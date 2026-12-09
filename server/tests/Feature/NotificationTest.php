<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\MaintenanceWindow;
use App\Models\NotificationDelivery;
use App\Models\NotificationIncident;
use App\Models\NotificationRecipient;
use App\Models\NotificationRecipientAssignment;
use App\Models\NotificationRecipientGroup;
use App\Models\NotificationRule;
use App\Models\RouteChange;
use App\Models\TransportProfile;
use App\Services\EventRecorder;
use App\Services\Notifications\DeliveryProcessor;
use App\Services\Notifications\IncidentNotifier;
use App\Services\Notifications\MessageComposer;
use App\Services\Notifications\NotificationScheduler;
use App\Services\Notifications\OfflineReviewService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    private Firewall $fw;

    private Gateway $wan1;

    private Gateway $wan2;

    private Gateway $wan3;

    private TransportProfile $webhook;

    private TransportProfile $mail;

    private NotificationRule $rule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:15:00Z'));
        $this->fw = $this->firewall(['name' => 'RGT-FW01']);
        $this->fw->site->update(['code' => 'RGT']);
        $this->wan1 = Gateway::factory()->create(['firewall_id' => $this->fw->id, 'name' => 'WAN1_DHCP', 'display_label' => 'FRITZ!Box', 'state' => 'down', 'is_default_route' => false]);
        $this->wan2 = Gateway::factory()->create(['firewall_id' => $this->fw->id, 'name' => 'WAN2_LTE', 'display_label' => 'LTE', 'state' => 'online', 'is_default_route' => true]);
        $this->wan3 = Gateway::factory()->create(['firewall_id' => $this->fw->id, 'name' => 'WAN3_PPPOE', 'display_label' => 'öffentliche IPv4', 'state' => 'down']);
        $this->webhook = TransportProfile::create([
            'customer_id' => $this->fw->customer_id, 'name' => 'noc', 'method' => 'webhook',
            'config' => ['url' => 'https://hooks.example/ogm', 'secret' => 's3cr3t'], 'is_enabled' => true,
        ]);
        $this->mail = TransportProfile::query()->where('is_default', true)->firstOrFail(); // migrated server mail profile
        $this->rule = NotificationRule::create([
            'customer_id' => $this->fw->customer_id, 'name' => 'all', 'event_types' => [], 'min_severity' => 'warning',
            'min_duration_seconds' => 60, 'repeat_interval_seconds' => 0, 'notify_recovery' => true,
            'include_historical' => false, 'send_offline_summary' => true, 'is_enabled' => true,
            'correlation_enabled' => true, 'correlation_window_seconds' => 30, 'respect_maintenance' => true,
        ]);
        $this->rule->webhooks()->sync([$this->webhook->id]);
        Http::fake(['hooks.example/*' => Http::response('ok')]);
    }

    private function routeChange(Gateway $from, Gateway $to, string $at, FailoverEpisode $episode): RouteChange
    {
        return RouteChange::create([
            'firewall_id' => $this->fw->id, 'address_family' => 'inet', 'changed_at' => $at,
            'from_gateway_id' => $from->id, 'to_gateway_id' => $to->id, 'from_ip' => $from->gateway_ip, 'to_ip' => $to->gateway_ip,
            'source' => 'routing_table', 'confidence' => 'confirmed', 'classification' => 'failover', 'failover_episode_id' => $episode->id,
        ]);
    }

    /**
     * Messages handed to the array mailer (the server mail profile uses the configured mailer).
     *
     * @return list<Email>
     */
    private function sentMails(): array
    {
        $transport = app('mail.manager')->mailer()->getSymfonyTransport();

        return array_values(array_map(fn ($m) => $m->getOriginalMessage(), iterator_to_array($transport->messages())));
    }

    private function down(Gateway $gateway, string $at): Event
    {
        $outage = GatewayOutage::create([
            'gateway_id' => $gateway->id, 'firewall_id' => $this->fw->id, 'kind' => 'down', 'started_at' => $at,
            'source' => 'gateway_log', 'confidence' => 'confirmed', 'status' => 'open',
        ]);

        return app(EventRecorder::class)->record(Event::GATEWAY_DOWN, CarbonImmutable::parse($at), 'critical', 'confirmed',
            $gateway->name.' down', 'gw:'.$outage->id, firewall: $this->fw, gateway: $gateway, subject: $outage);
    }

    private function recover(Gateway $gateway, string $at): ?Event
    {
        GatewayOutage::query()->where('gateway_id', $gateway->id)->where('status', 'open')
            ->update(['status' => 'closed', 'ended_at' => CarbonImmutable::parse($at)]);
        $gateway->update(['state' => 'online']);

        return app(EventRecorder::class)->record(Event::GATEWAY_RECOVERED, CarbonImmutable::parse($at), 'info', 'confirmed',
            $gateway->name.' recovered', 'gw:rec:'.$gateway->id.':'.$at, firewall: $this->fw, gateway: $gateway);
    }

    /**
     * Processes the delivery if it is still open and returns its resulting status. Messages that
     * are due immediately were already sent by the synchronous test queue when they were created.
     */
    private function process(?NotificationDelivery $delivery = null): ?string
    {
        $delivery ??= NotificationDelivery::query()->where('status', NotificationDelivery::QUEUED)->orderBy('id')->firstOrFail();
        app(DeliveryProcessor::class)->process($delivery->id);

        return $delivery->fresh()?->status;
    }

    private function mailRecipient(string $email, ?int $customerId, string $locale = 'de'): NotificationRecipient
    {
        return NotificationRecipient::create(['customer_id' => $customerId, 'name' => $email, 'email' => $email, 'locale' => $locale, 'is_enabled' => true]);
    }

    private function assign(NotificationRule $rule, NotificationRecipient|NotificationRecipientGroup $target, string $field = 'to', int $step = 0): void
    {
        NotificationRecipientAssignment::create([
            'assignable_type' => 'rule', 'assignable_id' => $rule->id, 'step' => $step, 'field' => $field,
            'notification_recipient_id' => $target instanceof NotificationRecipient ? $target->id : null,
            'notification_recipient_group_id' => $target instanceof NotificationRecipientGroup ? $target->id : null,
        ]);
    }

    public function test_initial_message_after_minimum_duration_with_signed_webhook(): void
    {
        $event = $this->down($this->wan1, '2026-12-09T09:14:50Z');
        $delivery = NotificationDelivery::query()->sole();
        $this->assertSame(NotificationDelivery::QUEUED, $delivery->status);
        $this->assertSame('initial', $delivery->kind);
        $this->assertSame('2026-12-09T09:15:50Z', $delivery->scheduled_for->toIso8601ZuluString(), 'max(min duration 60 s, window 30 s)');
        $this->assertSame(NotificationDelivery::QUEUED, $this->process($delivery), 'not due yet');
        Http::assertNothingSent();

        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:16:00Z'));
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($delivery));
        Http::assertSent(function (Request $request) use ($event) {
            $body = $request->body();
            $expected = 'sha256='.hash_hmac('sha256', $request->header('X-OGM-Timestamp')[0].'.'.$body, 's3cr3t');

            return $request->header('X-OGM-Signature')[0] === $expected
                && $request->data()['events'][0]['uuid'] === $event->uuid
                && ! str_contains($body, 's3cr3t');
        });
        $this->assertSame(1, $delivery->fresh()->attemptHistory()->count());
        $this->assertSame('accepted', $delivery->fresh()->attemptHistory()->first()->outcome);
    }

    public function test_resolved_before_minimum_duration_is_not_sent(): void
    {
        $this->down($this->wan1, '2026-12-09T09:14:50Z');
        $this->recover($this->wan1, '2026-12-09T09:15:10Z');
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:17:00Z'));
        $delivery = NotificationDelivery::query()->where('kind', 'initial')->sole();
        $this->assertSame(NotificationDelivery::CANCELLED, $this->process($delivery));
        $this->assertSame('condition_resolved', $delivery->fresh()->suppression_reason);
        $this->assertSame(0, NotificationDelivery::query()->where('kind', 'recovery')->count(), 'no all-clear without problem message');
        Http::assertNothingSent();
    }

    public function test_multi_stage_failover_is_correlated_with_update_and_all_clear(): void
    {
        $this->assign($this->rule, $this->mailRecipient('it@rgt.example', $this->fw->customer_id));
        $episode = FailoverEpisode::create([
            'firewall_id' => $this->fw->id, 'address_family' => 'inet', 'origin_gateway_id' => $this->wan1->id,
            'started_at' => '2026-12-09 09:15:36', 'status' => 'open', 'step_count' => 2, 'confidence' => 'confirmed',
        ]);
        $this->down($this->wan1, '2026-12-09T09:15:32Z');
        $this->routeChange($this->wan1, $this->wan3, '2026-12-09 09:15:36', $episode);
        $failover = fn (Gateway $to, string $at, int $seq) => app(EventRecorder::class)->record(Event::FAILOVER, CarbonImmutable::parse($at), 'warning', 'confirmed',
            'RGT-FW01: failover -> '.$to->name, 'fo:'.$seq, firewall: $this->fw, gateway: $to, details: ['episode_id' => $episode->id, 'sequence' => $seq], subject: $episode);
        $failover($this->wan3, '2026-12-09T09:15:36Z', 1);

        $incident = NotificationIncident::query()->sole();
        $this->assertSame(2, $incident->events()->count(), 'both events in one incident');
        $this->assertSame($episode->id, $incident->failover_episode_id);
        $mails = NotificationDelivery::query()->where('kind', 'initial')->where('method', 'smtp')->get();
        $this->assertCount(1, $mails, 'one initial message per rule and language');

        // Initial message after the window.
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:16:40Z'));
        foreach (NotificationDelivery::query()->where('kind', 'initial')->get() as $d) {
            $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($d));
        }
        $this->assertSame(['it@rgt.example'], array_map(fn ($a) => $a->getAddress(), $this->sentMails()[0]->getTo()));
        $initial = NotificationDelivery::query()->where('kind', 'initial')->where('method', 'smtp')->sole();
        $this->assertStringStartsWith('[KRITISCH] RGT – ', $initial->subject);

        // Second stage: WAN3 down, failover to WAN2 -> one update.
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:17:30Z'));
        $this->down($this->wan3, '2026-12-09T09:17:07Z');
        $this->routeChange($this->wan3, $this->wan2, '2026-12-09 09:17:11', $episode);
        $failover($this->wan2, '2026-12-09T09:17:11Z', 2);
        $this->assertSame(1, NotificationIncident::query()->count(), 'still one incident');
        $updates = NotificationDelivery::query()->where('kind', 'update')->where('method', 'smtp')->get();
        $this->assertCount(1, $updates);
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:18:00Z'));
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($updates->first()));
        $this->assertStringStartsWith('[UPDATE] RGT – Mehrere WAN-Ausfälle, Failover auf WAN2_LTE LTE', $updates->first()->fresh()->subject);

        // Recovery of both gateways + failback: all-clear with facts.
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:48:20Z'));
        $this->recover($this->wan3, '2026-12-09T09:46:15Z');
        $this->wan2->update(['is_default_route' => false]);
        $this->wan1->update(['is_default_route' => true]);
        $this->routeChange($this->wan2, $this->wan1, '2026-12-09 09:48:15', $episode);
        $episode->update(['status' => 'closed', 'ended_at' => '2026-12-09 09:48:15']);
        $this->recover($this->wan1, '2026-12-09T09:48:15Z');
        $incident->refresh();
        $this->assertSame('resolved', $incident->status);
        $recovery = NotificationDelivery::query()->where('kind', 'recovery')->where('method', 'smtp')->sole();
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($recovery));
        $recovery->refresh();
        $this->assertSame('[ENTWARNUNG] RGT – Internetanbindungen wieder verfügbar', $recovery->subject);

        $composed = app(MessageComposer::class)->compose($recovery);
        $this->assertStringContainsString('09.12.2026 10:15:32', $composed['text'], 'local time (Europe/Berlin)');
        $this->assertStringContainsString('09.12.2026 10:48:15', $composed['text']);
        $this->assertStringContainsString('32 Minuten 43 Sekunden', $composed['text']);
        $this->assertStringContainsString('Aktuelle Default-Route: WAN1_DHCP FRITZ!Box', $composed['text']);
        $this->assertStringContainsString('Failback erkannt', $composed['text']);
        $this->assertStringContainsString('WAN2_LTE LTE', $composed['text'], 'replacement connection');

        // Running the planner again does not create duplicates.
        app(IncidentNotifier::class)->plan($incident);
        $this->assertSame(1, NotificationDelivery::query()->where('kind', 'recovery')->where('method', 'smtp')->count());
        $this->assertSame(1, NotificationDelivery::query()->where('kind', 'update')->where('method', 'smtp')->count());
    }

    public function test_maintenance_and_historical_events_are_suppressed(): void
    {
        MaintenanceWindow::create([
            'customer_id' => $this->fw->customer_id, 'firewall_id' => $this->fw->id, 'title' => 'work',
            'starts_at' => '2026-12-09 09:00:00', 'ends_at' => '2026-12-09 11:00:00', 'suppress_notifications' => true, 'exclude_from_sla' => true,
        ]);
        $this->down($this->wan1, '2026-12-09T09:14:50Z');
        $this->assertSame('maintenance', NotificationDelivery::query()->sole()->suppression_reason);

        MaintenanceWindow::query()->delete();
        NotificationDelivery::query()->delete();
        NotificationIncident::query()->delete();
        $this->down($this->wan3, '2026-12-09T05:00:00Z'); // received 4 h late
        $this->assertSame(0, NotificationDelivery::query()->count(), 'historical events are summarized, not sent');
        $this->assertTrue(NotificationIncident::query()->sole()->is_historical);
    }

    public function test_escalation_and_repeat_while_condition_persists(): void
    {
        $oncall = $this->mailRecipient('oncall@example.com', $this->fw->customer_id);
        $this->assign($this->rule, $oncall, 'to', 1);
        $this->rule->update(['repeat_interval_seconds' => 600, 'escalation_steps' => [['after_seconds' => 900, 'webhook_profile_ids' => []]]]);
        $this->down($this->wan1, '2026-12-09T09:14:50Z');
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:16:00Z'));
        $this->process();

        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:30:00Z'));
        $stats = app(NotificationScheduler::class)->tick();
        $this->assertGreaterThanOrEqual(1, $stats['planned']);
        $escalation = NotificationDelivery::query()->where('kind', 'escalation')->sole();
        $this->assertSame(['oncall@example.com'], $escalation->recipients['to']);
        $this->assertSame(1, NotificationDelivery::query()->where('kind', 'repeat')->count());
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($escalation));
        $this->assertStringStartsWith('[ESKALATION]', $escalation->fresh()->subject);

        app(NotificationScheduler::class)->tick();
        $this->assertSame(1, NotificationDelivery::query()->where('kind', 'escalation')->count(), 'no duplicates');
    }

    public function test_global_and_specific_rules_do_not_duplicate_and_respect_tenants(): void
    {
        $other = Customer::factory()->create();
        $shared = $this->mailRecipient('noc@msp.example', null); // internal (global) recipient
        $customerIt = $this->mailRecipient('it@rgt.example', $this->fw->customer_id, 'en');
        $foreign = $this->mailRecipient('it@other.example', $other->id);
        $global = NotificationRule::create(['customer_id' => null, 'name' => 'global', 'event_types' => [], 'min_severity' => 'warning',
            'min_duration_seconds' => 0, 'is_enabled' => true, 'notify_recovery' => true, 'correlation_enabled' => true]);
        $this->assign($global, $shared);
        $this->assign($global, $foreign); // never receives messages of another customer
        $this->assign($this->rule, $shared, 'cc');
        $this->assign($this->rule, $customerIt);

        $this->down($this->wan1, '2026-12-09T09:14:50Z');
        $mails = NotificationDelivery::query()->where('method', 'smtp')->where('kind', 'initial')->get();
        $addresses = $mails->where('status', '!=', 'suppressed')->flatMap(fn ($d) => $d->allAddresses())->sort()->values()->all();
        $this->assertSame(['it@rgt.example', 'noc@msp.example'], $addresses, 'each address once, foreign recipient excluded');

        $globalDelivery = $mails->firstWhere('notification_rule_id', $global->id);
        $this->assertSame('suppressed', $globalDelivery->status);
        $this->assertSame('covered_by_more_specific_rule', $globalDelivery->suppression_reason);
        $this->assertSame(['noc@msp.example'], $globalDelivery->resolution['removed_addresses']);
        $this->assertSame(['en', 'de'], $mails->where('notification_rule_id', $this->rule->id)->pluck('locale')->sort()->reverse()->values()->all(), 'one message per language');
    }

    public function test_offline_review_summarizes_late_events_after_synchronization(): void
    {
        $collector = $this->collectorFor($this->fw);
        $collector->update(['pending_records' => 120]);
        $this->assign($this->rule, $this->mailRecipient('it@rgt.example', $this->fw->customer_id));
        $this->travelTo(CarbonImmutable::parse('2026-12-09T12:00:00Z'));
        $this->down($this->wan1, '2026-12-09T09:15:32Z');
        $this->down($this->wan3, '2026-12-09T09:17:07Z');
        $this->assertSame(0, NotificationDelivery::query()->count(), 'no flood of late single messages');

        $this->travelTo(CarbonImmutable::parse('2026-12-09T12:10:00Z'));
        $this->assertSame(0, app(OfflineReviewService::class)->run(), 'backlog not yet synchronized');
        $collector->update(['pending_records' => 0]);
        $this->assertSame(1, app(OfflineReviewService::class)->run());
        $this->assertSame(0, app(OfflineReviewService::class)->run(), 'only once');

        $review = NotificationIncident::query()->where('kind', 'offline_review')->sole();
        $this->assertFalse($review->details['incomplete']);
        $summary = NotificationDelivery::query()->where('kind', 'summary')->where('method', 'smtp')->sole();
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($summary));
        $this->assertSame('[RÜCKBLICK] RGT – Ereignisse während der Offline-Phase', $summary->fresh()->subject);
    }

    public function test_offline_review_is_marked_incomplete_after_maximum_wait(): void
    {
        $collector = $this->collectorFor($this->fw);
        $collector->update(['pending_records' => 50]);
        $this->travelTo(CarbonImmutable::parse('2026-12-09T12:00:00Z'));
        $this->down($this->wan1, '2026-12-09T09:15:32Z');
        $this->travelTo(CarbonImmutable::parse('2026-12-09T12:31:00Z'));
        $this->assertSame(1, app(OfflineReviewService::class)->run());
        $review = NotificationIncident::query()->where('kind', 'offline_review')->sole();
        $this->assertTrue($review->details['incomplete']);
        $this->assertSame(50, $review->details['pending_records']);
    }

    public function test_system_events_reach_only_global_rules(): void
    {
        $global = NotificationRule::create(['customer_id' => null, 'name' => 'system', 'event_types' => [Event::SYSTEM_JOB_FAILED], 'min_severity' => 'warning',
            'min_duration_seconds' => 0, 'is_enabled' => true, 'notify_recovery' => false, 'correlation_enabled' => true]);
        $this->assign($global, $this->mailRecipient('ops@msp.example', null));
        $event = app(EventRecorder::class)->system(Event::SYSTEM_JOB_FAILED, 'Background job failed: ImportFirewallLogs', 'job:test');
        $this->assertNotNull($event);
        $this->assertNull($event->customer_id);
        $delivery = NotificationDelivery::query()->where('notification_rule_id', $global->id)->sole();
        $this->assertSame('notice', $delivery->kind);
        $this->assertSame(0, NotificationDelivery::query()->where('notification_rule_id', $this->rule->id)->count());
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($delivery));
    }
}

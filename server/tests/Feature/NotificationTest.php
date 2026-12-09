<?php

namespace Tests\Feature;

use App\Jobs\SendNotification;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\MaintenanceWindow;
use App\Models\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use App\Services\EventRecorder;
use App\Services\Notifications\NotificationPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    private Firewall $fw;

    private Gateway $gateway;

    private NotificationChannel $webhook;

    private NotificationRule $rule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T10:00:00Z'));
        $this->fw = $this->firewall();
        $this->gateway = Gateway::factory()->create(['firewall_id' => $this->fw->id, 'name' => 'WAN1_DHCP', 'state' => 'down']);
        $this->webhook = NotificationChannel::create([
            'customer_id' => $this->fw->customer_id, 'name' => 'noc', 'type' => 'webhook',
            'config' => ['url' => 'https://hooks.example/ogm', 'secret' => 's3cr3t'], 'is_enabled' => true,
        ]);
        $this->rule = NotificationRule::create([
            'customer_id' => $this->fw->customer_id, 'name' => 'all', 'event_types' => [], 'min_severity' => 'warning',
            'min_duration_seconds' => 60, 'repeat_interval_seconds' => 0, 'notify_recovery' => true,
            'include_historical' => false, 'send_offline_summary' => true, 'is_enabled' => true,
        ]);
        $this->rule->channels()->sync([$this->webhook->id]);
        Http::fake(['hooks.example/*' => Http::response('ok')]);
    }

    private function outageEvent(string $at = '2026-12-09T09:59:30Z'): Event
    {
        $outage = GatewayOutage::create([
            'gateway_id' => $this->gateway->id, 'firewall_id' => $this->fw->id, 'kind' => 'down', 'started_at' => $at,
            'source' => 'gateway_log', 'confidence' => 'confirmed', 'status' => 'open',
        ]);

        return app(EventRecorder::class)->record(Event::GATEWAY_DOWN, CarbonImmutable::parse($at), 'critical', 'confirmed',
            'WAN1 down', 'gw:'.$outage->id, firewall: $this->fw, gateway: $this->gateway, subject: $outage);
    }

    public function test_minimum_duration_then_signed_webhook(): void
    {
        $event = $this->outageEvent();
        $delivery = NotificationDelivery::query()->sole();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame('2026-12-09T10:00:30Z', $delivery->scheduled_for->toIso8601ZuluString());
        Http::assertNothingSent();

        $this->travelTo(CarbonImmutable::parse('2026-12-09T10:01:00Z'));
        (new SendNotification($delivery->id))->handle(app(\App\Services\Notifications\ChannelSender::class), app(\App\Services\Notifications\ConditionChecker::class), app(NotificationPlanner::class));

        $this->assertSame('sent', $delivery->fresh()->status);
        Http::assertSent(function (Request $request) use ($event) {
            $body = $request->body();
            $expected = 'sha256='.hash_hmac('sha256', $request->header('X-OGM-Timestamp')[0].'.'.$body, 's3cr3t');

            return $request->header('X-OGM-Signature')[0] === $expected
                && $request->data()['event_uuid'] === $event->uuid
                && ! str_contains($body, 's3cr3t');
        });
    }

    public function test_resolved_before_minimum_duration_is_not_sent(): void
    {
        $this->outageEvent();
        GatewayOutage::query()->update(['status' => 'closed', 'ended_at' => '2026-12-09 10:00:10']);
        $this->travelTo(CarbonImmutable::parse('2026-12-09T10:02:00Z'));
        $delivery = NotificationDelivery::query()->sole();
        (new SendNotification($delivery->id))->handle(app(\App\Services\Notifications\ChannelSender::class), app(\App\Services\Notifications\ConditionChecker::class), app(NotificationPlanner::class));

        $this->assertSame('cancelled', $delivery->fresh()->status);
        $this->assertSame('condition_resolved', $delivery->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    public function test_maintenance_and_historical_events_are_suppressed(): void
    {
        MaintenanceWindow::create([
            'customer_id' => $this->fw->customer_id, 'firewall_id' => $this->fw->id, 'title' => 'work',
            'starts_at' => '2026-12-09 09:00:00', 'ends_at' => '2026-12-09 11:00:00', 'suppress_notifications' => true, 'exclude_from_sla' => true,
        ]);
        $this->outageEvent();
        $this->assertSame('maintenance', NotificationDelivery::query()->sole()->suppression_reason);

        MaintenanceWindow::query()->delete();
        NotificationDelivery::query()->delete();
        $this->outageEvent('2026-12-09T06:00:00Z'); // received 4 h late
        $this->assertSame('historical', NotificationDelivery::query()->sole()->suppression_reason);
    }

    public function test_recovery_only_after_notified_problem_and_deduplication(): void
    {
        $recovery = fn (string $at) => app(EventRecorder::class)->record(Event::GATEWAY_RECOVERED, CarbonImmutable::parse($at), 'info', 'confirmed',
            'WAN1 recovered', 'gw:rec:'.$at, firewall: $this->fw, gateway: $this->gateway);

        $recovery('2026-12-09T09:59:40Z');
        $this->assertSame('no_problem_notified', NotificationDelivery::query()->sole()->suppression_reason);

        NotificationDelivery::query()->delete();
        $event = $this->outageEvent();
        NotificationDelivery::query()->update(['status' => 'sent', 'sent_at' => now()]);
        $recovery('2026-12-09T10:00:05Z');
        // Recoveries are not delayed (sync queue in tests delivers immediately).
        $this->assertSame('sent', NotificationDelivery::query()->where('kind', 'recovery')->sole()->status);

        // Same event twice -> one delivery per rule/channel.
        app(NotificationPlanner::class)->plan($event->fresh());
        $this->assertSame(1, NotificationDelivery::query()->where('kind', 'initial')->count());
    }

    public function test_escalation_and_repeat_while_condition_persists(): void
    {
        $mail = NotificationChannel::create(['customer_id' => $this->fw->customer_id, 'name' => 'oncall', 'type' => 'email', 'config' => ['recipients' => ['oncall@example.com']], 'is_enabled' => true]);
        $this->rule->update(['repeat_interval_seconds' => 600, 'escalation_after_seconds' => 900, 'escalation_channel_id' => $mail->id]);
        $this->outageEvent();
        NotificationDelivery::query()->update(['status' => 'sent', 'sent_at' => '2026-12-09 10:00:30']);

        $this->travelTo(CarbonImmutable::parse('2026-12-09T10:20:00Z'));
        $stats = app(NotificationPlanner::class)->tick();
        $this->assertSame(1, $stats['repeats']);
        $this->assertSame(1, $stats['escalations']);
        $this->assertSame(1, NotificationDelivery::query()->where('kind', 'escalation')->where('notification_channel_id', $mail->id)->count());
        // Running the tick again does not duplicate.
        app(NotificationPlanner::class)->tick();
        $this->assertSame(1, NotificationDelivery::query()->where('kind', 'escalation')->count());
    }
}

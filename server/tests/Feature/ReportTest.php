<?php

namespace Tests\Feature;

use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\NotificationDelivery;
use App\Models\NotificationRecipient;
use App\Models\NotificationRecipientAssignment;
use App\Models\ReportRun;
use App\Models\ReportSchedule;
use App\Services\Notifications\DeliveryProcessor;
use App\Services\Notifications\MessageComposer;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\ReportPresenter;
use App\Services\Reports\ReportScheduler;
use App\Services\RetentionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReportTest extends TestCase
{
    public function test_periods_and_run_times(): void
    {
        $at = CarbonImmutable::parse('2026-12-01T06:30:00Z'); // 07:30 Berlin
        [$from, $to] = ReportPeriod::previous('monthly', $at, 'Europe/Berlin');
        $this->assertSame('2026-10-31T23:00:00Z', $from->toIso8601ZuluString());
        $this->assertSame('2026-11-30T23:00:00Z', $to->toIso8601ZuluString());
        [$from] = ReportPeriod::previous('quarterly', $at, 'Europe/Berlin');
        $this->assertSame('2026-06-30T22:00:00Z', $from->toIso8601ZuluString(), 'Q3 starts 1 July (CEST)');
        [$from, $to] = ReportPeriod::previous('weekly', CarbonImmutable::parse('2026-12-09T10:00:00Z'), 'Europe/Berlin');
        $this->assertSame('2026-11-29T23:00:00Z', $from->toIso8601ZuluString(), 'previous Monday');
        $this->assertSame('2026-12-01T06:00:00Z', ReportPeriod::nextRun('monthly', '07:00', 'Europe/Berlin', CarbonImmutable::parse('2026-11-15T00:00:00Z'))->toIso8601ZuluString());
        $this->assertSame('2026-12-10T06:00:00Z', ReportPeriod::nextRun('daily', '07:00', 'Europe/Berlin', CarbonImmutable::parse('2026-12-09T06:00:00Z'))->toIso8601ZuluString());
        $this->assertSame('2027-01-01T06:00:00Z', ReportPeriod::nextRun('yearly', '07:00', 'Europe/Berlin', CarbonImmutable::parse('2026-12-09T06:00:00Z'))->toIso8601ZuluString());
        $this->assertSame('November 2026', ReportPeriod::label('monthly', CarbonImmutable::parse('2026-10-31T23:00:00Z'), 'Europe/Berlin', 'de'));
        $this->assertSame('KW 49/2026', ReportPeriod::label('weekly', CarbonImmutable::parse('2026-11-29T23:00:00Z'), 'Europe/Berlin', 'de'));
    }

    public function test_monthly_report_with_pdf_and_csv_is_generated_and_sent(): void
    {
        Storage::fake(ReportPresenter::DISK);
        $this->travelTo(CarbonImmutable::parse('2026-11-30T12:00:00Z'));
        $fw = $this->firewall(['name' => 'RGT-FW01']);
        $fw->site->update(['code' => 'RGT']);
        $gateway = Gateway::factory()->create(['firewall_id' => $fw->id, 'name' => 'WAN1_DHCP', 'display_label' => 'FRITZ!Box']);
        GatewayOutage::create(['gateway_id' => $gateway->id, 'firewall_id' => $fw->id, 'kind' => 'down', 'started_at' => '2026-11-10 08:00:00',
            'ended_at' => '2026-11-10 08:32:43', 'duration_seconds' => 1963, 'source' => 'gateway_log', 'confidence' => 'confirmed', 'status' => 'closed']);
        $schedule = ReportSchedule::create([
            'customer_id' => $fw->customer_id, 'site_id' => $fw->site_id, 'name' => 'Monatsbericht RGT', 'interval' => 'monthly', 'send_time' => '07:00',
            'timezone' => 'Europe/Berlin', 'locale' => 'de', 'formats' => ['html', 'pdf', 'csv'], 'is_enabled' => true,
            'next_run_at' => '2026-12-01 06:00:00',
        ]);
        $recipient = NotificationRecipient::create(['customer_id' => $fw->customer_id, 'name' => 'GF', 'email' => 'gf@rgt.example', 'locale' => 'de', 'is_enabled' => true]);
        NotificationRecipientAssignment::create(['assignable_type' => 'report', 'assignable_id' => $schedule->id, 'step' => 0, 'field' => 'to', 'notification_recipient_id' => $recipient->id]);

        $this->assertSame(0, app(ReportScheduler::class)->dispatchDue(), 'not due yet');
        $this->travelTo(CarbonImmutable::parse('2026-12-01T06:00:30Z'));
        $this->assertSame(1, app(ReportScheduler::class)->dispatchDue()); // sync queue generates immediately
        $this->assertSame(0, app(ReportScheduler::class)->dispatchDue(), 'idempotent');
        $this->assertSame('2027-01-01T06:00:00Z', $schedule->fresh()->next_run_at->toIso8601ZuluString());

        $run = ReportRun::query()->sole();
        $this->assertSame('sent', $run->status);
        $this->assertSame(['csv', 'pdf'], collect($run->files)->pluck('format')->sort()->values()->all());
        $gatewayRow = $run->summary['gateways'][0];
        $this->assertSame(1, $gatewayRow['outage_count']);
        $this->assertSame(1963, $gatewayRow['outage_seconds']);

        $delivery = NotificationDelivery::query()->where('kind', 'report')->sole();
        $composed = app(MessageComposer::class)->compose($delivery);
        $this->assertSame('[MONATSBERICHT] RGT – Gateway-Verfügbarkeit November 2026', $composed['subject']);
        $this->assertSame([], $composed['unknown']);
        $attachments = collect($composed['message']->attachments);
        $this->assertStringStartsWith('%PDF', (string) $attachments->firstWhere('mime', 'application/pdf')['content']);
        $csv = (string) $attachments->firstWhere('mime', 'text/csv')['content'];
        $this->assertStringContainsString('WAN1_DHCP FRITZ!Box', $csv);
        $this->assertStringContainsString('10.11.2026 09:00:00', $csv, 'local time in the outage list');

        $this->assertSame(NotificationDelivery::ACCEPTED, $delivery->status, 'sent by the queue right after generation');
        $this->assertNull(app(DeliveryProcessor::class)->process($delivery->id), 'nothing to do twice');

        // Temporary files are removed after their retention.
        $this->travelTo(CarbonImmutable::parse('2026-12-20T00:00:00Z'));
        app(RetentionService::class)->run();
        $this->assertNull($run->fresh()->files);
        Storage::disk(ReportPresenter::DISK)->assertMissing($run->files[0]['path']);
    }

    public function test_report_scope_respects_tenants_in_the_ui(): void
    {
        $fw = $this->firewall();
        $other = $this->firewall();
        $admin = $this->userWithRole('admin', [$fw->customer_id]);
        $this->actingAs($admin)->post('/notifications/reports', [
            'name' => 'foreign', 'customer_id' => $other->customer_id, 'interval' => 'monthly', 'send_time' => '07:00',
            'timezone' => 'Europe/Berlin', 'locale' => 'de', 'formats' => ['html'],
        ])->assertForbidden();
        $this->actingAs($admin)->post('/notifications/reports', [
            'name' => 'global', 'customer_id' => '', 'interval' => 'monthly', 'send_time' => '07:00',
            'timezone' => 'Europe/Berlin', 'locale' => 'de', 'formats' => ['html'],
        ])->assertForbidden();
        $this->actingAs($admin)->post('/notifications/reports', [
            'name' => 'own', 'customer_id' => $fw->customer_id, 'firewall_id' => $other->id, 'interval' => 'monthly', 'send_time' => '07:00',
            'timezone' => 'Europe/Berlin', 'locale' => 'de', 'formats' => ['html'],
        ])->assertSessionHasErrors('firewall_id');
        $this->assertSame(0, ReportSchedule::query()->count());
    }
}

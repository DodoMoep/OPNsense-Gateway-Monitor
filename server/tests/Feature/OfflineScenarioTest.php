<?php

namespace Tests\Feature;

use App\Ingestion\IngestionService;
use App\Models\Collector;
use App\Models\DataGap;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayMeasurement;
use App\Models\GatewayOutage;
use App\Services\Collectors\CollectorSync;
use App\Services\StalenessEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Scenarios C, E, G, J (server side): data recorded locally while the central server was
 * unreachable is synchronized later with original timestamps; unreachability is not an outage.
 */
class OfflineScenarioTest extends TestCase
{
    private Firewall $fw;

    private Collector $collector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T08:00:00Z'));
        $this->fw = $this->firewall();
        $this->collector = $this->collectorFor($this->fw);
        $this->collector->update(['last_heartbeat_at' => now(), 'connectivity' => 'online']);
    }

    private function statusRecord(string $at): array
    {
        return $this->record($this->fw, 'gateway_status', $this->fixture('real-26.7/logs-and-status/GatewayStatus.json'), $at, ['endpoint' => 'gateway_status']);
    }

    public function test_collector_offline_and_backlog_sync_restores_history_without_gaps(): void
    {
        $ingestion = app(IngestionService::class);
        $ingestion->ingest($this->fw, [$this->statusRecord('2026-12-09T07:59:30Z'), $this->statusRecord('2026-12-09T08:00:00Z')], 'collector');

        // Central server unreachable for the collector: no heartbeats for 30 minutes.
        $this->travelTo(CarbonImmutable::parse('2026-12-09T08:30:00Z'));
        $this->assertSame(1, app(CollectorSync::class)->evaluateOffline());
        $this->assertSame('offline', $this->collector->fresh()->connectivity);
        $this->assertSame(1, Event::query()->where('type', Event::COLLECTOR_OFFLINE)->count());
        $this->assertSame(1, DataGap::query()->whereNull('ended_at')->count(), 'pending data is shown as open gap');

        // Gateways become unknown, never "down" (missing heartbeats prove nothing).
        app(StalenessEvaluator::class)->run();
        $this->assertSame(['unknown'], Gateway::query()->pluck('state')->unique()->values()->all());
        $this->assertSame(0, GatewayOutage::query()->count());

        // Collector returns and uploads the buffered readings with original timestamps.
        $records = [];
        for ($t = CarbonImmutable::parse('2026-12-09T08:00:30Z'); $t->lessThanOrEqualTo(CarbonImmutable::parse('2026-12-09T08:30:00Z')); $t = $t->addSeconds(30)) {
            $records[] = $this->statusRecord($t->toIso8601ZuluString());
        }
        $result = app(CollectorSync::class)->batch($this->collector, ['batch_id' => (string) Str::uuid(), 'records' => $records]);
        $this->assertSame(count($records), $result['accepted']);

        $this->assertSame(0, DataGap::query()->count(), 'gap fully closed by synchronized data');
        $this->assertSame('2026-12-09T08:00:30Z', GatewayMeasurement::query()->orderBy('measured_at')->skip(6)->first()->measured_at->toIso8601ZuluString());
        $this->assertSame('online', Gateway::query()->first()->state);
    }

    public function test_unrecoverable_period_stays_visible_as_gap_scenario_j(): void
    {
        $ingestion = app(IngestionService::class);
        $ingestion->ingest($this->fw, [$this->statusRecord('2026-12-09T08:00:00Z')], 'collector');
        // Power failure of firewall and collector: next data only 40 minutes later.
        $this->travelTo(CarbonImmutable::parse('2026-12-09T08:41:00Z'));
        $ingestion->ingest($this->fw, [$this->statusRecord('2026-12-09T08:40:00Z')], 'collector');

        $gap = DataGap::query()->sole();
        $this->assertSame('2026-12-09T08:00:00Z', $gap->started_at->toIso8601ZuluString());
        $this->assertSame('2026-12-09T08:40:00Z', $gap->ended_at->toIso8601ZuluString());
        $this->assertFalse($gap->reconstructable);
        $this->assertSame(1, Event::query()->where('type', Event::DATA_GAP)->count());
    }

    public function test_firewall_unreachable_is_not_a_gateway_outage_scenario_g(): void
    {
        $ingestion = app(IngestionService::class);
        $ingestion->ingest($this->fw, [$this->statusRecord('2026-12-09T08:00:00Z')], 'collector');

        $errors = [];
        foreach (['08:00:30', '08:01:00', '08:01:30'] as $i => $time) {
            $errors[] = $this->record($this->fw, 'poll_error', null, "2026-12-09T{$time}Z", ['endpoint' => 'gateway_status', 'error_class' => 'timeout', 'error' => 'timed out']);
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-09T08:05:00Z'));
        $ingestion->ingest($this->fw, $errors, 'collector');

        $fw = $this->fw->fresh();
        $this->assertSame('unreachable', $fw->reachability);
        $event = Event::query()->where('type', Event::FIREWALL_UNREACHABLE)->sole();
        $this->assertSame('2026-12-09T08:00:30Z', $event->occurred_at->toIso8601ZuluString());

        app(StalenessEvaluator::class)->run();
        $this->assertSame(['unknown'], Gateway::query()->pluck('state')->unique()->values()->all());
        $this->assertSame(0, GatewayOutage::query()->count());
        $this->assertSame(0, Event::query()->where('type', Event::GATEWAY_DOWN)->count());

        // Recovery.
        $ingestion->ingest($this->fw, [$this->statusRecord('2026-12-09T08:05:00Z')], 'collector');
        $this->assertSame('reachable', $this->fw->fresh()->reachability);
        $this->assertSame(1, Event::query()->where('type', Event::FIREWALL_RECOVERED)->count());
    }

    public function test_late_events_are_flagged_historical(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09T12:00:00Z'));
        app(IngestionService::class)->ingest($this->fw, [
            $this->record($this->fw, 'log_rows', $this->logPayload('gateways', 'ALERT', [
                $this->row('2026-12-09T09:00:00', 'ALERT: WAN1_DHCP (Addr: 8.8.8.8 Alarm: none -> down RTT: 0 ms RTTd: 0 ms Loss: 100 %)'),
            ]), '2026-12-09T08:00:05Z'),
        ], 'collector');

        $event = Event::query()->where('type', Event::GATEWAY_DOWN)->sole();
        $this->assertTrue($event->is_historical);
        $this->assertSame('2026-12-09T08:00:00Z', $event->occurred_at->toIso8601ZuluString(), 'CET log time converted to UTC');
    }
}

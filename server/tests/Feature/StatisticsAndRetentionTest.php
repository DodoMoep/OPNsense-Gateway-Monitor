<?php

namespace Tests\Feature;

use App\Models\Gateway;
use App\Models\GatewayMeasurement;
use App\Models\GatewayOutage;
use App\Models\GatewayStatistic;
use App\Models\GatewayStatusHistory;
use App\Models\MaintenanceWindow;
use App\Models\RawLog;
use App\Services\RetentionService;
use App\Services\Statistics\StatisticsService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class StatisticsAndRetentionTest extends TestCase
{
    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10T00:00:00Z'));
        $this->gateway = Gateway::factory()->create();
    }

    private function segment(string $state, string $from, string $to): void
    {
        GatewayStatusHistory::create([
            'gateway_id' => $this->gateway->id, 'state' => $state, 'source' => 'direct', 'confidence' => 'confirmed',
            'started_at' => $from, 'ended_at' => $to, 'last_observed_at' => $to,
        ]);
    }

    public function test_unknown_time_is_not_counted_as_available(): void
    {
        // 00:00-02:00 known (online, with a confirmed 10 min outage), 02:00-03:00 no data.
        $this->segment('online', '2026-12-09 00:00:00', '2026-12-09 02:00:00');
        GatewayOutage::create([
            'gateway_id' => $this->gateway->id, 'firewall_id' => $this->gateway->firewall_id, 'kind' => 'down',
            'started_at' => '2026-12-09 01:00:00', 'ended_at' => '2026-12-09 01:10:00', 'duration_seconds' => 600,
            'source' => 'gateway_log', 'confidence' => 'confirmed', 'status' => 'closed',
        ]);

        $stats = app(StatisticsService::class)->forGateway($this->gateway, CarbonImmutable::parse('2026-12-09T00:00:00Z'), CarbonImmutable::parse('2026-12-09T03:00:00Z'));

        $this->assertSame(7200, $stats['known_seconds']);
        $this->assertSame(600, $stats['down_seconds']);
        $this->assertSame(3600, $stats['unknown_seconds']);
        $this->assertSame(91.667, $stats['availability_pct']);
        $this->assertSame(66.67, $stats['coverage_pct']);
        $this->assertSame(1, $stats['outage_count']);
        $this->assertSame(600, $stats['outage_max_seconds']);
    }

    public function test_maintenance_is_excluded_from_sla(): void
    {
        $this->segment('online', '2026-12-09 00:00:00', '2026-12-09 01:00:00');
        $this->segment('down', '2026-12-09 01:00:00', '2026-12-09 01:30:00');
        $this->segment('online', '2026-12-09 01:30:00', '2026-12-09 02:00:00');
        MaintenanceWindow::create([
            'customer_id' => $this->gateway->firewall->customer_id, 'title' => 'Provider work',
            'starts_at' => '2026-12-09 01:00:00', 'ends_at' => '2026-12-09 01:30:00',
            'suppress_notifications' => true, 'exclude_from_sla' => true,
        ]);
        $from = CarbonImmutable::parse('2026-12-09T00:00:00Z');
        $to = CarbonImmutable::parse('2026-12-09T02:00:00Z');

        config(['ogm.statistics.sla_exclude_maintenance' => true]);
        $this->assertSame(100.0, (float) app(StatisticsService::class)->forGateway($this->gateway, $from, $to)['availability_pct']);
        config(['ogm.statistics.sla_exclude_maintenance' => false]);
        $this->assertSame(75.0, (float) app(StatisticsService::class)->forGateway($this->gateway, $from, $to)['availability_pct']);
    }

    public function test_hourly_aggregation_and_long_range_queries_agree(): void
    {
        $this->segment('online', '2026-12-07 00:00:00', '2026-12-09 23:59:59');
        GatewayMeasurement::create(['gateway_id' => $this->gateway->id, 'measured_at' => '2026-12-08 10:00:00', 'rtt_ms' => 10, 'rttd_ms' => 1, 'loss_pct' => 0, 'state' => 'online', 'source' => 'direct']);
        GatewayMeasurement::create(['gateway_id' => $this->gateway->id, 'measured_at' => '2026-12-08 10:00:30', 'rtt_ms' => 30, 'rttd_ms' => 1, 'loss_pct' => 10, 'state' => 'online', 'source' => 'direct']);

        $result = app(StatisticsService::class)->aggregate(72);
        $this->assertSame(72, $result['hours']);
        $this->assertSame(72, GatewayStatistic::forPeriod('hourly')->count());
        $this->assertSame(3, GatewayStatistic::forPeriod('daily')->count());
        $hour = GatewayStatistic::forPeriod('hourly')->where('period_start', '2026-12-08 10:00:00')->first();
        $this->assertSame(20.0, (float) $hour->rtt_avg_ms);
        $this->assertSame(30.0, (float) $hour->rtt_max_ms);

        $stats = app(StatisticsService::class)->forGateway($this->gateway, CarbonImmutable::parse('2026-12-07T00:00:00Z'), CarbonImmutable::parse('2026-12-10T00:00:00Z'));
        $this->assertSame(20.0, (float) $stats['rtt_avg_ms']);
        $this->assertSame(5.0, (float) $stats['loss_avg_pct']);
        $this->assertSame(2, $stats['samples']);
    }

    public function test_retention_deletes_raw_data_only_after_aggregation(): void
    {
        GatewayMeasurement::create(['gateway_id' => $this->gateway->id, 'measured_at' => '2026-08-01 00:00:00', 'rtt_ms' => 1, 'state' => 'online', 'source' => 'direct']);
        GatewayMeasurement::create(['gateway_id' => $this->gateway->id, 'measured_at' => '2026-12-09 00:00:00', 'rtt_ms' => 1, 'state' => 'online', 'source' => 'direct']);
        RawLog::create([
            'firewall_id' => $this->gateway->firewall_id, 'log_type' => 'gateways', 'fingerprint' => str_repeat('a', 64),
            'local_timestamp' => '2026-01-01T00:00:00', 'logged_at' => '2026-01-01 00:00:00', 'line' => 'old', 'source' => 'direct', 'received_at' => now(),
        ]);

        $first = app(RetentionService::class)->run();
        $this->assertSame(1, $first['measurements_skipped'], 'no aggregation yet: measurements kept');
        $this->assertSame(2, GatewayMeasurement::query()->count());
        $this->assertSame(0, RawLog::query()->count());

        app(StatisticsService::class)->aggregate(1);
        app(RetentionService::class)->run();
        $this->assertSame(1, GatewayMeasurement::query()->count());
    }
}

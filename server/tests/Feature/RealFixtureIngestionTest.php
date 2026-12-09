<?php

namespace Tests\Feature;

use App\Ingestion\IngestionService;
use App\Models\ConfigurationWarning;
use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayGroup;
use App\Models\GatewayMeasurement;
use App\Models\GatewayOutage;
use App\Models\RawLog;
use App\Models\RouteChange;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Uses the anonymized real OPNsense 26.7 exports in test-fixtures/opnsense/real-26.7.
 */
class RealFixtureIngestionTest extends TestCase
{
    private Firewall $fw;

    private IngestionService $ingestion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:00:00Z'));
        $this->fw = $this->firewall();
        $this->ingestion = app(IngestionService::class);
    }

    private function ingestConfiguration(): void
    {
        $result = $this->ingestion->ingest($this->fw, [
            $this->record($this->fw, 'gateway_config', $this->fixture('real-26.7/configuration/GatewaySearch.json'), '2026-12-09T08:54:42Z', ['endpoint' => 'gateway_config']),
            $this->record($this->fw, 'routing_settings', $this->fixture('real-26.7/configuration/RoutingSettings.json'), '2026-12-09T08:54:42Z', ['endpoint' => 'routing_settings']),
            $this->record($this->fw, 'group_config', $this->fixture('real-26.7/configuration/GatewayGroupSearch.json'), '2026-12-09T08:54:43Z', ['endpoint' => 'group_config']),
        ], 'direct');
        $this->assertSame(3, $result['accepted'], json_encode($result));
    }

    public function test_configuration_gateways_groups_and_scenario_h_warning(): void
    {
        $this->ingestConfiguration();

        $gateways = Gateway::query()->where('firewall_id', $this->fw->id)->get()->keyBy('name');
        $this->assertCount(3, $gateways);
        $this->assertSame('e82d1843-1e96-41f9-89c6-61ce608a0e11', $gateways['WAN1_DHCP']->uuid);
        $this->assertSame(1, $gateways['WAN1_DHCP']->priority);
        $this->assertSame(50, $gateways['WAN3_DHCP']->priority);
        $this->assertSame(255, $gateways['WAN2_STATIC']->priority);
        $this->assertTrue($gateways['WAN3_DHCP']->is_dynamic);
        $this->assertSame('200', $gateways['WAN1_DHCP']->thresholds['effective']['latencylow']);
        $this->assertNull($gateways['WAN1_DHCP']->thresholds['configured']['latencylow']);

        $groups = GatewayGroup::query()->where('firewall_id', $this->fw->id)->with('members')->get()->keyBy('name');
        $this->assertCount(5, $groups);
        $this->assertSame([1, 2, 3], $groups['GWG_PROD_FAILOVER_LTE']->members->pluck('tier')->all());
        $this->assertSame(['WAN3_DHCP', 'WAN1_DHCP'], $groups['GWG_MARQUIS']->members->sortBy('tier')->pluck('gateway_name')->values()->all());

        // Scenario H: group references WAN2_DHCP which does not exist (WAN2_STATIC does).
        $member = $groups['WAN2_GWG']->members->first();
        $this->assertTrue($member->is_missing);
        $warning = ConfigurationWarning::query()->where('code', 'group_member_missing')->whereNull('resolved_at')->first();
        $this->assertNotNull($warning);
        $this->assertSame('WAN2_DHCP', $warning->context['gateway']);
        $this->assertContains('WAN2_STATIC', $warning->context['suggestions']);
        $this->assertTrue($groups['WAN2_GWG']->present_in_config, 'group stays visible');
        // The monitor never writes to the firewall; nothing else to assert than "no HTTP" here.
    }

    public function test_status_and_routes(): void
    {
        $this->ingestConfiguration();
        $this->ingestion->ingest($this->fw, [
            $this->record($this->fw, 'gateway_status', $this->fixture('real-26.7/logs-and-status/GatewayStatus.json'), '2026-12-09T08:49:40Z', ['endpoint' => 'gateway_status']),
            $this->record($this->fw, 'routes', $this->fixture('real-26.7/logs-and-status/RoutingTable.json'), '2026-12-09T08:49:41Z', ['endpoint' => 'routes']),
        ], 'direct');

        $wan1 = Gateway::query()->where('firewall_id', $this->fw->id)->where('name', 'WAN1_DHCP')->first();
        $this->assertSame('online', $wan1->state);
        $this->assertSame(3.1, $wan1->rtt_ms);
        $this->assertSame(1.9, $wan1->rttd_ms);
        $this->assertSame(0.0, $wan1->loss_pct);
        $this->assertSame('none', $wan1->raw_status);
        $this->assertTrue($wan1->is_default_route);
        $this->assertSame(3, GatewayMeasurement::query()->count());
        $this->assertSame('reachable', $this->fw->fresh()->reachability);

        $wan3 = Gateway::query()->where('name', 'WAN3_DHCP')->first();
        $this->assertSame('203.0.113.1', $wan3->gateway_ip, 'dynamic gateway IP comes from status');
        $this->assertFalse($wan3->is_default_route);

        $marquis = GatewayGroup::query()->where('name', 'GWG_MARQUIS')->first();
        $this->assertSame(1, $marquis->derived_active_tier);
        $this->assertSame('ok', $marquis->status);
    }

    public function test_logs_produce_outages_route_changes_and_failover_episodes(): void
    {
        $this->ingestConfiguration();
        $system = $this->fixture('real-26.7/logs-and-status/system_filter_1.json')['rows'];
        $gateways = $this->fixture('real-26.7/logs-and-status/gateways_filter_1.json')['rows'];

        $result = $this->ingestion->ingest($this->fw, [
            $this->record($this->fw, 'log_rows', $this->logPayload('gateways', 'ALERT', $gateways), '2026-12-09T08:50:00Z'),
            $this->record($this->fw, 'log_rows', $this->logPayload('system', 'ROUTING:', $system), '2026-12-09T08:50:01Z'),
        ], 'direct', historical: true);
        $this->assertSame(2, $result['accepted']);
        $this->assertSame(200, RawLog::query()->count());

        // WAN3 07:56:39 loss -> down, 07:56:50 down -> none (local CET) = 11 s.
        $wan3 = Gateway::query()->where('name', 'WAN3_DHCP')->first();
        $outage = GatewayOutage::query()->where('gateway_id', $wan3->id)->where('kind', 'down')
            ->where('started_at', '2026-12-09 06:56:39')->first();
        $this->assertNotNull($outage);
        $this->assertSame('2026-12-09T06:56:50Z', $outage->ended_at->toIso8601ZuluString());
        $this->assertSame(11, $outage->duration_seconds);
        $this->assertSame('confirmed', $outage->confidence);

        // Route changes from "setting inet default route" lines.
        $changes = RouteChange::query()->where('firewall_id', $this->fw->id)->where('source', 'system_log')->orderBy('changed_at')->get();
        $this->assertSame(['192.168.99.1', '192.168.188.1', '192.168.99.1', '192.168.188.1', '192.168.99.1', '192.168.188.1'], $changes->pluck('to_ip')->all());
        $this->assertSame(['WAN1_DHCP', 'WAN3_DHCP'], $changes[0]->down_gateways);

        $episodes = FailoverEpisode::query()->where('firewall_id', $this->fw->id)->orderBy('started_at')->get();
        $this->assertCount(3, $episodes);
        $this->assertTrue($episodes->every(fn ($e) => $e->status === 'closed'));
        $this->assertSame('192.168.188.1', $episodes[0]->origin_ip);
        // First change has no known previous route -> origin assumed from "ignoring down gateways".
        $this->assertSame('assumed', $episodes[0]->confidence);
        $this->assertSame('confirmed', $episodes[1]->confidence);
        $this->assertSame(70, $episodes[0]->duration_seconds); // 03:12:47 -> 03:13:57
        $this->assertSame(10, $episodes[2]->duration_seconds); // 06:06:44 -> 06:06:54
        $this->assertSame('WAN2_STATIC', $episodes[2]->path[0]['name']);

        $this->assertGreaterThanOrEqual(3, Event::query()->where('type', Event::FAILOVER)->count());
        $this->assertTrue(Event::query()->where('type', Event::FAILOVER)->first()->is_historical);

        // Re-ingesting the same rows (overlapping incremental import) creates nothing new.
        $before = [GatewayOutage::count(), RouteChange::count(), FailoverEpisode::count(), Event::count()];
        $this->ingestion->ingest($this->fw, [
            $this->record($this->fw, 'log_rows', $this->logPayload('system', 'ROUTING:', $system), '2026-12-09T08:51:00Z'),
            $this->record($this->fw, 'log_rows', $this->logPayload('gateways', 'ALERT', $gateways), '2026-12-09T08:51:01Z'),
        ], 'direct');
        $this->assertSame($before, [GatewayOutage::count(), RouteChange::count(), FailoverEpisode::count(), Event::count()]);
    }

    public function test_full_1000_row_exports_do_not_fail_and_keep_unknown_lines(): void
    {
        $this->ingestConfiguration();
        $result = $this->ingestion->ingest($this->fw, [
            $this->record($this->fw, 'log_rows', $this->logPayload('gateways', '', $this->fixture('real-26.7/logs-and-status/gateways_limit_1000.json')['rows']), '2026-12-09T08:50:00Z'),
            $this->record($this->fw, 'log_rows', $this->logPayload('system', '', $this->fixture('real-26.7/logs-and-status/system_limit_1000.json')['rows']), '2026-12-09T08:50:00Z'),
        ], 'direct', historical: true);

        $this->assertSame(0, $result['rejected'], json_encode($result['errors']));
        $this->assertSame(2000, RawLog::query()->count());
        $this->assertGreaterThan(0, GatewayOutage::query()->count());
    }
}

<?php

namespace Tests\Feature;

use App\Ingestion\IngestionService;
use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\FailoverEvent;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\RouteChange;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Mandatory failover scenarios A and B (brief section 33) with SYNTHETIC log lines.
 * Reference configuration (section 34): WAN1_DHCP prio 1, WAN3_DHCP prio 50, WAN2_STATIC prio 255.
 */
class FailoverScenarioTest extends TestCase
{
    private Firewall $fw;

    private IngestionService $ingestion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-01T12:00:00Z'));
        $this->fw = $this->firewall(['timezone' => 'UTC']);
        $this->ingestion = app(IngestionService::class);

        $config = ['rows' => [
            $this->gw('11111111-1111-1111-1111-111111111111', 'WAN1_DHCP', '10.0.1.1', 1, true),
            $this->gw('33333333-3333-3333-3333-333333333333', 'WAN3_DHCP', '10.0.3.1', 50),
            $this->gw('22222222-2222-2222-2222-222222222222', 'WAN2_STATIC', '10.0.2.1', 255),
        ]];
        $routes = [['proto' => 'ipv4', 'destination' => 'default', 'gateway' => '10.0.1.1', 'flags' => 'UGS', 'netif' => 'igb0', 'intf_description' => 'WAN1']];
        $this->ingest([
            $this->record($this->fw, 'gateway_config', $config, '2026-06-01T09:00:00Z'),
            $this->record($this->fw, 'routes', $routes, '2026-06-01T09:00:00Z'),
        ]);
    }

    private function gw(string $uuid, string $name, string $ip, int $prio, bool $default = false): array
    {
        return ['uuid' => $uuid, 'name' => $name, 'gateway' => $ip, 'priority' => (string) $prio, 'ipprotocol' => 'inet',
            'disabled' => false, 'monitor' => '192.0.2.'.$prio % 250, 'monitor_disable' => '0', 'defaultgw' => $default, 'interface' => 'wan'];
    }

    private function ingest(array $records): void
    {
        $result = $this->ingestion->ingest($this->fw, $records, 'collector');
        $this->assertSame(0, $result['rejected'], json_encode($result['errors']));
    }

    private function alarm(string $time, string $gw, string $from, string $to): array
    {
        return $this->row("2026-06-01T{$time}", "ALERT: {$gw} (Addr: 192.0.2.1 Alarm: {$from} -> {$to} RTT: 5.0 ms RTTd: 1.0 ms Loss: ".($to === 'none' ? '0.0' : '100.0').' %)');
    }

    /**
     * @param  list<string>  $down
     * @return list<array<string,mixed>>
     */
    private function routing(string $time, string $ip, array $down, string $pid): array
    {
        $rows = [];
        // Newest first: setting line after the ignoring line of the same run.
        $rows[] = $this->row("2026-06-01T{$time}", "/usr/local/etc/rc.routing_configure: ROUTING: setting inet default route to {$ip}", 'opnsense', $pid);
        if ($down !== []) {
            $rows[] = $this->row("2026-06-01T{$time}", '/usr/local/etc/rc.routing_configure: ROUTING: ignoring down gateways: '.implode(', ', $down), 'opnsense', $pid);
        }

        return $rows;
    }

    public function test_scenario_a_outage_failover_failback(): void
    {
        $gatewayRows = [
            $this->alarm('10:20:05', 'WAN1_DHCP', 'down', 'none'),
            $this->alarm('10:00:00', 'WAN1_DHCP', 'none', 'down'),
        ];
        $systemRows = array_merge(
            $this->routing('10:20:10', '10.0.1.1', [], '200'),
            $this->routing('10:00:10', '10.0.3.1', ['WAN1_DHCP'], '100'),
        );
        $this->ingest([
            $this->record($this->fw, 'log_rows', $this->logPayload('gateways', 'ALERT', $gatewayRows), '2026-06-01T10:21:00Z'),
            $this->record($this->fw, 'log_rows', $this->logPayload('system', 'ROUTING:', $systemRows), '2026-06-01T10:21:00Z'),
        ]);

        $wan1 = Gateway::query()->where('name', 'WAN1_DHCP')->first();
        $outage = GatewayOutage::query()->where('gateway_id', $wan1->id)->where('kind', 'down')->sole();
        $this->assertSame(1205, $outage->duration_seconds);
        $this->assertSame('closed', $outage->status);

        $episode = FailoverEpisode::query()->sole();
        $this->assertSame('closed', $episode->status);
        $this->assertSame(1200, $episode->duration_seconds);
        $this->assertSame('10.0.1.1', $episode->origin_ip);
        $this->assertSame('confirmed', $episode->confidence);
        $this->assertSame(['failover', 'failback'], FailoverEvent::query()->orderBy('sequence')->pluck('type')->all());
        $this->assertSame([$outage->id], FailoverEvent::query()->where('type', 'failover')->first()->related_outage_ids);
        $this->assertSame(1, Event::query()->where('type', Event::FAILOVER)->count());
        $this->assertSame(1, Event::query()->where('type', Event::FAILBACK)->count());
        $this->assertSame(1, Event::query()->where('type', Event::GATEWAY_DOWN)->count());
    }

    public function test_scenario_b_multi_step_episode_with_out_of_order_delivery(): void
    {
        $late = array_merge(
            $this->routing('11:40:00', '10.0.1.1', [], '400'),
            $this->routing('11:30:00', '10.0.3.1', ['WAN1_DHCP'], '300'),
        );
        $early = array_merge(
            $this->routing('11:10:00', '10.0.2.1', ['WAN1_DHCP', 'WAN3_DHCP'], '200'),
            $this->routing('11:00:00', '10.0.3.1', ['WAN1_DHCP'], '100'),
        );
        // Newer part arrives first (e.g. direct poll), older part later (collector backlog).
        $this->ingest([$this->record($this->fw, 'log_rows', $this->logPayload('system', 'ROUTING:', $late), '2026-06-01T11:41:00Z')]);
        $this->ingest([$this->record($this->fw, 'log_rows', $this->logPayload('system', 'ROUTING:', $early), '2026-06-01T11:42:00Z')]);

        $episode = FailoverEpisode::query()->sole();
        $this->assertSame('closed', $episode->status);
        $this->assertSame(2400, $episode->duration_seconds);
        $this->assertSame(4, $episode->step_count);
        $this->assertSame(['WAN3_DHCP', 'WAN2_STATIC', 'WAN3_DHCP'], array_column($episode->path, 'name'));
        $perGateway = collect($episode->path)->groupBy('name')->map->sum('seconds');
        $this->assertSame(600 + 600, $perGateway['WAN3_DHCP']);
        $this->assertSame(1200, $perGateway['WAN2_STATIC']);
        $this->assertSame(['failover', 'switch', 'switch', 'failback'], FailoverEvent::query()->orderBy('sequence')->pluck('type')->all());
        $this->assertSame(4, RouteChange::query()->where('source', 'system_log')->count());
    }

    public function test_keeping_is_no_change_and_manual_change_is_unclassified(): void
    {
        $rows = [
            $this->row('2026-06-01T10:30:00', '/usr/local/etc/rc.routing_configure: ROUTING: keeping inet default route to 10.0.3.1', 'opnsense', '600'),
            $this->row('2026-06-01T10:10:00', '/usr/local/etc/rc.routing_configure: ROUTING: keeping inet default route to 10.0.3.1', 'opnsense', '500'),
            $this->row('2026-06-01T10:00:00', '/usr/local/etc/rc.routing_configure: ROUTING: setting inet default route to 10.0.3.1', 'opnsense', '400'),
        ];
        $this->ingest([$this->record($this->fw, 'log_rows', $this->logPayload('system', 'ROUTING:', $rows), '2026-06-01T10:31:00Z')]);

        $this->assertSame(1, RouteChange::query()->count());
        $change = RouteChange::query()->sole();
        $this->assertSame('unclassified', $change->classification, 'no evidence of a failure: not a failover');
        $this->assertSame('10.0.1.1', $change->from_ip);
        $this->assertSame(0, FailoverEpisode::query()->count());
        $this->assertSame(1, Event::query()->where('type', Event::DEFAULT_ROUTE_CHANGED)->count());
    }

    public function test_routing_table_change_without_logs_is_derived(): void
    {
        $routes = [['proto' => 'ipv4', 'destination' => 'default', 'gateway' => '10.0.3.1', 'flags' => 'UGS', 'netif' => 'igb1', 'intf_description' => 'WAN3']];
        $this->ingest([$this->record($this->fw, 'routes', $routes, '2026-06-01T10:00:30Z')]);

        $change = RouteChange::query()->sole();
        $this->assertSame('routing_table', $change->source);
        $this->assertSame('derived', $change->confidence);
        $this->assertTrue(Gateway::query()->where('name', 'WAN3_DHCP')->first()->is_default_route);
        $this->assertFalse(Gateway::query()->where('name', 'WAN1_DHCP')->first()->is_default_route);

        // A later arriving system log for the same change supersedes the derived one.
        $this->ingest([$this->record($this->fw, 'log_rows', $this->logPayload('system', 'ROUTING:', $this->routing('10:00:12', '10.0.3.1', ['WAN1_DHCP'], '77')), '2026-06-01T10:05:00Z')]);
        $this->assertSame(['system_log'], RouteChange::query()->pluck('source')->all());
        $this->assertSame('confirmed', FailoverEpisode::query()->sole()->confidence);
    }

    public function test_unknown_start_of_outage_is_not_invented(): void
    {
        $this->ingest([$this->record($this->fw, 'log_rows', $this->logPayload('gateways', 'ALERT', [
            $this->alarm('10:05:00', 'WAN3_DHCP', 'down', 'none'),
        ]), '2026-06-01T10:06:00Z')]);

        $outage = GatewayOutage::query()->sole();
        $this->assertNull($outage->started_at);
        $this->assertNull($outage->duration_seconds);
        $this->assertSame('2026-06-01T10:05:00Z', $outage->ended_at->toIso8601ZuluString());
    }
}

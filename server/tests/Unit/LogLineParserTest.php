<?php

namespace Tests\Unit;

use App\Ingestion\Parsing\LogLineParser;
use App\Ingestion\Parsing\RoutingLogEntry;
use Tests\TestCase;

class LogLineParserTest extends TestCase
{
    public function test_parses_alert_line_from_brief(): void
    {
        $alarm = LogLineParser::gatewayAlarm(' ALERT: WAN1_DHCP (Addr: 8.8.8.8 Alarm: loss -> none RTT: 2.9 ms RTTd: 1.5 ms Loss: 10.0 %)');

        $this->assertNotNull($alarm);
        $this->assertSame('ALERT', $alarm->type);
        $this->assertSame('WAN1_DHCP', $alarm->gatewayName);
        $this->assertSame('8.8.8.8', $alarm->monitorIp);
        $this->assertSame('loss', $alarm->fromAlarm);
        $this->assertSame('none', $alarm->toAlarm);
        $this->assertSame(2.9, $alarm->rttMs);
        $this->assertSame(1.5, $alarm->rttdMs);
        $this->assertSame(10.0, $alarm->lossPct);
        $this->assertSame('packet_loss', $alarm->fromState());
        $this->assertSame('online', $alarm->toState());
    }

    public function test_parses_monitor_and_delay_lines(): void
    {
        $alarm = LogLineParser::gatewayAlarm(' MONITOR: WAN1_DHCP (Addr: 8.8.8.8 Alarm: none -> delay RTT: 512.3 ms RTTd: 40.0 ms Loss: 0.0 %)');
        $this->assertSame('MONITOR', $alarm?->type);
        $this->assertSame('high_latency', $alarm->toState());

        $down = LogLineParser::gatewayAlarm(' ALERT: WAN3_DHCP (Addr: 9.9.9.9 Alarm: loss -> down RTT: 1.6 ms RTTd: 0.3 ms Loss: 26.0 %)');
        $this->assertSame('down', $down?->toState());
    }

    public function test_tolerates_unknown_formats(): void
    {
        $this->assertNull(LogLineParser::gatewayAlarm(' Reloaded gateway watcher configuration on SIGHUP'));
        $this->assertNull(LogLineParser::gatewayAlarm(' WAN2_STATIC 8.8.4.4: sendto error: 65'));
        $this->assertNull(LogLineParser::gatewayAlarm(' ALERT: WAN1 (garbage without alarm)'));
        $this->assertNull(LogLineParser::routing(' flowd_aggregate.py: vacuum done'));
        // Future format with an extra field still parses the known parts.
        $alarm = LogLineParser::gatewayAlarm(' ALERT: WAN9 (Addr: 2001:db8::1 Alarm: none -> loss RTT: 1 ms RTTd: 1 ms Loss: 30 % Extra: x)');
        $this->assertSame('2001:db8::1', $alarm?->monitorIp);
        $this->assertSame(30.0, $alarm->lossPct);
    }

    public function test_every_alarm_line_in_real_fixture_is_parsed(): void
    {
        $rows = $this->fixture('real-26.7/logs-and-status/gateways_limit_1000.json')['rows'];
        $alarmLines = array_filter($rows, fn ($r) => preg_match('/^\s*(ALERT|MONITOR):/', $r['line']));
        $this->assertNotEmpty($alarmLines);
        foreach ($alarmLines as $row) {
            $this->assertNotNull(LogLineParser::gatewayAlarm($row['line']), 'unparsed: '.$row['line']);
        }
    }

    public function test_routing_lines(): void
    {
        $set = LogLineParser::routing(' /usr/local/etc/rc.routing_configure: ROUTING: setting inet default route to 192.168.99.1');
        $this->assertSame(RoutingLogEntry::SETTING_DEFAULT, $set?->kind);
        $this->assertSame('inet', $set->addressFamily);
        $this->assertSame('192.168.99.1', $set->ip);
        $this->assertSame('/usr/local/etc/rc.routing_configure', $set->script);

        $keep = LogLineParser::routing(' /usr/local/etc/rc.routing_configure: ROUTING: keeping inet default route to 192.168.188.1');
        $this->assertSame(RoutingLogEntry::KEEPING_DEFAULT, $keep?->kind);

        $v6 = LogLineParser::routing(' ROUTING: setting inet6 default route to fe80::1%igb0');
        $this->assertSame('inet6', $v6?->addressFamily);
        $this->assertSame('fe80::1%igb0', $v6->ip);

        $down = LogLineParser::routing(' /usr/local/etc/rc.routing_configure: ROUTING: ignoring down gateways: WAN1_DHCP, WAN3_DHCP');
        $this->assertSame(RoutingLogEntry::IGNORING_DOWN, $down?->kind);
        $this->assertSame(['WAN1_DHCP', 'WAN3_DHCP'], $down->gatewayNames);

        $kill = LogLineParser::routing(' /usr/local/etc/rc.syshook.d/monitor/20-recover: ROUTING: killing states for unreachable gateway WAN3_DHCP [ee0b29b7-8555-4daa-8b85-08b571680a37]');
        $this->assertSame(RoutingLogEntry::KILLING_STATES, $kill?->kind);
        $this->assertSame(['WAN3_DHCP'], $kill->gatewayNames);

        $other = LogLineParser::routing(' /usr/local/etc/rc.routing_configure: ROUTING: entering configure using defaults');
        $this->assertSame(RoutingLogEntry::OTHER, $other?->kind);
    }
}

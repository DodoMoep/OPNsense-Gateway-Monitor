<?php

namespace App\Ingestion\Parsing;

/**
 * Tolerant parsers for the OPNsense log formats relevant to gateway monitoring.
 * Unknown formats return null and are kept as raw logs only.
 */
final class LogLineParser
{
    private const ALARM = '/^\s*(?<type>ALERT|MONITOR):\s+(?<name>\S+)\s+\((?<body>.*)\)\s*$/';

    public static function gatewayAlarm(string $line): ?GatewayAlarm
    {
        if (! preg_match(self::ALARM, $line, $m)) {
            return null;
        }
        $body = $m['body'];
        if (! preg_match('/Alarm:\s*(?<from>[\w+\-]+)\s*->\s*(?<to>[\w+\-]+)/i', $body, $alarm)) {
            return null;
        }

        return new GatewayAlarm(
            type: $m['type'],
            gatewayName: $m['name'],
            monitorIp: preg_match('/Addr:\s*([0-9a-fA-F.:]+)/', $body, $addr) ? $addr[1] : null,
            fromAlarm: strtolower($alarm['from']),
            toAlarm: strtolower($alarm['to']),
            rttMs: self::number($body, '/RTT:\s*([\d.]+)\s*ms/i'),
            rttdMs: self::number($body, '/RTTd:\s*([\d.]+)\s*ms/i'),
            lossPct: self::number($body, '/Loss:\s*([\d.]+)\s*%/i'),
        );
    }

    public static function routing(string $line): ?RoutingLogEntry
    {
        $pos = strpos($line, 'ROUTING:');
        if ($pos === false) {
            return null;
        }
        $script = trim(rtrim(substr($line, 0, $pos), ': ')) ?: null;
        $text = trim(substr($line, $pos + strlen('ROUTING:')));

        if (preg_match('/^setting (inet6?) default route to (\S+)/', $text, $m)) {
            return new RoutingLogEntry(RoutingLogEntry::SETTING_DEFAULT, $m[1], self::cleanIp($m[2]), [], $script);
        }
        if (preg_match('/^keeping (inet6?) default route to (\S+)/', $text, $m)) {
            return new RoutingLogEntry(RoutingLogEntry::KEEPING_DEFAULT, $m[1], self::cleanIp($m[2]), [], $script);
        }
        if (preg_match('/^ignoring down gateways:\s*(.*)$/', $text, $m)) {
            $names = array_values(array_filter(array_map('trim', explode(',', $m[1])), fn ($n) => $n !== ''));

            return new RoutingLogEntry(RoutingLogEntry::IGNORING_DOWN, null, null, $names, $script);
        }
        if (preg_match('/^killing states for unreachable gateway (\S+)/', $text, $m)) {
            return new RoutingLogEntry(RoutingLogEntry::KILLING_STATES, null, null, [$m[1]], $script);
        }

        return new RoutingLogEntry(RoutingLogEntry::OTHER, null, null, [], $script);
    }

    private static function number(string $text, string $pattern): ?float
    {
        return preg_match($pattern, $text, $m) ? (float) $m[1] : null;
    }

    private static function cleanIp(string $value): string
    {
        // Values may carry a zone/interface suffix for IPv6 (fe80::1%igb0) or trailing punctuation.
        return rtrim($value, '.,;');
    }
}

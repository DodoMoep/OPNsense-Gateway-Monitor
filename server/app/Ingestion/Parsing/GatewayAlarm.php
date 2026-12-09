<?php

namespace App\Ingestion\Parsing;

/**
 * Parsed dpinger alarm line, e.g.
 * " ALERT: WAN1_DHCP (Addr: 8.8.8.8 Alarm: loss -> none RTT: 2.9 ms RTTd: 1.5 ms Loss: 10.0 %)".
 */
final class GatewayAlarm
{
    public function __construct(
        public readonly string $type,        // ALERT | MONITOR
        public readonly string $gatewayName,
        public readonly ?string $monitorIp,
        public readonly string $fromAlarm,   // none | down | loss | delay | delay+loss ...
        public readonly string $toAlarm,
        public readonly ?float $rttMs,
        public readonly ?float $rttdMs,
        public readonly ?float $lossPct,
    ) {}

    public static function stateFor(string $alarm): string
    {
        $alarm = strtolower($alarm);

        return match (true) {
            $alarm === 'none' => 'online',
            $alarm === 'down' || str_contains($alarm, 'down') => 'down',
            str_contains($alarm, 'loss') && str_contains($alarm, 'delay') => 'degraded',
            str_contains($alarm, 'loss') => 'packet_loss',
            str_contains($alarm, 'delay') || str_contains($alarm, 'latency') => 'high_latency',
            default => 'unknown',
        };
    }

    public function fromState(): string
    {
        return self::stateFor($this->fromAlarm);
    }

    public function toState(): string
    {
        return self::stateFor($this->toAlarm);
    }
}

<?php

namespace App\Ingestion;

use App\Models\Gateway;

/**
 * Maps OPNsense gateway status values to the normalized states (brief section 11).
 * The original status is always stored alongside.
 */
final class StateMapper
{
    public static function fromStatus(?string $status, ?Gateway $gateway = null): string
    {
        if ($gateway?->is_disabled) {
            return 'disabled';
        }
        $status = strtolower(trim((string) $status));

        $state = match (true) {
            $status === 'none', $status === 'online', $status === 'up' => 'online',
            $status === 'down', $status === 'force_down', $status === 'offline' => 'down',
            str_contains($status, 'loss') && (str_contains($status, 'delay') || str_contains($status, 'latency')) => 'degraded',
            str_contains($status, 'loss') => 'packet_loss',
            str_contains($status, 'delay') || str_contains($status, 'latency') => 'high_latency',
            str_contains($status, 'disabled') || str_contains($status, 'inactive') => 'disabled',
            default => 'unknown',
        };

        if ($state === 'online' && $gateway?->monitoring_disabled) {
            return 'monitoring_disabled';
        }

        return $state;
    }

    /**
     * "3.1 ms" -> 3.1, "10.0 %" -> 10.0, "~" / "" -> null.
     */
    public static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (! is_string($value) || ! preg_match('/-?\d+(?:\.\d+)?/', $value, $m)) {
            return null;
        }

        return (float) $m[0];
    }

    public static function isProblem(string $state): bool
    {
        return in_array($state, ['down', 'packet_loss', 'high_latency', 'degraded'], true);
    }

    public static function severity(string $state): string
    {
        return match ($state) {
            'down' => 'critical',
            'packet_loss', 'high_latency', 'degraded' => 'warning',
            default => 'info',
        };
    }
}

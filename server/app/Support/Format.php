<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;

/**
 * Display helpers: UTC is stored, local time is displayed (user or site time zone).
 */
final class Format
{
    public static function tz(?string $override = null): string
    {
        return $override ?: (Auth::user()?->displayTimezone() ?? (string) config('app.display_timezone'));
    }

    public static function dt(?CarbonInterface $value, ?string $tz = null, string $format = 'd.m.Y H:i:s'): string
    {
        if ($value === null) {
            return '–';
        }

        return $value->copy()->setTimezone(self::tz($tz))->format(app()->getLocale() === 'en' ? 'Y-m-d H:i:s' : $format);
    }

    public static function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return '–';
        }
        $d = intdiv($seconds, 86400);
        $h = intdiv($seconds % 86400, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        if ($d > 0) {
            return sprintf('%dd %02dh %02dm', $d, $h, $m);
        }
        if ($h > 0) {
            return sprintf('%dh %02dm %02ds', $h, $m, $s);
        }

        return $m > 0 ? sprintf('%dm %02ds', $m, $s) : sprintf('%ds', $s);
    }

    public static function pct(?float $value, int $decimals = 2): string
    {
        return $value === null ? '–' : number_format($value, $decimals, app()->getLocale() === 'en' ? '.' : ',', '').' %';
    }

    public static function num(?float $value, int $decimals = 1, string $unit = ''): string
    {
        return $value === null ? '–' : number_format($value, $decimals, app()->getLocale() === 'en' ? '.' : ',', app()->getLocale() === 'en' ? ',' : '.').($unit ? ' '.$unit : '');
    }

    public static function bytes(?int $bytes): string
    {
        if ($bytes === null) {
            return '–';
        }
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $i = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return self::num($value, $i === 0 ? 0 : 1).' '.$units[$i];
    }

    /**
     * Bootstrap contextual class for a normalized state.
     */
    public static function stateClass(?string $state): string
    {
        return match ($state) {
            'online', 'reachable', 'ok', 'supported', 'active', 'sent', 'closed', 'completed', 'accepted', 'resolved', 'generated' => 'success',
            'degraded', 'high_latency', 'packet_loss', 'failover_active', 'synchronizing', 'api_error', 'warning', 'partial', 'pending', 'delivery_unknown' => 'warning',
            'queued', 'sending', 'retry_scheduled', 'generating' => 'info',
            'down', 'unreachable', 'offline', 'unavailable', 'critical', 'failed', 'revoked', 'open' => 'danger',
            'disabled', 'monitoring_disabled', 'suppressed', 'cancelled' => 'secondary',
            default => 'dark',
        };
    }

    public static function confidenceClass(?string $confidence): string
    {
        return match ($confidence) {
            'confirmed' => 'success',
            'derived' => 'info',
            'assumed' => 'warning',
            default => 'secondary',
        };
    }
}

<?php

namespace App\Services\Statistics;

use App\Models\FailoverEvent;
use App\Models\Gateway;
use App\Models\GatewayMeasurement;
use App\Models\GatewayOutage;
use App\Models\GatewayStatusHistory;
use App\Models\MaintenanceWindow;
use App\Support\Intervals;
use Carbon\CarbonImmutable;

/**
 * Computes gateway statistics for an arbitrary period directly from history (ADR-0008).
 */
class GatewayStatisticsCalculator
{
    /**
     * @return array<string, int|float|null>
     */
    public function compute(Gateway $gateway, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $a = $from->getTimestamp();
        $b = min($to->getTimestamp(), time());
        $total = max(0, $to->getTimestamp() - $a);
        if ($b <= $a) {
            return $this->empty($total);
        }

        $known = [];
        $down = [];
        $degraded = [];
        $segments = GatewayStatusHistory::query()->where('gateway_id', $gateway->id)
            ->where('started_at', '<', $to)
            ->where(fn ($q) => $q->where('last_observed_at', '>=', $from)->orWhere('ended_at', '>=', $from))
            ->get(['state', 'started_at', 'ended_at', 'last_observed_at']);
        foreach ($segments as $segment) {
            $end = ($segment->ended_at ?? $segment->last_observed_at)->getTimestamp();
            $interval = [$segment->started_at->getTimestamp(), $end];
            if (in_array($segment->state, ['unknown', 'stale'], true)) {
                continue;
            }
            $known[] = $interval;
            if ($segment->state === 'down') {
                $down[] = $interval;
            } elseif (in_array($segment->state, ['packet_loss', 'high_latency', 'degraded'], true)) {
                $degraded[] = $interval;
            }
        }

        $outages = GatewayOutage::query()->where('gateway_id', $gateway->id)
            ->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<', $to))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->get(['kind', 'started_at', 'ended_at']);
        $outageCount = 0;
        $outageSeconds = 0;
        $outageMax = 0;
        foreach ($outages as $outage) {
            if ($outage->started_at === null) {
                continue; // unknown start: cannot contribute a duration
            }
            $interval = [$outage->started_at->getTimestamp(), $outage->ended_at?->getTimestamp() ?? $b];
            $known[] = $interval;
            if ($outage->kind === 'down') {
                $down[] = $interval;
                if ($outage->started_at->getTimestamp() >= $a) {
                    $outageCount++;
                }
                $clipped = Intervals::length(Intervals::clip([$interval], $a, $b));
                $outageSeconds += $clipped;
                $outageMax = max($outageMax, $interval[1] - $interval[0]);
            } else {
                $degraded[] = $interval;
            }
        }

        $known = Intervals::clip(Intervals::union($known), $a, $b);
        $down = Intervals::intersect(Intervals::clip($down, $a, $b), $known);
        $degraded = Intervals::subtract(Intervals::intersect(Intervals::clip($degraded, $a, $b), $known), $down);

        $maintenance = $this->maintenance($gateway, $from, $to);
        $knownSeconds = Intervals::length($known);
        $downSeconds = Intervals::length($down);
        $degradedSeconds = Intervals::length($degraded);

        $measurements = GatewayMeasurement::query()->where('gateway_id', $gateway->id)
            ->where('measured_at', '>=', $from)->where('measured_at', '<', $to)
            ->selectRaw('COUNT(*) as samples, AVG(rtt_ms) as rtt_avg, MAX(rtt_ms) as rtt_max, AVG(loss_pct) as loss_avg')
            ->first();

        $failovers = FailoverEvent::query()->where('from_gateway_id', $gateway->id)->where('type', 'failover')
            ->where('started_at', '>=', $from)->where('started_at', '<', $to)->count();
        $failbacks = FailoverEvent::query()->where('to_gateway_id', $gateway->id)->where('type', 'failback')
            ->where('started_at', '>=', $from)->where('started_at', '<', $to)->count();
        $replacement = [];
        foreach (FailoverEvent::query()->where('to_gateway_id', $gateway->id)->whereIn('type', ['failover', 'switch'])
            ->where('started_at', '<', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->get(['started_at', 'ended_at']) as $step) {
            $replacement[] = [$step->started_at->getTimestamp(), $step->ended_at?->getTimestamp() ?? $b];
        }

        return [
            'total_seconds' => $total,
            'known_seconds' => $knownSeconds,
            'up_seconds' => max(0, $knownSeconds - $downSeconds - $degradedSeconds),
            'degraded_seconds' => $degradedSeconds,
            'down_seconds' => $downSeconds,
            'maintenance_seconds' => Intervals::length(Intervals::clip($maintenance, $a, $b)),
            'maintenance_down_seconds' => Intervals::length(Intervals::intersect($down, $maintenance)),
            'maintenance_known_seconds' => Intervals::length(Intervals::intersect($known, $maintenance)),
            'outage_count' => $outageCount,
            'outage_seconds' => $outageSeconds,
            'outage_max_seconds' => $outageMax,
            'failover_count' => $failovers,
            'failback_count' => $failbacks,
            'replacement_route_seconds' => Intervals::length(Intervals::clip($replacement, $a, $b)),
            'rtt_avg_ms' => $measurements?->getAttribute('rtt_avg') !== null ? round((float) $measurements->getAttribute('rtt_avg'), 3) : null,
            'rtt_max_ms' => $measurements?->getAttribute('rtt_max') !== null ? round((float) $measurements->getAttribute('rtt_max'), 3) : null,
            'loss_avg_pct' => $measurements?->getAttribute('loss_avg') !== null ? round((float) $measurements->getAttribute('loss_avg'), 2) : null,
            'samples' => (int) ($measurements?->getAttribute('samples') ?? 0),
        ];
    }

    /**
     * @return list<array{0:int,1:int}>
     */
    private function maintenance(Gateway $gateway, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $firewall = $gateway->firewall;

        return MaintenanceWindow::query()->where('customer_id', $firewall->customer_id)
            ->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $firewall->site_id))
            ->where(fn ($q) => $q->whereNull('firewall_id')->orWhere('firewall_id', $firewall->id))
            ->where(fn ($q) => $q->whereNull('gateway_id')->orWhere('gateway_id', $gateway->id))
            ->where('exclude_from_sla', true)
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->get(['starts_at', 'ends_at'])
            ->map(fn ($w) => [$w->starts_at->getTimestamp(), $w->ends_at->getTimestamp()])->all();
    }

    /**
     * @return array<string, int|null>
     */
    private function empty(int $total): array
    {
        return [
            'total_seconds' => $total, 'known_seconds' => 0, 'up_seconds' => 0, 'degraded_seconds' => 0,
            'down_seconds' => 0, 'maintenance_seconds' => 0, 'maintenance_down_seconds' => 0, 'maintenance_known_seconds' => 0,
            'outage_count' => 0, 'outage_seconds' => 0, 'outage_max_seconds' => 0, 'failover_count' => 0,
            'failback_count' => 0, 'replacement_route_seconds' => 0, 'rtt_avg_ms' => null, 'rtt_max_ms' => null,
            'loss_avg_pct' => null, 'samples' => 0,
        ];
    }
}

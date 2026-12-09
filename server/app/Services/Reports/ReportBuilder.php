<?php

namespace App\Services\Reports;

use App\Models\Collector;
use App\Models\CollectorAvailability;
use App\Models\ConfigurationWarning;
use App\Models\DataGap;
use App\Models\FailoverEvent;
use App\Models\Firewall;
use App\Models\FirewallAvailability;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\ReportSchedule;
use App\Services\Notifications\IncidentFacts;
use App\Services\Statistics\StatisticsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Raw report metrics for a scope and period (formatting: ReportPresenter).
 * Availability/coverage follow ADR-0008: unknown time is never counted as available,
 * maintenance is reported separately.
 */
class ReportBuilder
{
    public function __construct(private readonly StatisticsService $statistics) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(ReportSchedule $schedule, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $firewalls = $this->firewalls($schedule)->with('site')->orderBy('name')->get();
        $gateways = Gateway::query()->whereIn('firewall_id', $firewalls->pluck('id'))
            ->where('present_in_config', true)
            ->when($schedule->gateway_id, fn ($q) => $q->whereKey($schedule->gateway_id))
            ->orderBy('firewall_id')->orderBy('name')->get();
        $firewallNames = $firewalls->pluck('name', 'id');

        $rows = [];
        $totals = ['failovers' => 0, 'failbacks' => 0, 'replacement_seconds' => 0, 'maintenance_seconds' => 0, 'unknown_seconds' => 0, 'outage_seconds' => 0, 'outages' => 0];
        foreach ($gateways as $gateway) {
            $s = $this->statistics->forGateway($gateway, $from, $to);
            $rows[] = [
                'id' => $gateway->id,
                'name' => $gateway->name,
                'label' => ($firewalls->count() > 1 ? $firewallNames[$gateway->firewall_id].' / ' : '').IncidentFacts::label($gateway),
                'availability_pct' => $s['availability_pct'],
                'coverage_pct' => $s['coverage_pct'],
                'outage_count' => (int) $s['outage_count'],
                'outage_seconds' => (int) $s['outage_seconds'],
                'outage_avg_seconds' => $s['outage_avg_seconds'],
                'outage_max_seconds' => (int) ($s['outage_max_seconds'] ?? 0),
                'rtt_avg_ms' => $s['rtt_avg_ms'],
                'loss_avg_pct' => $s['loss_avg_pct'],
                'failover_count' => (int) $s['failover_count'],
                'failback_count' => (int) $s['failback_count'],
                'replacement_route_seconds' => (int) $s['replacement_route_seconds'],
                'maintenance_seconds' => (int) $s['maintenance_seconds'],
                'unknown_seconds' => (int) $s['unknown_seconds'],
            ];
            $totals['failovers'] += (int) $s['failover_count'];
            $totals['failbacks'] += (int) $s['failback_count'];
            $totals['replacement_seconds'] += (int) $s['replacement_route_seconds'];
            $totals['maintenance_seconds'] += (int) $s['maintenance_seconds'];
            $totals['unknown_seconds'] += (int) $s['unknown_seconds'];
            $totals['outage_seconds'] += (int) $s['outage_seconds'];
            $totals['outages'] += (int) $s['outage_count'];
        }
        // Failover counts are per firewall; avoid counting them once per gateway.
        $totals['failovers'] = (int) FailoverEvent::query()->whereIn('firewall_id', $firewalls->pluck('id'))
            ->where('type', 'failover')->where('started_at', '>=', $from)->where('started_at', '<', $to)->count();
        $totals['failbacks'] = (int) FailoverEvent::query()->whereIn('firewall_id', $firewalls->pluck('id'))
            ->where('type', 'failback')->where('started_at', '>=', $from)->where('started_at', '<', $to)->count();

        $reachability = [];
        foreach ($firewalls as $firewall) {
            $reachability[] = ['type' => 'firewall', 'name' => $firewall->name] + $this->availability(
                FirewallAvailability::query()->where('firewall_id', $firewall->id), 'reachable', $from, $to);
        }
        $collectorIds = $firewalls->pluck('collector_id')->filter()->unique();
        foreach (Collector::query()->whereIn('id', $collectorIds)->orderBy('name')->get() as $collector) {
            $reachability[] = ['type' => 'collector', 'name' => $collector->name] + $this->availability(
                CollectorAvailability::query()->where('collector_id', $collector->id), 'online', $from, $to, ['online', 'synchronizing']);
        }

        $gaps = DataGap::query()->whereIn('firewall_id', $firewalls->pluck('id'))
            ->where('started_at', '<', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))->get();
        $gapSeconds = (int) $gaps->sum(fn ($g) => max(0, CarbonImmutable::parse($g->ended_at ?? $to)->min($to)->getTimestamp() - CarbonImmutable::parse($g->started_at)->max($from)->getTimestamp()));

        $timeline = GatewayOutage::query()->whereIn('gateway_id', $gateways->pluck('id'))
            ->where('started_at', '<', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->orderBy('started_at')->limit((int) config('ogm.reports.max_rows', 5000))->get()
            ->map(fn (GatewayOutage $o) => [
                'from' => $o->started_at->toIso8601ZuluString(),
                'to' => $o->ended_at?->toIso8601ZuluString(),
                'seconds' => $o->ended_at ? (int) $o->started_at->diffInSeconds($o->ended_at, true) : null,
                'gateway' => ($gateways->firstWhere('id', $o->gateway_id)?->name ?? '?'),
            ])->all();

        return [
            'interval' => $schedule->interval,
            'from' => $from->toIso8601ZuluString(),
            'to' => $to->toIso8601ZuluString(),
            'inventory' => [
                'sites' => $firewalls->pluck('site_id')->unique()->count(),
                'firewalls' => $firewalls->count(),
                'gateways' => $gateways->count(),
            ],
            'gateways' => $rows,
            'totals' => $totals,
            'reachability' => $reachability,
            'gaps' => ['count' => $gaps->count(), 'seconds' => $gapSeconds],
            'warnings' => ConfigurationWarning::query()->whereIn('firewall_id', $firewalls->pluck('id'))->whereNull('resolved_at')->count(),
            'timeline' => $timeline,
        ];
    }

    /**
     * @return Builder<Firewall>
     */
    public function firewalls(ReportSchedule $schedule): Builder
    {
        $query = Firewall::query();
        if ($schedule->firewall_id) {
            return $query->whereKey($schedule->firewall_id);
        }
        if ($schedule->gateway_id) {
            return $query->whereKey(Gateway::query()->whereKey($schedule->gateway_id)->value('firewall_id'));
        }
        if ($schedule->site_id) {
            return $query->where('site_id', $schedule->site_id);
        }
        if ($schedule->customer_id) {
            return $query->where('customer_id', $schedule->customer_id);
        }

        return $query;
    }

    /**
     * Share of known time in a good state from an availability history.
     *
     * @param  Builder<FirewallAvailability>|Builder<CollectorAvailability>  $history
     * @param  list<string>|null  $goodStates
     * @return array{availability_pct: float|null, outages: int}
     */
    private function availability(Builder $history, string $good, CarbonImmutable $from, CarbonImmutable $to, ?array $goodStates = null): array
    {
        $goodStates ??= [$good];
        $known = 0;
        $up = 0;
        $outages = 0;
        foreach ((clone $history)->where('started_at', '<', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))->get() as $row) {
            $start = CarbonImmutable::parse($row->started_at)->max($from);
            $end = CarbonImmutable::parse($row->ended_at ?? $row->last_observed_at ?? $to)->min($to);
            $seconds = max(0, $end->getTimestamp() - $start->getTimestamp());
            $known += $seconds;
            if (in_array($row->state, $goodStates, true)) {
                $up += $seconds;
            } else {
                $outages++;
            }
        }

        return ['availability_pct' => $known > 0 ? round(100 * $up / $known, 3) : null, 'outages' => $outages];
    }
}

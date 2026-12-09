<?php

namespace App\Services\Statistics;

use App\Models\Gateway;
use App\Models\GatewayStatistic;
use App\Models\SystemRun;
use Carbon\CarbonImmutable;

/**
 * Aggregation (hourly -> daily -> monthly) and period queries.
 */
class StatisticsService
{
    private const SUM_FIELDS = [
        'total_seconds', 'known_seconds', 'up_seconds', 'degraded_seconds', 'down_seconds',
        'maintenance_seconds', 'maintenance_down_seconds', 'outage_count', 'outage_seconds',
        'failover_count', 'failback_count', 'replacement_route_seconds', 'samples',
    ];

    public function __construct(private readonly GatewayStatisticsCalculator $calculator) {}

    /**
     * Aggregate completed hours (re-computes the last $hoursBack hours so late collector data
     * is reflected), then roll up days and months touched by them.
     */
    public function aggregate(int $hoursBack = 48): array
    {
        $run = SystemRun::create(['task' => 'aggregation', 'status' => 'running', 'started_at' => now()]);
        $end = CarbonImmutable::now('UTC')->startOfHour();
        $start = $end->subHours($hoursBack);
        $hours = 0;

        foreach (Gateway::query()->cursor() as $gateway) {
            for ($h = $start; $h->lessThan($end); $h = $h->addHour()) {
                $this->store('hourly', $gateway, $h, $this->calculator->compute($gateway, $h, $h->addHour()));
                $hours++;
            }
            for ($d = $start->startOfDay(); $d->lessThan($end); $d = $d->addDay()) {
                $this->rollUp('daily', 'hourly', $gateway, $d, $d->addDay());
            }
            for ($m = $start->startOfMonth(); $m->lessThan($end); $m = $m->addMonth()) {
                $this->rollUp('monthly', 'daily', $gateway, $m, $m->addMonth());
            }
        }

        $result = ['hours' => $hours, 'from' => $start->toIso8601ZuluString(), 'to' => $end->toIso8601ZuluString()];
        $run->update(['status' => 'completed', 'finished_at' => now(), 'result' => $result]);

        return $result;
    }

    /**
     * @param  array<string, int|float|null>  $values
     */
    private function store(string $period, Gateway $gateway, CarbonImmutable $start, array $values): void
    {
        unset($values['maintenance_known_seconds']);
        GatewayStatistic::forPeriod($period)->toBase()->updateOrInsert(
            ['gateway_id' => $gateway->id, 'period_start' => $start],
            $values + ['computed_at' => now()],
        );
    }

    private function rollUp(string $target, string $source, Gateway $gateway, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $rows = GatewayStatistic::forPeriod($source)->where('gateway_id', $gateway->id)
            ->where('period_start', '>=', $from)->where('period_start', '<', $to)->get();
        if ($rows->isEmpty()) {
            return;
        }
        $values = self::combine($rows->map(fn ($r) => $r->getAttributes())->all());
        $values['total_seconds'] = $to->getTimestamp() - $from->getTimestamp();
        $this->store($target, $gateway, $from, $values);
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     * @return array<string, int|float|null>
     */
    public static function combine(array $rows): array
    {
        $out = array_fill_keys(self::SUM_FIELDS, 0);
        $rttWeighted = 0.0;
        $lossWeighted = 0.0;
        $rttMax = null;
        $outageMax = 0;
        foreach ($rows as $row) {
            foreach (self::SUM_FIELDS as $field) {
                $out[$field] += (int) ($row[$field] ?? 0);
            }
            $samples = (int) ($row['samples'] ?? 0);
            if (isset($row['rtt_avg_ms'])) {
                $rttWeighted += (float) $row['rtt_avg_ms'] * $samples;
            }
            if (isset($row['loss_avg_pct'])) {
                $lossWeighted += (float) $row['loss_avg_pct'] * $samples;
            }
            if (isset($row['rtt_max_ms'])) {
                $rttMax = max($rttMax ?? 0, (float) $row['rtt_max_ms']);
            }
            $outageMax = max($outageMax, (int) ($row['outage_max_seconds'] ?? 0));
        }
        $out['rtt_avg_ms'] = $out['samples'] > 0 ? round($rttWeighted / $out['samples'], 3) : null;
        $out['loss_avg_pct'] = $out['samples'] > 0 ? round($lossWeighted / $out['samples'], 2) : null;
        $out['rtt_max_ms'] = $rttMax;
        $out['outage_max_seconds'] = $outageMax;

        return $out;
    }

    /**
     * Statistics for an arbitrary period: aggregated full hours plus live computation of the
     * partial edges and of recent hours that are not aggregated yet.
     *
     * @return array<string, int|float|null>
     */
    public function forGateway(Gateway $gateway, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($to->diffInHours($from, true) <= 48) {
            return self::withRates($this->calculator->compute($gateway, $from, $to));
        }
        $firstHour = $from->startOfHour()->equalTo($from) ? $from : $from->startOfHour()->addHour();
        $lastHour = $to->startOfHour();
        $rows = GatewayStatistic::forPeriod('hourly')->where('gateway_id', $gateway->id)
            ->where('period_start', '>=', $firstHour)->where('period_start', '<', $lastHour)->get();
        $parts = $rows->map(fn ($r) => $r->getAttributes())->all();
        $covered = $rows->pluck('period_start')->map(fn ($p) => CarbonImmutable::parse($p)->getTimestamp())->all();

        for ($h = $firstHour; $h->lessThan($lastHour); $h = $h->addHour()) {
            if (! in_array($h->getTimestamp(), $covered, true)) {
                $parts[] = $this->calculator->compute($gateway, $h, $h->addHour());
            }
        }
        if ($from->lessThan($firstHour)) {
            $parts[] = $this->calculator->compute($gateway, $from, $firstHour);
        }
        if ($lastHour->lessThan($to) && $lastHour->greaterThanOrEqualTo($firstHour)) {
            $parts[] = $this->calculator->compute($gateway, $lastHour, $to);
        }
        $combined = self::combine($parts);
        $combined['total_seconds'] = $to->getTimestamp() - $from->getTimestamp();

        return self::withRates($combined);
    }

    /**
     * @param  array<string, int|float|null>  $s
     * @return array<string, int|float|null>
     */
    public static function withRates(array $s): array
    {
        $excludeMaintenance = (bool) config('ogm.statistics.sla_exclude_maintenance');
        $known = (int) $s['known_seconds'];
        $down = (int) $s['down_seconds'];
        if ($excludeMaintenance) {
            $known -= (int) ($s['maintenance_known_seconds'] ?? min($known, (int) $s['maintenance_seconds']));
            $down -= (int) $s['maintenance_down_seconds'];
        }
        $s['availability_pct'] = $known > 0 ? round(100 * ($known - max(0, $down)) / $known, 3) : null;
        $s['coverage_pct'] = $s['total_seconds'] > 0 ? round(100 * $s['known_seconds'] / $s['total_seconds'], 2) : null;
        $s['unknown_seconds'] = max(0, (int) $s['total_seconds'] - (int) $s['known_seconds']);
        $s['outage_avg_seconds'] = $s['outage_count'] > 0 ? (int) round($s['outage_seconds'] / $s['outage_count']) : null;

        return $s;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function range(string $preset, ?string $from = null, ?string $to = null, string $tz = 'UTC'): array
    {
        $now = CarbonImmutable::now($tz);

        [$a, $b] = match ($preset) {
            '1h' => [$now->subHour(), $now],
            '7d' => [$now->subDays(7), $now],
            '30d' => [$now->subDays(30), $now],
            '90d' => [$now->subDays(90), $now],
            'month' => [$now->startOfMonth(), $now],
            'year' => [$now->startOfYear(), $now],
            'custom' => [
                $from ? CarbonImmutable::parse($from, $tz) : $now->subDay(),
                $to ? CarbonImmutable::parse($to, $tz) : $now,
            ],
            default => [$now->subDay(), $now],
        };
        if ($b->lessThanOrEqualTo($a)) {
            $b = $a->addHour();
        }

        return [$a->utc(), $b->utc()];
    }
}

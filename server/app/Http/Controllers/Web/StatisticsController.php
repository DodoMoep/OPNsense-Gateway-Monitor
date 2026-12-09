<?php

namespace App\Http\Controllers\Web;

use App\Models\Firewall;
use App\Models\FirewallAvailability;
use App\Models\Gateway;
use App\Services\Statistics\StatisticsService;
use App\Support\Intervals;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StatisticsController extends WebController
{
    public const PRESETS = ['1h', '24h', '7d', '30d', '90d', 'month', 'year', 'custom'];

    public function __construct(private readonly StatisticsService $statistics) {}

    public function index(Request $request): View
    {
        [$preset, $from, $to] = $this->period($request);
        $rows = $this->rows($request, $from, $to);

        return view('statistics.index', [
            'rows' => $rows,
            'preset' => $preset,
            'from' => $from,
            'to' => $to,
            'presets' => self::PRESETS,
            'customers' => $this->customers($request),
            'firewallAvailability' => $this->firewallAvailability($request, $from, $to),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->requirePermission($request, 'statistics.export');
        [, $from, $to] = $this->period($request);
        $rows = $this->rows($request, $from, $to);
        $filename = 'gateway-statistics-'.$from->format('Ymd\THis').'-'.$to->format('Ymd\THis').'.csv';

        return response()->streamDownload(function () use ($rows, $from, $to) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['customer', 'site', 'firewall', 'gateway', 'from_utc', 'to_utc', 'availability_pct', 'coverage_pct',
                'known_seconds', 'unknown_seconds', 'down_seconds', 'degraded_seconds', 'maintenance_seconds',
                'outage_count', 'outage_total_seconds', 'outage_avg_seconds', 'outage_max_seconds',
                'rtt_avg_ms', 'rtt_max_ms', 'loss_avg_pct', 'failover_count', 'failback_count', 'replacement_route_seconds'], ';');
            foreach ($rows as $row) {
                $g = $row['gateway'];
                $s = $row['stats'];
                fputcsv($out, [
                    self::csvSafe($g->firewall->customer->name), self::csvSafe($g->firewall->site->name), self::csvSafe($g->firewall->name), self::csvSafe($g->name),
                    $from->toIso8601ZuluString(), $to->toIso8601ZuluString(),
                    $s['availability_pct'], $s['coverage_pct'], $s['known_seconds'], $s['unknown_seconds'], $s['down_seconds'],
                    $s['degraded_seconds'], $s['maintenance_seconds'], $s['outage_count'], $s['outage_seconds'],
                    $s['outage_avg_seconds'], $s['outage_max_seconds'], $s['rtt_avg_ms'], $s['rtt_max_ms'], $s['loss_avg_pct'],
                    $s['failover_count'], $s['failback_count'], $s['replacement_route_seconds'],
                ], ';');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Prevent CSV formula injection in spreadsheet applications.
     */
    public static function csvSafe(?string $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * @return array{0:string, 1:CarbonImmutable, 2:CarbonImmutable}
     */
    private function period(Request $request): array
    {
        $preset = in_array($request->query('range'), self::PRESETS, true) ? (string) $request->query('range') : '24h';
        [$from, $to] = StatisticsService::range($preset, $request->query('from'), $request->query('to'), $this->user($request)->displayTimezone());

        return [$preset, $from, $to];
    }

    /**
     * @return list<array{gateway: Gateway, stats: array<string, mixed>}>
     */
    private function rows(Request $request, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $gateways = Gateway::query()->visibleTo($this->user($request))->where('present_in_config', true)
            ->when($request->integer('customer'), fn ($q, $c) => $q->whereIn('firewall_id', Firewall::query()->where('customer_id', $c)->select('id')))
            ->with(['firewall.site', 'firewall.customer'])->orderBy('firewall_id')->orderBy('priority')->limit(500)->get();

        return $gateways->map(fn (Gateway $g) => ['gateway' => $g, 'stats' => $this->statistics->forGateway($g, $from, $to)])->all();
    }

    /**
     * Firewall reachability per firewall: reachable / unreachable / unknown seconds.
     *
     * @return list<array<string,mixed>>
     */
    private function firewallAvailability(Request $request, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $a = $from->getTimestamp();
        $b = min($to->getTimestamp(), time());
        $out = [];
        foreach (Firewall::query()->visibleTo($this->user($request))->with('site')->orderBy('name')->get() as $firewall) {
            $segments = FirewallAvailability::query()->where('firewall_id', $firewall->id)
                ->where('started_at', '<', $to)->where(fn ($q) => $q->where('last_observed_at', '>=', $from)->orWhereNull('ended_at'))->get();
            $reachable = [];
            $unreachable = [];
            foreach ($segments as $segment) {
                $interval = [$segment->started_at->getTimestamp(), ($segment->ended_at ?? $segment->last_observed_at)->getTimestamp()];
                $segment->state === 'unreachable' ? $unreachable[] = $interval : $reachable[] = $interval;
            }
            $r = Intervals::length(Intervals::clip($reachable, $a, $b));
            $u = Intervals::length(Intervals::clip($unreachable, $a, $b));
            $total = max(1, $b - $a);
            $out[] = [
                'firewall' => $firewall,
                'reachable_pct' => ($r + $u) > 0 ? round(100 * $r / ($r + $u), 3) : null,
                'coverage_pct' => round(100 * ($r + $u) / $total, 2),
                'unreachable_seconds' => $u,
            ];
        }

        return $out;
    }
}

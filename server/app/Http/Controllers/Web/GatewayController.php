<?php

namespace App\Http\Controllers\Web;

use App\Models\Gateway;
use App\Models\GatewayMeasurement;
use App\Models\GatewayOutage;
use App\Models\GatewayStatusHistory;
use App\Services\AuditLogger;
use App\Services\Statistics\StatisticsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class GatewayController extends WebController
{
    public function index(Request $request): View
    {
        $gateways = Gateway::query()->visibleTo($this->user($request))
            ->with(['firewall.site', 'firewall.customer'])->orderBy('firewall_id')->orderByRaw('priority IS NULL')->orderBy('priority')->get();

        return view('gateways.index', compact('gateways'));
    }

    public function show(Request $request, Gateway $gateway, StatisticsService $statistics): View
    {
        $this->requireVisible($request, $gateway);
        $gateway->load(['firewall.site', 'firewall.customer', 'addresses', 'groupMemberships.group']);
        $range = (string) $request->query('range', '24h');
        [$from, $to] = StatisticsService::range($range, $request->query('from'), $request->query('to'), $this->user($request)->displayTimezone());

        $outages = GatewayOutage::query()->where('gateway_id', $gateway->id)->orderByDesc('id')->limit(200)->get();
        $allTime = GatewayOutage::query()->where('gateway_id', $gateway->id)->where('kind', 'down')
            ->selectRaw('COUNT(*) as total, SUM(duration_seconds) as seconds, MAX(duration_seconds) as longest, MAX(started_at) as last_at')->first();

        return view('gateways.show', [
            'gateway' => $gateway,
            'range' => $range,
            'from' => $from,
            'to' => $to,
            'stats' => $statistics->forGateway($gateway, $from, $to),
            'outages' => $outages,
            'allTime' => $allTime,
            'configHistory' => $gateway->configurationSnapshots()->orderByDesc('valid_from')->limit(50)->get(),
            'timeline' => GatewayStatusHistory::query()->where('gateway_id', $gateway->id)
                ->where('started_at', '<', $to)->where(fn ($q) => $q->where('last_observed_at', '>=', $from)->orWhereNull('ended_at'))
                ->orderBy('started_at')->get(),
        ]);
    }

    public function update(Request $request, Gateway $gateway, AuditLogger $audit): RedirectResponse
    {
        $this->requireVisible($request, $gateway);
        $this->requirePermission($request, 'firewalls.manage');
        $data = $request->validate([
            'connection_type' => ['nullable', Rule::in(Gateway::CONNECTION_TYPES)],
            'display_label' => ['nullable', 'string', 'max:255'],
        ]);
        $gateway->fill($data);
        $audit->log('gateway.updated', $gateway, AuditLogger::diff($gateway), null, $gateway->firewall->customer_id);
        $gateway->save();

        return back()->with('status', __('ui.saved'));
    }

    /**
     * Measurement series for Chart.js, bucketed to at most ~500 points.
     */
    public function chart(Request $request, Gateway $gateway): JsonResponse
    {
        $this->requireVisible($request, $gateway);
        [$from, $to] = StatisticsService::range((string) $request->query('range', '24h'), $request->query('from'), $request->query('to'), $this->user($request)->displayTimezone());
        $bucket = max(30, (int) ceil(($to->getTimestamp() - $from->getTimestamp()) / 500));

        $rows = GatewayMeasurement::query()->where('gateway_id', $gateway->id)
            ->whereBetween('measured_at', [$from, $to])->orderBy('measured_at')
            ->get(['measured_at', 'rtt_ms', 'rttd_ms', 'loss_pct', 'state']);

        /** @var array<int, array{n: int, rtt: float, rttd: float, loss: float, rttMax: float, down: bool}> $series */
        $series = [];
        foreach ($rows as $row) {
            $key = intdiv($row->measured_at->getTimestamp(), $bucket) * $bucket;
            $series[$key] ??= ['n' => 0, 'rtt' => 0.0, 'rttd' => 0.0, 'loss' => 0.0, 'rttMax' => 0.0, 'down' => false];
            $s = &$series[$key];
            $s['n']++;
            $s['rtt'] += (float) $row->rtt_ms;
            $s['rttd'] += (float) $row->rttd_ms;
            $s['loss'] += (float) $row->loss_pct;
            $s['rttMax'] = max($s['rttMax'], (float) $row->rtt_ms);
            $s['down'] = $s['down'] || $row->state === 'down';
            unset($s);
        }
        $tz = $this->user($request)->displayTimezone();
        $points = [];
        foreach ($series as $ts => $s) {
            $points[] = [
                't' => CarbonImmutable::createFromTimestamp($ts, 'UTC')->setTimezone($tz)->format('Y-m-d H:i'),
                'rtt' => round($s['rtt'] / $s['n'], 2),
                'rttd' => round($s['rttd'] / $s['n'], 2),
                'rtt_max' => round($s['rttMax'], 2),
                'loss' => round($s['loss'] / $s['n'], 2),
                'down' => $s['down'],
            ];
        }

        return new JsonResponse(['bucket_seconds' => $bucket, 'points' => $points]);
    }
}

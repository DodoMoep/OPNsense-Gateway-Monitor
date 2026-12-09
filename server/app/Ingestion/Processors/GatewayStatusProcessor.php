<?php

namespace App\Ingestion\Processors;

use App\Ingestion\DirtyState;
use App\Ingestion\GatewayResolver;
use App\Ingestion\StateMapper;
use App\Ingestion\Timeline;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayMeasurement;
use App\Models\GatewayStatusHistory;
use App\Services\DataGapService;
use App\Services\EventRecorder;
use Carbon\CarbonImmutable;

/**
 * Processes /api/routes/gateway/status readings: measurements, status segments, current state.
 */
class GatewayStatusProcessor
{
    public function __construct(
        private readonly GatewayResolver $resolver,
        private readonly DataGapService $gaps,
        private readonly EventRecorder $events,
    ) {}

    /**
     * @param  array<string,mixed>  $payload
     */
    public function process(Firewall $firewall, array $payload, CarbonImmutable $at, string $source, DirtyState $dirty): int
    {
        $interval = $firewall->interval('gateway_status');
        $stale = $interval * (int) config('ogm.state.stale_factor');
        $timeline = new Timeline(GatewayStatusHistory::class, 'gateway_id');
        $previousObservation = $this->neighbour($firewall, $at, '<');
        $nextObservation = $this->neighbour($firewall, $at, '>');
        $stored = 0;

        foreach ($payload['items'] ?? [] as $item) {
            if (! is_array($item) || ! is_string($item['name'] ?? null) || $item['name'] === '') {
                continue;
            }
            $gateway = $this->resolver->byName($firewall, $item['name'], create: true, seenAt: $at);
            if ($gateway === null) {
                continue;
            }

            // Parallel collection (collector + direct) is deduplicated within half an interval.
            $tolerance = max(1, intdiv($interval, 2));
            $duplicate = GatewayMeasurement::query()->where('gateway_id', $gateway->id)
                ->whereBetween('measured_at', [$at->subSeconds($tolerance - 1), $at->addSeconds($tolerance - 1)])
                ->where('source', '!=', $source)->exists();
            if ($duplicate) {
                continue;
            }

            $state = StateMapper::fromStatus($item['status'] ?? null, $gateway);
            $rtt = StateMapper::number($item['delay'] ?? null);
            $rttd = StateMapper::number($item['stddev'] ?? null);
            $loss = StateMapper::number($item['loss'] ?? null);

            $inserted = GatewayMeasurement::query()->insertOrIgnore([
                'gateway_id' => $gateway->id,
                'measured_at' => $at,
                'rtt_ms' => $rtt,
                'rttd_ms' => $rttd,
                'loss_pct' => $loss,
                'raw_status' => mb_substr((string) ($item['status'] ?? ''), 0, 32),
                'state' => $state,
                'source' => $source,
            ]);
            if ($inserted === 0) {
                continue; // identical reading already stored (idempotent replay)
            }
            $stored++;

            $this->resolver->remember($gateway, 'gateway_ip', is_string($item['address'] ?? null) ? $item['address'] : null, $at);
            $this->resolver->remember($gateway, 'monitor_ip', is_string($item['monitor'] ?? null) ? $item['monitor'] : null, $at);

            $result = $timeline->observe($gateway->id, $state, $at, $stale, [
                'raw_status' => mb_substr((string) ($item['status'] ?? ''), 0, 32),
                'source' => $source,
                'confidence' => 'confirmed',
            ]);

            // Current state only moves forward in time.
            if ($gateway->last_measured_at === null || $at->greaterThanOrEqualTo($gateway->last_measured_at)) {
                $changes = [
                    'raw_status' => mb_substr((string) ($item['status'] ?? ''), 0, 32),
                    'raw_status_translated' => mb_substr((string) ($item['status_translated'] ?? ''), 0, 64),
                    'rtt_ms' => $rtt,
                    'rttd_ms' => $rttd,
                    'loss_pct' => $loss,
                    'last_measured_at' => $at,
                    'state' => $state,
                ];
                if ($gateway->state !== $state) {
                    $changes['last_state_change_at'] = $at;
                    $dirty->statusChanged = true;
                }
                if (! $gateway->is_dynamic || blank($gateway->gateway_ip)) {
                    $address = $item['address'] ?? null;
                    if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP)) {
                        $changes['gateway_ip'] = $address;
                    }
                }
                $monitor = $item['monitor'] ?? null;
                if (is_string($monitor) && filter_var($monitor, FILTER_VALIDATE_IP)) {
                    $changes['monitor_ip'] = $monitor;
                }
                $gateway->forceFill($changes)->save();
            }

            if ($result['changed']) {
                $dirty->statusChanged = true;
            }
        }

        $this->gaps->observe(
            $firewall, 'gateway_status', $at, $previousObservation, $nextObservation,
            $interval * (int) config('ogm.state.data_gap_factor'),
        );
        $this->checkAllDown($firewall, $at);

        return $stored;
    }

    private function neighbour(Firewall $firewall, CarbonImmutable $at, string $direction): ?CarbonImmutable
    {
        $query = GatewayMeasurement::query()
            ->whereIn('gateway_id', Gateway::query()->where('firewall_id', $firewall->id)->select('id'))
            ->where('measured_at', $direction, $at);
        $value = $direction === '<' ? $query->max('measured_at') : $query->min('measured_at');

        return $value ? CarbonImmutable::parse($value, 'UTC') : null;
    }

    /**
     * "All monitored gateways down" (brief section 13). Only gateways with active monitoring
     * count; unknown/stale gateways prevent the conclusion.
     */
    private function checkAllDown(Firewall $firewall, CarbonImmutable $at): void
    {
        $monitored = Gateway::query()->where('firewall_id', $firewall->id)
            ->where('present_in_config', true)->where('is_disabled', false)->where('monitoring_disabled', false)
            ->get(['id', 'state', 'last_measured_at']);
        if ($monitored->isEmpty() || $monitored->contains(fn ($g) => $g->state !== 'down')) {
            return;
        }
        if ($monitored->contains(fn ($g) => $g->last_measured_at === null || $at->lessThan($g->last_measured_at))) {
            return; // late reading; current state is decided by newer data
        }
        // One event per "all down" period: keyed by the latest start of the individual down segments.
        $since = GatewayStatusHistory::query()->whereIn('gateway_id', $monitored->pluck('id'))
            ->where('state', 'down')->whereNull('ended_at')->max('started_at');
        $since = $since ? CarbonImmutable::parse($since, 'UTC') : $at;

        $this->events->record(
            Event::ALL_GATEWAYS_DOWN, $since, 'critical', 'confirmed',
            sprintf('All %d monitored gateways of %s are down', $monitored->count(), $firewall->name),
            "fw:{$firewall->id}:{$since->getTimestamp()}",
            firewall: $firewall,
            details: ['gateway_ids' => $monitored->pluck('id')->all()],
        );
    }
}

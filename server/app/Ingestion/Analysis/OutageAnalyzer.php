<?php

namespace App\Ingestion\Analysis;

use App\Ingestion\GatewayResolver;
use App\Ingestion\Parsing\GatewayAlarm;
use App\Ingestion\Parsing\LogLineParser;
use App\Ingestion\StateMapper;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\GatewayStatusHistory;
use App\Models\RawLog;
use App\Services\EventRecorder;
use Carbon\CarbonImmutable;

/**
 * Derives gateway outage intervals from dpinger ALERT/MONITOR lines (confirmed) and, where
 * no alarm logs exist, from status readings (derived).
 *
 * The analysis is a deterministic replay from a point in time, so late or out-of-order logs
 * (collector sync, historical import) are integrated by rebuilding from the oldest new row.
 * Events use stable dedup keys, therefore a replay never creates duplicate events.
 */
class OutageAnalyzer
{
    private const KIND_FOR_STATE = [
        'down' => 'down',
        'packet_loss' => 'packet_loss',
        'degraded' => 'packet_loss',
        'high_latency' => 'high_latency',
    ];

    public function __construct(
        private readonly GatewayResolver $resolver,
        private readonly EventRecorder $events,
    ) {}

    public function rebuild(Firewall $firewall, CarbonImmutable $from): void
    {
        $this->reset($firewall, $from);

        $logs = RawLog::query()->where('firewall_id', $firewall->id)->where('log_type', 'gateways')
            ->where('logged_at', '>=', $from)
            ->where(fn ($q) => $q->where('line', 'like', '%ALERT:%')->orWhere('line', 'like', '%MONITOR:%'))
            ->orderBy('logged_at')->orderBy('id')->cursor();

        foreach ($logs as $log) {
            $alarm = LogLineParser::gatewayAlarm($log->line);
            if ($alarm === null) {
                continue;
            }
            $at = CarbonImmutable::parse($log->logged_at, 'UTC');
            $gateway = $this->resolver->byName($firewall, $alarm->gatewayName, create: true, seenAt: $at);
            if ($gateway === null) {
                continue;
            }
            if ($alarm->monitorIp) {
                $this->resolver->remember($gateway, 'monitor_ip', $alarm->monitorIp, $at);
            }
            $this->apply($firewall, $gateway, $alarm, $at, $log);
        }

        $this->dropSupersededStatusOutages($firewall, $from);
    }

    private function reset(Firewall $firewall, CarbonImmutable $from): void
    {
        // Outages that started after $from (or unknown start ending after $from) are recomputed.
        GatewayOutage::query()->where('firewall_id', $firewall->id)->where('source', 'gateway_log')
            ->where(fn ($q) => $q->where('started_at', '>=', $from)
                ->orWhere(fn ($q) => $q->whereNull('started_at')->where('ended_at', '>=', $from)))
            ->delete();

        // Outages spanning $from are reopened and their end is recomputed.
        GatewayOutage::query()->where('firewall_id', $firewall->id)->where('source', 'gateway_log')
            ->where('started_at', '<', $from)->where('ended_at', '>=', $from)
            ->update(['ended_at' => null, 'duration_seconds' => null, 'status' => 'open', 'end_raw_log_id' => null]);
    }

    private function apply(Firewall $firewall, Gateway $gateway, GatewayAlarm $alarm, CarbonImmutable $at, RawLog $log): void
    {
        $toState = $alarm->toState();
        $fromState = $alarm->fromState();
        $targetKind = self::KIND_FOR_STATE[$toState] ?? null;

        $open = GatewayOutage::query()->where('gateway_id', $gateway->id)->where('source', 'gateway_log')
            ->where('status', 'open')->get();

        $closedAny = false;
        foreach ($open as $outage) {
            if ($outage->kind === $targetKind) {
                continue;
            }
            $this->close($outage, $at, $log);
            $closedAny = true;
        }

        // Transition out of a problem state that started before our knowledge: unknown start.
        $fromKind = self::KIND_FOR_STATE[$fromState] ?? null;
        if ($fromKind === 'down' && $targetKind !== 'down' && ! $open->contains(fn ($o) => $o->kind === 'down')) {
            $previous = RawLog::query()->where('firewall_id', $firewall->id)->where('log_type', 'gateways')
                ->where('logged_at', '<', $at)->where('line', 'like', '%'.$gateway->name.' %')
                ->orderByDesc('logged_at')->value('logged_at');
            GatewayOutage::create([
                'gateway_id' => $gateway->id,
                'firewall_id' => $firewall->id,
                'kind' => 'down',
                'started_at' => null,
                'start_lower_bound' => $previous,
                'ended_at' => $at,
                'duration_seconds' => null,
                'cause' => 'alarm '.$alarm->fromAlarm,
                'source' => 'gateway_log',
                'confidence' => 'confirmed',
                'status' => 'closed',
                'end_raw_log_id' => $log->id,
                'evidence' => ['start_unknown' => true, 'end_line' => trim($log->line)],
            ]);
            $closedAny = true;
        }

        if ($targetKind !== null && ! $open->contains(fn ($o) => $o->kind === $targetKind)) {
            $outage = GatewayOutage::create([
                'gateway_id' => $gateway->id,
                'firewall_id' => $firewall->id,
                'kind' => $targetKind,
                'started_at' => $at,
                'cause' => sprintf('alarm %s -> %s (loss %s%%, rtt %s ms)', $alarm->fromAlarm, $alarm->toAlarm, $alarm->lossPct ?? '?', $alarm->rttMs ?? '?'),
                'source' => 'gateway_log',
                'confidence' => 'confirmed',
                'status' => 'open',
                'start_raw_log_id' => $log->id,
                'evidence' => ['start_line' => trim($log->line), 'monitor_ip' => $alarm->monitorIp],
            ]);
            $type = match ($targetKind) {
                'down' => Event::GATEWAY_DOWN,
                'packet_loss' => $toState === 'degraded' ? Event::GATEWAY_DEGRADED : Event::GATEWAY_PACKET_LOSS,
                default => Event::GATEWAY_HIGH_LATENCY,
            };
            $this->events->record(
                $type, $at, StateMapper::severity($toState), 'confirmed',
                sprintf('%s: %s (%s -> %s, loss %s%%, RTT %s ms)', $gateway->label(), $type, $alarm->fromAlarm, $alarm->toAlarm, $alarm->lossPct ?? '?', $alarm->rttMs ?? '?'),
                "gw:{$gateway->id}:{$at->getTimestamp()}:{$targetKind}",
                firewall: $firewall, gateway: $gateway,
                details: ['alarm_type' => $alarm->type, 'from' => $alarm->fromAlarm, 'to' => $alarm->toAlarm, 'rtt_ms' => $alarm->rttMs, 'rttd_ms' => $alarm->rttdMs, 'loss_pct' => $alarm->lossPct, 'monitor_ip' => $alarm->monitorIp],
                subject: $outage, rawLogId: $log->id,
            );
        }

        if ($toState === 'online' && ($closedAny || $fromKind !== null)) {
            $this->events->record(
                Event::GATEWAY_RECOVERED, $at, 'info', 'confirmed',
                sprintf('%s recovered (%s -> none)', $gateway->label(), $alarm->fromAlarm),
                "gw:{$gateway->id}:{$at->getTimestamp()}:recovered",
                firewall: $firewall, gateway: $gateway,
                details: ['from' => $alarm->fromAlarm, 'rtt_ms' => $alarm->rttMs, 'loss_pct' => $alarm->lossPct],
                rawLogId: $log->id,
            );
        }
    }

    private function close(GatewayOutage $outage, CarbonImmutable $at, RawLog $log): void
    {
        $outage->update([
            'ended_at' => $at,
            'duration_seconds' => $outage->started_at ? max(0, (int) CarbonImmutable::parse($outage->started_at)->diffInSeconds($at, true)) : null,
            'status' => 'closed',
            'end_raw_log_id' => $log->id,
        ]);
    }

    /**
     * Status-derived outages are removed where alarm logs provide confirmed intervals.
     */
    private function dropSupersededStatusOutages(Firewall $firewall, CarbonImmutable $from): void
    {
        $statusOutages = GatewayOutage::query()->where('firewall_id', $firewall->id)->where('source', 'status')
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))->get();
        foreach ($statusOutages as $outage) {
            $overlap = GatewayOutage::query()->where('gateway_id', $outage->gateway_id)->where('source', 'gateway_log')
                ->where('kind', $outage->kind)
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $outage->started_at))
                ->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<=', $outage->ended_at ?? now()))
                ->exists();
            if ($overlap) {
                $outage->delete();
            }
        }
    }

    /**
     * Fallback for gateways without alarm logs (e.g. gateway log stream unsupported): derives
     * "down" outages from status segments. Confidence "derived"; the start is the first down
     * reading, the lower bound the last reading in another state.
     */
    public function reconcileFromStatus(Firewall $firewall): void
    {
        $gateways = Gateway::query()->where('firewall_id', $firewall->id)->get();
        foreach ($gateways as $gateway) {
            $segment = GatewayStatusHistory::query()->where('gateway_id', $gateway->id)
                ->orderByDesc('started_at')->first();
            $openStatus = GatewayOutage::query()->where('gateway_id', $gateway->id)->where('source', 'status')
                ->where('status', 'open')->first();
            $openLog = GatewayOutage::query()->where('gateway_id', $gateway->id)->where('source', 'gateway_log')
                ->where('kind', 'down')->where('status', 'open')->exists();

            if ($segment && $segment->state === 'down' && $openStatus === null && ! $openLog) {
                // Give alarm logs a chance first (one gateway-log interval).
                $grace = $firewall->interval('gateway_log') * 2;
                if (CarbonImmutable::parse($segment->last_observed_at)->diffInSeconds(CarbonImmutable::parse($segment->started_at), true) < $grace) {
                    continue;
                }
                $previous = GatewayStatusHistory::query()->where('gateway_id', $gateway->id)
                    ->where('started_at', '<', $segment->started_at)->orderByDesc('started_at')->first();
                $outage = GatewayOutage::create([
                    'gateway_id' => $gateway->id,
                    'firewall_id' => $firewall->id,
                    'kind' => 'down',
                    'started_at' => $segment->started_at,
                    'start_lower_bound' => $previous?->ended_at ?? $previous?->last_observed_at,
                    'cause' => 'status reading down',
                    'source' => 'status',
                    'confidence' => 'derived',
                    'status' => 'open',
                ]);
                $this->events->record(
                    Event::GATEWAY_DOWN, CarbonImmutable::parse($segment->started_at), 'critical', 'derived',
                    sprintf('%s down (status reading)', $gateway->label()),
                    "gw:{$gateway->id}:status:{$outage->started_at->getTimestamp()}",
                    firewall: $firewall, gateway: $gateway, subject: $outage,
                );
            } elseif ($openStatus !== null && $segment && $segment->state !== 'down' && $segment->state !== 'unknown') {
                $end = CarbonImmutable::parse($segment->started_at);
                $openStatus->update([
                    'ended_at' => $end,
                    'duration_seconds' => (int) $openStatus->started_at->diffInSeconds($end, true),
                    'status' => 'closed',
                ]);
                $this->events->record(
                    Event::GATEWAY_RECOVERED, $end, 'info', 'derived',
                    sprintf('%s recovered (status reading)', $gateway->label()),
                    "gw:{$gateway->id}:status-recovered:{$end->getTimestamp()}",
                    firewall: $firewall, gateway: $gateway, subject: $openStatus,
                );
            }
        }
    }
}

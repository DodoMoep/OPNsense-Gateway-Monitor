<?php

namespace App\Services\Notifications;

use App\Models\Collector;
use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Services\Collectors\CollectorHealthMonitor;

/**
 * Decides whether the problem behind an event is still active (minimum duration, repetition,
 * escalation, incident resolution).
 */
class ConditionChecker
{
    /** Event types that describe a lasting condition. */
    public const STATEFUL = [
        Event::GATEWAY_DOWN, Event::GATEWAY_PACKET_LOSS, Event::GATEWAY_HIGH_LATENCY, Event::GATEWAY_DEGRADED,
        Event::FAILOVER, Event::ALL_GATEWAYS_DOWN, Event::FIREWALL_UNREACHABLE, Event::FIREWALL_API_ERROR,
        Event::COLLECTOR_OFFLINE, Event::COLLECTOR_SYNC_PROBLEM, Event::COLLECTOR_BUFFER,
        Event::COLLECTOR_DISK_LOW, Event::COLLECTOR_CONFIG_ERROR,
    ];

    public function __construct(private readonly CollectorHealthMonitor $collectorHealth) {}

    public function isStateful(Event $event): bool
    {
        return in_array($event->type, self::STATEFUL, true);
    }

    public function isActive(Event $event): bool
    {
        if (! $this->isStateful($event)) {
            return true;
        }

        return match ($event->type) {
            Event::FIREWALL_UNREACHABLE => Firewall::query()->whereKey($event->firewall_id)->where('reachability', 'unreachable')->exists(),
            Event::FIREWALL_API_ERROR => Firewall::query()->whereKey($event->firewall_id)->where('reachability', 'api_error')->exists(),
            Event::COLLECTOR_OFFLINE => Collector::query()->whereKey($event->collector_id)->where('connectivity', 'offline')->exists(),
            Event::COLLECTOR_SYNC_PROBLEM, Event::COLLECTOR_BUFFER, Event::COLLECTOR_DISK_LOW, Event::COLLECTOR_CONFIG_ERROR => $this->collectorProblem($event),
            Event::FAILOVER => FailoverEpisode::query()->whereKey($event->details['episode_id'] ?? $event->subject_id)->where('status', 'open')->exists(),
            Event::ALL_GATEWAYS_DOWN => ! Gateway::query()->where('firewall_id', $event->firewall_id)
                ->where('present_in_config', true)->where('is_disabled', false)->where('monitoring_disabled', false)
                ->where('state', '!=', 'down')->exists(),
            default => $event->subject_type === GatewayOutage::class
                ? GatewayOutage::query()->whereKey($event->subject_id)->where('status', 'open')->exists()
                : Gateway::query()->whereKey($event->gateway_id)->whereIn('state', ['down', 'packet_loss', 'high_latency', 'degraded'])->exists(),
        };
    }

    private function collectorProblem(Event $event): bool
    {
        $collector = Collector::query()->find($event->collector_id);

        return $collector !== null && in_array($event->type, $this->collectorHealth->problems($collector), true);
    }
}

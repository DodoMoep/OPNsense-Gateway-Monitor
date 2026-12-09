<?php

namespace App\Services\Notifications;

use App\Models\Event;
use App\Models\NotificationIncident;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Attaches events to notification incidents (ADR-0009). The single events remain unchanged
 * in the event history.
 *
 * - Problem events (stateful) open or extend the incident of their scope
 *   (collector events: per collector; otherwise per firewall; system events: per type).
 * - Recoveries and related events (default route change, failback, data gap ...) join an
 *   open incident of the same scope.
 * - Other events without an open incident form a single "notice" incident.
 * - Historical (late) events go to a separate historical thread; the offline review
 *   summarizes them.
 */
class IncidentCorrelator
{
    public function __construct(private readonly ConditionChecker $conditions) {}

    public function attach(Event $event): ?NotificationIncident
    {
        $key = $this->key($event);
        $lock = Cache::lock('ogm:incident:'.sha1($key), 30);

        return $lock->block(15, function () use ($event, $key) {
            return DB::transaction(function () use ($event, $key) {
                $existing = NotificationIncident::query()->whereHas('events', fn ($q) => $q->whereKey($event->id))->first();
                if ($existing !== null) {
                    return $existing;
                }

                $isProblem = $this->conditions->isStateful($event);
                $open = NotificationIncident::query()->where('correlation_key', $key)->where('status', 'open')
                    ->orderByDesc('id')->first();

                if ($open === null && ! $isProblem) {
                    if (array_key_exists($event->type, Event::RECOVERIES)) {
                        // Recovery without open incident (problem already resolved): attach to the
                        // last resolved incident of this scope for the history, nothing to send.
                        $last = NotificationIncident::query()->where('correlation_key', $key)->orderByDesc('id')->first();
                        $last?->events()->syncWithoutDetaching([$event->id]);

                        return $last;
                    }

                    return $this->create($event, $key, NotificationIncident::KIND_NOTICE, 'resolved');
                }
                if ($open === null) {
                    return $this->create($event, $key, NotificationIncident::KIND_INCIDENT, 'open');
                }

                $open->events()->syncWithoutDetaching([$event->id]);
                $changes = ['last_event_at' => CarbonImmutable::parse($event->occurred_at)->max($open->last_event_at)];
                if (Event::severityRank($event->severity) > Event::severityRank($open->severity)) {
                    $changes['severity'] = $event->severity;
                }
                if ($event->type === Event::FAILOVER && $open->failover_episode_id === null) {
                    $changes['failover_episode_id'] = $event->details['episode_id'] ?? null;
                }
                if (CarbonImmutable::parse($event->occurred_at)->lt($open->opened_at) && $isProblem) {
                    $changes['opened_at'] = $event->occurred_at;
                }
                $open->forceFill($changes)->save();

                return $open;
            });
        });
    }

    public function key(Event $event): string
    {
        $prefix = $event->is_historical ? 'h:' : '';
        if (in_array($event->type, Event::SYSTEM_TYPES, true)) {
            return $prefix.'sys:'.$event->type;
        }
        if ($event->firewall_id !== null) {
            return $prefix.'fw:'.$event->firewall_id;
        }
        if ($event->collector_id !== null) {
            return $prefix.'col:'.$event->collector_id;
        }

        return $prefix.'cust:'.$event->customer_id;
    }

    private function create(Event $event, string $key, string $kind, string $status): NotificationIncident
    {
        $incident = NotificationIncident::create([
            'uuid' => (string) Str::uuid7(),
            'kind' => in_array($event->type, Event::SYSTEM_TYPES, true) && $kind === NotificationIncident::KIND_NOTICE ? NotificationIncident::KIND_SYSTEM : $kind,
            'customer_id' => $event->customer_id,
            'site_id' => $event->site_id,
            'firewall_id' => $event->firewall_id,
            'collector_id' => $event->collector_id,
            'failover_episode_id' => $event->type === Event::FAILOVER ? ($event->details['episode_id'] ?? null) : null,
            'correlation_key' => $key,
            'status' => $status,
            'severity' => $event->severity,
            'title' => mb_substr($event->summary, 0, 255),
            'opened_at' => $event->occurred_at,
            'last_event_at' => $event->occurred_at,
            'resolved_at' => $status === 'resolved' ? $event->occurred_at : null,
            'is_historical' => $event->is_historical,
        ]);
        $incident->events()->attach($event->id);

        return $incident;
    }

    /**
     * Resolves the incident when none of its problems is active any more.
     */
    public function refresh(NotificationIncident $incident): bool
    {
        if (! $incident->isOpen()) {
            return false;
        }
        $problems = $incident->events()->whereIn('type', ConditionChecker::STATEFUL)->get();
        foreach ($problems as $problem) {
            if ($this->conditions->isActive($problem)) {
                return false;
            }
        }
        $recoveredAt = $incident->events()->whereIn('type', array_keys(Event::RECOVERIES))->max('occurred_at');
        $incident->forceFill([
            'status' => 'resolved',
            'resolved_at' => $recoveredAt ? CarbonImmutable::parse($recoveredAt, 'UTC')->max($incident->opened_at) : CarbonImmutable::now('UTC'),
        ])->save();

        return true;
    }
}

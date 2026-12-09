<?php

namespace App\Services\Collectors;

use App\Models\Collector;
use App\Models\Event;
use App\Models\NotificationIncident;
use App\Services\EventRecorder;
use Carbon\CarbonImmutable;

/**
 * Derives collector problems from the last heartbeat: synchronization stuck, buffer nearly
 * full/full, low disk space, outdated version, configuration not applied. Problems are recorded
 * as events once per occurrence; the notification system resolves them via ConditionChecker.
 */
class CollectorHealthMonitor
{
    public function __construct(private readonly EventRecorder $events) {}

    /**
     * Active problem event types for a collector.
     *
     * @return list<string>
     */
    public function problems(Collector $collector): array
    {
        if ($collector->status !== 'active' || $collector->connectivity === 'offline' || $collector->last_heartbeat_at === null) {
            return [];
        }
        $cfg = (array) config('ogm.collector_alerts');
        $now = CarbonImmutable::now('UTC');
        $problems = [];

        if ((int) $collector->pending_records > 0 && $collector->oldest_pending_at !== null
            && $collector->oldest_pending_at->lt($now->subMinutes((int) ($cfg['sync_stuck_minutes'] ?? 30)))
            && ($collector->last_sync_at === null || $collector->last_sync_at->lt($now->subMinutes((int) ($cfg['sync_stuck_minutes'] ?? 30))))) {
            $problems[] = Event::COLLECTOR_SYNC_PROBLEM;
        }
        if ($this->bufferLevel($collector) !== null) {
            $problems[] = Event::COLLECTOR_BUFFER;
        }
        $details = (array) ($collector->health_details ?? []);
        if (($details['disk'] ?? null) === 'low'
            || ($collector->free_disk_bytes !== null && (int) $collector->free_disk_bytes < (int) ($cfg['disk_low_bytes'] ?? 1073741824))) {
            $problems[] = Event::COLLECTOR_DISK_LOW;
        }
        $configLag = (int) ($cfg['config_lag_minutes'] ?? 15);
        if (in_array($details['config'] ?? null, ['invalid', 'error', 'rejected'], true)
            || ($collector->applied_config_version !== null && (int) $collector->applied_config_version < (int) $collector->config_version
                && $collector->updated_at !== null && $collector->updated_at->lt($now->subMinutes($configLag))
                && $collector->last_heartbeat_at->gt($now->subMinutes(5)))) {
            $problems[] = Event::COLLECTOR_CONFIG_ERROR;
        }

        return $problems;
    }

    /**
     * "near_full", "full" or null.
     */
    public function bufferLevel(Collector $collector): ?string
    {
        $max = (int) $collector->buffer_max_mb * 1024 * 1024;
        if ($max <= 0) {
            return null;
        }
        $pct = 100 * (int) $collector->buffer_bytes / $max;
        $cfg = (array) config('ogm.collector_alerts');

        return match (true) {
            $pct >= (float) ($cfg['buffer_full_pct'] ?? 98) => 'full',
            $pct >= (float) ($cfg['buffer_warn_pct'] ?? 80) => 'near_full',
            default => null,
        };
    }

    public function isOutdated(Collector $collector): bool
    {
        $supported = (array) config('ogm.collector.protocol_versions', [1]);
        if ($collector->protocol_version !== null && ! in_array((int) $collector->protocol_version, array_map('intval', $supported), true)) {
            return true;
        }
        $minimum = (string) config('ogm.collector_alerts.minimum_version', '');

        return $minimum !== '' && $collector->version && preg_match('/^\d+\.\d+/', (string) $collector->version) === 1
            && version_compare((string) $collector->version, $minimum, '<');
    }

    /**
     * Records new problems as events (called every minute by ogm:evaluate).
     */
    public function run(): int
    {
        $recorded = 0;
        $now = CarbonImmutable::now('UTC');
        foreach (Collector::query()->where('status', 'active')->whereNotNull('last_heartbeat_at')->get() as $collector) {
            foreach ($this->problems($collector) as $type) {
                // One event per problem occurrence: the key changes only after the problem was resolved.
                $open = Event::query()->where('collector_id', $collector->id)->where('type', $type)
                    ->orderByDesc('occurred_at')->first();
                if ($open !== null && ! $this->resolvedSince($open)) {
                    continue;
                }
                $severity = $type === Event::COLLECTOR_BUFFER && $this->bufferLevel($collector) === 'full' ? 'critical' : 'warning';
                $event = $this->events->record($type, $now, $severity, 'derived', $this->summary($collector, $type),
                    "col:{$collector->id}:{$type}:{$now->getTimestamp()}", collector: $collector,
                    details: [
                        'buffer_level' => $this->bufferLevel($collector), 'buffer_bytes' => $collector->buffer_bytes,
                        'pending_records' => $collector->pending_records, 'free_disk_bytes' => $collector->free_disk_bytes,
                        'version' => $collector->version, 'config_version' => $collector->config_version,
                        'applied_config_version' => $collector->applied_config_version,
                    ]);
                $recorded += $event ? 1 : 0;
            }
            if ($this->isOutdated($collector)) {
                $event = $this->events->record(Event::COLLECTOR_OUTDATED, $now, 'warning', 'confirmed',
                    "Collector {$collector->name}: outdated version {$collector->version} (protocol {$collector->protocol_version})",
                    "col:{$collector->id}:outdated:{$collector->version}:{$collector->protocol_version}", collector: $collector,
                    details: ['version' => $collector->version, 'protocol_version' => $collector->protocol_version]);
                $recorded += $event ? 1 : 0;
            }
        }

        return $recorded;
    }

    /**
     * The previous occurrence counts as finished once its notification incident was resolved
     * (the condition checker found the problem gone).
     */
    private function resolvedSince(Event $last): bool
    {
        return NotificationIncident::query()
            ->whereHas('events', fn ($q) => $q->whereKey($last->id))
            ->where('status', 'resolved')->exists();
    }

    private function summary(Collector $collector, string $type): string
    {
        return match ($type) {
            Event::COLLECTOR_SYNC_PROBLEM => "Collector {$collector->name}: synchronization stalled ({$collector->pending_records} records pending)",
            Event::COLLECTOR_BUFFER => "Collector {$collector->name}: buffer ".($this->bufferLevel($collector) === 'full' ? 'full' : 'nearly full')
                .' ('.round((int) $collector->buffer_bytes / 1048576).' of '.$collector->buffer_max_mb.' MB)',
            Event::COLLECTOR_DISK_LOW => "Collector {$collector->name}: low disk space (".($collector->free_disk_bytes !== null ? round((int) $collector->free_disk_bytes / 1048576).' MB free' : 'reported by collector').')',
            Event::COLLECTOR_CONFIG_ERROR => "Collector {$collector->name}: configuration {$collector->config_version} not applied (applied: ".($collector->applied_config_version ?? '–').')',
            default => "Collector {$collector->name}: {$type}",
        };
    }
}

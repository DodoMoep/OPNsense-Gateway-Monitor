<?php

namespace App\Services\Collectors;

use App\Ingestion\IngestionService;
use App\Ingestion\Timeline;
use App\Models\Collector;
use App\Models\CollectorAvailability;
use App\Models\CollectorBatch;
use App\Models\CollectorHeartbeat;
use App\Models\Event;
use App\Models\Firewall;
use App\Services\DataGapService;
use App\Services\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Server side of the collector protocol: heartbeats and batches (brief section 17).
 *
 * Batch semantics: at-least-once delivery from the collector, idempotent processing on the
 * server (batch_uuid + record_id + natural keys). The response is only sent after the data is
 * committed; a lost acknowledgement leads to a re-send that is answered from the stored result.
 */
class CollectorSync
{
    public function __construct(
        private readonly IngestionService $ingestion,
        private readonly EventRecorder $events,
        private readonly DataGapService $gaps,
    ) {}

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function heartbeat(Collector $collector, array $payload, ?string $ip): array
    {
        $now = CarbonImmutable::now('UTC');
        $sentAt = isset($payload['timestamp']) ? rescue(fn () => CarbonImmutable::parse((string) $payload['timestamp'])->utc(), null, false) : null;
        $skewMs = $sentAt ? (int) round(($sentAt->getTimestampMs() - $now->getTimestampMs())) : null;

        CollectorHeartbeat::create([
            'collector_id' => $collector->id,
            'sent_at' => $sentAt ?? $now,
            'received_at' => $now,
            'clock_skew_ms' => $skewMs,
            'payload' => self::sanitizeHeartbeat($payload),
        ]);

        $pending = max(0, (int) ($payload['pending_records'] ?? 0));
        $previousConnectivity = $collector->connectivity;
        $state = $pending > 0 ? 'synchronizing' : 'online';

        $collector->forceFill([
            'version' => mb_substr((string) ($payload['version'] ?? $collector->version), 0, 32),
            'protocol_version' => (int) ($payload['protocol_version'] ?? 1),
            'architecture' => mb_substr((string) ($payload['architecture'] ?? ''), 0, 32) ?: $collector->architecture,
            'hostname' => mb_substr((string) ($payload['hostname'] ?? ''), 0, 255) ?: $collector->hostname,
            'uptime_seconds' => (int) ($payload['uptime_seconds'] ?? 0),
            'applied_config_version' => isset($payload['config_version']) ? (int) $payload['config_version'] : $collector->applied_config_version,
            'pending_records' => $pending,
            'buffer_bytes' => max(0, (int) ($payload['buffer_bytes'] ?? 0)),
            'oldest_pending_at' => ! empty($payload['oldest_pending_at']) ? rescue(fn () => CarbonImmutable::parse((string) $payload['oldest_pending_at'])->utc(), null, false) : null,
            'last_sync_at' => ! empty($payload['last_sync_at']) ? rescue(fn () => CarbonImmutable::parse((string) $payload['last_sync_at'])->utc(), null, false) : $collector->last_sync_at,
            'free_disk_bytes' => isset($payload['free_disk_bytes']) ? (int) $payload['free_disk_bytes'] : null,
            'health' => mb_substr((string) ($payload['health'] ?? 'unknown'), 0, 16),
            'health_details' => is_array($payload['health_details'] ?? null) ? $payload['health_details'] : null,
            'clock_skew_ms' => $skewMs,
            'last_heartbeat_at' => $now,
            'last_ip' => $ip,
            'connectivity' => $state,
        ])->save();

        $stale = (int) $collector->heartbeat_interval * (int) config('ogm.state.collector_offline_factor');
        (new Timeline(CollectorAvailability::class, 'collector_id'))->observe($collector->id, $state, $now, $stale);

        if ($previousConnectivity === 'offline') {
            $this->events->record(
                Event::COLLECTOR_ONLINE, $now, 'info', 'confirmed',
                "Collector {$collector->name} online again",
                "col:{$collector->id}:{$now->getTimestamp()}",
                collector: $collector, details: ['pending_records' => $pending],
            );
        }
        if ($state === 'synchronizing' && $previousConnectivity !== 'synchronizing') {
            $this->events->record(
                Event::COLLECTOR_SYNCHRONIZING, $now, 'info', 'confirmed',
                "Collector {$collector->name} synchronizing {$pending} buffered records",
                "col:{$collector->id}:sync:{$now->getTimestamp()}",
                collector: $collector, details: ['pending_records' => $pending, 'oldest_pending_at' => $payload['oldest_pending_at'] ?? null],
            );
        }

        // Explicit data loss reported by the collector (buffer limits).
        foreach ((array) ($payload['data_gaps'] ?? []) as $gap) {
            if (! is_array($gap) || empty($gap['from'])) {
                continue;
            }
            $firewall = isset($gap['firewall_id']) ? Firewall::query()->where('collector_id', $collector->id)->find((int) $gap['firewall_id']) : null;
            $this->gaps->record(
                $firewall, $collector, (string) ($gap['data_type'] ?? 'collector_buffer'),
                CarbonImmutable::parse((string) $gap['from'])->utc(),
                ! empty($gap['to']) ? CarbonImmutable::parse((string) $gap['to'])->utc() : null,
                (string) ($gap['reason'] ?? 'buffer_limit'), false,
            );
        }

        // Completed manual re-imports are cleared.
        foreach ((array) ($payload['completed_reimports'] ?? []) as $done) {
            if (! is_array($done) || ! isset($done['firewall_id'], $done['id'])) {
                continue;
            }
            $firewall = Firewall::query()->where('collector_id', $collector->id)->find((int) $done['firewall_id']);
            if ($firewall && ($firewall->collector_reimport['id'] ?? null) === $done['id']) {
                $firewall->forceFill(['collector_reimport' => null])->save();
            }
        }

        return [
            'server_time' => $now->toIso8601ZuluString(),
            'config_version' => (int) $collector->config_version,
            'rotate_credentials' => (bool) $collector->rotation_requested,
            'clock_skew_ms' => $skewMs,
        ];
    }

    /**
     * @param  array<string,mixed>  $batch
     * @return array<string,mixed>
     */
    public function batch(Collector $collector, array $batch): array
    {
        $batchId = (string) $batch['batch_id'];
        $existing = CollectorBatch::query()->where('collector_id', $collector->id)->where('batch_uuid', $batchId)->first();
        if ($existing !== null && $existing->status === 'processed') {
            return self::response($existing) + ['replayed' => true];
        }

        $records = array_values(array_filter((array) ($batch['records'] ?? []), 'is_array'));
        $batchModel = $existing ?? CollectorBatch::create([
            'collector_id' => $collector->id,
            'batch_uuid' => $batchId,
            'checksum' => isset($batch['checksum']) ? mb_substr((string) $batch['checksum'], 0, 64) : null,
            'record_count' => count($records),
            'status' => 'received',
            'received_at' => now(),
        ]);

        $allowed = Firewall::query()->where('collector_id', $collector->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $byFirewall = [];
        $result = ['accepted' => 0, 'duplicates' => 0, 'rejected' => 0, 'errors' => []];
        $oldest = null;
        $newest = null;

        foreach ($records as $record) {
            $firewallId = (int) ($record['firewall_id'] ?? 0);
            if (! in_array($firewallId, $allowed, true)) {
                $result['rejected']++;
                $result['errors'][] = ['record_id' => $record['record_id'] ?? null, 'error' => 'firewall_not_assigned'];

                continue;
            }
            $byFirewall[$firewallId][] = $record;
            $observed = (string) ($record['observed_at'] ?? '');
            $oldest = $oldest === null || $observed < $oldest ? $observed : $oldest;
            $newest = $newest === null || $observed > $newest ? $observed : $newest;
        }

        try {
            foreach ($byFirewall as $firewallId => $list) {
                $firewall = Firewall::findOrFail($firewallId);
                // Data observed long before reception is historical: no alarm flood.
                $partial = $this->ingestion->ingest($firewall, $list, 'collector');
                $result['accepted'] += $partial['accepted'];
                $result['duplicates'] += $partial['duplicates'];
                $result['rejected'] += $partial['rejected'];
                array_push($result['errors'], ...$partial['errors']);
                $firewall->forceFill(['last_sync_at' => now()])->save();
            }
        } catch (Throwable $e) {
            $batchModel->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
            throw $e;
        }

        DB::transaction(function () use ($batchModel, $result, $oldest, $newest, $collector) {
            $batchModel->update([
                'accepted' => $result['accepted'],
                'duplicates' => $result['duplicates'],
                'rejected' => $result['rejected'],
                'status' => 'processed',
                'processed_at' => now(),
                'oldest_observed_at' => $oldest ? CarbonImmutable::parse($oldest)->utc() : null,
                'newest_observed_at' => $newest ? CarbonImmutable::parse($newest)->utc() : null,
                'result' => ['errors' => array_slice($result['errors'], 0, 200)],
            ]);
            $collector->forceFill(['last_sync_at' => now()])->save();
        });

        return self::response($batchModel->refresh());
    }

    /**
     * @return array<string,mixed>
     */
    public static function response(CollectorBatch $batch): array
    {
        return [
            'batch_id' => $batch->batch_uuid,
            'status' => $batch->status,
            'record_count' => $batch->record_count,
            'accepted' => $batch->accepted,
            'duplicates' => $batch->duplicates,
            'rejected' => $batch->rejected,
            'errors' => $batch->result['errors'] ?? [],
            'processed_at' => $batch->processed_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private static function sanitizeHeartbeat(array $payload): array
    {
        unset($payload['token'], $payload['access_token'], $payload['api_key'], $payload['api_secret']);

        return $payload;
    }

    /**
     * Marks collectors without heartbeat as offline (scheduler). Missing heartbeats prove
     * neither a power nor an internet outage at the site (brief section 18).
     */
    public function evaluateOffline(): int
    {
        $count = 0;
        $collectors = Collector::query()->where('status', 'active')->where('connectivity', '!=', 'offline')->get();
        foreach ($collectors as $collector) {
            $limit = (int) $collector->heartbeat_interval * (int) config('ogm.state.collector_offline_factor');
            $last = $collector->last_heartbeat_at;
            if ($last !== null && $last->diffInSeconds(now(), true) <= $limit) {
                continue;
            }
            if ($last === null && $collector->registered_at === null) {
                continue;
            }
            $since = CarbonImmutable::parse($last ?? $collector->registered_at);
            $collector->forceFill(['connectivity' => 'offline'])->save();
            CollectorAvailability::query()->where('collector_id', $collector->id)->whereNull('ended_at')
                ->update(['ended_at' => $since]);
            CollectorAvailability::create([
                'collector_id' => $collector->id, 'state' => 'offline', 'started_at' => $since,
                'last_observed_at' => now(), 'ended_at' => null,
            ]);
            $this->events->record(
                Event::COLLECTOR_OFFLINE, $since, 'critical', 'derived',
                "Collector {$collector->name}: no heartbeat since {$since->toIso8601ZuluString()}",
                "col:{$collector->id}:{$since->getTimestamp()}",
                collector: $collector, details: ['last_heartbeat_at' => $last?->toIso8601ZuluString()],
            );
            // Data of its firewalls is pending (not lost) until the buffer is synchronized.
            foreach (Firewall::query()->where('collector_id', $collector->id)->where('monitoring_mode', 'collector')->get() as $firewall) {
                $this->gaps->openGap($firewall, 'gateway_status', $since, 'collector_offline_pending_sync', true);
            }
            $count++;
        }

        return $count;
    }
}

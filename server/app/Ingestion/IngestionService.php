<?php

namespace App\Ingestion;

use App\Ingestion\Analysis\ConfigurationAnalyzer;
use App\Ingestion\Analysis\FailoverAnalyzer;
use App\Ingestion\Analysis\GroupEvaluator;
use App\Ingestion\Analysis\OutageAnalyzer;
use App\Ingestion\Processors\AvailabilityProcessor;
use App\Ingestion\Processors\ConfigProcessor;
use App\Ingestion\Processors\GatewayStatusProcessor;
use App\Ingestion\Processors\LogRowsProcessor;
use App\Ingestion\Processors\RoutesProcessor;
use App\Jobs\AnalyzeFirewall;
use App\Models\Firewall;
use App\Models\IngestedRecord;
use App\OpnSense\Endpoint;
use App\Services\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Central entry point for observation records of both monitoring modes (ADR-0002).
 */
class IngestionService
{
    public const KINDS = ['gateway_status', 'routes', 'log_rows', 'gateway_config', 'routing_settings', 'group_config', 'poll_error'];

    public function __construct(
        private readonly GatewayStatusProcessor $status,
        private readonly RoutesProcessor $routes,
        private readonly LogRowsProcessor $logs,
        private readonly ConfigProcessor $config,
        private readonly AvailabilityProcessor $availability,
        private readonly OutageAnalyzer $outages,
        private readonly FailoverAnalyzer $failovers,
        private readonly GroupEvaluator $groups,
        private readonly ConfigurationAnalyzer $configAnalyzer,
        private readonly EventRecorder $events,
        private readonly GatewayResolver $resolver,
    ) {}

    /**
     * Ingest records of one firewall atomically. Returns per-record outcome.
     *
     * @param  list<array<string,mixed>>  $records
     * @return array{accepted:int, duplicates:int, rejected:int, errors: list<array{record_id:?string, error:string}>}
     */
    public function ingest(Firewall $firewall, array $records, string $source, bool $historical = false, ?int $importRunId = null): array
    {
        $result = ['accepted' => 0, 'duplicates' => 0, 'rejected' => 0, 'errors' => []];
        $dirty = new DirtyState;

        // Chronological processing keeps state machines and current values consistent.
        usort($records, fn ($a, $b) => strcmp((string) ($a['observed_at'] ?? ''), (string) ($b['observed_at'] ?? '')));

        $retry = null;
        $lock = Cache::lock('ogm:ingest:firewall:'.$firewall->id, 120);
        $lock->block(60);
        try {
            // Gateways may have been changed meanwhile (staleness evaluation, UI): no stale cache.
            $this->resolver->forget($firewall);
            $this->events->historical($historical);
            DB::transaction(function () use ($firewall, $records, $source, $dirty, $importRunId, &$result) {
                foreach ($records as $record) {
                    $error = self::validateRecord($record, $firewall->id);
                    if ($error !== null) {
                        $result['rejected']++;
                        $result['errors'][] = ['record_id' => is_string($record['record_id'] ?? null) ? $record['record_id'] : null, 'error' => $error];

                        continue;
                    }
                    try {
                        $outcome = DB::transaction(fn () => $this->ingestOne($firewall->refresh(), $record, $source, $dirty, $importRunId));
                    } catch (Throwable $e) {
                        report($e);
                        $result['rejected']++;
                        $result['errors'][] = ['record_id' => $record['record_id'], 'error' => 'processing_failed'];

                        continue;
                    }
                    $outcome ? $result['accepted']++ : $result['duplicates']++;
                }
            });

            try {
                $this->analyze($firewall->refresh(), $dirty);
            } catch (Throwable $e) {
                // Raw data is committed; derived data is retried asynchronously so that a
                // re-sent batch (deduplicated) cannot leave the analysis behind.
                report($e);
                $retry = AnalyzeFirewall::fromDirty($firewall->id, $dirty);
            }
        } finally {
            $this->events->historical(false);
            $lock->release();
        }
        if ($retry !== null) {
            dispatch($retry);
        }

        return $result;
    }

    /**
     * @param  array<string,mixed>  $record
     */
    private function ingestOne(Firewall $firewall, array $record, string $source, DirtyState $dirty, ?int $importRunId): bool
    {
        $observedAt = CarbonImmutable::parse((string) $record['observed_at'])->utc()->startOfSecond();
        $inserted = IngestedRecord::query()->insertOrIgnore([
            'record_id' => $record['record_id'],
            'firewall_id' => $firewall->id,
            'kind' => $record['kind'],
            'observed_at' => $observedAt,
            'received_at' => now(),
        ]);
        if ($inserted === 0) {
            return false; // at-least-once delivery: already processed
        }

        $payload = is_array($record['payload'] ?? null) ? $record['payload'] : [];
        $kind = (string) $record['kind'];
        $endpoint = (string) ($record['endpoint'] ?? ($kind === 'log_rows' ? (($payload['log_type'] ?? '') === 'system' ? 'system_log' : 'gateway_log') : $kind));

        match ($kind) {
            'gateway_status' => $this->status->process($firewall, $payload, $observedAt, $source, $dirty),
            'routes' => $this->routes->process($firewall, $payload, $observedAt, $source, $dirty),
            'log_rows' => $this->logs->process($firewall, $payload, $observedAt, $source, $dirty, $importRunId),
            'gateway_config' => $this->config->gateways($firewall, $payload, $observedAt, $dirty),
            'routing_settings' => $this->config->routingSettings($firewall, $payload, $observedAt),
            'group_config' => $this->config->groups($firewall, $payload, $observedAt, $dirty),
            'poll_error' => null,
            default => throw new InvalidArgumentException('unknown record kind: '.$kind),
        };

        $this->availability->observe(
            $firewall->refresh(), $endpoint, $observedAt, $source,
            $kind === 'poll_error' ? (string) ($record['error_class'] ?? 'unknown') : null,
            is_int($record['http_status'] ?? null) ? $record['http_status'] : null,
            is_string($record['error'] ?? null) ? $record['error'] : null,
            is_int($record['duration_ms'] ?? null) ? $record['duration_ms'] : null,
        );

        if ($kind !== 'poll_error' && ($firewall->last_data_at === null || $observedAt->greaterThan($firewall->last_data_at))) {
            $firewall->forceFill(['last_data_at' => $observedAt])->save();
        }

        return true;
    }

    /**
     * Derived data: outages, failover episodes, group tiers, configuration warnings.
     */
    public function analyze(Firewall $firewall, DirtyState $dirty): void
    {
        if ($dirty->alarmsFrom !== null) {
            $this->outages->rebuild($firewall, $dirty->alarmsFrom);
        }
        foreach ($dirty->routesFrom as $family => $from) {
            $this->failovers->rebuild($firewall, $family, $from);
        }
        if ($dirty->statusChanged) {
            $this->outages->reconcileFromStatus($firewall);
        }
        if ($dirty->statusChanged || $dirty->configChanged || $dirty->alarmsFrom !== null) {
            $this->groups->evaluate($firewall);
        }
        if ($dirty->configChanged) {
            $this->configAnalyzer->evaluate($firewall);
        }
    }

    /**
     * @param  array<string,mixed>  $record
     */
    public static function validateRecord(array $record, int $firewallId): ?string
    {
        if (! is_string($record['record_id'] ?? null) || ! Str::isUuid($record['record_id'])) {
            return 'invalid_record_id';
        }
        if ((int) ($record['firewall_id'] ?? 0) !== $firewallId) {
            return 'firewall_mismatch';
        }
        if (! in_array($record['kind'] ?? null, self::KINDS, true)) {
            return 'unknown_kind';
        }
        if ($record['kind'] === 'poll_error' && ! is_string($record['error_class'] ?? null)) {
            return 'missing_error_class';
        }
        if ($record['kind'] !== 'poll_error' && ! is_array($record['payload'] ?? null)) {
            return 'missing_payload';
        }
        try {
            $at = CarbonImmutable::parse((string) ($record['observed_at'] ?? ''));
        } catch (Throwable) {
            return 'invalid_observed_at';
        }
        if ($at->greaterThan(now()->addMinutes(10)) || $at->lessThan(now()->subDays(400))) {
            return 'observed_at_out_of_range';
        }
        if (isset($record['endpoint']) && Endpoint::tryFrom((string) $record['endpoint']) === null) {
            return 'unknown_endpoint';
        }

        return null;
    }

    public static function logFailure(Firewall $firewall, Throwable $e): void
    {
        Log::warning('ingestion failed', ['firewall_id' => $firewall->id, 'exception' => $e::class, 'message' => $e->getMessage()]);
    }
}

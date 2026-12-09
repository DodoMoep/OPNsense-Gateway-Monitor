<?php

namespace App\Ingestion\Processors;

use App\Ingestion\Analysis\OutageAnalyzer;
use App\Ingestion\DirtyState;
use App\Ingestion\GatewayResolver;
use App\Ingestion\Logs\Fingerprint;
use App\Ingestion\Logs\LocalTimeConverter;
use App\Ingestion\Parsing\LogLineParser;
use App\Ingestion\Parsing\RoutingLogEntry;
use App\Models\Firewall;
use App\Models\RawLog;
use App\Models\RouteChange;
use App\Models\SyncState;
use App\Services\DataGapService;
use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Stores log rows idempotently (fingerprint) and extracts route facts from system logs.
 * Gateway alarm interpretation happens in {@see OutageAnalyzer}
 * which replays raw logs, so late or out-of-order rows are handled by a rebuild.
 *
 * Payload:
 * {"log_type":"gateways","search_phrase":"ALERT","rows":[{timestamp,facility,severity,
 *  process_name,pid,line,occurrence}],"window":{"newest":"...","oldest":"...",
 *  "complete":true,"watermark_before":"..."},"gap":{"from":"...","to":"...","reason":"..."}}
 */
class LogRowsProcessor
{
    public function __construct(
        private readonly GatewayResolver $resolver,
        private readonly DataGapService $gaps,
    ) {}

    /**
     * @param  array<string,mixed>  $payload
     * @return array{new:int, duplicate:int}
     */
    public function process(Firewall $firewall, array $payload, CarbonImmutable $at, string $source, DirtyState $dirty, ?int $importRunId = null): array
    {
        $logType = ($payload['log_type'] ?? '') === 'system' ? 'system' : 'gateways';
        $rows = array_values(array_filter($payload['rows'] ?? [], fn ($r) => is_array($r) && isset($r['timestamp'], $r['line'])));
        $converter = new LocalTimeConverter(new DateTimeZone($firewall->effectiveTimezone()));
        $now = now('UTC');

        $prepared = [];
        foreach ($rows as $row) { // newest first (API order)
            $occurrence = max(1, (int) ($row['occurrence'] ?? 1));
            [$utc, $ambiguous] = $converter->toUtc((string) $row['timestamp']);
            $fingerprint = Fingerprint::compute($firewall->id, $logType, $row, $occurrence);
            $prepared[$fingerprint] = [
                'firewall_id' => $firewall->id,
                'log_type' => $logType,
                'fingerprint' => $fingerprint,
                'local_timestamp' => mb_substr((string) $row['timestamp'], 0, 32),
                'logged_at' => $utc,
                'timestamp_ambiguous' => $ambiguous,
                'facility' => is_numeric($row['facility'] ?? null) ? (int) $row['facility'] : null,
                'severity' => mb_substr((string) ($row['severity'] ?? ''), 0, 16) ?: null,
                'process_name' => mb_substr((string) ($row['process_name'] ?? ''), 0, 64) ?: null,
                'pid' => mb_substr((string) ($row['pid'] ?? ''), 0, 16) ?: null,
                'line' => (string) $row['line'],
                'occurrence' => $occurrence,
                'source' => $source,
                'import_run_id' => $importRunId,
                'received_at' => $now,
            ];
        }

        $existing = [];
        foreach (array_chunk(array_keys($prepared), 500) as $chunk) {
            foreach (RawLog::query()->where('firewall_id', $firewall->id)->whereIn('fingerprint', $chunk)->pluck('fingerprint') as $fp) {
                $existing[$fp] = true;
            }
        }
        // Chronological insert order keeps ids ordered within equal timestamps.
        $new = array_reverse(array_values(array_diff_key($prepared, $existing)));
        foreach (array_chunk($new, 500) as $chunk) {
            RawLog::query()->insertOrIgnore($chunk);
        }

        if ($new !== []) {
            $oldestNew = min(array_map(fn ($r) => $r['logged_at'], $new));
            if ($logType === 'gateways') {
                $dirty->alarms($oldestNew);
            } else {
                $this->extractRouteFacts($firewall, array_column($new, 'fingerprint'), $dirty);
            }
        }

        $this->updateSyncState($firewall, $payload, $logType, $source, $converter, $at);

        return ['new' => count($new), 'duplicate' => count($prepared) - count($new)];
    }

    /**
     * Turns "setting/keeping inet default route" lines into route change facts.
     *
     * @param  list<string>  $fingerprints
     */
    private function extractRouteFacts(Firewall $firewall, array $fingerprints, DirtyState $dirty): void
    {
        $logs = RawLog::query()->where('firewall_id', $firewall->id)->whereIn('fingerprint', $fingerprints)
            ->orderBy('logged_at')->orderBy('id')->get();

        foreach ($logs as $log) {
            $entry = LogLineParser::routing($log->line);
            if ($entry === null || ! in_array($entry->kind, [RoutingLogEntry::SETTING_DEFAULT, RoutingLogEntry::KEEPING_DEFAULT], true)) {
                continue;
            }
            $at = CarbonImmutable::parse($log->logged_at, 'UTC');
            $ip = (string) $entry->ip;
            $family = $entry->addressFamily ?? 'inet';

            if ($entry->kind === RoutingLogEntry::KEEPING_DEFAULT) {
                // Not a change; only a correction if our knowledge differs (missed change).
                $current = RouteChange::query()->where('firewall_id', $firewall->id)->where('address_family', $family)
                    ->where('changed_at', '<=', $at)->orderByDesc('changed_at')->orderByDesc('id')->value('to_ip');
                if ($current === null || $current === $ip) {
                    continue;
                }
                $confidence = 'derived';
            } else {
                $confidence = 'confirmed';
            }

            RouteChange::query()->insertOrIgnore([
                'firewall_id' => $firewall->id,
                'address_family' => $family,
                'changed_at' => $at,
                'to_ip' => $ip,
                'to_gateway_id' => $this->resolver->byIp($firewall, $ip)?->id,
                'source' => 'system_log',
                'confidence' => $confidence,
                'classification' => 'unclassified',
                'down_gateways' => json_encode($this->downGatewaysFor($firewall, $log)),
                'raw_log_id' => $log->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            // A logged change supersedes table-derived changes around the same time.
            $window = (int) config('ogm.state.failover_correlation_seconds');
            RouteChange::query()->where('firewall_id', $firewall->id)->where('address_family', $family)
                ->where('source', 'routing_table')
                ->whereBetween('changed_at', [$at->subSeconds($window), $at->addSeconds($window)])->delete();
            $dirty->routes($family, $at->subSeconds($window));
        }
    }

    /**
     * "ignoring down gateways" of the same rc.routing_configure run (same PID, same second range).
     *
     * @return list<string>
     */
    private function downGatewaysFor(Firewall $firewall, RawLog $log): array
    {
        $at = CarbonImmutable::parse($log->logged_at, 'UTC');
        $candidates = RawLog::query()->where('firewall_id', $firewall->id)->where('log_type', 'system')
            ->where('pid', $log->pid)
            ->whereBetween('logged_at', [$at->subSeconds(5), $at->addSeconds(1)])
            ->where('line', 'like', '%ignoring down gateways%')->pluck('line');
        $names = [];
        foreach ($candidates as $line) {
            $entry = LogLineParser::routing($line);
            if ($entry && $entry->kind === RoutingLogEntry::IGNORING_DOWN) {
                array_push($names, ...$entry->gatewayNames);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function updateSyncState(Firewall $firewall, array $payload, string $logType, string $source, LocalTimeConverter $converter, CarbonImmutable $at): void
    {
        $phrase = (string) ($payload['search_phrase'] ?? '');
        $stream = "log:{$logType}:{$phrase}";
        $window = is_array($payload['window'] ?? null) ? $payload['window'] : [];

        $state = SyncState::query()->firstOrCreate(
            ['firewall_id' => $firewall->id, 'stream' => $stream, 'source' => $source],
        );
        $newest = isset($window['newest']) ? LocalTimeConverter::normalize((string) $window['newest']) : null;
        $complete = (bool) ($window['complete'] ?? true);
        $changes = ['last_attempt_at' => $at, 'last_observed_at' => $at];
        if ($complete) {
            $changes['last_success_at'] = $at;
            $changes['last_error'] = null;
            $changes['consecutive_failures'] = 0;
            if ($newest !== null && ($state->watermark_local === null || $newest > $state->watermark_local)) {
                $changes['watermark_local'] = $newest;
                $changes['watermark_at'] = (new LocalTimeConverter(new DateTimeZone($firewall->effectiveTimezone())))->toUtc($newest)[0];
            }
        }
        $state->update($changes);

        $gap = $payload['gap'] ?? null;
        if (is_array($gap) && ! empty($gap['from'])) {
            $tz = new DateTimeZone($firewall->effectiveTimezone());
            $from = (new LocalTimeConverter($tz))->toUtc((string) $gap['from'])[0];
            $to = ! empty($gap['to']) ? (new LocalTimeConverter($tz))->toUtc((string) $gap['to'])[0] : null;
            $this->gaps->record($firewall, null, $stream, $from, $to, (string) ($gap['reason'] ?? 'log_gap'), false);
        }
    }
}

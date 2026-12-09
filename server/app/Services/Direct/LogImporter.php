<?php

namespace App\Services\Direct;

use App\Ingestion\IngestionService;
use App\Ingestion\Logs\LocalTimeConverter;
use App\Ingestion\Logs\LogPager;
use App\Models\Firewall;
use App\Models\ImportRun;
use App\Models\RawLog;
use App\Models\SyncState;
use App\OpnSense\OpnSenseClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Historical and incremental log import for direct mode (brief section 10).
 * Progress (watermark) is only advanced after the rows were durably stored.
 */
class LogImporter
{
    public function __construct(
        private readonly IngestionService $ingestion,
        private readonly LogPager $pager,
    ) {}

    /**
     * @param  string  $mode  initial | incremental | manual | recovery
     */
    public function import(Firewall $firewall, string $logType, string $phrase, string $mode = 'incremental', ?CarbonImmutable $manualFrom = null, ?int $userId = null): ImportRun
    {
        $stream = "log:{$logType}:{$phrase}";
        $state = SyncState::query()->firstOrCreate(['firewall_id' => $firewall->id, 'stream' => $stream, 'source' => 'direct']);
        $watermark = $state->watermark_local;
        $tz = $firewall->effectiveTimezone();
        $nowLocal = CarbonImmutable::now($tz)->format('Y-m-d\TH:i:s');

        if ($mode === 'manual' && $manualFrom !== null) {
            $cutoff = $manualFrom->setTimezone($tz)->format('Y-m-d\TH:i:s');
            $maxPages = (int) config('ogm.logs.max_pages_initial');
        } elseif ($watermark !== null && $mode !== 'initial') {
            $cutoff = LocalTimeConverter::subtractSeconds($watermark, (int) config('ogm.logs.overlap_seconds'));
            $maxPages = (int) config('ogm.logs.max_pages_incremental');
        } else {
            $mode = $mode === 'incremental' ? 'initial' : $mode;
            $cutoff = LocalTimeConverter::subtractSeconds($nowLocal, (int) config('ogm.logs.initial_lookback_days') * 86400);
            $maxPages = (int) config('ogm.logs.max_pages_initial');
        }

        $run = ImportRun::create([
            'firewall_id' => $firewall->id,
            'stream' => $stream,
            'mode' => $mode,
            'source' => 'direct',
            'status' => 'running',
            'started_at' => now(),
            'triggered_by' => $userId,
        ]);

        $pageSize = min((int) config('ogm.logs.page_size'), (int) config('ogm.logs.max_page_size'));
        $client = OpnSenseClient::for($firewall);
        $window = $this->pager->fetch(
            fn (int $page) => $client->logs($logType, $page, $pageSize, $phrase),
            $pageSize, $maxPages, $cutoff,
        );

        if ($window->failed()) {
            $run->update(['status' => 'failed', 'finished_at' => now(), 'error' => $window->error, 'pages' => $window->pages, 'anomalies' => $window->anomalies]);
            $state->update([
                'last_attempt_at' => now(),
                'last_error' => mb_substr($window->errorClass.': '.$window->error, 0, 1000),
                'consecutive_failures' => $state->consecutive_failures + 1,
            ]);
            // The failure itself is an observation (reachability, capability).
            $this->ingestion->ingest($firewall, [[
                'record_id' => (string) Str::uuid7(),
                'firewall_id' => $firewall->id,
                'kind' => 'poll_error',
                'endpoint' => $logType === 'system' ? 'system_log' : 'gateway_log',
                'observed_at' => now()->toIso8601ZuluString(),
                'error_class' => $window->errorClass ?? 'unknown',
                'error' => $window->error,
            ]], 'direct');

            return $run;
        }

        $gap = null;
        if ($window->hasGap($watermark) && $mode !== 'manual') {
            $gap = [
                'from' => $watermark,
                'to' => $window->oldestLocal,
                'reason' => $window->reachedEnd ? 'log_rotated' : 'page_limit_reached',
            ];
        }

        $result = $this->ingestion->ingest($firewall, [[
            'record_id' => (string) Str::uuid7(),
            'firewall_id' => $firewall->id,
            'kind' => 'log_rows',
            'endpoint' => $logType === 'system' ? 'system_log' : 'gateway_log',
            'observed_at' => now()->toIso8601ZuluString(),
            'payload' => [
                'log_type' => $logType,
                'search_phrase' => $phrase,
                'rows' => $window->rows,
                'window' => [
                    'newest' => $window->newestLocal,
                    'oldest' => $window->oldestLocal,
                    'complete' => true,
                    'anomalies' => $window->anomalies,
                    'watermark_before' => $watermark,
                ],
                'gap' => $gap,
            ],
        ]], 'direct', historical: $mode !== 'incremental', importRunId: $run->id);

        $newRows = (int) RawLog::query()->where('import_run_id', $run->id)->count();
        $run->update([
            'status' => in_array('max_pages_reached', $window->anomalies, true) ? 'partial' : 'completed',
            'finished_at' => now(),
            'pages' => $window->pages,
            'rows_fetched' => $window->rowsFetched,
            'rows_new' => $newRows,
            'rows_duplicate' => max(0, count($window->rows) - $newRows),
            'oldest_local' => $window->oldestLocal,
            'newest_local' => $window->newestLocal,
            'reached_watermark' => $window->reachedWatermark,
            'reached_end' => $window->reachedEnd,
            'gap_detected' => $gap !== null,
            'anomalies' => $window->anomalies ?: null,
            'error' => $result['rejected'] > 0 ? 'rejected records: '.json_encode($result['errors']) : null,
        ]);

        if ($mode === 'initial' && $firewall->initial_import_completed_at === null) {
            $firewall->forceFill(['initial_import_completed_at' => now()])->save();
        }

        return $run;
    }
}

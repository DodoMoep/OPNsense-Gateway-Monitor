<?php

namespace App\Services;

use App\Models\Collector;
use App\Models\SystemRun;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Liveness (process up), readiness (dependencies usable) and internal diagnostics
 * (admin only) are strictly separated (brief section 30).
 */
class HealthService
{
    /**
     * @return array{status:string}
     */
    public function liveness(): array
    {
        return ['status' => 'ok'];
    }

    /**
     * @return array{status:string, checks: array<string,string>}
     */
    public function readiness(): array
    {
        $checks = [];
        try {
            DB::select('SELECT 1');
            $checks['database'] = 'ok';
        } catch (Throwable) {
            $checks['database'] = 'fail';
        }
        try {
            $checks['migrations'] = DB::table('migrations')->exists() ? 'ok' : 'pending';
        } catch (Throwable) {
            $checks['migrations'] = 'fail';
        }
        if (config('cache.default') === 'redis' || config('queue.default') === 'redis') {
            try {
                Redis::connection()->ping();
                $checks['redis'] = 'ok';
            } catch (Throwable) {
                $checks['redis'] = 'fail';
            }
        }
        $status = in_array('fail', $checks, true) || in_array('pending', $checks, true) ? 'fail' : 'ok';

        return ['status' => $status, 'checks' => $checks];
    }

    /**
     * Detailed diagnostics for the system status page.
     *
     * @return array<string,mixed>
     */
    public function diagnostics(): array
    {
        $readiness = $this->readiness();
        $dbSize = null;
        try {
            if (DB::getDriverName() === 'mariadb' || DB::getDriverName() === 'mysql') {
                $dbSize = (int) DB::table('information_schema.tables')->where('table_schema', DB::getDatabaseName())
                    ->sum(DB::raw('data_length + index_length'));
            }
        } catch (Throwable) {
        }

        $queueSizes = [];
        foreach (['default', 'polling', 'notifications'] as $queue) {
            try {
                $queueSizes[$queue] = Queue::size($queue);
            } catch (Throwable) {
                $queueSizes[$queue] = null;
            }
        }

        $last = fn (string $task) => SystemRun::query()->where('task', $task)->orderByDesc('started_at')->first();
        $schedulerLast = Cache::get('ogm:scheduler:last_run');
        $supported = (array) config('ogm.collector.protocol_versions');

        return [
            'version' => config('app.version'),
            'php' => PHP_VERSION,
            'environment' => config('app.env'),
            'readiness' => $readiness,
            'database_size_bytes' => $dbSize,
            'queue_sizes' => $queueSizes,
            'failed_jobs' => DB::table('failed_jobs')->count(),
            'scheduler_last_run' => $schedulerLast,
            'scheduler_ok' => $schedulerLast !== null && now()->diffInSeconds($schedulerLast, true) < 180,
            'last_aggregation' => $last('aggregation'),
            'last_retention' => $last('retention'),
            'counts' => [
                'gateway_measurements' => DB::table('gateway_measurements')->count(),
                'raw_logs' => DB::table('raw_logs')->count(),
                'events' => DB::table('events')->count(),
                'collector_batches' => DB::table('collector_batches')->count(),
            ],
            'last_poll' => DB::table('monitoring_runs')->max('observed_at'),
            'last_collector_sync' => Collector::query()->max('last_sync_at'),
            'collector_versions' => Collector::query()->whereNotNull('version')
                ->selectRaw('version, protocol_version, COUNT(*) as total')->groupBy('version', 'protocol_version')->get()
                ->map(fn ($r) => [
                    'version' => $r->version,
                    'protocol_version' => $r->protocol_version,
                    'total' => (int) $r->getAttribute('total'),
                    'compatible' => $r->protocol_version === null || in_array((int) $r->protocol_version, $supported, true),
                ])->all(),
        ];
    }
}

<?php

namespace App\Services;

use App\Models\NotificationDelivery;
use App\Models\ReportRun;
use App\Models\SystemRun;
use App\Services\Notifications\NotificationSettings;
use App\Services\Reports\ReportPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Retention (brief section 22). Raw data is only deleted for periods that were aggregated
 * successfully, in bounded batches to keep locks short. Outages, failover and configuration
 * history are kept forever.
 */
class RetentionService
{
    /**
     * @return array<string,int>
     */
    public function run(): array
    {
        $run = SystemRun::create(['task' => 'retention', 'status' => 'running', 'started_at' => now()]);
        $cfg = config('ogm.retention');
        $now = CarbonImmutable::now('UTC');

        // Only delete measurements older than the last successful aggregation window.
        $lastAggregation = SystemRun::query()->where('task', 'aggregation')->where('status', 'completed')
            ->orderByDesc('finished_at')->value('result');
        $aggregatedFrom = is_array($lastAggregation) && isset($lastAggregation['from'])
            ? CarbonImmutable::parse($lastAggregation['from']) : null;

        $result = [];
        $measurementCutoff = $now->subDays((int) $cfg['measurements_days']);
        if ($aggregatedFrom !== null && $measurementCutoff->lessThan($aggregatedFrom)) {
            $result['gateway_measurements'] = $this->purge('gateway_measurements', 'measured_at', $measurementCutoff);
        } else {
            $result['gateway_measurements'] = 0;
            $result['measurements_skipped'] = 1;
        }
        $result['gateway_statistics_hourly'] = $this->purge('gateway_statistics_hourly', 'period_start', $now->subMonths((int) $cfg['hourly_months']));
        $result['gateway_statistics_daily'] = $this->purge('gateway_statistics_daily', 'period_start', $now->subYears((int) $cfg['daily_years']));
        $result['raw_logs'] = $this->purgeRawLogs($now->subDays((int) $cfg['raw_logs_days']));
        $result['collector_heartbeats'] = $this->purge('collector_heartbeats', 'received_at', $now->subDays((int) $cfg['heartbeats_days']));
        $result['monitoring_runs'] = $this->purge('monitoring_runs', 'received_at', $now->subDays((int) $cfg['monitoring_runs_days']));
        $result['ingested_records'] = $this->purge('ingested_records', 'received_at', $now->subDays(max(35, (int) config('ogm.collector.buffer_days') + 5)));
        $result['notification_deliveries'] = $this->purge('notification_deliveries', 'scheduled_for', $now->subDays(NotificationSettings::int('delivery_retention_days', 365)));
        $result['notification_bodies'] = NotificationDelivery::query()->whereNotNull('body_expires_at')->where('body_expires_at', '<', $now)
            ->update(['body_html' => null, 'body_text' => null, 'body_expires_at' => null]);
        $result['notification_incidents'] = $this->purge('notification_incidents', 'opened_at', $now->subDays(NotificationSettings::int('delivery_retention_days', 365)));
        $result['report_files'] = $this->purgeReportFiles($now);
        $result['collector_batches'] = $this->purge('collector_batches', 'received_at', $now->subDays(90));

        $run->update(['status' => 'completed', 'finished_at' => now(), 'result' => $result]);

        return $result;
    }

    private function purge(string $table, string $column, CarbonImmutable $before): int
    {
        $batch = (int) config('ogm.retention.batch_size');
        $deleted = 0;
        do {
            $ids = DB::table($table)->where($column, '<', $before)->orderBy('id')->limit($batch)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $deleted += DB::table($table)->whereIn('id', $ids)->delete();
        } while ($ids->count() === $batch);

        return $deleted;
    }

    /**
     * Temporary report files (PDF/CSV) are removed after their retention period.
     */
    private function purgeReportFiles(CarbonImmutable $now): int
    {
        $removed = 0;
        foreach (ReportRun::query()->whereNotNull('files')->where('files_expire_at', '<', $now)->limit(500)->get() as $run) {
            foreach ($run->files ?? [] as $file) {
                Storage::disk(ReportPresenter::DISK)->delete($file['path']);
                $removed++;
            }
            Storage::disk(ReportPresenter::DISK)->deleteDirectory('reports/'.$run->id);
            $run->forceFill(['files' => null])->save();
        }

        return $removed;
    }

    /**
     * Raw logs referenced as evidence (outage start/end, route changes, events) are kept.
     */
    private function purgeRawLogs(CarbonImmutable $before): int
    {
        $batch = (int) config('ogm.retention.batch_size');
        $deleted = 0;
        do {
            $ids = DB::table('raw_logs')->where('logged_at', '<', $before)
                ->whereNotExists(fn ($q) => $q->from('route_changes')->whereColumn('route_changes.raw_log_id', 'raw_logs.id'))
                ->whereNotExists(fn ($q) => $q->from('gateway_outages')->whereColumn('gateway_outages.start_raw_log_id', 'raw_logs.id'))
                ->whereNotExists(fn ($q) => $q->from('gateway_outages')->whereColumn('gateway_outages.end_raw_log_id', 'raw_logs.id'))
                ->orderBy('id')->limit($batch)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $deleted += DB::table('raw_logs')->whereIn('id', $ids)->delete();
        } while ($ids->count() === $batch);

        return $deleted;
    }
}

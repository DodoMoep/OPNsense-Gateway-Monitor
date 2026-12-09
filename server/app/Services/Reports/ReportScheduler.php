<?php

namespace App\Services\Reports;

use App\Jobs\GenerateReport;
use App\Models\ReportRun;
use App\Models\ReportSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Creates report runs for due schedules (called every minute) and queues their generation on
 * the separate "reports" queue so that monitoring is never blocked.
 */
class ReportScheduler
{
    public function dispatchDue(): int
    {
        $now = CarbonImmutable::now('UTC');
        $count = 0;
        $schedules = ReportSchedule::query()->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('next_run_at')->orWhere('next_run_at', '<=', $now))->get();
        foreach ($schedules as $schedule) {
            if ($schedule->next_run_at === null) {
                $schedule->forceFill(['next_run_at' => ReportPeriod::nextRun($schedule->interval, $schedule->send_time, $schedule->timezone, $now)])->save();

                continue;
            }
            $run = $this->createRun($schedule, $now, false);
            $schedule->forceFill([
                'last_run_at' => $now,
                'next_run_at' => ReportPeriod::nextRun($schedule->interval, $schedule->send_time, $schedule->timezone, $now),
            ])->save();
            if ($run !== null) {
                GenerateReport::dispatch($run->id, true);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Run for the previous complete period (idempotent per schedule, period and test flag).
     */
    public function createRun(ReportSchedule $schedule, CarbonImmutable $at, bool $test): ?ReportRun
    {
        [$from, $to] = ReportPeriod::previous($schedule->interval, $at, $schedule->timezone);
        $existing = ReportRun::query()->where('report_schedule_id', $schedule->id)->where('period_start', $from)
            ->where('is_test', $test)->first();
        if ($existing !== null) {
            return $test ? $existing : null;
        }
        try {
            return ReportRun::create([
                'report_schedule_id' => $schedule->id,
                'customer_id' => $schedule->customer_id,
                'period_start' => $from,
                'period_end' => $to,
                'status' => 'pending',
                'is_test' => $test,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }
}

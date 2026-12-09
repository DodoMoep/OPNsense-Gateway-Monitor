<?php

namespace App\Jobs;

use App\Models\ReportRun;
use App\Services\Reports\ReportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Report generation runs on its own queue ("reports"), processed after monitoring and
 * notification jobs.
 */
class GenerateReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 600;

    public function __construct(public readonly int $runId, public readonly bool $send = true)
    {
        $this->onQueue('reports');
    }

    public function handle(ReportService $reports): void
    {
        $run = ReportRun::query()->with('schedule')->find($this->runId);
        if ($run === null || ! in_array($run->status, ['pending', 'failed', 'generating'], true)) {
            return;
        }
        $reports->generate($run, $this->send);
    }
}

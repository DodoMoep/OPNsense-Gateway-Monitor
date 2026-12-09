<?php

namespace App\Console\Commands;

use App\Services\Statistics\StatisticsService;
use Illuminate\Console\Command;

class AggregateCommand extends Command
{
    protected $signature = 'ogm:aggregate {--hours=48 : Hours to (re)compute}';

    protected $description = 'Aggregate gateway statistics (hourly, daily, monthly)';

    public function handle(StatisticsService $statistics): int
    {
        $this->line(json_encode($statistics->aggregate((int) $this->option('hours'))));

        return self::SUCCESS;
    }
}

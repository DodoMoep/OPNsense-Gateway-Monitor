<?php

namespace App\Console\Commands;

use App\Services\Collectors\CollectorHealthMonitor;
use App\Services\StalenessEvaluator;
use Illuminate\Console\Command;

class EvaluateCommand extends Command
{
    protected $signature = 'ogm:evaluate';

    protected $description = 'Evaluate stale gateways, offline collectors, collector health and data gaps';

    public function handle(StalenessEvaluator $evaluator, CollectorHealthMonitor $collectors): int
    {
        $result = $evaluator->run();
        $result['collector_problems'] = $collectors->run();
        $this->line((string) json_encode($result));

        return self::SUCCESS;
    }
}

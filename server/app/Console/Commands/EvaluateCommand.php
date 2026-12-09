<?php

namespace App\Console\Commands;

use App\Services\StalenessEvaluator;
use Illuminate\Console\Command;

class EvaluateCommand extends Command
{
    protected $signature = 'ogm:evaluate';

    protected $description = 'Evaluate stale gateways, offline collectors and data gaps';

    public function handle(StalenessEvaluator $evaluator): int
    {
        $this->line(json_encode($evaluator->run()));

        return self::SUCCESS;
    }
}

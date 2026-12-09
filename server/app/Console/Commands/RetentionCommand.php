<?php

namespace App\Console\Commands;

use App\Services\RetentionService;
use Illuminate\Console\Command;

class RetentionCommand extends Command
{
    protected $signature = 'ogm:retention';

    protected $description = 'Delete expired raw data in controlled batches';

    public function handle(RetentionService $retention): int
    {
        $this->line(json_encode($retention->run()));

        return self::SUCCESS;
    }
}

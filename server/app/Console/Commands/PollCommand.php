<?php

namespace App\Console\Commands;

use App\Services\Direct\PollScheduler;
use Illuminate\Console\Command;

class PollCommand extends Command
{
    protected $signature = 'ogm:poll';

    protected $description = 'Dispatch due direct-mode polls';

    public function handle(PollScheduler $scheduler): int
    {
        $count = $scheduler->dispatchDue();
        $this->line("dispatched {$count}");

        return self::SUCCESS;
    }
}

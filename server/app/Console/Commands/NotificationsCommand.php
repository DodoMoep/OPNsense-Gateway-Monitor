<?php

namespace App\Console\Commands;

use App\Services\Notifications\NotificationPlanner;
use Illuminate\Console\Command;

class NotificationsCommand extends Command
{
    protected $signature = 'ogm:notifications';

    protected $description = 'Repeat, escalate and summarize notifications';

    public function handle(NotificationPlanner $planner): int
    {
        $this->line(json_encode($planner->tick()));

        return self::SUCCESS;
    }
}

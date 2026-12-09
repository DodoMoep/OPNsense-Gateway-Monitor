<?php

namespace App\Console\Commands;

use App\Services\Notifications\NotificationScheduler;
use Illuminate\Console\Command;

class NotificationsCommand extends Command
{
    protected $signature = 'ogm:notifications';

    protected $description = 'Incident updates, repetitions, escalations, all-clear messages, offline reviews, due reports and delivery recovery';

    public function handle(NotificationScheduler $scheduler): int
    {
        $this->line((string) json_encode($scheduler->tick()));

        return self::SUCCESS;
    }
}

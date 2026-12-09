<?php

namespace App\Jobs;

use App\Models\Event;
use App\Services\Notifications\NotificationPlanner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ProcessEventNotifications implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $eventId)
    {
        $this->onQueue('notifications');
    }

    public function handle(NotificationPlanner $planner): void
    {
        $event = Event::query()->with('customer')->find($this->eventId);
        if ($event !== null && $event->notified_at === null) {
            $planner->plan($event);
        }
    }
}

<?php

namespace App\Jobs;

use App\Models\Event;
use App\Services\Notifications\IncidentCorrelator;
use App\Services\Notifications\IncidentNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * New event: attach it to its incident and plan the resulting messages.
 */
class ProcessEventNotifications implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $eventId)
    {
        $this->onQueue('notifications');
    }

    public function handle(IncidentCorrelator $correlator, IncidentNotifier $notifier): void
    {
        $event = Event::query()->find($this->eventId);
        if ($event === null) {
            return;
        }
        $incident = $correlator->attach($event);
        if ($incident !== null) {
            $notifier->plan($incident);
        }
    }
}

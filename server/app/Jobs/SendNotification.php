<?php

namespace App\Jobs;

use App\Services\Notifications\DeliveryProcessor;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends one delivery. State lives in the database (notification_deliveries), so a lost or
 * duplicated job is harmless: the processor claims the delivery under a row lock and the
 * scheduler re-dispatches deliveries whose job got lost (e.g. container restart).
 */
class SendNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;

    public function __construct(public readonly int $deliveryId)
    {
        $this->onQueue('notifications');
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(DeliveryProcessor $processor): void
    {
        $processor->process($this->deliveryId);
        if ($processor->deferredFor !== null && $this->job !== null) {
            $this->release($processor->deferredFor);
        }
    }
}

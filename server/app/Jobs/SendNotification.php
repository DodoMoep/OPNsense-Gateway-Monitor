<?php

namespace App\Jobs;

use App\Models\NotificationDelivery;
use App\Services\Notifications\ChannelSender;
use App\Services\Notifications\ConditionChecker;
use App\Services\Notifications\NotificationPlanner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class SendNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(public readonly int $deliveryId)
    {
        $this->onQueue('notifications');
    }

    public function handle(ChannelSender $sender, ConditionChecker $conditions, NotificationPlanner $planner): void
    {
        $delivery = NotificationDelivery::query()->with(['channel', 'event', 'rule'])->find($this->deliveryId);
        if ($delivery === null || $delivery->status !== 'pending') {
            return;
        }
        if ($delivery->scheduled_for->isFuture()) {
            $this->release((int) ceil($delivery->scheduled_for->diffInSeconds(now(), true)) + 1);

            return;
        }
        $event = $delivery->event;
        // Minimum duration / repetition / escalation: only while the condition persists.
        if ($event !== null && in_array($delivery->kind, ['initial', 'repeat', 'escalation'], true)) {
            if (! $conditions->isActive($event)) {
                $delivery->update(['status' => 'cancelled', 'suppression_reason' => 'condition_resolved']);

                return;
            }
            if ($planner->inMaintenance($event)) {
                $delivery->update(['status' => 'suppressed', 'suppression_reason' => 'maintenance']);

                return;
            }
        }
        if ($delivery->channel === null || ! $delivery->channel->is_enabled) {
            $delivery->update(['status' => 'cancelled', 'suppression_reason' => 'channel_disabled']);

            return;
        }

        $delivery->increment('attempts');
        try {
            $message = $sender->message($delivery);
            $sender->send($delivery->channel, $delivery);
            $delivery->update(['status' => 'sent', 'sent_at' => now(), 'error' => null, 'subject' => mb_substr($message['subject'], 0, 255)]);
        } catch (Throwable $e) {
            $delivery->update(['error' => mb_substr($e->getMessage(), 0, 1000)]);
            if ($this->attempts() >= $this->tries) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            throw $e;
        }
    }
}

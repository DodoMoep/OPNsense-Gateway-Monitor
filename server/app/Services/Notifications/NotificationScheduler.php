<?php

namespace App\Services\Notifications;

use App\Jobs\SendNotification;
use App\Models\NotificationDelivery;
use App\Models\NotificationIncident;
use App\Services\Reports\ReportScheduler;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Runs every minute (ogm:notifications): incident resolution, updates, repetitions,
 * escalations, all-clear messages, offline reviews, due reports and recovery of deliveries
 * whose job was lost (container restart).
 */
class NotificationScheduler
{
    public function __construct(
        private readonly IncidentNotifier $notifier,
        private readonly OfflineReviewService $reviews,
        private readonly ReportScheduler $reports,
    ) {}

    /**
     * @return array<string, int>
     */
    public function tick(): array
    {
        $stats = ['incidents' => 0, 'planned' => 0, 'reviews' => 0, 'reports' => 0, 'redispatched' => 0, 'unknown' => 0];
        $now = CarbonImmutable::now('UTC');

        $incidents = NotificationIncident::query()
            ->where(fn ($q) => $q->where('status', 'open')->where('last_event_at', '>=', $now->subDays(30))
                ->orWhere(fn ($q) => $q->where('status', 'resolved')->where('resolved_at', '>=', $now->subDay())
                    ->whereIn('kind', [NotificationIncident::KIND_INCIDENT])))
            ->orderBy('id')->limit(500)->get();
        foreach ($incidents as $incident) {
            $stats['incidents']++;
            try {
                $stats['planned'] += $this->notifier->plan($incident);
            } catch (Throwable $e) {
                report($e);
            }
        }

        $stats['reviews'] = $this->reviews->run();
        $stats['reports'] = $this->reports->dispatchDue();
        [$stats['redispatched'], $stats['unknown']] = $this->sweep($now);

        return $stats;
    }

    /**
     * Deliveries whose job got lost are dispatched again; deliveries stuck in "sending"
     * (worker died during the send) become "delivery_unknown".
     *
     * @return array{0: int, 1: int}
     */
    public function sweep(CarbonImmutable $now): array
    {
        $redispatched = 0;
        $due = NotificationDelivery::query()->whereIn('status', [NotificationDelivery::PENDING, NotificationDelivery::QUEUED, NotificationDelivery::RETRY_SCHEDULED])
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->where('scheduled_for', '<=', $now->subMinutes(2))
                ->orWhere('next_attempt_at', '<=', $now->subMinutes(2)))
            ->where(fn ($q) => $q->whereNull('queued_at')->orWhere('queued_at', '<=', $now->subMinutes(5)))
            ->orderBy('id')->limit(500)->get();
        foreach ($due as $delivery) {
            $delivery->forceFill(['status' => $delivery->status === NotificationDelivery::PENDING ? NotificationDelivery::QUEUED : $delivery->status, 'queued_at' => $now])->save();
            SendNotification::dispatch($delivery->id);
            $redispatched++;
        }

        $unknown = NotificationDelivery::query()->where('status', NotificationDelivery::SENDING)
            ->where('last_attempt_at', '<=', $now->subMinutes(10))
            ->update([
                'status' => NotificationDelivery::DELIVERY_UNKNOWN,
                'error' => 'send was interrupted (worker restart); delivery state unknown',
            ]);

        return [$redispatched, $unknown];
    }
}

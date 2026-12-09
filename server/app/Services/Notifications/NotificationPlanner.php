<?php

namespace App\Services\Notifications;

use App\Jobs\SendNotification;
use App\Models\Event;
use App\Models\MaintenanceWindow;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Turns events into scheduled deliveries according to the rules (brief section 23):
 * minimum duration, maintenance windows, deduplication, recovery, historical suppression.
 * Repetition, escalation and offline summaries are handled by {@see tick()}.
 */
class NotificationPlanner
{
    public function __construct(private readonly ConditionChecker $conditions) {}

    public function plan(Event $event): int
    {
        $planned = 0;
        $rules = NotificationRule::query()->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $event->customer_id))
            ->with('channels')->get();

        foreach ($rules as $rule) {
            if (! $rule->matches($event)) {
                continue;
            }
            foreach ($rule->channels as $channel) {
                if (! $channel->is_enabled) {
                    continue;
                }
                $isRecovery = array_key_exists($event->type, Event::RECOVERIES);
                $kind = $isRecovery ? 'recovery' : 'initial';
                $suppression = $this->suppression($rule, $event, $isRecovery, $channel->id);
                $scheduled = CarbonImmutable::now();
                if ($suppression === null && ! $isRecovery && $this->conditions->isStateful($event) && $rule->min_duration_seconds > 0) {
                    $scheduled = CarbonImmutable::parse($event->occurred_at)->addSeconds($rule->min_duration_seconds)->max(CarbonImmutable::now());
                }

                $delivery = NotificationDelivery::query()->firstOrCreate(
                    ['dedup_key' => "r{$rule->id}:c{$channel->id}:e{$event->id}:{$kind}"],
                    [
                        'notification_rule_id' => $rule->id,
                        'notification_channel_id' => $channel->id,
                        'event_id' => $event->id,
                        'kind' => $kind,
                        'status' => $suppression ? 'suppressed' : 'pending',
                        'suppression_reason' => $suppression,
                        'scheduled_for' => $scheduled,
                    ],
                );
                if ($delivery->wasRecentlyCreated && $suppression === null) {
                    SendNotification::dispatch($delivery->id)->delay($scheduled)->afterCommit();
                    $planned++;
                }
            }
        }
        $event->forceFill(['notified_at' => now()])->save();

        return $planned;
    }

    private function suppression(NotificationRule $rule, Event $event, bool $isRecovery, int $channelId): ?string
    {
        if ($event->is_historical && ! $rule->include_historical) {
            return 'historical';
        }
        if ($this->inMaintenance($event)) {
            return 'maintenance';
        }
        if ($event->customer && ! $event->customer->notifications_enabled) {
            return 'customer_disabled';
        }
        if ($isRecovery) {
            if (! $rule->notify_recovery) {
                return 'recovery_disabled';
            }
            // Only recover what was notified: a sent problem notification for the same subject.
            $problemTypes = Event::RECOVERIES[$event->type];
            $notified = NotificationDelivery::query()->where('notification_rule_id', $rule->id)
                ->where('notification_channel_id', $channelId)->where('status', 'sent')->where('kind', 'initial')
                ->whereHas('event', fn ($q) => $q->whereIn('type', $problemTypes)
                    ->where('occurred_at', '<=', $event->occurred_at)
                    ->when($event->gateway_id, fn ($q) => $q->where('gateway_id', $event->gateway_id))
                    ->when($event->firewall_id, fn ($q) => $q->where('firewall_id', $event->firewall_id))
                    ->when($event->collector_id, fn ($q) => $q->where('collector_id', $event->collector_id)))
                ->where('sent_at', '>=', now()->subDays(30))->exists();
            if (! $notified) {
                return 'no_problem_notified';
            }
        }

        return null;
    }

    public function inMaintenance(Event $event): bool
    {
        return MaintenanceWindow::query()->where('customer_id', $event->customer_id)
            ->where('suppress_notifications', true)
            ->where('starts_at', '<=', $event->occurred_at)->where('ends_at', '>=', $event->occurred_at)
            ->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $event->site_id))
            ->where(fn ($q) => $q->whereNull('firewall_id')->orWhere('firewall_id', $event->firewall_id))
            ->where(fn ($q) => $q->whereNull('gateway_id')->orWhere('gateway_id', $event->gateway_id))
            ->exists();
    }

    /**
     * Periodic: repetitions, escalations and offline summaries.
     *
     * @return array<string,int>
     */
    public function tick(): array
    {
        $stats = ['repeats' => 0, 'escalations' => 0, 'summaries' => 0];
        $initials = NotificationDelivery::query()->where('kind', 'initial')->where('status', 'sent')
            ->where('sent_at', '>=', now()->subDays(7))->with(['rule', 'event'])->get();

        foreach ($initials as $initial) {
            $rule = $initial->rule;
            $event = $initial->event;
            if ($rule === null || $event === null || ! $rule->is_enabled || ! $this->conditions->isStateful($event)) {
                continue;
            }
            if (! $this->conditions->isActive($event)) {
                continue;
            }
            if ($rule->repeat_interval_seconds > 0) {
                $count = NotificationDelivery::query()->where('event_id', $event->id)->where('notification_rule_id', $rule->id)
                    ->where('notification_channel_id', $initial->notification_channel_id)->where('kind', 'repeat')->count();
                $next = CarbonImmutable::parse($initial->sent_at)->addSeconds($rule->repeat_interval_seconds * ($count + 1));
                if ($next->isPast() && $this->create($initial, 'repeat', $count + 1, $initial->notification_channel_id)) {
                    $stats['repeats']++;
                }
            }
            if ($rule->escalation_after_seconds && $rule->escalation_channel_id
                && CarbonImmutable::parse($event->occurred_at)->addSeconds($rule->escalation_after_seconds)->isPast()
                && $this->create($initial, 'escalation', 1, $rule->escalation_channel_id)) {
                $stats['escalations']++;
            }
        }

        $stats['summaries'] = $this->offlineSummaries();

        return $stats;
    }

    private function create(NotificationDelivery $initial, string $kind, int $n, int $channelId): bool
    {
        $delivery = NotificationDelivery::query()->firstOrCreate(
            ['dedup_key' => "r{$initial->notification_rule_id}:c{$channelId}:e{$initial->event_id}:{$kind}:{$n}"],
            [
                'notification_rule_id' => $initial->notification_rule_id,
                'notification_channel_id' => $channelId,
                'event_id' => $initial->event_id,
                'kind' => $kind,
                'status' => 'pending',
                'scheduled_for' => now(),
            ],
        );
        if ($delivery->wasRecentlyCreated) {
            SendNotification::dispatch($delivery->id);

            return true;
        }

        return false;
    }

    /**
     * One summary per rule and firewall for events that arrived late (collector backlog),
     * instead of an alarm flood.
     */
    private function offlineSummaries(): int
    {
        $count = 0;
        $groups = Event::query()->where('is_historical', true)->where('received_at', '>=', now()->subHour())
            ->where('received_at', '<', now()->subMinutes(5))->whereNotNull('firewall_id')
            ->select('customer_id', 'firewall_id', DB::raw('COUNT(*) as total'), DB::raw('MIN(occurred_at) as first_at'), DB::raw('MAX(occurred_at) as last_at'))
            ->groupBy('customer_id', 'firewall_id')->get();

        foreach ($groups as $group) {
            $rules = NotificationRule::query()->where('is_enabled', true)->where('send_offline_summary', true)
                ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $group->customer_id))
                ->where(fn ($q) => $q->whereNull('firewall_id')->orWhere('firewall_id', $group->firewall_id))
                ->with('channels')->get();
            $hour = now()->format('YmdH');
            foreach ($rules as $rule) {
                foreach ($rule->channels->where('is_enabled', true) as $channel) {
                    $delivery = NotificationDelivery::query()->firstOrCreate(
                        ['dedup_key' => "r{$rule->id}:c{$channel->id}:fw{$group->firewall_id}:summary:{$hour}"],
                        [
                            'notification_rule_id' => $rule->id,
                            'notification_channel_id' => $channel->id,
                            'kind' => 'summary',
                            'status' => 'pending',
                            'scheduled_for' => now(),
                            'payload' => [
                                'firewall_id' => (int) $group->firewall_id,
                                'events' => (int) $group->getAttribute('total'),
                                'first_at' => (string) $group->getAttribute('first_at'),
                                'last_at' => (string) $group->getAttribute('last_at'),
                            ],
                        ],
                    );
                    if ($delivery->wasRecentlyCreated) {
                        SendNotification::dispatch($delivery->id);
                        $count++;
                    }
                }
            }
        }

        return $count;
    }
}

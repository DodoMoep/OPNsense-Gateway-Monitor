<?php

namespace App\Services\Notifications;

use App\Jobs\SendNotification;
use App\Models\Event;
use App\Models\NotificationDelivery;
use App\Models\NotificationIncident;
use App\Models\NotificationRecipientAssignment;
use App\Models\NotificationRule;
use App\Models\TransportProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Plans deliveries per incident and rule (ADR-0009): initial message after correlation window
 * and minimum duration, updates, repetitions, escalation steps and the all-clear.
 * Idempotent: every message has a deterministic dedup key.
 */
class IncidentNotifier
{
    /** Events that justify an update message after the initial one. */
    private const UPDATE_TYPES = [
        Event::GATEWAY_DOWN, Event::GATEWAY_PACKET_LOSS, Event::GATEWAY_HIGH_LATENCY, Event::GATEWAY_DEGRADED,
        Event::FAILOVER, Event::DEFAULT_ROUTE_CHANGED, Event::ALL_GATEWAYS_DOWN, Event::FIREWALL_UNREACHABLE,
        Event::FIREWALL_API_ERROR, Event::COLLECTOR_OFFLINE, Event::COLLECTOR_BUFFER,
    ];

    public function __construct(
        private readonly ConditionChecker $conditions,
        private readonly IncidentCorrelator $correlator,
        private readonly RecipientResolver $recipients,
        private readonly MaintenanceChecker $maintenance,
    ) {}

    public function plan(NotificationIncident $incident): int
    {
        if ($incident->kind === NotificationIncident::KIND_INCIDENT) {
            $this->correlator->refresh($incident);
        }
        $incident->refresh();
        $events = $incident->events()->get();
        if ($events->isEmpty()) {
            return 0;
        }

        $rules = NotificationRule::query()->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $incident->customer_id))
            ->with(['webhooks', 'transportProfile'])->get()
            ->sortBy([fn ($a, $b) => $b->specificity() <=> $a->specificity(), fn ($a, $b) => $a->id <=> $b->id])->values();

        $planned = 0;
        foreach ($rules as $rule) {
            $matched = $events->filter(fn (Event $e) => $rule->matches($e))->values();
            if ($matched->isEmpty()) {
                continue;
            }
            $planned += match ($incident->kind) {
                NotificationIncident::KIND_OFFLINE_REVIEW => $rule->send_offline_summary
                    ? $this->create($incident, $rule, 'summary', 0, CarbonImmutable::now('UTC'), $matched) : 0,
                NotificationIncident::KIND_NOTICE, NotificationIncident::KIND_SYSTEM => $incident->is_historical && ! $rule->include_historical
                    ? 0 : $this->notice($incident, $rule, $matched),
                default => $incident->is_historical && ! $rule->include_historical ? 0 : $this->incident($incident, $rule, $matched),
            };
        }
        Event::query()->whereIn('id', $events->pluck('id'))->whereNull('notified_at')->update(['notified_at' => now()]);

        return $planned;
    }

    /**
     * @param  Collection<int, Event>  $matched
     */
    private function notice(NotificationIncident $incident, NotificationRule $rule, Collection $matched): int
    {
        return $this->create($incident, $rule, 'notice', 0, CarbonImmutable::now('UTC'), $matched);
    }

    /**
     * @param  Collection<int, Event>  $matched
     */
    private function incident(NotificationIncident $incident, NotificationRule $rule, Collection $matched): int
    {
        $problems = $matched->filter(fn (Event $e) => $this->conditions->isStateful($e))->values();
        if ($problems->isEmpty()) {
            return 0; // only recoveries/info of this rule's scope
        }
        $first = $problems->first();
        $now = CarbonImmutable::now('UTC');
        $planned = 0;

        $initial = $this->ruleDelivery($incident, $rule, 'initial');
        if ($initial === null) {
            $critical = $problems->contains(fn (Event $e) => $e->severity === 'critical');
            $delay = $critical && $rule->immediate_critical
                ? (int) $rule->min_duration_seconds
                : max((int) $rule->min_duration_seconds, $rule->correlationWindow());
            $due = CarbonImmutable::parse($first->occurred_at)->addSeconds($delay)->max($now);
            if ($incident->isOpen()) {
                $planned += $this->create($incident, $rule, 'initial', 0, $due, $problems);
            }

            return $planned;
        }
        if ($initial->status === NotificationDelivery::SUPPRESSED && $incident->isOpen()
            && in_array($initial->suppression_reason, ['maintenance', 'outside_time_window'], true)) {
            // Maintenance/time window over while the problem persists: send the initial message now.
            $gatewayIds = $problems->pluck('gateway_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            if ($this->suppression($incident, $rule, 'initial_late', $gatewayIds) === null) {
                $planned += $this->create($incident, $rule, 'initial', 2, $now, $problems);
            }

            return $planned;
        }
        $initialSent = $initial->status === NotificationDelivery::ACCEPTED && $initial->sent_at !== null;

        if ($incident->isOpen() && $initialSent) {
            // Updates for events that arrived after the last message. At most one update is pending
            // per rule; it is rendered at send time and therefore contains all events up to then.
            $updates = NotificationDelivery::query()->where('notification_incident_id', $incident->id)
                ->where('notification_rule_id', $rule->id)->where('kind', 'update')->orderByDesc('id')->get();
            $pending = $updates->contains(fn (NotificationDelivery $d) => $d->isOpen() || $d->status === NotificationDelivery::SENDING);
            if (! $pending) {
                $cutoff = $updates->first()->sent_at ?? $initial->sent_at;
                $new = $matched->filter(fn (Event $e) => in_array($e->type, self::UPDATE_TYPES, true)
                    && $e->received_at !== null && $e->received_at->gt($cutoff))->values();
                if ($new->isNotEmpty()) {
                    $due = CarbonImmutable::parse($new->max('received_at'))->addSeconds($rule->correlationWindow())->max($now);
                    $n = (int) $updates->pluck('payload')->map(fn ($p) => (int) ($p['n'] ?? 0))->max() + 1;
                    $planned += $this->create($incident, $rule, 'update', $n, $due, $matched);
                }
            }

            if ((int) $rule->repeat_interval_seconds > 0) {
                $n = intdiv((int) $initial->sent_at->diffInSeconds($now, true), (int) $rule->repeat_interval_seconds);
                if ($n >= 1) {
                    $planned += $this->create($incident, $rule, 'repeat', $n, $now, $matched);
                }
            }

            foreach ($rule->escalationSteps() as $index => $step) {
                if (CarbonImmutable::parse($first->occurred_at)->addSeconds($step['after_seconds'])->lte($now)) {
                    $planned += $this->create($incident, $rule, 'escalation', $index + 1, $now, $matched, $step['webhook_profile_ids']);
                }
            }
        }

        if (! $incident->isOpen() && $rule->notify_recovery
            && in_array($initial->status, [NotificationDelivery::ACCEPTED, NotificationDelivery::DELIVERY_UNKNOWN], true)) {
            $planned += $this->create($incident, $rule, 'recovery', 0, $now, $matched);
        }

        return $planned;
    }

    private function ruleDelivery(NotificationIncident $incident, NotificationRule $rule, string $kind): ?NotificationDelivery
    {
        return NotificationDelivery::query()->where('notification_incident_id', $incident->id)
            ->where('notification_rule_id', $rule->id)->where('kind', $kind)
            ->whereNotIn('status', [NotificationDelivery::SUPPRESSED])
            ->orderBy('id')->first()
            ?? NotificationDelivery::query()->where('notification_incident_id', $incident->id)
                ->where('notification_rule_id', $rule->id)->where('kind', $kind)->orderBy('id')->first();
    }

    /**
     * Creates the mail deliveries (per language) and webhook deliveries of one message.
     *
     * @param  Collection<int, Event>  $matched
     * @param  list<int>|null  $webhookIds  escalation step webhooks (null = rule webhooks)
     */
    private function create(NotificationIncident $incident, NotificationRule $rule, string $kind, int $n, CarbonImmutable $due, Collection $matched, ?array $webhookIds = null): int
    {
        $suffix = $n > 0 ? ':'.$n : '';
        $step = $kind === 'escalation' ? $n : 0;
        $gatewayIds = $matched->pluck('gateway_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $reason = $this->suppression($incident, $rule, $kind, $gatewayIds);
        $base = [
            'notification_rule_id' => $rule->id,
            'notification_incident_id' => $incident->id,
            'event_id' => $matched->first()?->id,
            'customer_id' => $incident->customer_id,
            'site_id' => $incident->site_id,
            'firewall_id' => $incident->firewall_id,
            'kind' => $kind,
            'scheduled_for' => $due,
            'payload' => ['n' => $n],
        ];
        $created = 0;

        // E-mail.
        $lists = $this->recipients->resolve(NotificationRecipientAssignment::RULE, $rule->id, $step, $incident->customer_id, $incident->site_id, $rule->locale);
        if ($lists !== []) {
            $profile = $rule->transportProfile && $rule->transportProfile->is_enabled ? $rule->transportProfile : TransportProfile::defaultFor($incident->customer_id);
            $covered = $this->coveredAddresses($incident, $kind, $suffix, $rule->id);
            foreach ($lists as $locale => $list) {
                $remaining = [
                    'to' => array_values(array_diff($list['to'], $covered)),
                    'cc' => array_values(array_diff($list['cc'], $covered)),
                    'bcc' => array_values(array_diff($list['bcc'], $covered)),
                ];
                $removed = array_values(array_intersect(array_merge($list['to'], $list['cc'], $list['bcc']), $covered));
                $empty = $remaining['to'] === [] && $remaining['cc'] === [] && $remaining['bcc'] === [];
                $deliveryReason = $reason ?? match (true) {
                    $profile === null => 'no_transport_profile',
                    $empty => 'covered_by_more_specific_rule',
                    default => null,
                };
                $delivery = NotificationDelivery::query()->firstOrCreate(
                    ['dedup_key' => mb_substr("i{$incident->id}:r{$rule->id}:{$kind}{$suffix}:{$locale}", 0, 191)],
                    $base + [
                        'transport_profile_id' => $profile?->id,
                        'method' => $profile?->method,
                        'locale' => $locale,
                        'recipients' => $empty ? $list : $remaining,
                        'status' => $deliveryReason ? NotificationDelivery::SUPPRESSED : NotificationDelivery::PENDING,
                        'suppression_reason' => $deliveryReason,
                        'resolution' => [
                            'rule_scope' => $rule->scopeLabel(),
                            'specificity' => $rule->specificity(),
                            'removed_addresses' => $removed,
                            'timezone' => $list['timezone'],
                        ],
                    ],
                );
                $created += $this->dispatch($delivery);
            }
        }

        // Webhooks (one per profile and message, even if several rules use it).
        $profiles = $webhookIds !== null
            ? TransportProfile::query()->whereIn('id', $webhookIds)->get()
            : ($kind === 'escalation' ? collect() : $rule->webhooks);
        foreach ($profiles as $profile) {
            if (! $profile->is_enabled || $profile->method !== TransportProfile::WEBHOOK
                || ($profile->customer_id !== null && (int) $profile->customer_id !== (int) $incident->customer_id)) {
                continue;
            }
            $delivery = NotificationDelivery::query()->firstOrCreate(
                ['dedup_key' => mb_substr("i{$incident->id}:w{$profile->id}:{$kind}{$suffix}", 0, 191)],
                $base + [
                    'transport_profile_id' => $profile->id,
                    'method' => TransportProfile::WEBHOOK,
                    'locale' => $rule->locale ?: (string) config('app.locale', 'de'),
                    'status' => $reason ? NotificationDelivery::SUPPRESSED : NotificationDelivery::PENDING,
                    'suppression_reason' => $reason,
                    'resolution' => ['rule_scope' => $rule->scopeLabel(), 'specificity' => $rule->specificity()],
                ],
            );
            $created += $this->dispatch($delivery);
        }

        return $created;
    }

    /**
     * Addresses that already receive this message of the incident through another rule.
     *
     * @return list<string>
     */
    private function coveredAddresses(NotificationIncident $incident, string $kind, string $suffix, int $ruleId): array
    {
        $covered = [];
        $others = NotificationDelivery::query()->where('notification_incident_id', $incident->id)
            ->where('kind', $kind)->where('notification_rule_id', '!=', $ruleId)
            ->where('status', '!=', NotificationDelivery::SUPPRESSED)
            ->where('dedup_key', 'like', '%:'.$kind.$suffix.':%')
            ->whereNotNull('recipients')->get(['recipients']);
        foreach ($others as $other) {
            $covered = array_merge($covered, $other->allAddresses());
        }

        return array_values(array_unique($covered));
    }

    /**
     * @param  list<int>  $gatewayIds
     */
    private function suppression(NotificationIncident $incident, NotificationRule $rule, string $kind, array $gatewayIds): ?string
    {
        if ($incident->customer_id !== null && $incident->customer && ! $incident->customer->notifications_enabled) {
            return 'customer_disabled';
        }
        if ($kind === 'recovery' || $kind === 'summary') {
            return null; // the all-clear follows a sent message; reviews summarize the past
        }
        $now = CarbonImmutable::now('UTC');
        $at = in_array($kind, ['initial', 'notice'], true) ? CarbonImmutable::parse($incident->opened_at) : $now;
        if ($rule->respect_maintenance && $this->maintenance->active($incident->customer_id, $incident->site_id, $incident->firewall_id, $gatewayIds, $at)) {
            return 'maintenance';
        }
        if (! $rule->withinTimeWindow($now)) {
            return 'outside_time_window';
        }

        return null;
    }

    private function dispatch(NotificationDelivery $delivery): int
    {
        if (! $delivery->wasRecentlyCreated || $delivery->status !== NotificationDelivery::PENDING) {
            return 0;
        }
        $delivery->forceFill(['status' => NotificationDelivery::QUEUED, 'queued_at' => now()])->save();
        SendNotification::dispatch($delivery->id)->delay($delivery->scheduled_for)->afterCommit();

        return 1;
    }
}

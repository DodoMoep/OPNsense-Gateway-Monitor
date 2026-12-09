<?php

namespace App\Models;

use App\Models\Concerns\CustomerOwned;
use App\Services\Notifications\NotificationSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Notification rule. Scope: global (no customer), customer, site, firewall, gateway,
 * gateway group or collector. Rules are evaluated per incident; see ADR-0009 for the
 * resolution of global vs. specific rules.
 */
class NotificationRule extends Model
{
    use CustomerOwned;

    protected $guarded = ['id'];

    protected $casts = [
        'event_types' => 'array',
        'time_windows' => 'array',
        'escalation_steps' => 'array',
        'notify_recovery' => 'boolean',
        'include_historical' => 'boolean',
        'send_offline_summary' => 'boolean',
        'is_enabled' => 'boolean',
        'correlation_enabled' => 'boolean',
        'immediate_critical' => 'boolean',
        'respect_maintenance' => 'boolean',
        'min_duration_seconds' => 'integer',
        'repeat_interval_seconds' => 'integer',
        'correlation_window_seconds' => 'integer',
    ];

    /** @var array<int, bool> gateway id => member of the rule's gateway group */
    private array $groupMembership = [];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Firewall, $this> */
    public function firewall(): BelongsTo
    {
        return $this->belongsTo(Firewall::class);
    }

    /** @return BelongsTo<Gateway, $this> */
    public function gateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class);
    }

    /** @return BelongsTo<GatewayGroup, $this> */
    public function gatewayGroup(): BelongsTo
    {
        return $this->belongsTo(GatewayGroup::class);
    }

    /** @return BelongsTo<Collector, $this> */
    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class);
    }

    /** @return BelongsTo<TransportProfile, $this> */
    public function transportProfile(): BelongsTo
    {
        return $this->belongsTo(TransportProfile::class);
    }

    /** @return BelongsToMany<TransportProfile, $this> */
    public function webhooks(): BelongsToMany
    {
        return $this->belongsToMany(TransportProfile::class, 'notification_rule_webhooks', 'notification_rule_id', 'transport_profile_id');
    }

    /** @return HasMany<NotificationRecipientAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(NotificationRecipientAssignment::class, 'assignable_id')
            ->where('assignable_type', NotificationRecipientAssignment::RULE);
    }

    public function scopeLabel(): string
    {
        return match (true) {
            $this->gateway_id !== null => 'gateway',
            $this->gateway_group_id !== null => 'gateway_group',
            $this->firewall_id !== null => 'firewall',
            $this->collector_id !== null => 'collector',
            $this->site_id !== null => 'site',
            $this->customer_id !== null => 'customer',
            default => 'global',
        };
    }

    /**
     * Higher = more specific. Used to resolve overlapping global and specific rules.
     */
    public function specificity(): int
    {
        return [
            'gateway' => 70, 'gateway_group' => 60, 'firewall' => 50, 'collector' => 50,
            'site' => 30, 'customer' => 20, 'global' => 10,
        ][$this->scopeLabel()];
    }

    public function correlationWindow(): int
    {
        if (! $this->correlation_enabled) {
            return 0;
        }

        return $this->correlation_window_seconds ?? NotificationSettings::int('correlation_window_seconds', 30);
    }

    public function matches(Event $event): bool
    {
        if (! $this->is_enabled) {
            return false;
        }
        $types = $this->event_types ?? [];
        if ($types !== [] && ! in_array($event->type, $types, true)) {
            // Recoveries follow their problem type.
            $problems = Event::RECOVERIES[$event->type] ?? [];
            if (array_intersect($problems, $types) === []) {
                return false;
            }
        }
        foreach (['customer_id', 'site_id', 'firewall_id', 'gateway_id', 'collector_id'] as $column) {
            if ($this->{$column} !== null && (int) $this->{$column} !== (int) $event->{$column}) {
                return false;
            }
        }
        if ($this->gateway_group_id !== null && ! $this->gatewayInGroup($event)) {
            return false;
        }

        return Event::severityRank($event->severity) >= Event::severityRank($this->min_severity)
            || array_key_exists($event->type, Event::RECOVERIES);
    }

    private function gatewayInGroup(Event $event): bool
    {
        $group = GatewayGroup::query()->find($this->gateway_group_id);
        if ($group === null || (int) $group->firewall_id !== (int) $event->firewall_id) {
            return false;
        }
        if ($event->gateway_id === null) {
            // Firewall-wide events (failover, default route) concern every group of the firewall.
            return true;
        }

        return $this->groupMembership[$event->gateway_id] ??= GatewayGroupMember::query()
            ->where('gateway_group_id', $this->gateway_group_id)->where('gateway_id', $event->gateway_id)->exists();
    }

    /**
     * Time windows: {"timezone": "Europe/Berlin", "windows": [{"days": [1,2,3,4,5], "from": "07:00", "to": "19:00"}]}
     * (ISO days, 1 = Monday). No windows = always.
     */
    public function withinTimeWindow(CarbonInterface $at): bool
    {
        $config = $this->time_windows ?? [];
        $windows = $config['windows'] ?? [];
        if ($windows === []) {
            return true;
        }
        $local = CarbonImmutable::instance($at)->setTimezone($config['timezone'] ?? (string) config('app.display_timezone'));
        $minutes = $local->hour * 60 + $local->minute;
        foreach ($windows as $window) {
            $days = array_map('intval', (array) ($window['days'] ?? [1, 2, 3, 4, 5, 6, 7]));
            $from = self::minutesOf((string) ($window['from'] ?? '00:00'));
            $to = self::minutesOf((string) ($window['to'] ?? '24:00'));
            if (! in_array($local->dayOfWeekIso, $days, true)) {
                continue;
            }
            if ($from <= $to ? ($minutes >= $from && $minutes < $to) : ($minutes >= $from || $minutes < $to)) {
                return true;
            }
        }

        return false;
    }

    private static function minutesOf(string $time): int
    {
        $parts = explode(':', $time);

        return (int) $parts[0] * 60 + (int) ($parts[1] ?? 0);
    }

    /**
     * @return list<array{after_seconds: int, webhook_profile_ids: list<int>}>
     */
    public function escalationSteps(): array
    {
        $steps = [];
        foreach (array_values($this->escalation_steps ?? []) as $step) {
            if (! is_array($step) || (int) ($step['after_seconds'] ?? 0) <= 0) {
                continue;
            }
            $steps[] = [
                'after_seconds' => (int) $step['after_seconds'],
                'webhook_profile_ids' => array_values(array_map('intval', (array) ($step['webhook_profile_ids'] ?? []))),
            ];
        }

        return $steps;
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use App\Models\User as UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class NotificationRule extends Model
{
    use TenantScoped;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'event_types' => 'array',
            'notify_recovery' => 'boolean',
            'include_historical' => 'boolean',
            'send_offline_summary' => 'boolean',
            'is_enabled' => 'boolean',
        ];
    }

    public static function tenantColumns(): array
    {
        return ['customer' => 'customer_id'];
    }

    public function scopeVisibleTo(Builder $query, ?UserModel $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        $scope = $user->tenantScope();

        return $scope->unrestricted ? $query : $query->whereIn('customer_id', $scope->customerIds ?: [0]);
    }

    /** @return BelongsToMany<NotificationChannel, $this> */
    public function channels(): BelongsToMany
    {
        return $this->belongsToMany(NotificationChannel::class, 'notification_channel_rule');
    }

    /** @return BelongsTo<NotificationChannel, $this> */
    public function escalationChannel(): BelongsTo
    {
        return $this->belongsTo(NotificationChannel::class, 'escalation_channel_id');
    }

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

    public function matches(Event $event): bool
    {
        if (! $this->is_enabled) {
            return false;
        }
        $types = $this->event_types ?? [];
        if ($types !== [] && ! in_array($event->type, $types, true)) {
            return false;
        }
        foreach (['customer_id', 'site_id', 'firewall_id', 'gateway_id'] as $column) {
            if ($this->{$column} !== null && (int) $this->{$column} !== (int) $event->{$column}) {
                return false;
            }
        }

        return Event::severityRank($event->severity) >= Event::severityRank($this->min_severity)
            || array_key_exists($event->type, Event::RECOVERIES);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Correlated disturbance: groups related events (same customer/firewall or collector, failover
 * episode) into one notification thread. The single events stay in the event history.
 */
class NotificationIncident extends Model
{
    use TenantScoped;

    public const KIND_INCIDENT = 'incident';

    public const KIND_NOTICE = 'notice';

    public const KIND_OFFLINE_REVIEW = 'offline_review';

    public const KIND_SYSTEM = 'system';

    protected $guarded = ['id'];

    protected $casts = [
        'opened_at' => 'datetime',
        'last_event_at' => 'datetime',
        'resolved_at' => 'datetime',
        'is_historical' => 'boolean',
        'details' => 'array',
    ];

    public static function tenantColumns(): array
    {
        return ['customer' => 'customer_id', 'site' => 'site_id'];
    }

    /**
     * System incidents (no customer) are only visible to unrestricted users.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        $scope = $user->tenantScope();
        if ($scope->unrestricted) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($scope) {
            $q->whereIn('notification_incidents.customer_id', $scope->customerIds ?: [0]);
            if ($scope->siteIds !== []) {
                $q->orWhereIn('notification_incidents.site_id', $scope->siteIds);
            }
        });
    }

    /** @return BelongsToMany<Event, $this> */
    public function events(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'notification_incident_events')->orderBy('occurred_at')->orderBy('events.id');
    }

    /** @return HasMany<NotificationDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(NotificationDelivery::class);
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

    /** @return BelongsTo<Collector, $this> */
    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class);
    }

    /** @return BelongsTo<FailoverEpisode, $this> */
    public function failoverEpisode(): BelongsTo
    {
        return $this->belongsTo(FailoverEpisode::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}

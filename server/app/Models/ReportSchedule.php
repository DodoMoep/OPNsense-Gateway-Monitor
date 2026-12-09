<?php

namespace App\Models;

use App\Models\Concerns\CustomerOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Scheduled monitoring report (daily ... yearly) for a customer, site, firewall or gateway.
 */
class ReportSchedule extends Model
{
    use CustomerOwned;

    public const INTERVALS = ['daily', 'weekly', 'monthly', 'quarterly', 'yearly'];

    public const FORMATS = ['html', 'pdf', 'csv'];

    public const METRICS = [
        'inventory', 'availability', 'outages', 'latency', 'failover', 'replacement_routes',
        'reachability', 'coverage', 'gaps', 'warnings', 'timeline',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'formats' => 'array',
        'metrics' => 'array',
        'is_enabled' => 'boolean',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
    ];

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

    /** @return BelongsTo<TransportProfile, $this> */
    public function transportProfile(): BelongsTo
    {
        return $this->belongsTo(TransportProfile::class);
    }

    /** @return HasMany<ReportRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(ReportRun::class)->orderByDesc('period_start');
    }

    /** @return HasMany<NotificationRecipientAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(NotificationRecipientAssignment::class, 'assignable_id')
            ->where('assignable_type', NotificationRecipientAssignment::REPORT);
    }

    /**
     * @return list<string>
     */
    public function enabledMetrics(): array
    {
        $metrics = $this->metrics ?: self::METRICS;

        return array_values(array_intersect(self::METRICS, $metrics));
    }
}

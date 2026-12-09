<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Database\Factories\CollectorFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $uuid
 * @property string $status
 * @property string $connectivity
 * @property int $config_version
 */
class Collector extends Model
{
    /** @use HasFactory<CollectorFactory> */
    use HasFactory, TenantScoped;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'health_details' => 'array',
            'rotation_requested' => 'boolean',
            'oldest_pending_at' => 'datetime',
            'registered_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'last_config_fetch_at' => 'datetime',
        ];
    }

    public static function tenantColumns(): array
    {
        return ['customer' => 'customer_id', 'site' => 'site_id'];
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

    /** @return HasMany<Firewall, $this> */
    public function firewalls(): HasMany
    {
        return $this->hasMany(Firewall::class);
    }

    /** @return HasMany<CollectorCredential, $this> */
    public function credentials(): HasMany
    {
        return $this->hasMany(CollectorCredential::class);
    }

    /** @return HasMany<CollectorConfiguration, $this> */
    public function configurations(): HasMany
    {
        return $this->hasMany(CollectorConfiguration::class);
    }

    /** @return HasMany<CollectorHeartbeat, $this> */
    public function heartbeats(): HasMany
    {
        return $this->hasMany(CollectorHeartbeat::class);
    }

    /** @return HasMany<CollectorBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(CollectorBatch::class);
    }

    /** @return HasMany<CollectorAvailability, $this> */
    public function availability(): HasMany
    {
        return $this->hasMany(CollectorAvailability::class);
    }

    public function isUsable(): bool
    {
        return $this->status === 'active';
    }
}

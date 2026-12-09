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

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function firewalls(): HasMany
    {
        return $this->hasMany(Firewall::class);
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(CollectorCredential::class);
    }

    public function configurations(): HasMany
    {
        return $this->hasMany(CollectorConfiguration::class);
    }

    public function heartbeats(): HasMany
    {
        return $this->hasMany(CollectorHeartbeat::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(CollectorBatch::class);
    }

    public function availability(): HasMany
    {
        return $this->hasMany(CollectorAvailability::class);
    }

    public function isUsable(): bool
    {
        return $this->status === 'active';
    }
}

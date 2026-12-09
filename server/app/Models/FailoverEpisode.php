<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FailoverEpisode extends Model
{
    use TenantScoped;

    protected $table = 'failover_episodes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'path' => 'array',
        ];
    }

    public static function tenantColumns(): array
    {
        return ['firewall' => 'firewall_id'];
    }

    /** @return BelongsTo<Firewall, $this> */
    public function firewall(): BelongsTo
    {
        return $this->belongsTo(Firewall::class);
    }

    /** @return BelongsTo<Gateway, $this> */
    public function originGateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class, 'origin_gateway_id');
    }

    /** @return HasMany<FailoverEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(FailoverEvent::class);
    }

    /** @return HasMany<RouteChange, $this> */
    public function routeChanges(): HasMany
    {
        return $this->hasMany(RouteChange::class);
    }
}

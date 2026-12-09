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

    public function firewall(): BelongsTo
    {
        return $this->belongsTo(Firewall::class);
    }

    public function originGateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class, 'origin_gateway_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(FailoverEvent::class);
    }

    public function routeChanges(): HasMany
    {
        return $this->hasMany(RouteChange::class);
    }
}

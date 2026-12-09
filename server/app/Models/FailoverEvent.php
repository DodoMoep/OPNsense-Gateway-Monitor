<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FailoverEvent extends Model
{
    use TenantScoped;

    protected $table = 'failover_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'related_outage_ids' => 'array',
        ];
    }

    public static function tenantColumns(): array
    {
        return ['firewall' => 'firewall_id'];
    }

    /** @return BelongsTo<FailoverEpisode, $this> */
    public function episode(): BelongsTo
    {
        return $this->belongsTo(FailoverEpisode::class, 'failover_episode_id');
    }

    /** @return BelongsTo<Firewall, $this> */
    public function firewall(): BelongsTo
    {
        return $this->belongsTo(Firewall::class);
    }

    /** @return BelongsTo<Gateway, $this> */
    public function fromGateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class, 'from_gateway_id');
    }

    /** @return BelongsTo<Gateway, $this> */
    public function toGateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class, 'to_gateway_id');
    }

    /** @return BelongsTo<RouteChange, $this> */
    public function routeChange(): BelongsTo
    {
        return $this->belongsTo(RouteChange::class);
    }
}

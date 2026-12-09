<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RouteChange extends Model
{
    use TenantScoped;

    protected $table = 'route_changes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
            'down_gateways' => 'array',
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
    public function fromGateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class, 'from_gateway_id');
    }

    /** @return BelongsTo<Gateway, $this> */
    public function toGateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class, 'to_gateway_id');
    }

    /** @return BelongsTo<RawLog, $this> */
    public function rawLog(): BelongsTo
    {
        return $this->belongsTo(RawLog::class);
    }

    /** @return BelongsTo<FailoverEpisode, $this> */
    public function episode(): BelongsTo
    {
        return $this->belongsTo(FailoverEpisode::class, 'failover_episode_id');
    }
}

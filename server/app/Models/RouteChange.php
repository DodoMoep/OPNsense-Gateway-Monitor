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

    public function firewall(): BelongsTo
    {
        return $this->belongsTo(Firewall::class);
    }

    public function fromGateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class, 'from_gateway_id');
    }

    public function toGateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class, 'to_gateway_id');
    }

    public function rawLog(): BelongsTo
    {
        return $this->belongsTo(RawLog::class);
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(FailoverEpisode::class, 'failover_episode_id');
    }
}

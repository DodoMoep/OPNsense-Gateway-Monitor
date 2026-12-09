<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GatewayGroup extends Model
{
    use TenantScoped;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'present_in_config' => 'boolean',
            'derived_active_tier' => 'integer',
            'derived_at' => 'datetime',
            'config_seen_at' => 'datetime',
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

    /** @return HasMany<GatewayGroupMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(GatewayGroupMember::class)->orderBy('tier')->orderBy('gateway_name');
    }

    /** @return HasMany<GatewayGroupConfigurationSnapshot, $this> */
    public function configurationSnapshots(): HasMany
    {
        return $this->hasMany(GatewayGroupConfigurationSnapshot::class);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Database\Factories\GatewayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $firewall_id
 * @property ?string $uuid
 * @property string $name
 * @property string $state
 * @property ?int $priority
 * @property ?string $gateway_ip
 * @property ?string $monitor_ip
 * @property ?string $address_family
 */
class Gateway extends Model
{
    /** @use HasFactory<GatewayFactory> */
    use HasFactory, TenantScoped;

    public const STATES = [
        'online', 'degraded', 'high_latency', 'packet_loss', 'down', 'disabled',
        'monitoring_disabled', 'unknown', 'stale',
    ];

    public const CONNECTION_TYPES = [
        'fiber', 'dsl', 'cable', 'lte', '5g', 'leased_line', 'satellite', 'other',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'thresholds' => 'array',
            'is_upstream' => 'boolean',
            'is_default_candidate' => 'boolean',
            'is_disabled' => 'boolean',
            'is_dynamic' => 'boolean',
            'monitoring_disabled' => 'boolean',
            'force_down' => 'boolean',
            'is_default_route' => 'boolean',
            'present_in_config' => 'boolean',
            'rtt_ms' => 'float',
            'rttd_ms' => 'float',
            'loss_pct' => 'float',
            'priority' => 'integer',
            'last_state_change_at' => 'datetime',
            'last_measured_at' => 'datetime',
            'default_route_since' => 'datetime',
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

    /** @return HasMany<GatewayAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(GatewayAddress::class);
    }

    /** @return HasMany<GatewayMeasurement, $this> */
    public function measurements(): HasMany
    {
        return $this->hasMany(GatewayMeasurement::class);
    }

    /** @return HasMany<GatewayStatusHistory, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(GatewayStatusHistory::class);
    }

    /** @return HasMany<GatewayOutage, $this> */
    public function outages(): HasMany
    {
        return $this->hasMany(GatewayOutage::class);
    }

    /** @return HasMany<GatewayConfigurationSnapshot, $this> */
    public function configurationSnapshots(): HasMany
    {
        return $this->hasMany(GatewayConfigurationSnapshot::class);
    }

    /** @return HasMany<GatewayGroupMember, $this> */
    public function groupMemberships(): HasMany
    {
        return $this->hasMany(GatewayGroupMember::class);
    }

    public function label(): string
    {
        return $this->display_label ?: $this->name;
    }

    public function isUsableFor(string $trigger): bool
    {
        if ($this->is_disabled || ! $this->present_in_config) {
            return false;
        }

        return match ($trigger) {
            'downloss' => ! in_array($this->state, ['down', 'packet_loss'], true),
            'downlatency' => ! in_array($this->state, ['down', 'high_latency'], true),
            'downlosslatency' => ! in_array($this->state, ['down', 'packet_loss', 'high_latency', 'degraded'], true),
            default => $this->state !== 'down',
        } && ! in_array($this->state, ['unknown', 'stale'], true);
    }
}

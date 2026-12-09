<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Event extends Model
{
    use TenantScoped;

    public const GATEWAY_DOWN = 'gateway_down';

    public const GATEWAY_RECOVERED = 'gateway_recovered';

    public const GATEWAY_DEGRADED = 'gateway_degraded';

    public const GATEWAY_HIGH_LATENCY = 'gateway_high_latency';

    public const GATEWAY_PACKET_LOSS = 'gateway_packet_loss';

    public const DEFAULT_ROUTE_CHANGED = 'default_route_changed';

    public const FAILOVER = 'failover';

    public const FAILBACK = 'failback';

    public const ALL_GATEWAYS_DOWN = 'all_monitored_gateways_down';

    public const FIREWALL_UNREACHABLE = 'firewall_unreachable';

    public const FIREWALL_RECOVERED = 'firewall_recovered';

    public const COLLECTOR_OFFLINE = 'collector_offline';

    public const COLLECTOR_ONLINE = 'collector_online';

    public const COLLECTOR_SYNCHRONIZING = 'collector_synchronizing';

    public const CONFIGURATION_CHANGED = 'configuration_changed';

    public const CONFIGURATION_WARNING = 'configuration_warning';

    public const DATA_GAP = 'data_gap';

    public const TYPES = [
        self::GATEWAY_DOWN, self::GATEWAY_RECOVERED, self::GATEWAY_DEGRADED,
        self::GATEWAY_HIGH_LATENCY, self::GATEWAY_PACKET_LOSS, self::DEFAULT_ROUTE_CHANGED,
        self::FAILOVER, self::FAILBACK, self::ALL_GATEWAYS_DOWN, self::FIREWALL_UNREACHABLE,
        self::FIREWALL_RECOVERED, self::COLLECTOR_OFFLINE, self::COLLECTOR_ONLINE,
        self::COLLECTOR_SYNCHRONIZING, self::CONFIGURATION_CHANGED,
        self::CONFIGURATION_WARNING, self::DATA_GAP,
    ];

    /** Recovery type => problem type it resolves. */
    public const RECOVERIES = [
        self::GATEWAY_RECOVERED => [self::GATEWAY_DOWN, self::GATEWAY_PACKET_LOSS, self::GATEWAY_HIGH_LATENCY, self::GATEWAY_DEGRADED],
        self::FIREWALL_RECOVERED => [self::FIREWALL_UNREACHABLE],
        self::COLLECTOR_ONLINE => [self::COLLECTOR_OFFLINE],
        self::FAILBACK => [self::FAILOVER],
    ];

    protected $guarded = ['id'];

    /** occurred_at / received_at replace the default timestamps. */
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'occurred_at' => 'datetime',
            'received_at' => 'datetime',
            'notified_at' => 'datetime',
            'is_historical' => 'boolean',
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

    /** @return BelongsTo<Collector, $this> */
    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class);
    }

    /** @return BelongsTo<RawLog, $this> */
    public function rawLog(): BelongsTo
    {
        return $this->belongsTo(RawLog::class);
    }

    public static function severityRank(string $severity): int
    {
        return ['info' => 0, 'warning' => 1, 'critical' => 2][$severity] ?? 0;
    }
}

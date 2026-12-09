<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Database\Factories\FirewallFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $customer_id
 * @property int $site_id
 * @property string $name
 * @property string $base_url
 * @property ?string $api_key
 * @property ?string $api_secret
 * @property string $monitoring_mode
 * @property ?int $collector_id
 * @property bool $verify_tls
 * @property bool $allow_insecure_tls
 * @property ?string $ca_certificate
 * @property int $timeout_seconds
 * @property ?array $intervals
 * @property bool $is_enabled
 * @property bool $maintenance_mode
 * @property string $reachability
 */
class Firewall extends Model
{
    /** @use HasFactory<FirewallFactory> */
    use HasFactory, TenantScoped;

    public const MODE_DIRECT = 'direct';

    public const MODE_COLLECTOR = 'collector';

    protected $fillable = [
        'customer_id', 'site_id', 'name', 'description', 'hostname', 'base_url', 'api_key',
        'api_secret', 'monitoring_mode', 'collector_id', 'allow_parallel_collection',
        'verify_tls', 'ca_certificate', 'allow_insecure_tls', 'timeout_seconds', 'intervals',
        'timezone', 'is_enabled', 'maintenance_mode',
    ];

    protected $hidden = ['api_key', 'api_secret', 'ca_certificate', 'latest_routes'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'api_secret' => 'encrypted',
            'intervals' => 'array',
            'latest_routes' => 'array',
            'collector_reimport' => 'array',
            'verify_tls' => 'boolean',
            'allow_insecure_tls' => 'boolean',
            'allow_parallel_collection' => 'boolean',
            'is_enabled' => 'boolean',
            'maintenance_mode' => 'boolean',
            'last_success_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'last_data_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'latest_routes_at' => 'datetime',
            'initial_import_completed_at' => 'datetime',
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

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class);
    }

    public function gateways(): HasMany
    {
        return $this->hasMany(Gateway::class);
    }

    public function gatewayGroups(): HasMany
    {
        return $this->hasMany(GatewayGroup::class);
    }

    public function capabilities(): HasMany
    {
        return $this->hasMany(FirewallCapability::class);
    }

    public function syncStates(): HasMany
    {
        return $this->hasMany(SyncState::class);
    }

    public function importRuns(): HasMany
    {
        return $this->hasMany(ImportRun::class);
    }

    public function warnings(): HasMany
    {
        return $this->hasMany(ConfigurationWarning::class);
    }

    public function routeChanges(): HasMany
    {
        return $this->hasMany(RouteChange::class);
    }

    public function failoverEpisodes(): HasMany
    {
        return $this->hasMany(FailoverEpisode::class);
    }

    public function availability(): HasMany
    {
        return $this->hasMany(FirewallAvailability::class);
    }

    public function interval(string $kind): int
    {
        $value = $this->intervals[$kind] ?? null;

        return max(10, (int) ($value ?: config("ogm.intervals.{$kind}", 60)));
    }

    public function effectiveTimezone(): string
    {
        if ($this->timezone) {
            return $this->timezone;
        }

        return $this->site?->effectiveTimezone() ?? (string) config('app.display_timezone');
    }

    /**
     * Whether the central server polls this firewall itself.
     */
    public function isPolledDirectly(): bool
    {
        return $this->is_enabled && ($this->monitoring_mode === self::MODE_DIRECT
            || ($this->monitoring_mode === self::MODE_COLLECTOR && $this->allow_parallel_collection));
    }

    public function hasCredentials(): bool
    {
        return filled($this->api_key) && filled($this->api_secret);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\CustomerOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sending profile: SMTP server, Microsoft 365 tenant (Graph) or HTTP webhook.
 * Secrets live in the encrypted config and are never sent to the browser.
 */
class TransportProfile extends Model
{
    use CustomerOwned;

    public const SMTP = 'smtp';

    public const GRAPH = 'graph';

    public const WEBHOOK = 'webhook';

    public const METHODS = [self::SMTP, self::GRAPH, self::WEBHOOK];

    public const MAIL_METHODS = [self::SMTP, self::GRAPH];

    /** Config keys that contain secrets (write-only in the UI). */
    public const SECRET_KEYS = ['password', 'client_secret', 'private_key', 'secret', 'certificate_password'];

    protected $table = 'mail_transport_profiles';

    protected $guarded = ['id'];

    protected $hidden = ['config'];

    protected $casts = [
        'config' => 'encrypted:array',
        'is_enabled' => 'boolean',
        'is_default' => 'boolean',
        'last_success_at' => 'datetime',
        'last_error_at' => 'datetime',
    ];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<TransportProfile, $this> */
    public function fallback(): BelongsTo
    {
        return $this->belongsTo(self::class, 'fallback_profile_id');
    }

    public function isMail(): bool
    {
        return in_array($this->method, self::MAIL_METHODS, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return is_array($this->config) ? $this->config : [];
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings()[$key] ?? $default;
    }

    /**
     * Configuration for display: secrets replaced by a marker that only says whether a value exists.
     *
     * @return array<string, mixed>
     */
    public function safeConfig(): array
    {
        $config = $this->settings();
        foreach (self::SECRET_KEYS as $key) {
            if (array_key_exists($key, $config)) {
                $config[$key] = $config[$key] !== null && $config[$key] !== '' ? '********' : '';
            }
        }

        return $config;
    }

    public function hasSecret(string $key): bool
    {
        $value = $this->settings()[$key] ?? null;

        return is_string($value) && $value !== '';
    }

    /**
     * Default profile for a customer: customer default, else global default.
     */
    public static function defaultFor(?int $customerId): ?self
    {
        $query = self::query()->where('is_enabled', true)->where('is_default', true)
            ->whereIn('method', self::MAIL_METHODS);
        if ($customerId !== null) {
            $own = (clone $query)->where('customer_id', $customerId)->orderBy('id')->first();
            if ($own !== null) {
                return $own;
            }
        }

        return $query->whereNull('customer_id')->orderBy('id')->first();
    }
}

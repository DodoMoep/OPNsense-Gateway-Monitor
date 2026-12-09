<?php

namespace App\Models;

use App\Support\Roles;
use App\Support\TenantScope;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property bool $is_active
 * @property string $locale
 * @property ?string $timezone
 * @property ?string $two_factor_secret
 * @property ?array $two_factor_recovery_codes
 * @property ?Carbon $two_factor_confirmed_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    protected $fillable = [
        'name', 'email', 'password', 'locale', 'timezone', 'theme', 'is_active',
    ];

    protected $hidden = [
        'password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes',
    ];

    private ?TenantScope $resolvedScope = null;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /** @return HasMany<UserScope, $this> */
    public function scopes(): HasMany
    {
        return $this->hasMany(UserScope::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(Roles::SUPER_ADMIN);
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    public function tenantScope(): TenantScope
    {
        if ($this->resolvedScope !== null) {
            return $this->resolvedScope;
        }

        if ($this->isSuperAdmin()) {
            return $this->resolvedScope = new TenantScope(true);
        }

        $customers = [];
        $sites = [];
        foreach ($this->scopes()->get(['customer_id', 'site_id']) as $scope) {
            if ($scope->site_id === null) {
                $customers[] = (int) $scope->customer_id;
            } else {
                $sites[] = (int) $scope->site_id;
            }
        }

        return $this->resolvedScope = new TenantScope(false, array_values(array_unique($customers)), array_values(array_unique($sites)));
    }

    public function flushTenantScope(): void
    {
        $this->resolvedScope = null;
    }

    public function displayTimezone(): string
    {
        return $this->timezone ?: (string) config('app.display_timezone');
    }
}

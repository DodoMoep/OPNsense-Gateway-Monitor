<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use App\Models\User as UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class NotificationChannel extends Model
{
    use TenantScoped;

    protected $guarded = ['id'];

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
            'is_enabled' => 'boolean',
        ];
    }

    public static function tenantColumns(): array
    {
        return ['customer' => 'customer_id'];
    }

    /**
     * Global channels (customer_id NULL) are only visible to super administrators.
     */
    public function scopeVisibleTo(Builder $query, ?UserModel $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        $scope = $user->tenantScope();

        return $scope->unrestricted ? $query : $query->whereIn('customer_id', $scope->customerIds ?: [0]);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsToMany<NotificationRule, $this> */
    public function rules(): BelongsToMany
    {
        return $this->belongsToMany(NotificationRule::class, 'notification_channel_rule');
    }

    /**
     * Configuration without secrets for display/export.
     *
     * @return array<string, mixed>
     */
    public function safeConfig(): array
    {
        $config = $this->config ?? [];
        foreach (['secret', 'password', 'token', 'authorization'] as $key) {
            if (! empty($config[$key])) {
                $config[$key] = '********';
            }
        }

        return $config;
    }
}

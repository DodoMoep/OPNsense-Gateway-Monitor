<?php

namespace App\Models\Concerns;

use App\Models\Firewall;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Explicit tenant isolation on top of Spatie roles.
 *
 * Models using this trait declare how they relate to the tenant hierarchy via
 * {@see tenantColumns()}: either they carry customer_id/site_id themselves or
 * they belong to a firewall (firewall_id).
 */
trait TenantScoped
{
    /**
     * @return array{customer?: string, site?: string, firewall?: string}
     */
    public static function tenantColumns(): array
    {
        return ['customer' => 'customer_id', 'site' => 'site_id'];
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        $scope = $user->tenantScope();
        if ($scope->unrestricted) {
            return $query;
        }

        $columns = static::tenantColumns();
        $table = $query->getModel()->getTable();

        if (isset($columns['firewall'])) {
            $firewallIds = Firewall::query()->visibleTo($user)->select('id');

            return $query->whereIn($table.'.'.$columns['firewall'], $firewallIds);
        }

        return $query->where(function (Builder $q) use ($scope, $columns, $table) {
            $q->whereIn($table.'.'.$columns['customer'], $scope->customerIds ?: [0]);
            if (isset($columns['site']) && $scope->siteIds !== []) {
                $q->orWhereIn($table.'.'.$columns['site'], $scope->siteIds);
            }
        });
    }

    public function isVisibleTo(?User $user): bool
    {
        return static::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }
}

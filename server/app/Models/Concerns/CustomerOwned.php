<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Objects that belong to one customer (customer_id) or are global (customer_id NULL).
 * Global objects are only visible to users without tenant restriction (super administrators);
 * customer administrators only see objects of their customers.
 */
trait CustomerOwned
{
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        $scope = $user->tenantScope();

        return $scope->unrestricted ? $query : $query->whereIn($query->getModel()->getTable().'.customer_id', $scope->customerIds ?: [0]);
    }

    public function isVisibleTo(?User $user): bool
    {
        return static::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }

    public function isGlobal(): bool
    {
        return $this->getAttribute('customer_id') === null;
    }
}

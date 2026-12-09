<?php

namespace App\Support;

/**
 * Resolved tenant visibility of a user.
 *
 * customerIds: customers the user may see completely.
 * siteIds:     additional individual sites (user assigned to single sites only).
 */
final class TenantScope
{
    /**
     * @param  list<int>  $customerIds
     * @param  list<int>  $siteIds
     */
    public function __construct(
        public readonly bool $unrestricted,
        public readonly array $customerIds = [],
        public readonly array $siteIds = [],
    ) {}

    public function allowsCustomer(int $customerId): bool
    {
        return $this->unrestricted || in_array($customerId, $this->customerIds, true);
    }

    public function allowsSite(int $customerId, int $siteId): bool
    {
        return $this->allowsCustomer($customerId) || in_array($siteId, $this->siteIds, true);
    }

    /**
     * Customers that are at least partially visible (full customers + customers of single sites).
     *
     * @param  array<int,int>  $siteCustomerMap  site_id => customer_id
     * @return list<int>
     */
    public function touchedCustomerIds(array $siteCustomerMap): array
    {
        $ids = $this->customerIds;
        foreach ($this->siteIds as $siteId) {
            if (isset($siteCustomerMap[$siteId])) {
                $ids[] = $siteCustomerMap[$siteId];
            }
        }

        return array_values(array_unique($ids));
    }
}

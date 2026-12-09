<?php

namespace App\Services\Notifications;

use App\Models\MaintenanceWindow;
use Carbon\CarbonInterface;

class MaintenanceChecker
{
    /**
     * @param  list<int>  $gatewayIds  affected gateways (empty = firewall-wide)
     */
    public function active(?int $customerId, ?int $siteId, ?int $firewallId, array $gatewayIds, CarbonInterface $at): bool
    {
        if ($customerId === null) {
            return false;
        }
        $windows = MaintenanceWindow::query()->where('customer_id', $customerId)
            ->where('suppress_notifications', true)
            ->where('starts_at', '<=', $at)->where('ends_at', '>=', $at)
            ->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $siteId))
            ->where(fn ($q) => $q->whereNull('firewall_id')->orWhere('firewall_id', $firewallId))
            ->get(['gateway_id']);
        if ($windows->contains(fn ($w) => $w->gateway_id === null)) {
            return true; // window for the whole scope
        }
        if ($gatewayIds === []) {
            return false; // firewall-wide problem, only gateway windows
        }
        $covered = $windows->pluck('gateway_id')->map(fn ($id) => (int) $id)->all();

        // Suppressed only if every affected gateway is in maintenance.
        return array_diff($gatewayIds, $covered) === [];
    }
}

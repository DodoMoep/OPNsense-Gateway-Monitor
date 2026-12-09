<?php

namespace App\Http\Controllers\Web;

use App\Models\Collector;
use App\Models\ConfigurationWarning;
use App\Models\Customer;
use App\Models\DataGap;
use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends WebController
{
    public function __invoke(Request $request): View
    {
        $user = $this->user($request);
        $customerId = $request->integer('customer') ?: null;
        $siteId = $request->integer('site') ?: null;

        $firewalls = Firewall::query()->visibleTo($user)
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId));
        $firewallIds = (clone $firewalls)->pluck('id');

        $gateways = Gateway::query()->whereIn('firewall_id', $firewallIds)->where('present_in_config', true);
        $stateCounts = (clone $gateways)->selectRaw('state, COUNT(*) as total')->groupBy('state')->pluck('total', 'state');

        return view('dashboard', [
            'filters' => ['customer' => $customerId, 'site' => $siteId],
            'customers' => $this->customers($request),
            'sites' => $this->sites($request),
            'counts' => [
                'customers' => Customer::query()->visibleTo($user)->count(),
                'sites' => Site::query()->visibleTo($user)->when($customerId, fn ($q) => $q->where('customer_id', $customerId))->count(),
                'firewalls' => $firewallIds->count(),
                'gateways' => (clone $gateways)->count(),
            ],
            'reachability' => (clone $firewalls)->selectRaw('reachability, COUNT(*) as total')->groupBy('reachability')->pluck('total', 'reachability'),
            'gatewayStates' => $stateCounts,
            'activeOutages' => GatewayOutage::query()->whereIn('firewall_id', $firewallIds)->where('status', 'open')
                ->with(['gateway', 'firewall.site'])->orderByDesc('started_at')->limit(20)->get(),
            'activeFailovers' => FailoverEpisode::query()->whereIn('firewall_id', $firewallIds)->where('status', 'open')
                ->with(['firewall.site', 'originGateway'])->orderByDesc('started_at')->get(),
            'collectors' => Collector::query()->visibleTo($user)
                ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                ->when($siteId, fn ($q) => $q->where('site_id', $siteId))->get(),
            'warnings' => ConfigurationWarning::query()->whereIn('firewall_id', $firewallIds)->whereNull('resolved_at')->count(),
            'gaps' => DataGap::query()->whereIn('firewall_id', $firewallIds)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', now()->subDay()))->count(),
            'defaultGateways' => Gateway::query()->whereIn('firewall_id', $firewallIds)->where('is_default_route', true)
                ->with('firewall.site')->orderBy('firewall_id')->get(),
            'events' => Event::query()->visibleTo($user)
                ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
                ->with(['firewall', 'gateway'])->orderByDesc('occurred_at')->limit(15)->get(),
            'problemFirewalls' => (clone $firewalls)->where('reachability', '!=', 'reachable')->where('is_enabled', true)->with('site')->get(),
        ]);
    }
}

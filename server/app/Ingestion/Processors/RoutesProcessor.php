<?php

namespace App\Ingestion\Processors;

use App\Ingestion\DirtyState;
use App\Ingestion\GatewayResolver;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\RouteChange;
use App\Models\RoutingSnapshot;
use App\OpnSense\ResponseValidator;
use App\Support\IpUtils;
use Carbon\CarbonImmutable;

/**
 * Processes routing table readings. Several default routes per family are supported; the
 * presence of a route is not interpreted as "preferred" (brief section 7). A route change is
 * only derived from the table when exactly one default route exists before and after.
 */
class RoutesProcessor
{
    public function __construct(private readonly GatewayResolver $resolver) {}

    /**
     * @param  array<mixed>  $payload  full get_routes list or compact {"default_routes": [...], "route_count": n}
     */
    public function process(Firewall $firewall, array $payload, CarbonImmutable $at, string $source, DirtyState $dirty): void
    {
        $compact = ! array_is_list($payload) && array_key_exists('default_routes', $payload);
        $rows = $compact ? ($payload['default_routes'] ?? []) : ResponseValidator::routeRows($payload);
        $routeCount = $compact ? ($payload['route_count'] ?? null) : count($rows);

        $defaults = ['inet' => [], 'inet6' => []];
        foreach ($rows as $row) {
            if (! is_array($row) || ($row['destination'] ?? null) !== 'default') {
                continue;
            }
            $family = str_contains(strtolower((string) ($row['proto'] ?? '')), '6') ? 'inet6' : 'inet';
            $gatewayIp = (string) ($row['gateway'] ?? '');
            if (IpUtils::family(explode('%', $gatewayIp)[0]) !== null) {
                $family = IpUtils::family(explode('%', $gatewayIp)[0]);
            }
            $defaults[$family][] = [
                'gateway' => $gatewayIp,
                'netif' => (string) ($row['netif'] ?? ''),
                'interface' => (string) ($row['intf_description'] ?? ''),
                'flags' => (string) ($row['flags'] ?? ''),
            ];
        }

        foreach ($defaults as $family => $routes) {
            usort($routes, fn ($a, $b) => strcmp($a['gateway'], $b['gateway']));
            $this->snapshot($firewall, $family, $routes, is_int($routeCount) ? $routeCount : null, $at, $source, $dirty);
        }

        if (! $compact && ($firewall->latest_routes_at === null || $at->greaterThanOrEqualTo($firewall->latest_routes_at))) {
            $firewall->forceFill(['latest_routes' => $rows, 'latest_routes_at' => $at])->save();
        }
    }

    /**
     * @param  list<array<string,string>>  $routes
     */
    private function snapshot(Firewall $firewall, string $family, array $routes, ?int $routeCount, CarbonImmutable $at, string $source, DirtyState $dirty): void
    {
        $hash = hash('sha256', json_encode(array_map(fn ($r) => [$r['gateway'], $r['netif']], $routes)));

        $latest = RoutingSnapshot::query()->where('firewall_id', $firewall->id)->where('address_family', $family)
            ->where('valid_from', '<=', $at)->orderByDesc('valid_from')->orderByDesc('id')->first();

        if ($latest !== null && $latest->hash === $hash) {
            if ($latest->last_seen_at < $at) {
                $latest->update(['last_seen_at' => $at, 'valid_to' => null]);
            }

            return;
        }
        if ($latest !== null && $at->lessThan($latest->last_seen_at)) {
            return; // out-of-order reading contradicting a covered period: ignored
        }
        if ($latest === null && $routes === []) {
            return; // nothing known and nothing to record (e.g. no IPv6)
        }

        $latest?->update(['valid_to' => $at]);
        RoutingSnapshot::create([
            'firewall_id' => $firewall->id,
            'address_family' => $family,
            'hash' => $hash,
            'default_routes' => $routes,
            'route_count' => $routeCount,
            'valid_from' => $at,
            'last_seen_at' => $at,
            'source' => $source,
        ]);

        $this->updateDefaultFlags($firewall, $family, $routes, $at);

        if ($latest === null) {
            return;
        }
        $before = $latest->default_routes ?? [];
        if (count($before) !== 1 || count($routes) !== 1 || $before[0]['gateway'] === $routes[0]['gateway']) {
            return; // ambiguous (multiple/no default routes) or unchanged primary route
        }

        $window = (int) config('ogm.state.failover_correlation_seconds');
        $lowerBound = CarbonImmutable::parse($latest->last_seen_at);
        $loggedChange = RouteChange::query()->where('firewall_id', $firewall->id)->where('address_family', $family)
            ->where('source', 'system_log')
            ->whereBetween('changed_at', [$lowerBound->subSeconds($window), $at->addSeconds($window)])->exists();
        if ($loggedChange) {
            return;
        }

        $toIp = $routes[0]['gateway'];
        RouteChange::query()->insertOrIgnore([
            'firewall_id' => $firewall->id,
            'address_family' => $family,
            'changed_at' => $at,
            'from_ip' => $before[0]['gateway'],
            'from_gateway_id' => $this->resolver->byIp($firewall, $before[0]['gateway'])?->id,
            'to_ip' => $toIp,
            'to_gateway_id' => $this->resolver->byIp($firewall, $toIp)?->id,
            'source' => 'routing_table',
            'confidence' => 'derived',
            'classification' => 'unclassified',
            'down_gateways' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $dirty->routes($family, $lowerBound);
    }

    /**
     * @param  list<array<string,string>>  $routes
     */
    private function updateDefaultFlags(Firewall $firewall, string $family, array $routes, CarbonImmutable $at): void
    {
        if ($firewall->latest_routes_at !== null && $at->lessThan($firewall->latest_routes_at)) {
            return;
        }
        $ips = array_map(fn ($r) => explode('%', $r['gateway'])[0], $routes);
        $gateways = Gateway::query()->where('firewall_id', $firewall->id)->get();
        foreach ($gateways as $gateway) {
            if ($gateway->address_family !== null && $gateway->address_family !== $family) {
                continue;
            }
            if ($gateway->address_family === null && IpUtils::family((string) $gateway->gateway_ip) !== $family) {
                continue;
            }
            $isDefault = $gateway->gateway_ip !== null && in_array($gateway->gateway_ip, $ips, true);
            if ($isDefault !== $gateway->is_default_route) {
                $gateway->forceFill([
                    'is_default_route' => $isDefault,
                    'default_route_since' => $isDefault ? $at : null,
                ])->save();
            }
        }
    }
}

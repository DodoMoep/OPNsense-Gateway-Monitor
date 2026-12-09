<?php

namespace App\Ingestion;

use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayAddress;
use Carbon\CarbonInterface;

/**
 * Resolves gateways of a firewall by name or IP with history awareness.
 * Identity is the configuration UUID; names and IPs are attributes with history.
 */
class GatewayResolver
{
    /** @var array<int, array<string, Gateway>> */
    private array $byName = [];

    public function byName(Firewall $firewall, string $name, bool $create = false, ?CarbonInterface $seenAt = null): ?Gateway
    {
        $cache = $this->byName[$firewall->id] ??= [];
        if (isset($cache[$name])) {
            return $cache[$name];
        }

        $gateway = Gateway::query()->where('firewall_id', $firewall->id)->where('name', $name)
            ->orderByDesc('present_in_config')->orderByDesc('id')->first();

        if ($gateway === null) {
            // Former name of a renamed gateway.
            $gatewayId = GatewayAddress::query()->where('kind', 'name')->where('value', $name)
                ->whereIn('gateway_id', Gateway::query()->where('firewall_id', $firewall->id)->select('id'))
                ->orderByDesc('last_seen_at')->value('gateway_id');
            $gateway = $gatewayId ? Gateway::find($gatewayId) : null;
        }

        if ($gateway === null && $create) {
            // Seen in status/logs before the configuration was read: provisional identity
            // without UUID; bound to the UUID once configuration arrives.
            $gateway = Gateway::create([
                'firewall_id' => $firewall->id,
                'name' => $name,
                'present_in_config' => false,
                'state' => 'unknown',
            ]);
            $this->remember($gateway, 'name', $name, $seenAt);
        }

        if ($gateway !== null) {
            $this->byName[$firewall->id][$name] = $gateway;
        }

        return $gateway;
    }

    public function byIp(Firewall $firewall, string $ip): ?Gateway
    {
        $gateway = Gateway::query()->where('firewall_id', $firewall->id)->where('gateway_ip', $ip)
            ->orderByDesc('present_in_config')->first();
        if ($gateway) {
            return $gateway;
        }
        $gatewayId = GatewayAddress::query()->where('kind', 'gateway_ip')->where('value', $ip)
            ->whereIn('gateway_id', Gateway::query()->where('firewall_id', $firewall->id)->select('id'))
            ->orderByDesc('last_seen_at')->value('gateway_id');

        return $gatewayId ? Gateway::find($gatewayId) : null;
    }

    public function remember(Gateway $gateway, string $kind, ?string $value, ?CarbonInterface $at = null): void
    {
        if ($value === null || $value === '' || $value === '~') {
            return;
        }
        $at ??= now();
        $existing = GatewayAddress::query()->where('gateway_id', $gateway->id)->where('kind', $kind)->where('value', $value)->first();
        if ($existing) {
            if ($existing->last_seen_at < $at) {
                $existing->update(['last_seen_at' => $at]);
            }
            if ($existing->first_seen_at > $at) {
                $existing->update(['first_seen_at' => $at]);
            }

            return;
        }
        GatewayAddress::query()->insertOrIgnore([
            'gateway_id' => $gateway->id,
            'kind' => $kind,
            'value' => mb_substr($value, 0, 191),
            'first_seen_at' => $at,
            'last_seen_at' => $at,
        ]);
    }

    public function forget(Firewall $firewall): void
    {
        unset($this->byName[$firewall->id]);
    }
}

<?php

namespace App\Ingestion\Processors;

use App\Ingestion\DirtyState;
use App\Ingestion\GatewayResolver;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\FirewallConfigurationSnapshot;
use App\Models\Gateway;
use App\Models\GatewayConfigurationSnapshot;
use App\Models\GatewayGroup;
use App\Models\GatewayGroupConfigurationSnapshot;
use App\Models\GatewayGroupMember;
use App\Services\EventRecorder;
use Carbon\CarbonImmutable;

/**
 * Processes configuration endpoints: search_gateway, routing/settings/get, group_settings/search.
 * Configuration is only ever read; the application never changes OPNsense configuration.
 */
class ConfigProcessor
{
    /** Fields whose change raises a "configuration changed" event. */
    private const RELEVANT_GATEWAY_FIELDS = [
        'name', 'gateway', 'monitor', 'priority', 'weight', 'disabled', 'monitor_disable',
        'defaultgw', 'interface', 'ipprotocol', 'force_down', 'thresholds',
    ];

    private const THRESHOLD_FIELDS = ['latencylow', 'latencyhigh', 'losslow', 'losshigh', 'interval', 'time_period', 'loss_interval', 'data_length'];

    public function __construct(
        private readonly GatewayResolver $resolver,
        private readonly EventRecorder $events,
    ) {}

    /**
     * @param  array<mixed>  $payload
     */
    public function rawSnapshot(Firewall $firewall, string $kind, array $payload, CarbonImmutable $at): bool
    {
        $hash = hash('sha256', json_encode($payload));
        $latest = FirewallConfigurationSnapshot::query()->where('firewall_id', $firewall->id)->where('kind', $kind)
            ->orderByDesc('captured_at')->first();
        if ($latest !== null && $latest->hash === $hash) {
            if ($latest->last_seen_at < $at) {
                $latest->update(['last_seen_at' => $at]);
            }

            return false;
        }
        if ($latest !== null && $at->lessThan($latest->captured_at)) {
            return false; // older configuration than what we already know
        }
        FirewallConfigurationSnapshot::query()->insertOrIgnore([
            'firewall_id' => $firewall->id,
            'kind' => $kind,
            'hash' => $hash,
            'payload' => json_encode($payload),
            'captured_at' => $at,
            'last_seen_at' => $at,
            'received_at' => now(),
        ]);

        return true;
    }

    /**
     * @param  array<mixed>  $payload  search_gateway response
     */
    public function gateways(Firewall $firewall, array $payload, CarbonImmutable $at, DirtyState $dirty): void
    {
        $this->rawSnapshot($firewall, 'gateway_config', $payload, $at);
        $seen = [];

        foreach ($payload['rows'] ?? [] as $row) {
            if (! is_array($row) || ! is_string($row['name'] ?? null) || $row['name'] === '') {
                continue;
            }
            $uuid = is_string($row['uuid'] ?? null) && $row['uuid'] !== '' ? strtolower($row['uuid']) : null;

            $gateway = $uuid ? Gateway::query()->where('firewall_id', $firewall->id)->where('uuid', $uuid)->first() : null;
            if ($gateway === null) {
                // Bind a provisional gateway (seen in status/logs before config) to its UUID.
                $gateway = Gateway::query()->where('firewall_id', $firewall->id)->whereNull('uuid')->where('name', $row['name'])->first();
            }
            if ($gateway === null && $uuid === null) {
                $gateway = Gateway::query()->where('firewall_id', $firewall->id)->where('name', $row['name'])->first();
            }
            if ($gateway !== null && $gateway->config_seen_at !== null && $at->lessThan($gateway->config_seen_at)) {
                $seen[] = $gateway->id;

                continue; // older configuration
            }

            $config = $this->normalizeGateway($row);
            $gateway ??= new Gateway(['firewall_id' => $firewall->id, 'name' => $row['name'], 'state' => 'unknown']);
            $isDynamic = (bool) ($row['dynamic'] ?? false) || ($config['gateway'] === '' || $config['gateway'] === 'dynamic');
            $monitoringWasOn = $gateway->exists && ! $gateway->monitoring_disabled;
            $gateway->forceFill([
                'uuid' => $uuid ?? $gateway->uuid,
                'name' => $config['name'],
                'interface' => $config['interface'],
                'interface_description' => $config['interface_description'],
                'device' => $config['device'],
                'address_family' => $config['ipprotocol'] === 'inet6' ? 'inet6' : 'inet',
                'description' => $config['descr'] !== '' ? mb_substr($config['descr'], 0, 255) : null,
                'priority' => $config['priority'],
                'weight' => $config['weight'],
                'is_upstream' => $config['upstream'],
                'is_default_candidate' => $config['defaultgw'],
                'is_disabled' => $config['disabled'],
                'is_dynamic' => $isDynamic,
                'monitoring_disabled' => $config['monitor_disable'],
                'force_down' => $config['force_down'],
                'thresholds' => $config['thresholds'],
                'present_in_config' => true,
                'config_seen_at' => $at,
            ]);
            if (! $isDynamic && filter_var($config['gateway'], FILTER_VALIDATE_IP)) {
                $gateway->gateway_ip = $config['gateway'];
            }
            if (filter_var($config['monitor'], FILTER_VALIDATE_IP)) {
                $gateway->monitor_ip = $config['monitor'];
            }
            if ($gateway->is_disabled) {
                $gateway->state = 'disabled';
            }
            $gateway->save();
            $seen[] = $gateway->id;
            if ($monitoringWasOn && $gateway->monitoring_disabled) {
                $this->events->record(
                    Event::GATEWAY_MONITORING_DISABLED, $at, 'warning', 'confirmed',
                    "{$firewall->name}: monitoring disabled for gateway {$gateway->name}",
                    "gw:{$gateway->id}:monitor_off:{$at->getTimestamp()}",
                    firewall: $firewall, gateway: $gateway,
                );
            }

            $this->resolver->remember($gateway, 'name', $gateway->name, $at);
            if ($gateway->gateway_ip) {
                $this->resolver->remember($gateway, 'gateway_ip', $gateway->gateway_ip, $at);
            }
            if ($gateway->monitor_ip) {
                $this->resolver->remember($gateway, 'monitor_ip', $gateway->monitor_ip, $at);
            }

            $this->gatewaySnapshot($firewall, $gateway, $config, $at, $dirty);
        }

        // Gateways no longer configured keep their history but are flagged.
        Gateway::query()->where('firewall_id', $firewall->id)->whereNotIn('id', $seen ?: [0])
            ->where('present_in_config', true)->whereNotNull('uuid')
            ->update(['present_in_config' => false, 'updated_at' => now()]);

        $this->resolver->forget($firewall);
        $dirty->configChanged = true;
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    public function normalizeGateway(array $row): array
    {
        $bool = fn ($v) => $v === true || $v === 1 || $v === '1' || $v === 'true';
        $configured = [];
        $effective = [];
        foreach (self::THRESHOLD_FIELDS as $field) {
            $configured[$field] = isset($row[$field]) && $row[$field] !== '' ? (string) $row[$field] : null;
            $effective[$field] = isset($row['current_'.$field]) && $row['current_'.$field] !== '' ? (string) $row['current_'.$field] : $configured[$field];
        }

        return [
            'name' => (string) $row['name'],
            'descr' => (string) ($row['descr'] ?? ''),
            'interface' => is_string($row['interface'] ?? null) ? $row['interface'] : null,
            'interface_description' => is_string($row['interface_descr'] ?? null) ? $row['interface_descr'] : null,
            'device' => is_string($row['if'] ?? null) ? $row['if'] : null,
            'ipprotocol' => is_string($row['ipprotocol'] ?? null) ? $row['ipprotocol'] : 'inet',
            'gateway' => is_string($row['gateway'] ?? null) ? $row['gateway'] : '',
            'monitor' => is_string($row['monitor'] ?? null) ? $row['monitor'] : '',
            'priority' => is_numeric($row['priority'] ?? null) ? (int) $row['priority'] : null,
            'weight' => is_numeric($row['weight'] ?? null) ? (int) $row['weight'] : null,
            'defaultgw' => $bool($row['defaultgw'] ?? false),
            'disabled' => $bool($row['disabled'] ?? false),
            'monitor_disable' => $bool($row['monitor_disable'] ?? false),
            'force_down' => $bool($row['force_down'] ?? false),
            'upstream' => array_key_exists('upstream', $row) ? $bool($row['upstream']) : null,
            'thresholds' => ['configured' => $configured, 'effective' => $effective],
        ];
    }

    /**
     * @param  array<string,mixed>  $config
     */
    private function gatewaySnapshot(Firewall $firewall, Gateway $gateway, array $config, CarbonImmutable $at, DirtyState $dirty): void
    {
        $hash = hash('sha256', json_encode($config));
        $latest = GatewayConfigurationSnapshot::query()->where('gateway_id', $gateway->id)->orderByDesc('valid_from')->first();
        if ($latest !== null && $latest->hash === $hash) {
            return;
        }
        $changes = $latest ? self::diff($latest->config ?? [], $config) : null;
        $latest?->update(['valid_to' => $at]);
        GatewayConfigurationSnapshot::create([
            'gateway_id' => $gateway->id,
            'hash' => $hash,
            'config' => $config,
            'changes' => $changes,
            'valid_from' => $at,
        ]);

        $relevant = array_intersect_key($changes ?? [], array_flip(self::RELEVANT_GATEWAY_FIELDS));
        if ($relevant !== []) {
            $this->events->record(
                Event::CONFIGURATION_CHANGED, $at, 'info', 'confirmed',
                sprintf('%s configuration changed: %s', $gateway->name, implode(', ', array_keys($relevant))),
                "gw:{$gateway->id}:{$hash}",
                firewall: $firewall, gateway: $gateway,
                details: ['changes' => $relevant],
            );
        }
    }

    /**
     * @param  array<mixed>  $payload  routing/settings/get response
     */
    public function routingSettings(Firewall $firewall, array $payload, CarbonImmutable $at): void
    {
        $this->rawSnapshot($firewall, 'routing_settings', $payload, $at);

        // Complements UUID binding when search_gateway is unavailable.
        foreach ($payload['gateways']['gateway_item'] ?? [] as $uuid => $item) {
            if (! is_string($uuid) || ! is_array($item) || ! is_string($item['name'] ?? null) || $item['name'] === '') {
                continue;
            }
            Gateway::query()->where('firewall_id', $firewall->id)->whereNull('uuid')->where('name', $item['name'])
                ->update(['uuid' => strtolower($uuid), 'updated_at' => now()]);
        }
    }

    /**
     * @param  array<mixed>  $payload  group_settings/search response
     */
    public function groups(Firewall $firewall, array $payload, CarbonImmutable $at, DirtyState $dirty): void
    {
        $this->rawSnapshot($firewall, 'group_config', $payload, $at);
        $seen = [];

        foreach ($payload['rows'] ?? [] as $row) {
            if (! is_array($row) || ! is_string($row['name'] ?? null) || $row['name'] === '') {
                continue;
            }
            $uuid = is_string($row['uuid'] ?? null) && $row['uuid'] !== '' ? strtolower($row['uuid']) : null;
            $group = GatewayGroup::query()->where('firewall_id', $firewall->id)
                ->when($uuid, fn ($q) => $q->where('uuid', $uuid), fn ($q) => $q->where('name', $row['name']))->first();
            if ($group !== null && $group->config_seen_at !== null && $at->lessThan($group->config_seen_at)) {
                $seen[] = $group->id;

                continue;
            }

            $members = self::groupMembers($row);
            $config = [
                'name' => $row['name'],
                'descr' => (string) ($row['descr'] ?? ''),
                'trigger' => (string) ($row['trigger'] ?? ''),
                'poolopts' => (string) ($row['poolopts'] ?? ''),
                'members' => array_map(fn ($m) => ['name' => $m['name'], 'tier' => $m['tier']], $members),
            ];

            $group ??= new GatewayGroup(['firewall_id' => $firewall->id]);
            $group->forceFill([
                'uuid' => $uuid,
                'name' => $row['name'],
                'description' => $config['descr'] !== '' ? mb_substr($config['descr'], 0, 255) : null,
                'trigger' => $config['trigger'] ?: null,
                'pool_options' => $config['poolopts'] ?: null,
                'present_in_config' => true,
                'config_seen_at' => $at,
            ])->save();
            $seen[] = $group->id;

            $keep = [];
            foreach ($members as $member) {
                $gateway = Gateway::query()->where('firewall_id', $firewall->id)->where('name', $member['name'])
                    ->where('present_in_config', true)->first();
                $record = GatewayGroupMember::query()->updateOrCreate(
                    ['gateway_group_id' => $group->id, 'gateway_name' => $member['name'], 'tier' => $member['tier']],
                    ['gateway_id' => $gateway?->id, 'is_missing' => $gateway === null, 'reported_status' => $member['status']],
                );
                $keep[] = $record->id;
            }
            GatewayGroupMember::query()->where('gateway_group_id', $group->id)->whereNotIn('id', $keep ?: [0])->delete();

            $hash = hash('sha256', json_encode($config));
            $latest = GatewayGroupConfigurationSnapshot::query()->where('gateway_group_id', $group->id)->orderByDesc('valid_from')->first();
            if ($latest === null || $latest->hash !== $hash) {
                $changes = $latest ? self::diff($latest->config ?? [], $config) : null;
                $latest?->update(['valid_to' => $at]);
                GatewayGroupConfigurationSnapshot::create([
                    'gateway_group_id' => $group->id, 'hash' => $hash, 'config' => $config,
                    'changes' => $changes, 'valid_from' => $at,
                ]);
                if ($changes) {
                    $this->events->record(
                        Event::CONFIGURATION_CHANGED, $at, 'info', 'confirmed',
                        sprintf('Gateway group %s changed: %s', $group->name, implode(', ', array_keys($changes))),
                        "grp:{$group->id}:{$hash}",
                        firewall: $firewall, details: ['group_id' => $group->id, 'changes' => $changes], subject: $group,
                    );
                }
            }
        }

        GatewayGroup::query()->where('firewall_id', $firewall->id)->whereNotIn('id', $seen ?: [0])
            ->where('present_in_config', true)->update(['present_in_config' => false, 'updated_at' => now()]);
        $dirty->configChanged = true;
    }

    /**
     * Members per tier. Prefers the "gateways" map (supports several members per tier and
     * carries the reported status), falls back to item/item2..itemN.
     *
     * @param  array<string,mixed>  $row
     * @return list<array{name:string, tier:int, status:?string}>
     */
    public static function groupMembers(array $row): array
    {
        $members = [];
        if (is_array($row['gateways'] ?? null)) {
            foreach ($row['gateways'] as $tier => $list) {
                if (! is_numeric($tier) || ! is_array($list)) {
                    continue;
                }
                foreach ($list as $entry) {
                    if (is_array($entry) && is_string($entry['name'] ?? null) && $entry['name'] !== '') {
                        $members[] = ['name' => $entry['name'], 'tier' => (int) $tier, 'status' => isset($entry['status_translated']) ? (string) $entry['status_translated'] : null];
                    }
                }
            }
        }
        if ($members === []) {
            foreach ($row as $key => $value) {
                if (! is_string($key) || ! preg_match('/^item(\d*)$/', $key, $m) || ! is_string($value)) {
                    continue;
                }
                $tier = $m[1] === '' ? 1 : (int) $m[1];
                foreach (array_filter(array_map('trim', explode(',', $value))) as $name) {
                    $members[] = ['name' => $name, 'tier' => $tier, 'status' => null];
                }
            }
        }
        usort($members, fn ($a, $b) => [$a['tier'], $a['name']] <=> [$b['tier'], $b['name']]);

        return $members;
    }

    /**
     * @param  array<string,mixed>  $old
     * @param  array<string,mixed>  $new
     * @return array<string, array{old:mixed, new:mixed}>
     */
    public static function diff(array $old, array $new): array
    {
        $changes = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            $o = $old[$key] ?? null;
            $n = $new[$key] ?? null;
            if ($o != $n) {
                $changes[$key] = ['old' => $o, 'new' => $n];
            }
        }

        return $changes;
    }
}

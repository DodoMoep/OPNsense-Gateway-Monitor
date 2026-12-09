<?php

namespace App\Ingestion\Analysis;

use App\Models\ConfigurationWarning;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayGroup;
use App\Services\EventRecorder;

/**
 * Configuration checks (brief section 16). Only reports; never changes the firewall.
 */
class ConfigurationAnalyzer
{
    public function __construct(private readonly EventRecorder $events) {}

    public function evaluate(Firewall $firewall): void
    {
        $found = [];
        $gateways = Gateway::query()->where('firewall_id', $firewall->id)->get();
        $groups = GatewayGroup::query()->where('firewall_id', $firewall->id)->where('present_in_config', true)->with('members.gateway')->get();

        foreach ($gateways as $gateway) {
            if (! $gateway->present_in_config) {
                if ($gateway->last_measured_at !== null && $gateway->uuid === null) {
                    $found[] = $this->warn($firewall, 'gateway_not_in_configuration', "gw:{$gateway->id}", 'warning', ['gateway' => $gateway->name], $gateway->id);
                }

                continue;
            }
            if ($gateway->is_disabled) {
                continue;
            }
            if ($gateway->monitoring_disabled) {
                $found[] = $this->warn($firewall, 'monitoring_disabled', "gw:{$gateway->id}", 'warning', ['gateway' => $gateway->name], $gateway->id);
            } elseif (blank($gateway->monitor_ip)) {
                $found[] = $this->warn($firewall, 'monitor_ip_missing', "gw:{$gateway->id}", 'info', ['gateway' => $gateway->name], $gateway->id);
            }
        }

        // Ambiguous identities: same name twice or same gateway IP in the same family.
        foreach ($gateways->where('present_in_config', true)->groupBy('name') as $name => $list) {
            if ($list->count() > 1) {
                $found[] = $this->warn($firewall, 'ambiguous_gateway_name', "name:{$name}", 'warning', ['gateway' => $name, 'count' => $list->count()]);
            }
        }
        foreach ($gateways->where('present_in_config', true)->whereNotNull('gateway_ip')->groupBy(fn ($g) => $g->address_family.'|'.$g->gateway_ip) as $key => $list) {
            if ($list->count() > 1) {
                $found[] = $this->warn($firewall, 'ambiguous_gateway_ip', "ip:{$key}", 'warning', ['ip' => explode('|', $key)[1], 'gateways' => $list->pluck('name')->all()]);
            }
        }

        foreach ($groups as $group) {
            $available = 0;
            foreach ($group->members as $member) {
                $subject = "grp:{$group->id}:{$member->gateway_name}:{$member->tier}";
                if ($member->is_missing || $member->gateway === null) {
                    $similar = $gateways->where('present_in_config', true)
                        ->filter(fn ($g) => self::similarName($g->name, $member->gateway_name))->pluck('name')->values()->all();
                    $found[] = $this->warn($firewall, 'group_member_missing', $subject, 'critical', [
                        'group' => $group->name, 'gateway' => $member->gateway_name, 'tier' => $member->tier, 'suggestions' => $similar,
                    ], null, $group->id);

                    continue;
                }
                $reported = strtolower((string) $member->reported_status);
                if ($member->gateway->is_disabled || str_contains($reported, 'disabled') || str_contains($reported, 'inactive')) {
                    $found[] = $this->warn($firewall, 'group_member_disabled', $subject, 'warning', [
                        'group' => $group->name, 'gateway' => $member->gateway_name, 'tier' => $member->tier,
                    ], $member->gateway_id, $group->id);

                    continue;
                }
                if ($member->gateway->monitoring_disabled) {
                    $found[] = $this->warn($firewall, 'group_member_unmonitored', $subject, 'warning', [
                        'group' => $group->name, 'gateway' => $member->gateway_name, 'tier' => $member->tier,
                    ], $member->gateway_id, $group->id);
                }
                $available++;
            }
            if ($group->members->isEmpty()) {
                $found[] = $this->warn($firewall, 'group_without_members', "grp:{$group->id}", 'warning', ['group' => $group->name], null, $group->id);
            } elseif ($available === 0) {
                $found[] = $this->warn($firewall, 'group_without_available_members', "grp:{$group->id}", 'critical', ['group' => $group->name], null, $group->id);
            }
        }

        // Stale configuration: last configuration read older than 3 configuration intervals.
        $lastConfig = $gateways->max('config_seen_at');
        $limit = $firewall->interval('gateway_config') * 3;
        if ($lastConfig !== null && now()->diffInSeconds($lastConfig, true) > $limit) {
            $found[] = $this->warn($firewall, 'configuration_stale', 'fw', 'info', ['last_seen' => (string) $lastConfig]);
        }

        // Resolve warnings that are no longer present.
        ConfigurationWarning::query()->where('firewall_id', $firewall->id)->whereNull('resolved_at')
            ->whereNotIn('id', array_filter($found) ?: [0])->update(['resolved_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @param  array<string,mixed>  $context
     */
    private function warn(Firewall $firewall, string $code, string $subject, string $severity, array $context, ?int $gatewayId = null, ?int $groupId = null): int
    {
        $warning = ConfigurationWarning::query()->where('firewall_id', $firewall->id)->where('code', $code)
            ->where('subject_key', $subject)->whereNull('resolved_at')->first();
        if ($warning !== null) {
            $warning->update(['last_detected_at' => now(), 'context' => $context, 'severity' => $severity]);

            return $warning->id;
        }
        $warning = ConfigurationWarning::create([
            'firewall_id' => $firewall->id,
            'gateway_id' => $gatewayId,
            'gateway_group_id' => $groupId,
            'code' => $code,
            'subject_key' => $subject,
            'severity' => $severity,
            'context' => $context,
            'first_detected_at' => now(),
            'last_detected_at' => now(),
        ]);
        $this->events->record(
            Event::CONFIGURATION_WARNING, now(), $severity === 'critical' ? 'warning' : 'info', 'confirmed',
            sprintf('%s: %s %s', $firewall->name, $code, json_encode($context)),
            "warn:{$warning->id}",
            firewall: $firewall, details: ['code' => $code] + $context, subject: $warning,
        );

        return $warning->id;
    }

    /**
     * "WAN2_DHCP" vs "WAN2_STATIC": same interface prefix -> suggestion.
     */
    public static function similarName(string $a, string $b): bool
    {
        if ($a === $b) {
            return false;
        }
        $prefixA = explode('_', $a)[0];
        $prefixB = explode('_', $b)[0];

        return $prefixA !== '' && strcasecmp($prefixA, $prefixB) === 0 || levenshtein(strtolower($a), strtolower($b)) <= 2;
    }
}

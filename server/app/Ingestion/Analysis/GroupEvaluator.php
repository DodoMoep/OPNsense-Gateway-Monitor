<?php

namespace App\Ingestion\Analysis;

use App\Models\Firewall;
use App\Models\GatewayGroup;

/**
 * Derives the presumably active tier of each gateway group (brief section 15).
 *
 * Always "derived": OPNsense does not expose which member actually carries traffic, and
 * policy-based routing traffic is never shown as confirmed. Members of the same tier form a
 * load-balancing pool; the active tier is the lowest tier with at least one usable member
 * according to the group's trigger.
 */
class GroupEvaluator
{
    public function evaluate(Firewall $firewall): void
    {
        $groups = GatewayGroup::query()->where('firewall_id', $firewall->id)->with('members.gateway')->get();

        foreach ($groups as $group) {
            $result = self::derive($group);
            $group->forceFill([
                'derived_active_tier' => $result['tier'],
                'status' => $result['status'],
                'derived_at' => now(),
            ])->save();
        }
    }

    /**
     * @return array{tier: ?int, status: string, usable: list<string>, unusable: list<string>, unknown: list<string>}
     */
    public static function derive(GatewayGroup $group): array
    {
        $trigger = (string) ($group->trigger ?: 'down');
        $tiers = [];
        $usable = $unusable = $unknown = [];

        foreach ($group->members as $member) {
            $gateway = $member->gateway;
            $tiers[$member->tier] ??= ['usable' => 0, 'unknown' => 0];
            if ($member->is_missing || $gateway === null) {
                $unusable[] = $member->gateway_name;

                continue;
            }
            if (in_array($gateway->state, ['unknown', 'stale'], true)) {
                $tiers[$member->tier]['unknown']++;
                $unknown[] = $gateway->name;

                continue;
            }
            if ($gateway->isUsableFor($trigger)) {
                $tiers[$member->tier]['usable']++;
                $usable[] = $gateway->name;
            } else {
                $unusable[] = $gateway->name;
            }
        }

        ksort($tiers);
        $lowestTier = array_key_first($tiers);
        foreach ($tiers as $tier => $counts) {
            if ($counts['unknown'] > 0 && $counts['usable'] === 0) {
                // A higher-priority tier in unknown state makes the conclusion unreliable.
                return ['tier' => null, 'status' => 'unknown', 'usable' => $usable, 'unusable' => $unusable, 'unknown' => $unknown];
            }
            if ($counts['usable'] > 0) {
                return [
                    'tier' => (int) $tier,
                    'status' => $tier === $lowestTier ? 'ok' : 'failover_active',
                    'usable' => $usable, 'unusable' => $unusable, 'unknown' => $unknown,
                ];
            }
        }

        return ['tier' => null, 'status' => $tiers === [] ? 'unknown' : 'unavailable', 'usable' => $usable, 'unusable' => $unusable, 'unknown' => $unknown];
    }
}

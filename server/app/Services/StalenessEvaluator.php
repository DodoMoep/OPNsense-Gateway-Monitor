<?php

namespace App\Services;

use App\Ingestion\Analysis\GroupEvaluator;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Services\Collectors\CollectorSync;
use Carbon\CarbonImmutable;

/**
 * Periodic evaluation of current states without new data (brief section 18):
 * - gateways without fresh readings become "stale" (firewall reachable) or "unknown"
 *   (firewall unreachable / collector offline) — never "down";
 * - collectors without heartbeat become offline;
 * - direct-mode firewalls without any data get an open data gap.
 */
class StalenessEvaluator
{
    public function __construct(
        private readonly CollectorSync $collectors,
        private readonly GroupEvaluator $groups,
        private readonly DataGapService $gaps,
    ) {}

    /**
     * @return array<string,int>
     */
    public function run(): array
    {
        $now = CarbonImmutable::now('UTC');
        $offline = $this->collectors->evaluateOffline();
        $changed = 0;

        foreach (Firewall::query()->where('is_enabled', true)->with('collector')->get() as $firewall) {
            $limit = $firewall->interval('gateway_status') * (int) config('ogm.state.stale_factor');
            $sourceDown = $firewall->reachability === 'unreachable'
                || ($firewall->monitoring_mode === Firewall::MODE_COLLECTOR && $firewall->collector?->connectivity === 'offline');
            $target = $sourceDown ? 'unknown' : 'stale';
            $firewallChanged = false;

            $gateways = Gateway::query()->where('firewall_id', $firewall->id)
                ->whereNotIn('state', ['disabled', $target])
                ->where(fn ($q) => $q->whereNull('last_measured_at')->orWhere('last_measured_at', '<', $now->subSeconds($limit)))
                ->get();
            foreach ($gateways as $gateway) {
                if ($gateway->last_measured_at === null && $gateway->state === 'unknown') {
                    continue;
                }
                $gateway->forceFill(['state' => $target, 'last_state_change_at' => $now])->save();
                $changed++;
                $firewallChanged = true;
            }
            if ($firewallChanged) {
                $this->groups->evaluate($firewall);
            }

            // Direct mode without any data for a long time: open gap until data arrives.
            if ($firewall->isPolledDirectly() && $firewall->last_data_at !== null
                && $firewall->last_data_at->lt($now->subSeconds($firewall->interval('gateway_status') * (int) config('ogm.state.data_gap_factor')))) {
                $this->gaps->openGap($firewall, 'gateway_status', CarbonImmutable::parse($firewall->last_data_at), 'no_data_direct', false);
            }
        }

        return ['gateways_changed' => $changed, 'collectors_offline' => $offline];
    }
}

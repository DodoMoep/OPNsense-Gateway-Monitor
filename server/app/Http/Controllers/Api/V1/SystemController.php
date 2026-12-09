<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Collector;
use App\Models\ConfigurationWarning;
use App\Models\FailoverEpisode;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\User;
use App\Services\HealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Status information for external monitoring (Zabbix template integrations/zabbix).
 */
class SystemController extends Controller
{
    public function health(HealthService $health): JsonResponse
    {
        $result = $health->readiness();

        return new JsonResponse(['status' => $result['status']], $result['status'] === 'ok' ? 200 : 503);
    }

    /**
     * Tenant-scoped summary; super administrators additionally get server internals.
     */
    public function summary(Request $request, HealthService $health): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $firewallIds = Firewall::query()->visibleTo($user)->pluck('id');

        $data = [
            'version' => config('app.version'),
            'time' => now()->toIso8601ZuluString(),
            'firewalls_total' => $firewallIds->count(),
            'firewalls_unreachable' => Firewall::query()->whereIn('id', $firewallIds)->where('is_enabled', true)->where('reachability', 'unreachable')->count(),
            'gateways_total' => Gateway::query()->whereIn('firewall_id', $firewallIds)->where('present_in_config', true)->count(),
            'gateways_down' => Gateway::query()->whereIn('firewall_id', $firewallIds)->where('present_in_config', true)->where('state', 'down')->count(),
            'gateways_unknown' => Gateway::query()->whereIn('firewall_id', $firewallIds)->where('present_in_config', true)->whereIn('state', ['unknown', 'stale'])->count(),
            'outages_open' => GatewayOutage::query()->whereIn('firewall_id', $firewallIds)->where('status', 'open')->count(),
            'failover_episodes_open' => FailoverEpisode::query()->whereIn('firewall_id', $firewallIds)->where('status', 'open')->count(),
            'warnings_open' => ConfigurationWarning::query()->whereIn('firewall_id', $firewallIds)->whereNull('resolved_at')->count(),
            'collectors_total' => Collector::query()->visibleTo($user)->where('status', 'active')->count(),
            'collectors_offline' => Collector::query()->visibleTo($user)->where('status', 'active')->where('connectivity', 'offline')->count(),
            'collector_pending_records' => (int) Collector::query()->visibleTo($user)->sum('pending_records'),
        ];

        if ($user->tenantScope()->unrestricted) {
            $readiness = $health->readiness();
            $schedulerLast = Cache::get('ogm:scheduler:last_run');
            $data['server'] = [
                'readiness' => $readiness['status'],
                'checks' => $readiness['checks'],
                'scheduler_ok' => $schedulerLast !== null && now()->diffInSeconds($schedulerLast, true) < 180,
                'failed_jobs' => DB::table('failed_jobs')->count(),
                'last_poll_age_seconds' => ($last = DB::table('monitoring_runs')->max('received_at')) ? (int) now()->diffInSeconds($last, true) : null,
            ];
        }

        return new JsonResponse(['data' => $data]);
    }
}

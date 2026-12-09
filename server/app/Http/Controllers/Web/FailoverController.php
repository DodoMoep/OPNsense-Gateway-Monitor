<?php

namespace App\Http\Controllers\Web;

use App\Models\FailoverEpisode;
use App\Models\GatewayOutage;
use App\Models\RouteChange;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FailoverController extends WebController
{
    public function index(Request $request): View
    {
        $user = $this->user($request);
        $episodes = FailoverEpisode::query()->visibleTo($user)
            ->with(['firewall.site.customer', 'originGateway', 'events.toGateway'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('started_at')->limit(1000)->get();
        $changes = RouteChange::query()->visibleTo($user)->whereNull('failover_episode_id')
            ->with(['firewall.site', 'fromGateway', 'toGateway'])->orderByDesc('changed_at')->limit(500)->get();

        return view('failover.index', compact('episodes', 'changes'));
    }

    public function show(Request $request, FailoverEpisode $episode): View
    {
        $this->requireVisible($request, $episode);
        $episode->load(['firewall.site.customer', 'originGateway', 'events.toGateway', 'events.fromGateway', 'events.routeChange.rawLog']);
        $outageIds = $episode->events->flatMap(fn ($e) => $e->related_outage_ids ?? [])->unique()->all();

        return view('failover.show', [
            'episode' => $episode,
            'outages' => GatewayOutage::query()->whereIn('id', $outageIds ?: [0])->with('gateway')->get(),
        ]);
    }
}

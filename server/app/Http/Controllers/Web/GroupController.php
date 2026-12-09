<?php

namespace App\Http\Controllers\Web;

use App\Ingestion\Analysis\GroupEvaluator;
use App\Models\ConfigurationWarning;
use App\Models\GatewayGroup;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GroupController extends WebController
{
    public function index(Request $request): View
    {
        $groups = GatewayGroup::query()->visibleTo($this->user($request))
            ->with(['firewall.site', 'members.gateway'])->orderBy('firewall_id')->orderBy('name')->get();

        return view('groups.index', compact('groups'));
    }

    public function show(Request $request, GatewayGroup $group): View
    {
        $this->requireVisible($request, $group);
        $group->load(['firewall.site', 'members.gateway', 'configurationSnapshots' => fn ($q) => $q->orderByDesc('valid_from')]);

        return view('groups.show', [
            'group' => $group,
            'derived' => GroupEvaluator::derive($group),
            'warnings' => ConfigurationWarning::query()->where('gateway_group_id', $group->id)->whereNull('resolved_at')->get(),
        ]);
    }
}

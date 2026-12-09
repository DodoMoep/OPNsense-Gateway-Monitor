<?php

namespace App\Http\Controllers\Web;

use App\Models\GatewayOutage;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OutageController extends WebController
{
    public function index(Request $request): View
    {
        $outages = GatewayOutage::query()->visibleTo($this->user($request))
            ->with(['gateway', 'firewall.site.customer'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('kind'), fn ($q, $k) => $q->where('kind', $k))
            ->orderByRaw('started_at IS NULL')->orderByDesc('started_at')->limit(2000)->get();

        return view('outages.index', compact('outages'));
    }
}

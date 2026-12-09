<?php

namespace App\Http\Controllers\Web;

use App\Models\ConfigurationWarning;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WarningController extends WebController
{
    public function index(Request $request): View
    {
        $warnings = ConfigurationWarning::query()->visibleTo($this->user($request))
            ->with(['firewall.site', 'gateway', 'group'])
            ->when(! $request->boolean('resolved'), fn ($q) => $q->whereNull('resolved_at'))
            ->orderByDesc('last_detected_at')->limit(2000)->get();

        return view('warnings.index', compact('warnings'));
    }

    public function acknowledge(Request $request, ConfigurationWarning $warning, AuditLogger $audit): RedirectResponse
    {
        $this->requireVisible($request, $warning);
        $this->requirePermission($request, 'warnings.acknowledge');
        $warning->update(['acknowledged_at' => now(), 'acknowledged_by' => $this->user($request)->id]);
        $audit->log('warning.acknowledged', $warning, ['code' => $warning->code], null, $warning->firewall->customer_id);

        return back()->with('status', __('ui.saved'));
    }
}

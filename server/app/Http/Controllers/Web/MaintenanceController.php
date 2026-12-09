<?php

namespace App\Http\Controllers\Web;

use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\MaintenanceWindow;
use App\Models\Site;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MaintenanceController extends WebController
{
    public function index(Request $request): View
    {
        $user = $this->user($request);

        return view('maintenance.index', [
            'windows' => MaintenanceWindow::query()->visibleTo($user)->with(['customer', 'site', 'firewall', 'gateway'])->orderByDesc('starts_at')->limit(500)->get(),
            'customers' => $this->customers($request),
            'sites' => $this->sites($request),
            'firewalls' => Firewall::query()->visibleTo($user)->orderBy('name')->get(['id', 'name']),
            'gateways' => Gateway::query()->visibleTo($user)->with('firewall:id,name')->orderBy('name')->get(['id', 'name', 'firewall_id']),
            'canManage' => $user->can('maintenance.manage'),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $this->requirePermission($request, 'maintenance.manage');
        $data = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'firewall_id' => ['nullable', 'integer', 'exists:firewalls,id'],
            'gateway_id' => ['nullable', 'integer', 'exists:gateways,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);
        $user = $this->user($request);
        $this->requireTenant($request, (int) $data['customer_id']);
        if (! empty($data['site_id'])) {
            Site::query()->visibleTo($user)->where('customer_id', $data['customer_id'])->findOrFail($data['site_id']);
        }
        if (! empty($data['firewall_id'])) {
            Firewall::query()->visibleTo($user)->where('customer_id', $data['customer_id'])->findOrFail($data['firewall_id']);
        }
        if (! empty($data['gateway_id'])) {
            Gateway::query()->visibleTo($user)->findOrFail($data['gateway_id']);
        }
        $tz = $user->displayTimezone();
        $data['starts_at'] = CarbonImmutable::parse($data['starts_at'], $tz)->utc();
        $data['ends_at'] = CarbonImmutable::parse($data['ends_at'], $tz)->utc();
        $data['suppress_notifications'] = $request->boolean('suppress_notifications');
        $data['exclude_from_sla'] = $request->boolean('exclude_from_sla');
        $data['created_by'] = $user->id;
        $window = MaintenanceWindow::create($data);
        $audit->log('maintenance.created', $window, $data);

        return back()->with('status', __('ui.saved'));
    }

    public function destroy(Request $request, MaintenanceWindow $window, AuditLogger $audit): RedirectResponse
    {
        $this->requireVisible($request, $window);
        $this->requirePermission($request, 'maintenance.manage');
        $audit->log('maintenance.deleted', $window, ['title' => $window->title]);
        $window->delete();

        return back()->with('status', __('ui.deleted'));
    }
}

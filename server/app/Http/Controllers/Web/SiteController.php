<?php

namespace App\Http\Controllers\Web;

use App\Models\ConfigurationWarning;
use App\Models\FailoverEpisode;
use App\Models\GatewayGroup;
use App\Models\GatewayOutage;
use App\Models\Site;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SiteController extends WebController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $sites = Site::query()->visibleTo($this->user($request))->with('customer')
            ->withCount(['firewalls', 'collectors'])->orderBy('name')->get();

        return view('sites.index', compact('sites'));
    }

    public function create(Request $request): View
    {
        $this->requirePermission($request, 'sites.manage');

        return view('sites.form', ['site' => new Site(['status' => 'active', 'customer_id' => $request->integer('customer') ?: null]), 'customers' => $this->customers($request)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'sites.manage');
        $data = $this->validated($request);
        $this->requireTenant($request, (int) $data['customer_id']);
        $site = Site::create($data);
        $this->audit->log('site.created', $site, $data);

        return redirect()->route('sites.show', $site)->with('status', __('ui.saved'));
    }

    public function show(Request $request, Site $site): View
    {
        $this->requireVisible($request, $site);
        $site->load(['customer', 'collectors', 'firewalls.gateways' => fn ($q) => $q->orderBy('priority')]);
        $firewallIds = $site->firewalls->pluck('id');

        return view('sites.show', [
            'site' => $site,
            'groups' => GatewayGroup::query()->whereIn('firewall_id', $firewallIds)->with('members.gateway', 'firewall')->get(),
            'outages' => GatewayOutage::query()->whereIn('firewall_id', $firewallIds)->with('gateway', 'firewall')->orderByDesc('id')->limit(50)->get(),
            'episodes' => FailoverEpisode::query()->whereIn('firewall_id', $firewallIds)->with('firewall', 'originGateway')->orderByDesc('started_at')->limit(50)->get(),
            'warnings' => ConfigurationWarning::query()->whereIn('firewall_id', $firewallIds)->whereNull('resolved_at')->with('firewall')->get(),
        ]);
    }

    public function edit(Request $request, Site $site): View
    {
        $this->requireVisible($request, $site);
        $this->requirePermission($request, 'sites.manage');

        return view('sites.form', ['site' => $site, 'customers' => $this->customers($request)]);
    }

    public function update(Request $request, Site $site): RedirectResponse
    {
        $this->requireVisible($request, $site);
        $this->requirePermission($request, 'sites.manage');
        $data = $this->validated($request, $site);
        $this->requireTenant($request, (int) $data['customer_id']);
        $this->requireTenant($request, (int) $site->customer_id);
        $site->fill($data);
        $this->audit->log('site.updated', $site, AuditLogger::diff($site));
        $site->save();

        return redirect()->route('sites.show', $site)->with('status', __('ui.saved'));
    }

    public function destroy(Request $request, Site $site): RedirectResponse
    {
        $this->requireVisible($request, $site);
        $this->requirePermission($request, 'sites.manage');
        $this->requireTenant($request, (int) $site->customer_id);
        $this->audit->log('site.deleted', $site, ['name' => $site->name]);
        $site->delete();

        return redirect()->route('sites.index')->with('status', __('ui.deleted'));
    }

    /**
     * @return array<string,mixed>
     */
    private function validated(Request $request, ?Site $site = null): array
    {
        return $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:32', 'alpha_dash', Rule::unique('sites')->where('customer_id', $request->integer('customer_id'))->ignore($site?->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'address' => ['nullable', 'string', 'max:255'],
            'timezone' => ['nullable', 'timezone:all'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);
    }
}

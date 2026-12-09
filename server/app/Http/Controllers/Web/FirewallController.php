<?php

namespace App\Http\Controllers\Web;

use App\Jobs\AnalyzeFirewall;
use App\Jobs\ImportFirewallLogs;
use App\Models\Collector;
use App\Models\ConfigurationWarning;
use App\Models\DataGap;
use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\Firewall;
use App\Models\FirewallConfigurationSnapshot;
use App\Models\GatewayOutage;
use App\Models\ImportRun;
use App\Models\MonitoringRun;
use App\Models\RouteChange;
use App\Models\RoutingSnapshot;
use App\Models\Site;
use App\OpnSense\CaStore;
use App\OpnSense\Endpoint;
use App\Security\BlockedTargetException;
use App\Security\TargetGuard;
use App\Services\AuditLogger;
use App\Services\Direct\ConnectionTester;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class FirewallController extends WebController
{
    public const TABS = ['overview', 'gateways', 'groups', 'routing', 'measurements', 'outages', 'failover', 'events', 'configuration', 'sync', 'diagnostics'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $firewalls = Firewall::query()->visibleTo($this->user($request))
            ->with(['customer', 'site', 'collector'])->withCount('gateways')->orderBy('name')->get();

        return view('firewalls.index', compact('firewalls'));
    }

    public function create(Request $request): View
    {
        $this->requirePermission($request, 'firewalls.manage');

        return view('firewalls.form', $this->formData($request, new Firewall([
            'monitoring_mode' => 'direct', 'verify_tls' => true, 'timeout_seconds' => 15, 'is_enabled' => true,
            'site_id' => $request->integer('site') ?: null,
        ])));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'firewalls.manage');
        $data = $this->validated($request);
        $firewall = new Firewall($data);
        $firewall->save();
        $this->audit->log('firewall.created', $firewall, $data);

        if ($firewall->monitoring_mode === Firewall::MODE_DIRECT && $firewall->hasCredentials()) {
            ImportFirewallLogs::request($firewall, null, $this->user($request)->id);
        }

        return redirect()->route('firewalls.show', $firewall)->with('status', __('ui.saved'));
    }

    public function show(Request $request, Firewall $firewall): View
    {
        $this->requireVisible($request, $firewall);
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'overview';
        $firewall->load(['customer', 'site', 'collector', 'capabilities', 'gateways' => fn ($q) => $q->orderByRaw('priority IS NULL')->orderBy('priority')->orderBy('name')]);

        $data = ['firewall' => $firewall, 'tab' => $tab, 'tabs' => self::TABS];
        $data += match ($tab) {
            'groups' => ['groups' => $firewall->gatewayGroups()->with('members.gateway')->orderBy('name')->get()],
            'routing' => [
                'snapshots' => RoutingSnapshot::query()->where('firewall_id', $firewall->id)->orderByDesc('valid_from')->limit(100)->get(),
                'routeChanges' => RouteChange::query()->where('firewall_id', $firewall->id)->with(['fromGateway', 'toGateway'])->orderByDesc('changed_at')->limit(200)->get(),
            ],
            'measurements' => [],
            'outages' => ['outages' => GatewayOutage::query()->where('firewall_id', $firewall->id)->with('gateway')->orderByDesc('id')->limit(500)->get()],
            'failover' => ['episodes' => FailoverEpisode::query()->where('firewall_id', $firewall->id)->with(['events.toGateway', 'events.fromGateway', 'originGateway'])->orderByDesc('started_at')->limit(200)->get()],
            'events' => ['events' => Event::query()->where('firewall_id', $firewall->id)->with('gateway')->orderByDesc('occurred_at')->limit(500)->get()],
            'configuration' => [
                'warnings' => ConfigurationWarning::query()->where('firewall_id', $firewall->id)->orderByRaw('resolved_at IS NULL DESC')->orderByDesc('last_detected_at')->limit(200)->get(),
                'snapshots' => FirewallConfigurationSnapshot::query()->where('firewall_id', $firewall->id)->orderByDesc('captured_at')->limit(50)->get(['id', 'kind', 'hash', 'captured_at', 'last_seen_at']),
            ],
            'sync' => [
                'syncStates' => $firewall->syncStates()->orderBy('stream')->get(),
                'importRuns' => ImportRun::query()->where('firewall_id', $firewall->id)->orderByDesc('started_at')->limit(100)->get(),
                'gaps' => DataGap::query()->where('firewall_id', $firewall->id)->orderByDesc('started_at')->limit(100)->get(),
            ],
            'diagnostics' => [
                'runs' => MonitoringRun::query()->where('firewall_id', $firewall->id)->orderByDesc('observed_at')->limit(200)->get(),
                'endpoints' => Endpoint::cases(),
            ],
            default => [
                'openOutages' => GatewayOutage::query()->where('firewall_id', $firewall->id)->where('status', 'open')->with('gateway')->get(),
                'openEpisodes' => FailoverEpisode::query()->where('firewall_id', $firewall->id)->where('status', 'open')->get(),
                'warningsCount' => ConfigurationWarning::query()->where('firewall_id', $firewall->id)->whereNull('resolved_at')->count(),
                'recentEvents' => Event::query()->where('firewall_id', $firewall->id)->with('gateway')->orderByDesc('occurred_at')->limit(10)->get(),
            ],
        };

        return view('firewalls.show', $data);
    }

    public function edit(Request $request, Firewall $firewall): View
    {
        $this->requireVisible($request, $firewall);
        $this->requirePermission($request, 'firewalls.manage');

        return view('firewalls.form', $this->formData($request, $firewall));
    }

    public function update(Request $request, Firewall $firewall): RedirectResponse
    {
        $this->requireVisible($request, $firewall);
        $this->requirePermission($request, 'firewalls.manage');
        $this->requireTenant($request, (int) $firewall->customer_id, (int) $firewall->site_id);
        $firewall->fill($this->validated($request, $firewall));
        $this->audit->log('firewall.updated', $firewall, AuditLogger::diff($firewall));
        $firewall->save();

        return redirect()->route('firewalls.show', $firewall)->with('status', __('ui.saved'));
    }

    public function destroy(Request $request, Firewall $firewall): RedirectResponse
    {
        $this->requireVisible($request, $firewall);
        $this->requirePermission($request, 'firewalls.manage');
        $this->requireTenant($request, (int) $firewall->customer_id, (int) $firewall->site_id);
        $this->audit->log('firewall.deleted', $firewall, ['name' => $firewall->name]);
        $firewall->delete();

        return redirect()->route('firewalls.index')->with('status', __('ui.deleted'));
    }

    public function test(Request $request, Firewall $firewall, ConnectionTester $tester): RedirectResponse
    {
        $this->requireVisible($request, $firewall);
        $this->requirePermission($request, 'sync.trigger');
        $matrix = $tester->test($firewall);
        $this->audit->log('firewall.connection_tested', $firewall, ['result' => array_map(fn ($e) => $e['status'], $matrix)]);

        return redirect()->route('firewalls.show', [$firewall, 'tab' => 'diagnostics'])->with('status', __('firewalls.test_done'));
    }

    public function import(Request $request, Firewall $firewall): RedirectResponse
    {
        $this->requireVisible($request, $firewall);
        $this->requirePermission($request, 'sync.trigger');
        $data = $request->validate(['from' => ['nullable', 'date', 'before:now']]);
        $from = ! empty($data['from']) ? CarbonImmutable::parse($data['from'], $this->user($request)->displayTimezone())->utc() : null;
        ImportFirewallLogs::request($firewall, $from, $this->user($request)->id);

        return redirect()->route('firewalls.show', [$firewall, 'tab' => 'sync'])->with('status', __('firewalls.import_requested'));
    }

    public function rebuild(Request $request, Firewall $firewall): RedirectResponse
    {
        $this->requireVisible($request, $firewall);
        $this->requirePermission($request, 'sync.trigger');
        $data = $request->validate(['from' => ['required', 'date', 'before:now']]);
        $from = CarbonImmutable::parse($data['from'], $this->user($request)->displayTimezone())->utc();
        dispatch(AnalyzeFirewall::full($firewall->id, $from));
        $this->audit->log('firewall.rebuild_requested', $firewall, ['from' => $from->toIso8601ZuluString()]);

        return redirect()->route('firewalls.show', [$firewall, 'tab' => 'sync'])->with('status', __('firewalls.rebuild_requested'));
    }

    /**
     * @return array<string,mixed>
     */
    private function formData(Request $request, Firewall $firewall): array
    {
        return [
            'firewall' => $firewall,
            'sites' => $this->sites($request),
            'collectors' => Collector::query()->visibleTo($this->user($request))->whereIn('status', ['active', 'pending'])->with('site')->orderBy('name')->get(),
            'canCredentials' => $this->user($request)->can('firewalls.credentials'),
            'intervalKeys' => array_map(fn (Endpoint $e) => $e->value, Endpoint::cases()),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function validated(Request $request, ?Firewall $firewall = null): array
    {
        $data = $request->validate([
            'site_id' => ['required', 'integer', 'exists:sites,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'base_url' => ['required', 'url:https,http', 'max:255'],
            'api_key' => [$firewall ? 'nullable' : 'required', 'string', 'max:255'],
            'api_secret' => [$firewall ? 'nullable' : 'required', 'string', 'max:255'],
            'monitoring_mode' => ['required', Rule::in([Firewall::MODE_DIRECT, Firewall::MODE_COLLECTOR])],
            'collector_id' => ['nullable', 'required_if:monitoring_mode,collector', 'integer', 'exists:collectors,id'],
            'allow_parallel_collection' => ['nullable', 'boolean'],
            'verify_tls' => ['nullable', 'boolean'],
            'allow_insecure_tls' => ['nullable', 'boolean'],
            'ca_certificate' => ['nullable', 'string', 'max:20000'],
            'timeout_seconds' => ['required', 'integer', 'min:2', 'max:120'],
            'timezone' => ['nullable', 'timezone:all'],
            'is_enabled' => ['nullable', 'boolean'],
            'maintenance_mode' => ['nullable', 'boolean'],
            'intervals' => ['nullable', 'array'],
            'intervals.*' => ['nullable', 'integer', 'min:10', 'max:86400'],
        ]);

        $site = Site::findOrFail($data['site_id']);
        $this->requireTenant($request, (int) $site->customer_id, (int) $site->id);
        $data['customer_id'] = $site->customer_id;

        if (! empty($data['collector_id'])) {
            $collector = Collector::query()->visibleTo($this->user($request))->find($data['collector_id']);
            if ($collector === null || (int) $collector->customer_id !== (int) $site->customer_id) {
                throw ValidationException::withMessages(['collector_id' => __('firewalls.collector_customer_mismatch')]);
            }
        }
        if ($data['monitoring_mode'] === Firewall::MODE_DIRECT) {
            $data['collector_id'] = null;
        }

        try {
            app(TargetGuard::class)->check($data['base_url']);
        } catch (BlockedTargetException $e) {
            throw ValidationException::withMessages(['base_url' => __('firewalls.target_blocked', ['reason' => $e->reason])]);
        }
        if (! empty($data['ca_certificate']) && ! CaStore::isValid($data['ca_certificate'])) {
            throw ValidationException::withMessages(['ca_certificate' => __('firewalls.invalid_ca')]);
        }

        foreach (['allow_parallel_collection', 'verify_tls', 'allow_insecure_tls', 'is_enabled', 'maintenance_mode'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }
        // Insecure TLS requires an explicit second confirmation; otherwise verification stays on.
        if (! $data['verify_tls'] && ! $data['allow_insecure_tls']) {
            $data['verify_tls'] = true;
        }
        $data['intervals'] = array_filter($data['intervals'] ?? [], fn ($v) => $v !== null && $v !== '');

        // Credentials: only users with the permission may set them; empty input keeps the stored values.
        if (! $this->user($request)->can('firewalls.credentials')) {
            if ($firewall === null) {
                abort(403);
            }
            unset($data['api_key'], $data['api_secret'], $data['ca_certificate']);
        } else {
            foreach (['api_key', 'api_secret'] as $secret) {
                if ($firewall !== null && blank($data[$secret] ?? null)) {
                    unset($data[$secret]);
                }
            }
        }

        return $data;
    }
}

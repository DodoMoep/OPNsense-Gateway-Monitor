<?php

namespace App\Http\Controllers\Web;

use App\Models\Collector;
use App\Models\DataGap;
use App\Models\Site;
use App\Services\AuditLogger;
use App\Services\Collectors\CollectorConfigBuilder;
use App\Services\Collectors\CollectorTokens;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CollectorController extends WebController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CollectorTokens $tokens,
    ) {}

    public function index(Request $request): View
    {
        $collectors = Collector::query()->visibleTo($this->user($request))
            ->with(['customer', 'site'])->withCount('firewalls')->orderBy('name')->get();

        return view('collectors.index', compact('collectors'));
    }

    public function create(Request $request): View
    {
        $this->requirePermission($request, 'collectors.manage');

        return view('collectors.form', ['collector' => new Collector(['buffer_days' => 30, 'buffer_max_mb' => 2048, 'batch_size' => 500, 'sync_parallelism' => 1, 'heartbeat_interval' => 30]), 'sites' => $this->sites($request)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'collectors.manage');
        $data = $this->validated($request);
        $collector = Collector::create($data + ['uuid' => (string) Str::uuid(), 'status' => 'pending']);
        $token = $this->tokens->issueRegistrationToken($collector, $this->user($request)->id);
        $this->audit->log('collector.created', $collector, $data);

        return redirect()->route('collectors.show', $collector)->with('registration_token', $token);
    }

    public function show(Request $request, Collector $collector, CollectorConfigBuilder $builder): View
    {
        $this->requireVisible($request, $collector);
        $collector->load(['customer', 'site', 'firewalls.site']);

        return view('collectors.show', [
            'collector' => $collector,
            'heartbeats' => $collector->heartbeats()->orderByDesc('received_at')->limit(50)->get(),
            'batches' => $collector->batches()->orderByDesc('received_at')->limit(50)->get(),
            'configurations' => $collector->configurations()->orderByDesc('version')->limit(20)->get(['id', 'version', 'config_hash', 'created_at', 'delivered_at']),
            'credentials' => $collector->credentials()->orderByDesc('id')->limit(20)->get(),
            'gaps' => DataGap::query()->where('collector_id', $collector->id)->orWhereIn('firewall_id', $collector->firewalls->pluck('id'))->orderByDesc('started_at')->limit(50)->get(),
            'availability' => $collector->availability()->orderByDesc('started_at')->limit(50)->get(),
            'registrationToken' => session('registration_token'),
            'compose' => $this->compose($collector, session('registration_token')),
        ]);
    }

    public function edit(Request $request, Collector $collector): View
    {
        $this->requireVisible($request, $collector);
        $this->requirePermission($request, 'collectors.manage');

        return view('collectors.form', ['collector' => $collector, 'sites' => $this->sites($request)]);
    }

    public function update(Request $request, Collector $collector): RedirectResponse
    {
        $this->requireVisible($request, $collector);
        $this->requirePermission($request, 'collectors.manage');
        $collector->fill($this->validated($request));
        $this->audit->log('collector.updated', $collector, AuditLogger::diff($collector));
        $collector->save();

        return redirect()->route('collectors.show', $collector)->with('status', __('ui.saved'));
    }

    public function destroy(Request $request, Collector $collector): RedirectResponse
    {
        $this->requireVisible($request, $collector);
        $this->requirePermission($request, 'collectors.manage');
        $this->tokens->revokeAll($collector);
        $collector->firewalls()->update(['monitoring_mode' => 'direct', 'collector_id' => null]);
        $this->audit->log('collector.deleted', $collector, ['name' => $collector->name]);
        $collector->delete();

        return redirect()->route('collectors.index')->with('status', __('ui.deleted'));
    }

    public function registrationToken(Request $request, Collector $collector): RedirectResponse
    {
        $this->requireVisible($request, $collector);
        $this->requirePermission($request, 'collectors.manage');
        $token = $this->tokens->issueRegistrationToken($collector, $this->user($request)->id);
        $this->audit->log('collector.registration_token_issued', $collector);

        return redirect()->route('collectors.show', $collector)->with('registration_token', $token);
    }

    public function rotate(Request $request, Collector $collector): RedirectResponse
    {
        $this->requireVisible($request, $collector);
        $this->requirePermission($request, 'collectors.manage');
        $collector->forceFill(['rotation_requested' => true])->save();
        $this->audit->log('collector.rotation_requested', $collector);

        return back()->with('status', __('collectors.rotation_requested'));
    }

    public function revoke(Request $request, Collector $collector): RedirectResponse
    {
        $this->requireVisible($request, $collector);
        $this->requirePermission($request, 'collectors.manage');
        $this->tokens->revokeAll($collector);
        $collector->forceFill(['status' => 'revoked'])->save();
        $this->audit->log('collector.revoked', $collector);

        return back()->with('status', __('collectors.revoked'));
    }

    public function toggle(Request $request, Collector $collector): RedirectResponse
    {
        $this->requireVisible($request, $collector);
        $this->requirePermission($request, 'collectors.manage');
        $status = match ($collector->status) {
            'disabled' => $collector->registered_at ? 'active' : 'pending',
            'revoked' => 'revoked',
            default => 'disabled',
        };
        $collector->forceFill(['status' => $status])->save();
        $this->audit->log('collector.status_changed', $collector, ['status' => $status]);

        return back()->with('status', __('ui.saved'));
    }

    /**
     * @return array<string,mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'site_id' => ['required', 'integer', 'exists:sites,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'buffer_days' => ['required', 'integer', 'min:1', 'max:365'],
            'buffer_max_mb' => ['required', 'integer', 'min:64', 'max:102400'],
            'batch_size' => ['required', 'integer', 'min:10', 'max:'.(int) config('ogm.collector.max_batch_records')],
            'sync_parallelism' => ['required', 'integer', 'min:1', 'max:4'],
            'heartbeat_interval' => ['required', 'integer', 'min:10', 'max:600'],
        ]);
        $site = Site::findOrFail($data['site_id']);
        $this->requireTenant($request, (int) $site->customer_id, (int) $site->id);
        $data['customer_id'] = $site->customer_id;

        return $data;
    }

    private function compose(Collector $collector, ?string $token): string
    {
        $image = config('ogm.collector.image').':'.(preg_match('/^\d+\.\d+\.\d+/', (string) config('app.version')) ? config('app.version') : 'latest');

        return view('collectors.compose', [
            'image' => $image,
            'serverUrl' => rtrim((string) config('app.url'), '/'),
            'token' => $token ?? '<REGISTRATION_TOKEN>',
            'collector' => $collector,
        ])->render();
    }
}

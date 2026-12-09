<?php

namespace App\Http\Controllers\Web\Notifications;

use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\NotificationRecipientAssignment;
use App\Models\NotificationTemplate;
use App\Models\ReportRun;
use App\Models\ReportSchedule;
use App\Models\Site;
use App\Models\TransportProfile;
use App\Services\AuditLogger;
use App\Services\Notifications\TestNotificationService;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\ReportPresenter;
use App\Services\Reports\ReportScheduler;
use App\Services\Reports\ReportService;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportScheduleController extends NotificationAreaController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->requirePermission($request, 'reports.view');
        $user = $this->user($request);

        return view('notifications.reports.index', [
            'schedules' => ReportSchedule::query()->visibleTo($user)->with(['customer', 'site', 'firewall', 'gateway', 'transportProfile'])->orderBy('name')->get(),
            'runs' => ReportRun::query()->visibleTo($user)->with('schedule')->orderByDesc('id')->limit(50)->get(),
            'canManage' => $user->can('reports.manage'),
            'canGenerate' => $user->can('reports.generate'),
        ]);
    }

    public function create(Request $request): View
    {
        $this->requirePermission($request, 'reports.manage');

        return $this->form($request, new ReportSchedule([
            'interval' => 'monthly', 'send_time' => '07:00', 'timezone' => $this->user($request)->displayTimezone(),
            'locale' => $this->user($request)->locale ?? 'de', 'formats' => ['html', 'pdf'], 'is_enabled' => true,
        ]));
    }

    public function edit(Request $request, ReportSchedule $schedule): View
    {
        $this->requireVisible($request, $schedule);
        $this->requirePermission($request, 'reports.manage');

        return $this->form($request, $schedule);
    }

    private function form(Request $request, ReportSchedule $schedule): View
    {
        $user = $this->user($request);

        return view('notifications.reports.form', [
            'schedule' => $schedule,
            'assignments' => $this->assignmentTokens(NotificationRecipientAssignment::REPORT, $schedule->id)[0] ?? [],
            'recipientOptions' => $this->recipientOptions($request),
            'customers' => $this->customers($request),
            'sites' => $this->sites($request),
            'firewalls' => Firewall::query()->visibleTo($user)->orderBy('name')->get(['id', 'name', 'customer_id']),
            'gateways' => Gateway::query()->visibleTo($user)->with('firewall:id,name')->orderBy('name')->get(['id', 'name', 'firewall_id']),
            'profiles' => TransportProfile::query()->visibleTo($user)->whereIn('method', TransportProfile::MAIL_METHODS)->orderBy('name')->get(),
            'templateSets' => NotificationTemplate::query()->visibleTo($user)->distinct()->orderBy('set_name')->pluck('set_name')->push('default')->unique()->values(),
            'timezones' => DateTimeZone::listIdentifiers(),
            'unrestricted' => $this->unrestricted($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'reports.manage');
        $schedule = new ReportSchedule;
        $this->save($request, $schedule);
        $this->audit->log('report_schedule.created', $schedule, ['name' => $schedule->name, 'interval' => $schedule->interval]);

        return redirect()->route('notifications.reports.index')->with('status', __('ui.saved'));
    }

    public function update(Request $request, ReportSchedule $schedule): RedirectResponse
    {
        $this->requireVisible($request, $schedule);
        $this->requirePermission($request, 'reports.manage');
        $this->save($request, $schedule);
        $this->audit->log('report_schedule.updated', $schedule, ['name' => $schedule->name, 'interval' => $schedule->interval]);

        return redirect()->route('notifications.reports.index')->with('status', __('ui.saved'));
    }

    public function destroy(Request $request, ReportSchedule $schedule): RedirectResponse
    {
        $this->requireVisible($request, $schedule);
        $this->requirePermission($request, 'reports.manage');
        $this->audit->log('report_schedule.deleted', $schedule, ['name' => $schedule->name]);
        DB::transaction(function () use ($schedule) {
            NotificationRecipientAssignment::query()->where('assignable_type', NotificationRecipientAssignment::REPORT)->where('assignable_id', $schedule->id)->delete();
            $schedule->delete();
        });

        return back()->with('status', __('ui.deleted'));
    }

    /**
     * Generates a test report for the previous period now; optionally sends it to one address
     * (marked as test) or to the configured recipients.
     */
    public function generate(Request $request, ReportSchedule $schedule, ReportScheduler $scheduler, ReportService $reports, TestNotificationService $tests): RedirectResponse
    {
        $this->requireVisible($request, $schedule);
        $this->requirePermission($request, 'reports.generate');
        $data = $request->validate([
            'mode' => ['required', Rule::in(['download', 'address', 'recipients'])],
            'address' => ['nullable', 'required_if:mode,address', 'email:rfc'],
        ]);
        if ($data['mode'] === 'address' && ! $tests->allowedAddress($this->user($request), (string) $data['address'])) {
            return back()->withErrors(['address' => __('Test messages may only be sent to your own address or to configured recipients.')]);
        }
        if ($data['mode'] === 'recipients') {
            $this->requirePermission($request, 'reports.manage');
        }
        $run = $scheduler->createRun($schedule, CarbonImmutable::now('UTC'), $data['mode'] !== 'recipients');
        if ($run === null) {
            return back()->withErrors(['mode' => __('A report for this period has already been generated.')]);
        }
        $run->forceFill(['status' => 'pending', 'files' => null])->save();
        $reports->generate($run, false);
        if ($run->status === 'failed') {
            return back()->withErrors(['mode' => __('Report generation failed: :error', ['error' => $run->error])]);
        }
        if ($data['mode'] === 'address') {
            $reports->queueDeliveries($run, strtolower((string) $data['address']));
        } elseif ($data['mode'] === 'recipients') {
            $reports->queueDeliveries($run);
        }
        $this->audit->log('report.generated', $schedule, ['run_id' => $run->id, 'mode' => $data['mode']]);

        return back()->with('status', __('Report generated.'))->with('report_run', $run->id);
    }

    public function download(Request $request, ReportRun $run, string $format): StreamedResponse
    {
        $this->requireVisible($request, $run);
        $this->requirePermission($request, 'reports.view');
        $file = collect($run->files ?? [])->firstWhere('format', $format);
        abort_if($file === null || ! Storage::disk(ReportPresenter::DISK)->exists($file['path']), 404);

        return Storage::disk(ReportPresenter::DISK)->download($file['path'], $file['name'], ['Content-Type' => $file['mime']]);
    }

    public function show(Request $request, ReportRun $run, ReportService $reports): Response
    {
        $this->requireVisible($request, $run);
        $this->requirePermission($request, 'reports.view');
        abort_if($run->schedule === null || $run->summary === null, 404);

        // Rendered report HTML; shown in a sandboxed frame without scripts.
        return response($reports->html($run), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data: https: http:; sandbox",
        ]);
    }

    private function save(Request $request, ReportSchedule $schedule): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'firewall_id' => ['nullable', 'integer', 'exists:firewalls,id'],
            'gateway_id' => ['nullable', 'integer', 'exists:gateways,id'],
            'interval' => ['required', Rule::in(ReportSchedule::INTERVALS)],
            'send_time' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'timezone:all'],
            'locale' => ['required', Rule::in(['de', 'en'])],
            'formats' => ['required', 'array', 'min:1'],
            'formats.*' => [Rule::in(ReportSchedule::FORMATS)],
            'metrics' => ['array'],
            'metrics.*' => [Rule::in(ReportSchedule::METRICS)],
            'transport_profile_id' => ['nullable', 'integer'],
            'template_set' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'recipients' => ['array'],
        ]);
        $user = $this->user($request);
        $customerId = $schedule->exists && ! $this->unrestricted($request)
            ? $schedule->customer_id
            : $this->ownerCustomer($request, $data['customer_id'] ?? null);

        $scope = ['site_id' => null, 'firewall_id' => null, 'gateway_id' => null];
        if (! empty($data['site_id'])) {
            $site = Site::query()->visibleTo($user)->find($data['site_id']);
            $this->belongs($site?->customer_id, $customerId, 'site_id');
            $scope['site_id'] = (int) $data['site_id'];
        }
        if (! empty($data['firewall_id'])) {
            $firewall = Firewall::query()->visibleTo($user)->find($data['firewall_id']);
            $this->belongs($firewall?->customer_id, $customerId, 'firewall_id');
            $scope['firewall_id'] = (int) $data['firewall_id'];
        }
        if (! empty($data['gateway_id'])) {
            $gateway = Gateway::query()->visibleTo($user)->find($data['gateway_id']);
            $this->belongs($gateway ? Firewall::query()->whereKey($gateway->firewall_id)->value('customer_id') : null, $customerId, 'gateway_id');
            $scope['gateway_id'] = (int) $data['gateway_id'];
        }
        $profileId = $data['transport_profile_id'] ?? null;
        if ($profileId !== null) {
            $profile = TransportProfile::query()->visibleTo($user)->whereIn('method', TransportProfile::MAIL_METHODS)->find($profileId);
            if ($profile === null || ($profile->customer_id !== null && (int) $profile->customer_id !== (int) $customerId)) {
                throw ValidationException::withMessages(['transport_profile_id' => __('Invalid sending profile.')]);
            }
        }

        DB::transaction(function () use ($schedule, $data, $scope, $customerId, $profileId, $request) {
            $changedTiming = ! $schedule->exists || $schedule->interval !== $data['interval'] || $schedule->send_time !== $data['send_time'] || $schedule->timezone !== $data['timezone'];
            $schedule->fill($scope + [
                'name' => $data['name'],
                'customer_id' => $customerId,
                'interval' => $data['interval'],
                'send_time' => $data['send_time'],
                'timezone' => $data['timezone'],
                'locale' => $data['locale'],
                'formats' => array_values(array_unique(array_merge(['html'], $data['formats']))),
                'metrics' => array_values($data['metrics'] ?? []) ?: null,
                'transport_profile_id' => $profileId,
                'template_set' => ($data['template_set'] ?? '') !== '' ? $data['template_set'] : null,
                'is_enabled' => $request->boolean('is_enabled'),
            ]);
            if ($changedTiming) {
                $schedule->forceFill(['next_run_at' => ReportPeriod::nextRun($data['interval'], $data['send_time'], $data['timezone'], CarbonImmutable::now('UTC'))]);
            }
            $schedule->save();
            $this->syncAssignments($request, NotificationRecipientAssignment::REPORT, $schedule->id, 0, $customerId, (array) $request->input('recipients', []));
        });
    }

    private function belongs(mixed $objectCustomer, ?int $customerId, string $field): void
    {
        if ($objectCustomer === null || $customerId === null || (int) $objectCustomer !== $customerId) {
            throw ValidationException::withMessages([$field => __('The selection does not belong to the customer.')]);
        }
    }
}

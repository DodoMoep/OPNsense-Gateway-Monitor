<?php

namespace App\Http\Controllers\Web\Notifications;

use App\Models\Collector;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayGroup;
use App\Models\NotificationRecipientAssignment;
use App\Models\NotificationRule;
use App\Models\NotificationTemplate;
use App\Models\Site;
use App\Models\TransportProfile;
use App\Services\AuditLogger;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class NotificationRuleController extends NotificationAreaController
{
    public const MAX_ESCALATION_STEPS = 3;

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->requirePermission($request, 'notifications.view');
        $user = $this->user($request);

        return view('notifications.rules.index', [
            'rules' => NotificationRule::query()->visibleTo($user)
                ->with(['customer', 'site', 'firewall', 'gateway', 'gatewayGroup', 'collector', 'transportProfile', 'webhooks', 'assignments.recipient', 'assignments.group'])
                ->orderByRaw('customer_id IS NOT NULL')->orderBy('name')->get(),
            'canManage' => $user->can('notifications.manage'),
        ]);
    }

    public function create(Request $request): View
    {
        $this->requirePermission($request, 'notifications.manage');

        return $this->form($request, new NotificationRule([
            'is_enabled' => true, 'min_severity' => 'warning', 'event_types' => [],
            'min_duration_seconds' => (int) config('ogm.notifications.default_min_duration_seconds', 60),
            'repeat_interval_seconds' => 0, 'notify_recovery' => true, 'send_offline_summary' => true,
            'correlation_enabled' => true, 'respect_maintenance' => true,
        ]));
    }

    public function edit(Request $request, NotificationRule $rule): View
    {
        $this->requireVisible($request, $rule);
        $this->requirePermission($request, 'notifications.manage');

        return $this->form($request, $rule);
    }

    private function form(Request $request, NotificationRule $rule): View
    {
        $user = $this->user($request);

        return view('notifications.rules.form', [
            'rule' => $rule,
            'assignments' => $this->assignmentTokens(NotificationRecipientAssignment::RULE, $rule->id),
            'recipientOptions' => $this->recipientOptions($request),
            'customers' => $this->customers($request),
            'sites' => $this->sites($request),
            'firewalls' => Firewall::query()->visibleTo($user)->orderBy('name')->get(['id', 'name', 'customer_id', 'site_id']),
            'gateways' => Gateway::query()->visibleTo($user)->with('firewall:id,name')->orderBy('name')->get(['id', 'name', 'firewall_id']),
            'groups' => GatewayGroup::query()->visibleTo($user)->with('firewall:id,name')->orderBy('name')->get(['id', 'name', 'firewall_id']),
            'collectors' => Collector::query()->visibleTo($user)->orderBy('name')->get(['id', 'name', 'customer_id']),
            'mailProfiles' => TransportProfile::query()->visibleTo($user)->whereIn('method', TransportProfile::MAIL_METHODS)->orderBy('name')->get(),
            'webhookProfiles' => TransportProfile::query()->visibleTo($user)->where('method', TransportProfile::WEBHOOK)->orderBy('name')->get(),
            'templateSets' => NotificationTemplate::query()->visibleTo($user)->distinct()->orderBy('set_name')->pluck('set_name')->push('default')->unique()->values(),
            'eventTypes' => Event::TYPES,
            'unrestricted' => $this->unrestricted($request),
            'timezones' => DateTimeZone::listIdentifiers(),
            'maxSteps' => self::MAX_ESCALATION_STEPS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'notifications.manage');
        $rule = new NotificationRule;
        $data = $this->save($request, $rule);
        $this->audit->log('notification_rule.created', $rule, $data);

        return redirect()->route('notifications.rules.index')->with('status', __('ui.saved'));
    }

    public function update(Request $request, NotificationRule $rule): RedirectResponse
    {
        $this->requireVisible($request, $rule);
        $this->requirePermission($request, 'notifications.manage');
        $data = $this->save($request, $rule);
        $this->audit->log('notification_rule.updated', $rule, $data);

        return redirect()->route('notifications.rules.index')->with('status', __('ui.saved'));
    }

    public function destroy(Request $request, NotificationRule $rule): RedirectResponse
    {
        $this->requireVisible($request, $rule);
        $this->requirePermission($request, 'notifications.manage');
        $this->audit->log('notification_rule.deleted', $rule, ['name' => $rule->name]);
        DB::transaction(function () use ($rule) {
            NotificationRecipientAssignment::query()->where('assignable_type', NotificationRecipientAssignment::RULE)->where('assignable_id', $rule->id)->delete();
            $rule->delete();
        });

        return back()->with('status', __('ui.deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function save(Request $request, NotificationRule $rule): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'firewall_id' => ['nullable', 'integer', 'exists:firewalls,id'],
            'gateway_id' => ['nullable', 'integer', 'exists:gateways,id'],
            'gateway_group_id' => ['nullable', 'integer', 'exists:gateway_groups,id'],
            'collector_id' => ['nullable', 'integer', 'exists:collectors,id'],
            'event_types' => ['array'],
            'event_types.*' => [Rule::in(Event::TYPES)],
            'min_severity' => ['required', Rule::in(['info', 'warning', 'critical'])],
            'min_duration_seconds' => ['required', 'integer', 'min:0', 'max:86400'],
            'repeat_interval_minutes' => ['nullable', 'integer', 'min:0', 'max:10080'],
            'correlation_window_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'transport_profile_id' => ['nullable', 'integer'],
            'webhooks' => ['array'],
            'webhooks.*' => ['integer'],
            'template_set' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'locale' => ['nullable', Rule::in(['de', 'en'])],
            'windows' => ['array', 'max:5'],
            'windows.*.days' => ['array'],
            'windows.*.days.*' => ['integer', 'min:1', 'max:7'],
            'windows.*.from' => ['nullable', 'date_format:H:i'],
            'windows.*.to' => ['nullable', 'date_format:H:i'],
            'window_timezone' => ['nullable', 'timezone:all'],
            'steps' => ['array', 'max:'.self::MAX_ESCALATION_STEPS],
            'steps.*.after_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'steps.*.webhooks' => ['array'],
            'steps.*.webhooks.*' => ['integer'],
            'recipients' => ['array'],
        ]);
        $user = $this->user($request);
        $customerId = $rule->exists && ! $this->unrestricted($request)
            ? $rule->customer_id
            : $this->ownerCustomer($request, $data['customer_id'] ?? null);
        $scope = $this->scope($request, $data, $customerId);

        $profileId = $data['transport_profile_id'] ?? null;
        if ($profileId !== null && ! $this->usableProfile((int) $profileId, $customerId, $request, TransportProfile::MAIL_METHODS)) {
            throw ValidationException::withMessages(['transport_profile_id' => __('Invalid sending profile.')]);
        }
        $webhooks = array_values(array_filter(array_map('intval', $data['webhooks'] ?? []), fn ($id) => $this->usableProfile($id, $customerId, $request, [TransportProfile::WEBHOOK])));

        $windows = [];
        foreach ($data['windows'] ?? [] as $window) {
            if (! empty($window['days']) && ! empty($window['from']) && ! empty($window['to'])) {
                $windows[] = ['days' => array_values(array_map('intval', $window['days'])), 'from' => $window['from'], 'to' => $window['to']];
            }
        }
        $steps = [];
        foreach (array_values($data['steps'] ?? []) as $step) {
            if (! empty($step['after_minutes'])) {
                $steps[] = [
                    'after_seconds' => (int) $step['after_minutes'] * 60,
                    'webhook_profile_ids' => array_values(array_filter(array_map('intval', $step['webhooks'] ?? []), fn ($id) => $this->usableProfile($id, $customerId, $request, [TransportProfile::WEBHOOK]))),
                ];
            }
        }

        $attributes = $scope + [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'customer_id' => $customerId,
            'event_types' => array_values($data['event_types'] ?? []),
            'min_severity' => $data['min_severity'],
            'min_duration_seconds' => (int) $data['min_duration_seconds'],
            'repeat_interval_seconds' => (int) ($data['repeat_interval_minutes'] ?? 0) * 60,
            'correlation_enabled' => $request->boolean('correlation_enabled'),
            'correlation_window_seconds' => isset($data['correlation_window_seconds']) ? (int) $data['correlation_window_seconds'] : null,
            'immediate_critical' => $request->boolean('immediate_critical'),
            'respect_maintenance' => $request->boolean('respect_maintenance'),
            'notify_recovery' => $request->boolean('notify_recovery'),
            'include_historical' => $request->boolean('include_historical'),
            'send_offline_summary' => $request->boolean('send_offline_summary'),
            'is_enabled' => $request->boolean('is_enabled'),
            'transport_profile_id' => $profileId,
            'template_set' => ($data['template_set'] ?? '') !== '' ? $data['template_set'] : null,
            'locale' => $data['locale'] ?? null,
            'time_windows' => $windows !== [] ? ['timezone' => $data['window_timezone'] ?? $user->displayTimezone(), 'windows' => $windows] : null,
            'escalation_steps' => $steps !== [] ? $steps : null,
        ];

        DB::transaction(function () use ($rule, $attributes, $webhooks, $request, $customerId, $steps) {
            $rule->fill($attributes)->save();
            $rule->webhooks()->sync($webhooks);
            $recipients = (array) $request->input('recipients', []);
            for ($step = 0; $step <= self::MAX_ESCALATION_STEPS; $step++) {
                $input = $step === 0 || $step <= count($steps) ? (array) ($recipients[$step] ?? []) : [];
                $this->syncAssignments($request, NotificationRecipientAssignment::RULE, $rule->id, $step, $customerId, $input);
            }
        });

        return $attributes + ['webhooks' => $webhooks];
    }

    /**
     * Scope objects must be visible and belong to the rule's customer.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int|null>
     */
    private function scope(Request $request, array $data, ?int $customerId): array
    {
        $user = $this->user($request);
        $checks = [
            'site_id' => [Site::class, 'customer_id'],
            'firewall_id' => [Firewall::class, 'customer_id'],
            'collector_id' => [Collector::class, 'customer_id'],
        ];
        $scope = ['site_id' => null, 'firewall_id' => null, 'gateway_id' => null, 'gateway_group_id' => null, 'collector_id' => null];
        foreach ($checks as $field => [$class, $column]) {
            if (! empty($data[$field])) {
                $model = $class::query()->visibleTo($user)->find($data[$field]);
                if ($model === null || $customerId === null || (int) $model->{$column} !== $customerId) {
                    throw ValidationException::withMessages([$field => __('The selection does not belong to the customer.')]);
                }
                $scope[$field] = (int) $model->id;
            }
        }
        foreach (['gateway_id' => Gateway::class, 'gateway_group_id' => GatewayGroup::class] as $field => $class) {
            if (! empty($data[$field])) {
                $model = $class::query()->visibleTo($user)->find($data[$field]);
                $firewall = $model ? Firewall::query()->find($model->firewall_id) : null;
                if ($model === null || $firewall === null || $customerId === null || (int) $firewall->customer_id !== $customerId) {
                    throw ValidationException::withMessages([$field => __('The selection does not belong to the customer.')]);
                }
                $scope[$field] = (int) $model->id;
            }
        }

        return $scope;
    }

    /**
     * @param  list<string>  $methods
     */
    private function usableProfile(int $id, ?int $customerId, Request $request, array $methods): bool
    {
        $profile = TransportProfile::query()->visibleTo($this->user($request))->whereIn('method', $methods)->find($id);

        return $profile !== null && ($profile->customer_id === null || (int) $profile->customer_id === (int) $customerId);
    }
}

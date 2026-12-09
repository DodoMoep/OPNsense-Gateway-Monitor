<?php

namespace App\Http\Controllers\Web;

use App\Jobs\SendNotification;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use App\Models\Site;
use App\Security\BlockedTargetException;
use App\Security\TargetGuard;
use App\Services\AuditLogger;
use App\Services\Notifications\ChannelSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class NotificationController extends WebController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->requirePermission($request, 'monitoring.view');
        $user = $this->user($request);

        return view('notifications.index', [
            'channels' => NotificationChannel::query()->visibleTo($user)->with('customer')->orderBy('name')->get(),
            'rules' => NotificationRule::query()->visibleTo($user)->with(['channels', 'customer', 'site', 'firewall', 'gateway', 'escalationChannel'])->orderBy('name')->get(),
            'deliveries' => NotificationDelivery::query()
                ->whereIn('notification_channel_id', NotificationChannel::query()->visibleTo($user)->select('id'))
                ->with(['channel', 'event', 'rule'])->orderByDesc('id')->limit(300)->get(),
            'customers' => $this->customers($request),
            'sites' => $this->sites($request),
            'firewalls' => Firewall::query()->visibleTo($user)->orderBy('name')->get(['id', 'name', 'customer_id']),
            'gateways' => Gateway::query()->visibleTo($user)->with('firewall:id,name')->orderBy('name')->get(['id', 'name', 'firewall_id']),
            'eventTypes' => Event::TYPES,
            'canManage' => $user->can('notifications.manage'),
        ]);
    }

    public function storeChannel(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'notifications.manage');
        $channel = NotificationChannel::create($this->channelData($request));
        $this->audit->log('notification_channel.created', $channel, ['name' => $channel->name, 'type' => $channel->type]);

        return back()->with('status', __('ui.saved'));
    }

    public function updateChannel(Request $request, NotificationChannel $channel): RedirectResponse
    {
        $this->requireVisible($request, $channel);
        $this->requirePermission($request, 'notifications.manage');
        $data = $this->channelData($request, $channel);
        $channel->fill($data)->save();
        $this->audit->log('notification_channel.updated', $channel, ['name' => $channel->name]);

        return back()->with('status', __('ui.saved'));
    }

    public function destroyChannel(Request $request, NotificationChannel $channel): RedirectResponse
    {
        $this->requireVisible($request, $channel);
        $this->requirePermission($request, 'notifications.manage');
        $this->audit->log('notification_channel.deleted', $channel, ['name' => $channel->name]);
        $channel->delete();

        return back()->with('status', __('ui.deleted'));
    }

    public function testChannel(Request $request, NotificationChannel $channel): RedirectResponse
    {
        $this->requireVisible($request, $channel);
        $this->requirePermission($request, 'notifications.manage');
        $delivery = NotificationDelivery::create([
            'notification_channel_id' => $channel->id,
            'kind' => 'test',
            'dedup_key' => 'test:'.$channel->id.':'.Str::uuid7(),
            'status' => 'pending',
            'scheduled_for' => now(),
        ]);
        SendNotification::dispatch($delivery->id);

        return back()->with('status', __('notifications.test_queued'));
    }

    public function storeRule(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'notifications.manage');
        [$data, $channels] = $this->ruleData($request);
        $rule = NotificationRule::create($data);
        $rule->channels()->sync($channels);
        $this->audit->log('notification_rule.created', $rule, $data);

        return back()->with('status', __('ui.saved'));
    }

    public function updateRule(Request $request, NotificationRule $rule): RedirectResponse
    {
        $this->requireVisible($request, $rule);
        $this->requirePermission($request, 'notifications.manage');
        [$data, $channels] = $this->ruleData($request);
        $rule->fill($data)->save();
        $rule->channels()->sync($channels);
        $this->audit->log('notification_rule.updated', $rule, $data);

        return back()->with('status', __('ui.saved'));
    }

    public function destroyRule(Request $request, NotificationRule $rule): RedirectResponse
    {
        $this->requireVisible($request, $rule);
        $this->requirePermission($request, 'notifications.manage');
        $this->audit->log('notification_rule.deleted', $rule, ['name' => $rule->name]);
        $rule->delete();

        return back()->with('status', __('ui.deleted'));
    }

    /**
     * @return array<string,mixed>
     */
    private function channelData(Request $request, ?NotificationChannel $existing = null): array
    {
        $data = $request->validate([
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(ChannelSender::TYPES)],
            'recipients' => ['nullable', 'required_if:type,email', 'string', 'max:2000'],
            'url' => ['nullable', 'required_if:type,webhook', 'url:https,http', 'max:500'],
            'secret' => ['nullable', 'string', 'max:255'],
            'is_enabled' => ['nullable', 'boolean'],
        ]);
        $this->scopeCustomer($request, $data['customer_id'] ?? null);

        $config = $existing?->config ?? [];
        if ($data['type'] === 'email') {
            $recipients = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $data['recipients']) ?: [])));
            foreach ($recipients as $address) {
                if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages(['recipients' => __('notifications.invalid_recipient', ['address' => $address])]);
                }
            }
            $config = ['recipients' => $recipients];
        } else {
            try {
                app(TargetGuard::class)->check((string) $data['url'], (bool) config('ogm.security.webhook_allow_private'));
            } catch (BlockedTargetException $e) {
                throw ValidationException::withMessages(['url' => __('firewalls.target_blocked', ['reason' => $e->reason])]);
            }
            $config = ['url' => $data['url'], 'secret' => filled($data['secret'] ?? null) ? $data['secret'] : ($config['secret'] ?? null)];
        }

        return [
            'customer_id' => $data['customer_id'] ?? null,
            'name' => $data['name'],
            'type' => $data['type'],
            'config' => $config,
            'is_enabled' => $request->boolean('is_enabled', true),
        ];
    }

    /**
     * @return array{0: array<string,mixed>, 1: list<int>}
     */
    private function ruleData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'firewall_id' => ['nullable', 'integer', 'exists:firewalls,id'],
            'gateway_id' => ['nullable', 'integer', 'exists:gateways,id'],
            'event_types' => ['nullable', 'array'],
            'event_types.*' => [Rule::in(Event::TYPES)],
            'min_severity' => ['required', Rule::in(['info', 'warning', 'critical'])],
            'min_duration_seconds' => ['required', 'integer', 'min:0', 'max:86400'],
            'repeat_interval_seconds' => ['required', 'integer', 'min:0', 'max:604800'],
            'escalation_after_seconds' => ['nullable', 'integer', 'min:60', 'max:604800'],
            'escalation_channel_id' => ['nullable', 'integer', 'exists:notification_channels,id'],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['integer', 'exists:notification_channels,id'],
        ]);
        $user = $this->user($request);
        $this->scopeCustomer($request, $data['customer_id'] ?? null);

        // Narrower scopes must be consistent with the customer and visible to the user.
        if (! empty($data['site_id'])) {
            $site = Site::query()->visibleTo($user)->findOrFail($data['site_id']);
            $data['customer_id'] = $site->customer_id;
        }
        if (! empty($data['firewall_id'])) {
            $firewall = Firewall::query()->visibleTo($user)->findOrFail($data['firewall_id']);
            $data['customer_id'] = $firewall->customer_id;
            $data['site_id'] = $firewall->site_id;
        }
        if (! empty($data['gateway_id'])) {
            $gateway = Gateway::query()->visibleTo($user)->with('firewall')->findOrFail($data['gateway_id']);
            $data['firewall_id'] = $gateway->firewall_id;
            $data['customer_id'] = $gateway->firewall->customer_id;
            $data['site_id'] = $gateway->firewall->site_id;
        }
        $channels = NotificationChannel::query()->visibleTo($user)->whereIn('id', $data['channels'])->pluck('id')->all();
        if ($channels === []) {
            throw ValidationException::withMessages(['channels' => __('validation.required', ['attribute' => 'channels'])]);
        }
        if (! empty($data['escalation_channel_id'])) {
            NotificationChannel::query()->visibleTo($user)->findOrFail($data['escalation_channel_id']);
        }
        unset($data['channels']);
        $data['event_types'] = array_values($data['event_types'] ?? []);
        foreach (['notify_recovery', 'include_historical', 'send_offline_summary', 'is_enabled'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }

        return [$data, $channels];
    }

    private function scopeCustomer(Request $request, ?int $customerId): void
    {
        if ($customerId === null) {
            // Global channels/rules are reserved to super administrators.
            abort_unless($this->user($request)->tenantScope()->unrestricted, 403);

            return;
        }
        $this->requireTenant($request, $customerId);
    }
}

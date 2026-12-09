<?php

namespace App\Http\Controllers\Web\Notifications;

use App\Models\NotificationTemplate;
use App\Models\NotificationTemplateVersion;
use App\Models\TransportProfile;
use App\Services\AuditLogger;
use App\Services\Notifications\Format;
use App\Services\Notifications\MessageComposer;
use App\Services\Notifications\Templates\HtmlSanitizer;
use App\Services\Notifications\Templates\SampleData;
use App\Services\Notifications\Templates\TemplateEngine;
use App\Services\Notifications\Templates\TemplateException;
use App\Services\Notifications\Templates\TemplateRenderer;
use App\Services\Notifications\Templates\TemplateRepository;
use App\Services\Notifications\TestNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Template overrides per customer, template set and language with version history.
 * Built-in defaults stay untouched; "reset" deactivates the override.
 */
class NotificationTemplateController extends NotificationAreaController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TemplateRepository $repository,
        private readonly TemplateEngine $engine,
        private readonly HtmlSanitizer $sanitizer,
    ) {}

    public function index(Request $request): View
    {
        $this->requirePermission($request, 'notification-templates.view');
        $user = $this->user($request);

        return view('notifications.templates.index', [
            'templates' => NotificationTemplate::query()->visibleTo($user)->with('customer')
                ->orderBy('set_name')->orderBy('template_key')->orderBy('locale')->get(),
            'keys' => NotificationTemplate::KEYS,
            'locales' => NotificationTemplate::LOCALES,
            'customers' => $this->customers($request),
            'canManage' => $user->can('notification-templates.manage'),
            'unrestricted' => $this->unrestricted($request),
        ]);
    }

    /**
     * Editor for a new override (prefilled with the effective template) or an existing one.
     */
    public function edit(Request $request): View
    {
        $this->requirePermission($request, 'notification-templates.view');
        $user = $this->user($request);
        $data = $request->validate([
            'template' => ['nullable', 'integer'],
            'key' => ['nullable', Rule::in(NotificationTemplate::KEYS)],
            'locale' => ['nullable', Rule::in(NotificationTemplate::LOCALES)],
            'customer_id' => ['nullable', 'integer'],
            'set_name' => ['nullable', 'string', 'max:64'],
        ]);
        $template = isset($data['template']) ? NotificationTemplate::query()->visibleTo($user)->findOrFail($data['template']) : null;
        $key = $template->template_key ?? ($data['key'] ?? 'incident_opened');
        $locale = $template->locale ?? ($data['locale'] ?? 'de');
        $customerId = $template ? $template->customer_id : (isset($data['customer_id']) ? (int) $data['customer_id'] : null);
        if ($customerId !== null) {
            $this->requireTenant($request, $customerId);
        }
        $set = $template->set_name ?? ($data['set_name'] ?? 'default');
        $effective = $template
            ? ['subject' => $template->subject, 'html' => $template->body_html, 'text' => $template->body_text, 'source' => 'override']
            : $this->repository->resolve($customerId, $set, $key, $locale);

        return view('notifications.templates.edit', [
            'template' => $template,
            'key' => $key,
            'locale' => $locale,
            'customerId' => $customerId,
            'set' => $set,
            'content' => $effective,
            'default' => $this->repository->default($key, $locale),
            'versions' => $template ? $template->versions()->with('author')->limit(30)->get() : collect(),
            'customers' => $this->customers($request),
            'profiles' => TransportProfile::query()->visibleTo($user)->whereIn('method', TransportProfile::MAIL_METHODS)->where('is_enabled', true)->orderBy('name')->get(),
            'canManage' => $user->can('notification-templates.manage'),
            'canTest' => $user->can('notifications.test'),
            'unrestricted' => $this->unrestricted($request),
            'placeholders' => self::placeholders(),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'notification-templates.manage');
        $data = $this->validated($request);
        $user = $this->user($request);
        $template = isset($data['template']) ? NotificationTemplate::query()->visibleTo($user)->findOrFail($data['template']) : null;
        $customerId = $template ? $template->customer_id : $this->ownerCustomer($request, $data['customer_id'] ?? null);

        $template = DB::transaction(function () use ($template, $data, $customerId, $user) {
            $template ??= NotificationTemplate::query()->where('template_key', $data['key'])->where('locale', $data['locale'])
                ->where('set_name', $data['set_name'])
                ->when($customerId === null, fn ($q) => $q->whereNull('customer_id'), fn ($q) => $q->where('customer_id', $customerId))
                ->first() ?? new NotificationTemplate([
                    'customer_id' => $customerId, 'template_key' => $data['key'], 'locale' => $data['locale'],
                    'set_name' => $data['set_name'], 'version' => 0,
                ]);
            $template->fill([
                'subject' => $data['subject'],
                'body_html' => $data['body_html'],
                'body_text' => $data['body_text'],
                'is_active' => true,
                'version' => (int) $template->version + 1,
                'updated_by' => $user->id,
            ])->save();
            NotificationTemplateVersion::create([
                'notification_template_id' => $template->id,
                'version' => $template->version,
                'subject' => $template->subject,
                'body_html' => $template->body_html,
                'body_text' => $template->body_text,
                'created_by' => $user->id,
                'created_at' => now(),
            ]);

            return $template;
        });
        $this->audit->log('notification_template.saved', $template, ['key' => $template->template_key, 'locale' => $template->locale, 'set' => $template->set_name, 'version' => $template->version]);

        return redirect()->route('notifications.templates.edit', ['template' => $template->id])->with('status', __('ui.saved'));
    }

    public function preview(Request $request, TemplateRenderer $renderer, MessageComposer $composer): JsonResponse
    {
        $this->requirePermission($request, 'notification-templates.view');
        $data = $request->validate([
            'key' => ['required', Rule::in(NotificationTemplate::KEYS)],
            'locale' => ['required', Rule::in(NotificationTemplate::LOCALES)],
            'subject' => ['required', 'string', 'max:255'],
            'body_html' => ['required', 'string', 'max:'.TemplateEngine::MAX_LENGTH],
            'body_text' => ['required', 'string', 'max:'.TemplateEngine::MAX_LENGTH],
        ]);
        $format = new Format($data['locale'], $this->user($request)->displayTimezone());
        $sample = array_replace_recursive($composer->common(null, $format), SampleData::build($data['key'], $format),
            ['is_test' => true, 'test_label' => __('notify.test_label', [], $data['locale'])]);
        try {
            $rendered = $renderer->render([
                'subject' => $data['subject'],
                'html' => $this->sanitizer->clean($data['body_html']),
                'text' => $data['body_text'],
            ], $sample);
        } catch (TemplateException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        }

        return new JsonResponse($rendered);
    }

    public function test(Request $request, TestNotificationService $tests): RedirectResponse
    {
        $this->requirePermission($request, 'notifications.test');
        $data = $this->validated($request) + $request->validate([
            'profile_id' => ['required', 'integer'],
            'address' => ['required', 'email:rfc'],
        ]);
        $user = $this->user($request);
        $profile = TransportProfile::query()->visibleTo($user)->findOrFail($data['profile_id']);
        if (! $tests->allowedAddress($user, $data['address'])) {
            return back()->withInput()->withErrors(['address' => __('Test messages may only be sent to your own address or to configured recipients.')]);
        }
        $key = 'ogm:notify-test:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, (int) config('ogm.notifications.test_limit_per_hour', 20))) {
            return back()->withInput()->withErrors(['address' => __('Too many test messages. Please wait a moment.')]);
        }
        RateLimiter::hit($key, 3600);
        $delivery = $tests->send($profile, $data['address'], $profile->customer_id, $data['locale'], [
            'sample_key' => $data['key'],
            'draft' => ['subject' => $data['subject'], 'html' => $data['body_html'], 'text' => $data['body_text']],
        ]);

        return back()->withInput()->with('test_result', [
            'profile' => $profile->name, 'method' => $profile->method, 'ok' => $delivery->status === 'accepted',
            'status' => $delivery->status, 'delivery_id' => $delivery->id, 'error' => $delivery->error,
            'diagnostics' => $delivery->attemptHistory->last()->diagnostics ?? [],
        ]);
    }

    public function reset(Request $request, NotificationTemplate $template): RedirectResponse
    {
        $this->requireVisible($request, $template);
        $this->requirePermission($request, 'notification-templates.manage');
        $template->forceFill(['is_active' => false])->save();
        $this->audit->log('notification_template.reset', $template, ['key' => $template->template_key, 'locale' => $template->locale]);

        return redirect()->route('notifications.templates.index')->with('status', __('Template reset to the default.'));
    }

    public function activate(Request $request, NotificationTemplate $template): RedirectResponse
    {
        $this->requireVisible($request, $template);
        $this->requirePermission($request, 'notification-templates.manage');
        $template->forceFill(['is_active' => true])->save();
        $this->audit->log('notification_template.activated', $template, ['key' => $template->template_key]);

        return back()->with('status', __('ui.saved'));
    }

    public function duplicate(Request $request, NotificationTemplate $template): RedirectResponse
    {
        $this->requireVisible($request, $template);
        $this->requirePermission($request, 'notification-templates.manage');
        $data = $request->validate([
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'set_name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'locale' => ['required', Rule::in(NotificationTemplate::LOCALES)],
        ]);
        $customerId = $this->ownerCustomer($request, $data['customer_id'] ?? null);
        $exists = NotificationTemplate::query()->where('template_key', $template->template_key)->where('locale', $data['locale'])
            ->where('set_name', $data['set_name'])
            ->when($customerId === null, fn ($q) => $q->whereNull('customer_id'), fn ($q) => $q->where('customer_id', $customerId))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['set_name' => __('A template with this key, language and set already exists.')]);
        }
        $copy = $template->replicate(['version', 'updated_by']);
        $copy->fill(['customer_id' => $customerId, 'set_name' => $data['set_name'], 'locale' => $data['locale'], 'version' => 1, 'updated_by' => $this->user($request)->id])->save();
        NotificationTemplateVersion::create([
            'notification_template_id' => $copy->id, 'version' => 1, 'subject' => $copy->subject,
            'body_html' => $copy->body_html, 'body_text' => $copy->body_text, 'created_by' => $this->user($request)->id, 'created_at' => now(),
        ]);
        $this->audit->log('notification_template.duplicated', $copy, ['from' => $template->id]);

        return redirect()->route('notifications.templates.edit', ['template' => $copy->id])->with('status', __('ui.saved'));
    }

    public function restore(Request $request, NotificationTemplate $template, NotificationTemplateVersion $version): RedirectResponse
    {
        $this->requireVisible($request, $template);
        $this->requirePermission($request, 'notification-templates.manage');
        abort_unless($version->notification_template_id === $template->id, 404);
        $request->merge([
            'template' => $template->id, 'key' => $template->template_key, 'locale' => $template->locale, 'set_name' => $template->set_name,
            'subject' => $version->subject, 'body_html' => $version->body_html, 'body_text' => $version->body_text,
        ]);
        $this->audit->log('notification_template.restored', $template, ['version' => $version->version]);

        return $this->save($request);
    }

    public function destroy(Request $request, NotificationTemplate $template): RedirectResponse
    {
        $this->requireVisible($request, $template);
        $this->requirePermission($request, 'notification-templates.manage');
        $this->audit->log('notification_template.deleted', $template, ['key' => $template->template_key, 'locale' => $template->locale]);
        $template->delete();

        return redirect()->route('notifications.templates.index')->with('status', __('ui.deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'template' => ['nullable', 'integer'],
            'key' => ['required', Rule::in(NotificationTemplate::KEYS)],
            'locale' => ['required', Rule::in(NotificationTemplate::LOCALES)],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'set_name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'subject' => ['required', 'string', 'max:255', 'not_regex:/[\r\n]/'],
            'body_html' => ['required', 'string', 'max:'.TemplateEngine::MAX_LENGTH],
            'body_text' => ['required', 'string', 'max:'.TemplateEngine::MAX_LENGTH],
        ]);
        foreach (['subject', 'body_html', 'body_text'] as $field) {
            try {
                $this->engine->validate($data[$field]);
            } catch (TemplateException $e) {
                throw ValidationException::withMessages([$field => __('Template error: :error', ['error' => $e->getMessage()])]);
            }
        }
        $data['body_html'] = $this->sanitizer->clean($data['body_html']);

        return $data;
    }

    /**
     * @return array<string, string>
     */
    public static function placeholders(): array
    {
        return [
            'customer.name' => 'Kunde / customer', 'site.name' => 'Standort / site', 'scope_label' => 'Standortkürzel oder Kunde',
            'firewall.name' => 'Firewall', 'gateway.name' => 'Gateway (erstes betroffenes)', 'gateway.status' => 'Status',
            'gateway.latency' => 'Latenz', 'gateway.packet_loss' => 'Paketverlust',
            'event.type' => 'Ereignistyp (Code)', 'event.type_label' => 'Ereignistyp', 'event.severity' => 'Schweregrad (Code)',
            'event.started_at' => 'Beginn', 'event.ended_at' => 'Ende', 'event.duration' => 'Dauer', 'event.summary' => 'Beschreibung',
            'failover.previous_gateway' => 'Gateway vor dem Failover', 'failover.current_gateway' => 'Aktuelle Ersatzverbindung',
            'failover.detected' => 'Failover erkannt (Bedingung)', 'failover.failback_detected' => 'Failback erkannt (Bedingung)',
            'default_route.current' => 'Aktuelle Default-Route', 'collector.name' => 'Collector', 'collector.last_seen' => 'Collector zuletzt gesehen',
            'incident.headline' => 'Zusammenfassung', 'incident.started_at' => 'Beginn der Störung', 'incident.ended_at' => 'Ende der Störung',
            'incident.duration' => 'Dauer der Störung', 'incident.url' => 'Link zur Störung', 'dashboard.url' => 'Link zur WebGUI',
            'subject_tag' => 'KRITISCH / ENTWARNUNG / …', 'timezone' => 'Zeitzone',
            'events' => 'Liste: {{#each events}}{{time}} {{type_label}} {{summary}}{{/each}}',
            'gateways' => 'Liste: label, status_label, latency, packet_loss, outage_started_at, outage_ended_at, outage_duration',
            'replacement_routes' => 'Liste: gateway, from, to, duration', 'offline.*' => 'Offline-Rückblick', 'report.*' => 'Bericht',
        ];
    }
}

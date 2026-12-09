<?php

namespace App\Http\Controllers\Web\Notifications;

use App\Models\NotificationRecipient;
use App\Models\TransportProfile;
use App\OpnSense\CaStore;
use App\Security\BlockedTargetException;
use App\Security\TargetGuard;
use App\Services\AuditLogger;
use App\Services\Notifications\TestNotificationService;
use App\Services\Notifications\Transport\SmtpTransport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TransportProfileController extends NotificationAreaController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->requirePermission($request, 'mail-profiles.view');
        $user = $this->user($request);

        return view('notifications.profiles.index', [
            'profiles' => TransportProfile::query()->visibleTo($user)->with(['customer', 'fallback'])->orderByRaw('customer_id IS NOT NULL')->orderBy('name')->get(),
            'customers' => $this->customers($request),
            'canManage' => $user->can('mail-profiles.manage'),
            'canTest' => $user->can('notifications.test'),
            'unrestricted' => $this->unrestricted($request),
            'recipientAddresses' => NotificationRecipient::query()->visibleTo($user)->orderBy('email')->pluck('email')->unique()->values(),
        ]);
    }

    public function create(Request $request): View
    {
        $this->requirePermission($request, 'mail-profiles.manage');

        return $this->form($request, new TransportProfile(['method' => TransportProfile::SMTP, 'is_enabled' => true, 'config' => ['encryption' => 'starttls', 'port' => 587, 'verify_peer' => true]]));
    }

    public function edit(Request $request, TransportProfile $profile): View
    {
        $this->requireVisible($request, $profile);
        $this->requirePermission($request, 'mail-profiles.manage');

        return $this->form($request, $profile);
    }

    private function form(Request $request, TransportProfile $profile): View
    {
        $user = $this->user($request);

        return view('notifications.profiles.form', [
            'profile' => $profile,
            'config' => $profile->exists ? $profile->safeConfig() : $profile->settings(),
            'customers' => $this->customers($request),
            'unrestricted' => $this->unrestricted($request),
            'fallbacks' => TransportProfile::query()->visibleTo($user)->whereKeyNot($profile->id ?? 0)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, TargetGuard $guard): RedirectResponse
    {
        $this->requirePermission($request, 'mail-profiles.manage');
        $profile = new TransportProfile;
        $this->save($request, $profile, $guard);
        $this->audit->log('mail_profile.created', $profile, ['name' => $profile->name, 'method' => $profile->method]);

        return redirect()->route('notifications.profiles.index')->with('status', __('ui.saved'));
    }

    public function update(Request $request, TransportProfile $profile, TargetGuard $guard): RedirectResponse
    {
        $this->requireVisible($request, $profile);
        $this->requirePermission($request, 'mail-profiles.manage');
        $this->save($request, $profile, $guard);
        $this->audit->log('mail_profile.updated', $profile, ['name' => $profile->name, 'method' => $profile->method]);

        return redirect()->route('notifications.profiles.index')->with('status', __('ui.saved'));
    }

    public function destroy(Request $request, TransportProfile $profile): RedirectResponse
    {
        $this->requireVisible($request, $profile);
        $this->requirePermission($request, 'mail-profiles.manage');
        $this->audit->log('mail_profile.deleted', $profile, ['name' => $profile->name]);
        $profile->delete();

        return back()->with('status', __('ui.deleted'));
    }

    public function test(Request $request, TransportProfile $profile, TestNotificationService $tests): RedirectResponse
    {
        $this->requireVisible($request, $profile);
        $this->requirePermission($request, 'notifications.test');
        $user = $this->user($request);
        $data = $request->validate([
            'address' => [Rule::requiredIf($profile->isMail()), 'nullable', 'email:rfc', 'max:255'],
            'locale' => ['nullable', Rule::in(['de', 'en'])],
            'mode' => ['nullable', Rule::in(['send', 'probe'])],
        ]);
        $key = 'ogm:notify-test:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, (int) config('ogm.notifications.test_limit_per_hour', 20))) {
            return back()->withErrors(['address' => __('Too many test messages. Please wait a moment.')]);
        }
        RateLimiter::hit($key, 3600);

        if (($data['mode'] ?? 'send') === 'probe') {
            $result = $tests->probe($profile);
            $this->audit->log('mail_profile.probed', $profile, ['ok' => $result['ok']]);

            return back()->with('test_result', ['profile' => $profile->name, 'method' => $profile->method] + $result);
        }

        $address = $data['address'] ?? null;
        if ($profile->isMail() && ! $tests->allowedAddress($user, (string) $address)) {
            return back()->withErrors(['address' => __('Test messages may only be sent to your own address or to configured recipients.')]);
        }
        $delivery = $tests->send($profile, $profile->isMail() ? $address : null, $profile->customer_id, $data['locale'] ?? $user->locale ?? 'de');
        $attempt = $delivery->attemptHistory->last();
        $this->audit->log('mail_profile.tested', $profile, ['delivery_id' => $delivery->id, 'status' => $delivery->status]);

        return back()->with('test_result', [
            'profile' => $profile->name,
            'method' => $profile->method,
            'ok' => $delivery->status === 'accepted',
            'status' => $delivery->status,
            'delivery_id' => $delivery->id,
            'error' => $delivery->error,
            'diagnostics' => ($attempt->diagnostics ?? []) + array_filter([
                'http_status' => $attempt?->http_status,
                'request_id' => $attempt?->external_request_id,
                'message_id' => $attempt?->message_id,
                'duration_ms' => $attempt?->duration_ms,
            ]),
        ]);
    }

    private function save(Request $request, TransportProfile $profile, TargetGuard $guard): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'method' => ['required', Rule::in(TransportProfile::METHODS)],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'is_enabled' => ['nullable', 'boolean'],
            'is_default' => ['nullable', 'boolean'],
            'from_address' => ['nullable', 'email:rfc', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:120', 'not_regex:/[\r\n]/'],
            'reply_to' => ['nullable', 'email:rfc', 'max:255'],
            'fallback_profile_id' => ['nullable', 'integer'],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:10000'],
            // SMTP
            'smtp.use_server_settings' => ['nullable', 'boolean'],
            'smtp.host' => ['nullable', 'string', 'max:255'],
            'smtp.port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'smtp.encryption' => ['nullable', Rule::in(['starttls', 'tls', 'none'])],
            'smtp.username' => ['nullable', 'string', 'max:255'],
            'smtp.password' => ['nullable', 'string', 'max:1000'],
            'smtp.verify_peer' => ['nullable', 'boolean'],
            'smtp.ca_pem' => ['nullable', 'string', 'max:65000'],
            'smtp.timeout' => ['nullable', 'integer', 'min:3', 'max:120'],
            'smtp.local_domain' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            // Graph
            'graph.tenant_id' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'graph.client_id' => ['nullable', 'string', 'max:128'],
            'graph.auth' => ['nullable', Rule::in(['secret', 'certificate'])],
            'graph.client_secret' => ['nullable', 'string', 'max:2000'],
            'graph.certificate' => ['nullable', 'string', 'max:65000'],
            'graph.private_key' => ['nullable', 'string', 'max:65000'],
            'graph.certificate_password' => ['nullable', 'string', 'max:1000'],
            'graph.sender' => ['nullable', 'email:rfc', 'max:255'],
            'graph.save_to_sent' => ['nullable', 'boolean'],
            // Webhook
            'webhook.url' => ['nullable', 'url', 'max:2000'],
            'webhook.secret' => ['nullable', 'string', 'max:1000'],
        ]);

        $customerId = $profile->exists && ! $this->unrestricted($request)
            ? $profile->customer_id
            : $this->ownerCustomer($request, $data['customer_id'] ?? null);
        $method = $data['method'];
        $old = $profile->exists ? $profile->settings() : [];
        $config = $this->config($request, $method, $old);
        $draft = new TransportProfile(['customer_id' => $customerId, 'method' => $method, 'config' => $config]);
        $this->validateTarget($draft, $guard);

        $fallbackId = $data['fallback_profile_id'] ?? null;
        if ($fallbackId !== null) {
            $fallback = TransportProfile::query()->visibleTo($this->user($request))->find($fallbackId);
            if ($fallback === null || ($fallback->customer_id !== null && (int) $fallback->customer_id !== (int) $customerId) || $fallback->id === $profile->id) {
                throw ValidationException::withMessages(['fallback_profile_id' => __('Invalid fallback profile.')]);
            }
        }

        DB::transaction(function () use ($profile, $data, $customerId, $method, $config, $fallbackId, $request) {
            $profile->fill([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'method' => $method,
                'customer_id' => $customerId,
                'is_enabled' => $request->boolean('is_enabled'),
                'is_default' => $method !== TransportProfile::WEBHOOK && $request->boolean('is_default'),
                'from_address' => $data['from_address'] ?? null,
                'from_name' => $data['from_name'] ?? null,
                'reply_to' => $data['reply_to'] ?? null,
                'fallback_profile_id' => $fallbackId,
                'rate_limit_per_minute' => $data['rate_limit_per_minute'] ?? null,
                'config' => $config,
            ])->save();
            if ($profile->is_default) {
                TransportProfile::query()->whereKeyNot($profile->id)
                    ->when($customerId === null, fn ($q) => $q->whereNull('customer_id'), fn ($q) => $q->where('customer_id', $customerId))
                    ->update(['is_default' => false]);
            }
        });
    }

    /**
     * Method specific configuration. Empty secret fields keep the stored value
     * ("clear" checkbox removes it).
     *
     * @param  array<string, mixed>  $old
     * @return array<string, mixed>
     */
    private function config(Request $request, string $method, array $old): array
    {
        $in = (array) $request->input($method, []);
        $secret = function (string $key) use ($in, $old, $request, $method) {
            if ($request->boolean($method.'_clear_'.$key)) {
                return '';
            }
            $value = (string) ($in[$key] ?? '');

            return $value !== '' ? $value : (string) ($old[$key] ?? '');
        };

        return match ($method) {
            TransportProfile::SMTP => [
                'use_server_settings' => $request->boolean('smtp.use_server_settings'),
                'host' => trim((string) ($in['host'] ?? '')),
                'port' => (int) ($in['port'] ?? 587),
                'encryption' => (string) ($in['encryption'] ?? 'starttls'),
                'username' => (string) ($in['username'] ?? ''),
                'password' => $secret('password'),
                'verify_peer' => $request->boolean('smtp.verify_peer'),
                'ca_pem' => trim((string) ($in['ca_pem'] ?? '')),
                'timeout' => (int) ($in['timeout'] ?? 20),
                'local_domain' => (string) ($in['local_domain'] ?? ''),
            ],
            TransportProfile::GRAPH => [
                'tenant_id' => trim((string) ($in['tenant_id'] ?? '')),
                'client_id' => trim((string) ($in['client_id'] ?? '')),
                'auth' => (string) ($in['auth'] ?? 'secret'),
                'client_secret' => $secret('client_secret'),
                'certificate' => trim((string) ($in['certificate'] ?? '')) ?: (string) ($old['certificate'] ?? ''),
                'private_key' => $secret('private_key'),
                'certificate_password' => $secret('certificate_password'),
                'sender' => strtolower(trim((string) ($in['sender'] ?? ''))),
                'save_to_sent' => $request->boolean('graph.save_to_sent'),
            ],
            default => [
                'url' => trim((string) ($in['url'] ?? '')),
                'secret' => $secret('secret'),
            ],
        };
    }

    private function validateTarget(TransportProfile $profile, TargetGuard $guard): void
    {
        try {
            if ($profile->method === TransportProfile::SMTP && ! $profile->setting('use_server_settings')) {
                if ($profile->setting('host') === '') {
                    throw ValidationException::withMessages(['smtp.host' => __('validation.required', ['attribute' => 'Host'])]);
                }
                $guard->checkHost((string) $profile->setting('host'), (int) $profile->setting('port'), SmtpTransport::allowPrivate($profile));
                $ca = (string) $profile->setting('ca_pem', '');
                if ($ca !== '' && ! CaStore::isValid($ca)) {
                    throw ValidationException::withMessages(['smtp.ca_pem' => __('Invalid CA certificate (PEM).')]);
                }
            }
            if ($profile->method === TransportProfile::WEBHOOK) {
                $allow = $profile->customer_id === null
                    ? (bool) config('ogm.notifications.global_allow_private', true) || (bool) config('ogm.security.webhook_allow_private')
                    : (bool) config('ogm.security.webhook_allow_private');
                $guard->check((string) $profile->setting('url'), allowPrivate: $allow);
            }
            if ($profile->method === TransportProfile::GRAPH) {
                $missing = array_filter(['tenant_id', 'client_id', 'sender'], fn ($k) => (string) $profile->setting($k, '') === '');
                if ($missing !== []) {
                    throw ValidationException::withMessages(['graph.'.reset($missing) => __('validation.required', ['attribute' => reset($missing)])]);
                }
                if ($profile->setting('auth') === 'certificate' && (! @openssl_x509_read((string) $profile->setting('certificate')))) {
                    throw ValidationException::withMessages(['graph.certificate' => __('Invalid certificate (PEM).')]);
                }
            }
        } catch (BlockedTargetException $e) {
            $field = $profile->method === TransportProfile::WEBHOOK ? 'webhook.url' : 'smtp.host';
            throw ValidationException::withMessages([$field => __('Target not allowed: :reason', ['reason' => $e->getMessage()])]);
        }
    }
}

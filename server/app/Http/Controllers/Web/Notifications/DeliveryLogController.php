<?php

namespace App\Http\Controllers\Web\Notifications;

use App\Models\NotificationDelivery;
use App\Models\TransportProfile;
use App\Services\AuditLogger;
use App\Services\Notifications\DeliveryProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Delivery log: search, filters, details with attempt history, resend, CSV export.
 */
class DeliveryLogController extends NotificationAreaController
{
    public function index(Request $request): View
    {
        $this->requirePermission($request, 'notification-logs.view');
        $user = $this->user($request);
        $filters = $this->filters($request);

        return view('notifications.deliveries.index', [
            'deliveries' => $this->query($request, $filters)->with(['customer', 'profile', 'rule', 'incident'])
                ->orderByDesc('id')->paginate(50)->withQueryString(),
            'filters' => $filters,
            'customers' => $this->customers($request),
            'profiles' => TransportProfile::query()->visibleTo($user)->orderBy('name')->get(['id', 'name']),
            'statuses' => NotificationDelivery::STATUSES,
            'kinds' => NotificationDelivery::KINDS,
            'canResend' => $user->can('notifications.resend'),
        ]);
    }

    public function show(Request $request, NotificationDelivery $delivery): View
    {
        $this->requireVisible($request, $delivery);
        $this->requirePermission($request, 'notification-logs.view');
        $delivery->load(['attemptHistory.profile', 'customer', 'site', 'firewall', 'profile', 'rule', 'incident', 'reportRun.schedule']);

        return view('notifications.deliveries.show', [
            'delivery' => $delivery,
            'canResend' => $this->user($request)->can('notifications.resend') && in_array($delivery->status, NotificationDelivery::RESENDABLE, true),
        ]);
    }

    /**
     * Stored HTML body (only if body storage is enabled), shown in a sandboxed frame.
     */
    public function body(Request $request, NotificationDelivery $delivery): Response
    {
        $this->requireVisible($request, $delivery);
        $this->requirePermission($request, 'notification-logs.view');
        abort_if($delivery->body_html === null, 404);

        return response($delivery->body_html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data: https: http:; sandbox",
        ]);
    }

    public function resend(Request $request, NotificationDelivery $delivery, DeliveryProcessor $processor, AuditLogger $audit): RedirectResponse
    {
        $this->requireVisible($request, $delivery);
        $this->requirePermission($request, 'notifications.resend');
        if (! $processor->resend($delivery, $this->user($request)->id)) {
            return back()->withErrors(['resend' => __('This message cannot be resent in its current state.')]);
        }
        $audit->log('notification_delivery.resent', $delivery, ['delivery_id' => $delivery->id]);

        return back()->with('status', __('Message queued for resending.'));
    }

    public function export(Request $request): StreamedResponse
    {
        $this->requirePermission($request, 'notification-logs.view');
        $query = $this->query($request, $this->filters($request))->with(['customer', 'profile', 'rule'])->orderByDesc('id')->limit(10000);
        $safe = fn (?string $v) => $v !== null && preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'".$v : (string) $v;

        return response()->streamDownload(function () use ($query, $safe) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['id', 'created_at', 'kind', 'status', 'method', 'profile', 'customer', 'rule', 'recipients', 'subject',
                'attempts', 'sent_at', 'http_status', 'message_id', 'external_request_id', 'error', 'suppression_reason', 'test'], ';');
            foreach ($query->cursor() as $d) {
                fputcsv($out, [
                    $d->id, $d->created_at?->toIso8601ZuluString(), $d->kind, $d->status, $d->method, $safe($d->profile?->name),
                    $safe($d->customer?->name), $safe($d->rule?->name), implode(' ', $d->allAddresses()), $safe($d->subject),
                    $d->attempts, $d->sent_at?->toIso8601ZuluString(), $d->http_status, $d->message_id, $d->external_request_id,
                    $safe($d->error), $d->suppression_reason, $d->is_test ? 1 : 0,
                ], ';');
            }
            fclose($out);
        }, 'notification-deliveries-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        return $request->validate([
            'status' => ['nullable', Rule::in(NotificationDelivery::STATUSES)],
            'kind' => ['nullable', Rule::in(NotificationDelivery::KINDS)],
            'method' => ['nullable', Rule::in(TransportProfile::METHODS)],
            'customer_id' => ['nullable', 'integer'],
            'profile_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:200'],
            'incident' => ['nullable', 'integer'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $f
     * @return Builder<NotificationDelivery>
     */
    private function query(Request $request, array $f): Builder
    {
        $user = $this->user($request);

        return NotificationDelivery::query()->visibleTo($user)
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['method'] ?? null, fn ($q, $v) => $q->where('method', $v))
            ->when($f['customer_id'] ?? null, fn ($q, $v) => $q->where('customer_id', $v))
            ->when($f['profile_id'] ?? null, fn ($q, $v) => $q->where('transport_profile_id', $v))
            ->when($f['incident'] ?? null, fn ($q, $v) => $q->where('notification_incident_id', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', CarbonImmutable::parse($v, $user->displayTimezone())->utc()))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', CarbonImmutable::parse($v, $user->displayTimezone())->utc()->addDay()))
            ->when($f['q'] ?? null, function ($q, $v) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $v).'%';
                $q->where(fn ($q) => $q->where('subject', 'like', $like)->orWhere('recipients', 'like', $like)
                    ->orWhere('message_id', 'like', $like)->orWhere('external_request_id', 'like', $like)->orWhere('error', 'like', $like));
            });
    }
}

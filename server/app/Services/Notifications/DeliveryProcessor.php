<?php

namespace App\Services\Notifications;

use App\Jobs\SendNotification;
use App\Models\Event;
use App\Models\NotificationDelivery;
use App\Models\NotificationDeliveryAttempt;
use App\Models\TransportProfile;
use App\Services\EventRecorder;
use App\Services\Notifications\Transport\TransportException;
use App\Services\Notifications\Transport\TransportRegistry;
use App\Services\Notifications\Transport\TransportResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Sends one delivery: claim under row lock (no parallel double send), re-check conditions,
 * per-profile rate limit, send, attempt history, retry with exponential backoff, optional
 * fallback profile, honest states (accepted ≠ delivered; unclear sends are never retried
 * automatically).
 */
class DeliveryProcessor
{
    public function __construct(
        private readonly TransportRegistry $transports,
        private readonly MessageComposer $composer,
        private readonly ConditionChecker $conditions,
        private readonly MaintenanceChecker $maintenance,
        private readonly EventRecorder $events,
    ) {}

    /** Seconds after which the caller should try again (not due yet / rate limited), else null. */
    public ?int $deferredFor = null;

    /**
     * @return string|null resulting status (null = nothing to do)
     */
    public function process(int $deliveryId): ?string
    {
        $this->deferredFor = null;
        $delivery = NotificationDelivery::query()->with(['rule', 'incident', 'profile'])->find($deliveryId);
        if ($delivery === null || ! $delivery->isOpen()) {
            return null;
        }
        $due = $delivery->next_attempt_at ?? $delivery->scheduled_for;
        if ($due !== null && $due->isFuture()) {
            $this->deferredFor = max(1, (int) ceil(now()->diffInSeconds($due, true)));

            return $delivery->status;
        }

        if (($reason = $this->obsolete($delivery)) !== null) {
            $status = $reason === 'maintenance' ? NotificationDelivery::SUPPRESSED : NotificationDelivery::CANCELLED;
            $delivery->forceFill(['status' => $status, 'suppression_reason' => $reason])->save();

            return $status;
        }

        $profile = $delivery->profile;
        if ($profile === null) {
            return $this->fail($delivery, 'no transport profile available', 'configuration');
        }
        if (! $profile->is_enabled) {
            $delivery->forceFill(['status' => NotificationDelivery::CANCELLED, 'suppression_reason' => 'profile_disabled'])->save();

            return NotificationDelivery::CANCELLED;
        }

        $limiterKey = 'ogm:transport:'.$profile->id;
        $perMinute = (int) ($profile->rate_limit_per_minute ?: NotificationSettings::int('rate_limit_per_minute', 60));
        if (! $delivery->is_test && RateLimiter::tooManyAttempts($limiterKey, max(1, $perMinute))) {
            $delay = RateLimiter::availableIn($limiterKey) + 1;
            $delivery->forceFill(['status' => NotificationDelivery::QUEUED, 'next_attempt_at' => now()->addSeconds($delay)])->save();
            $this->deferredFor = $delay;

            return NotificationDelivery::QUEUED;
        }

        if (! $this->claim($delivery)) {
            return null; // another worker took it
        }
        RateLimiter::hit($limiterKey, 60);
        $attemptNo = (int) $delivery->attempts;
        $attempt = NotificationDeliveryAttempt::create([
            'notification_delivery_id' => $delivery->id,
            'attempt' => $attemptNo,
            'transport_profile_id' => $profile->id,
            'method' => $profile->method,
            'outcome' => 'unknown',
            'started_at' => now(),
        ]);

        try {
            $composed = $this->composer->compose($delivery);
        } catch (Throwable $e) {
            $attempt->forceFill(['outcome' => 'failed', 'error' => mb_substr('template/data: '.$e->getMessage(), 0, 1000), 'finished_at' => now()])->save();

            return $this->fail($delivery, 'message could not be built: '.$e->getMessage(), 'template');
        }
        if ($composed['message']->allRecipients() === [] && $profile->isMail()) {
            $attempt->forceFill(['outcome' => 'failed', 'error' => 'no recipients', 'finished_at' => now()])->save();

            return $this->fail($delivery, 'no recipients', 'configuration');
        }
        $delivery->forceFill(['subject' => mb_substr($composed['subject'], 0, 255)])->save();

        try {
            $result = $this->transports->for($profile)->send($profile, $composed['message']);
        } catch (TransportException $e) {
            return $this->failure($delivery, $profile, $attempt, $e);
        } catch (Throwable $e) {
            // Unexpected error inside the transport: the message may have left the system.
            return $this->failure($delivery, $profile, $attempt, TransportException::ambiguous('unexpected error: '.$e->getMessage(), $e));
        }

        return $this->accepted($delivery, $profile, $attempt, $result, $composed);
    }

    /**
     * Operator resend of a failed/unclear/cancelled delivery.
     */
    public function resend(NotificationDelivery $delivery, ?int $userId = null): bool
    {
        if (! in_array($delivery->status, NotificationDelivery::RESENDABLE, true)) {
            return false;
        }
        $resolution = $delivery->resolution ?? [];
        $resolution['resent'][] = ['at' => now()->toIso8601ZuluString(), 'by' => $userId, 'previous_status' => $delivery->status];
        $delivery->forceFill([
            'status' => NotificationDelivery::QUEUED,
            'suppression_reason' => null,
            'scheduled_for' => now(),
            'next_attempt_at' => null,
            'queued_at' => now(),
            'resolution' => $resolution,
        ])->save();
        SendNotification::dispatch($delivery->id);

        return true;
    }

    /**
     * Reason why the message is no longer appropriate, or null.
     */
    private function obsolete(NotificationDelivery $delivery): ?string
    {
        if ($delivery->is_test || in_array($delivery->kind, ['recovery', 'summary', 'report', 'notice'], true)) {
            return null;
        }
        $incident = $delivery->incident;
        if ($incident === null) {
            return 'incident_deleted';
        }
        $rule = $delivery->rule;
        if ($rule === null || ! $rule->is_enabled) {
            return 'rule_disabled';
        }
        $matched = $incident->events()->get()->filter(fn (Event $e) => $rule->matches($e) && $this->conditions->isStateful($e));
        if (! $matched->contains(fn (Event $e) => $this->conditions->isActive($e))) {
            return 'condition_resolved';
        }
        if ($delivery->kind !== 'initial' && $rule->respect_maintenance) {
            $gatewayIds = $matched->pluck('gateway_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            if ($this->maintenance->active($incident->customer_id, $incident->site_id, $incident->firewall_id, $gatewayIds, CarbonImmutable::now('UTC'))) {
                return 'maintenance';
            }
        }

        return null;
    }

    private function claim(NotificationDelivery $delivery): bool
    {
        return DB::transaction(function () use ($delivery) {
            $locked = NotificationDelivery::query()->whereKey($delivery->id)->lockForUpdate()->first();
            if ($locked === null || ! in_array($locked->status, NotificationDelivery::OPEN, true)) {
                return false;
            }
            $updated = NotificationDelivery::query()->whereKey($delivery->id)->where('status', $locked->status)->update([
                'status' => NotificationDelivery::SENDING,
                'attempts' => (int) $locked->attempts + 1,
                'last_attempt_at' => now(),
                'next_attempt_at' => null,
            ]);
            $delivery->refresh();

            return $updated === 1;
        });
    }

    /**
     * @param  array{subject: string, html: string, text: string, template: string, unknown: list<string>}  $composed
     */
    private function accepted(NotificationDelivery $delivery, TransportProfile $profile, NotificationDeliveryAttempt $attempt, TransportResult $result, array $composed): string
    {
        $attempt->forceFill([
            'outcome' => 'accepted',
            'http_status' => $result->httpStatus,
            'external_request_id' => $result->externalRequestId,
            'message_id' => $result->messageId,
            'diagnostics' => $result->diagnostics + ['template' => $composed['template']],
            'duration_ms' => $result->durationMs,
            'finished_at' => now(),
        ])->save();

        $store = NotificationSettings::bool('store_bodies');
        $delivery->forceFill([
            'status' => NotificationDelivery::ACCEPTED,
            'sent_at' => now(),
            'error' => null,
            'message_id' => $result->messageId ? mb_substr($result->messageId, 0, 255) : null,
            'external_request_id' => $result->externalRequestId ? mb_substr($result->externalRequestId, 0, 255) : null,
            'http_status' => $result->httpStatus,
            'body_html' => $store ? $composed['html'] : null,
            'body_text' => $store ? $composed['text'] : null,
            'body_expires_at' => $store ? now()->addDays(NotificationSettings::int('body_retention_days', 30)) : null,
        ])->save();
        $profile->forceFill(['last_success_at' => now()])->saveQuietly();

        return NotificationDelivery::ACCEPTED;
    }

    private function failure(NotificationDelivery $delivery, TransportProfile $profile, NotificationDeliveryAttempt $attempt, TransportException $e): string
    {
        $outcome = $e->isAmbiguous() ? 'unknown' : ($e->isRetryable() ? 'retry' : 'failed');
        $attempt->forceFill([
            'outcome' => $outcome,
            'http_status' => $e->httpStatus,
            'external_request_id' => $e->externalRequestId,
            'error' => mb_substr($e->getMessage(), 0, 1000),
            'diagnostics' => $e->diagnostics + ['classification' => $e->classification, 'error_code' => $e->errorCode],
            'finished_at' => now(),
        ])->save();
        $profile->forceFill(['last_error_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 1000)])->saveQuietly();

        $common = [
            'error' => mb_substr($e->getMessage(), 0, 1000),
            'http_status' => $e->httpStatus,
            'external_request_id' => $e->externalRequestId ? mb_substr($e->externalRequestId, 0, 255) : null,
        ];

        if ($e->isAmbiguous()) {
            $delivery->forceFill($common + ['status' => NotificationDelivery::DELIVERY_UNKNOWN])->save();
            $this->report($delivery, 'delivery state unknown: '.$e->getMessage());

            return NotificationDelivery::DELIVERY_UNKNOWN;
        }

        $max = $delivery->is_test ? 1 : NotificationSettings::int('max_attempts', 6);
        if ($e->isRetryable() && (int) $delivery->attempts < $max) {
            $backoff = (array) config('ogm.notifications.backoff_seconds', [30, 120, 600, 1800, 3600]);
            $delay = $e->retryAfter ?? (int) ($backoff[min((int) $delivery->attempts - 1, count($backoff) - 1)] ?? 600);
            $delivery->forceFill($common + [
                'status' => NotificationDelivery::RETRY_SCHEDULED,
                'next_attempt_at' => now()->addSeconds($delay),
            ])->save();
            SendNotification::dispatch($delivery->id)->delay($delay);

            return NotificationDelivery::RETRY_SCHEDULED;
        }

        // Permanent problem or attempts exhausted: optional fallback profile (never after an unclear send).
        $attempt->forceFill(['outcome' => 'failed'])->save();
        $fallback = $profile->fallback;
        $resolution = $delivery->resolution ?? [];
        if (! $delivery->is_test && $fallback !== null && $fallback->is_enabled && $fallback->id !== $profile->id
            && $fallback->isMail() === $profile->isMail() && empty($resolution['fallback_from'])) {
            $resolution['fallback_from'] = $profile->id;
            $delivery->forceFill($common + [
                'status' => NotificationDelivery::RETRY_SCHEDULED,
                'transport_profile_id' => $fallback->id,
                'method' => $fallback->method,
                'next_attempt_at' => now(),
                'resolution' => $resolution,
            ])->save();
            SendNotification::dispatch($delivery->id);

            return NotificationDelivery::RETRY_SCHEDULED;
        }

        $delivery->forceFill($common + ['status' => NotificationDelivery::FAILED])->save();
        $this->report($delivery, $e->getMessage());

        return NotificationDelivery::FAILED;
    }

    private function fail(NotificationDelivery $delivery, string $error, string $code): string
    {
        $delivery->forceFill(['status' => NotificationDelivery::FAILED, 'error' => mb_substr($error, 0, 1000)])->save();
        $this->report($delivery, $error);
        Log::warning('notification delivery failed', ['delivery' => $delivery->id, 'code' => $code]);

        return NotificationDelivery::FAILED;
    }

    /**
     * System event about a delivery problem (never for messages about delivery problems: no loop).
     */
    private function report(NotificationDelivery $delivery, string $error): void
    {
        if ($delivery->is_test) {
            return;
        }
        $aboutDeliveryProblem = $delivery->incident?->correlation_key === 'sys:'.Event::NOTIFICATION_DELIVERY_FAILED;
        if ($aboutDeliveryProblem) {
            return;
        }
        $this->events->system(
            Event::NOTIFICATION_DELIVERY_FAILED,
            'Notification delivery #'.$delivery->id.' '.$delivery->status.': '.mb_substr($error, 0, 200),
            'delivery:'.$delivery->id.':'.$delivery->status,
            ['delivery_id' => $delivery->id, 'profile_id' => $delivery->transport_profile_id, 'status' => $delivery->status],
        );
    }
}

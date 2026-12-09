<?php

namespace App\Services\Notifications;

use App\Models\NotificationDelivery;
use App\Models\NotificationRecipient;
use App\Models\TransportProfile;
use App\Models\User;
use App\Services\Notifications\Transport\TransportException;
use App\Services\Notifications\Transport\TransportRegistry;
use Illuminate\Support\Str;

/**
 * Test messages (clearly marked, synthetic data) and connection diagnostics without secrets.
 */
class TestNotificationService
{
    public function __construct(
        private readonly DeliveryProcessor $processor,
        private readonly TransportRegistry $transports,
    ) {}

    /**
     * Allowed test addresses: own address, recipients visible to the user, any for unrestricted users.
     */
    public function allowedAddress(User $user, string $address): bool
    {
        $address = strtolower(trim($address));
        if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return $user->tenantScope()->unrestricted
            || strtolower((string) $user->email) === $address
            || NotificationRecipient::query()->visibleTo($user)->whereRaw('LOWER(email) = ?', [$address])->exists();
    }

    /**
     * Sends a test message synchronously and returns the delivery with its attempt history.
     *
     * @param  array<string, mixed>  $payload  e.g. ['sample_key' => 'incident_opened', 'template_id' => 5]
     */
    public function send(TransportProfile $profile, ?string $address, ?int $customerId, string $locale, array $payload = []): NotificationDelivery
    {
        $delivery = NotificationDelivery::create([
            'dedup_key' => 'test:'.$profile->id.':'.Str::uuid7(),
            'transport_profile_id' => $profile->id,
            'method' => $profile->method,
            'customer_id' => $customerId ?? $profile->customer_id,
            'kind' => 'test',
            'is_test' => true,
            'locale' => $locale,
            'recipients' => $address !== null ? ['to' => [strtolower($address)], 'cc' => [], 'bcc' => []] : null,
            'status' => NotificationDelivery::QUEUED,
            'scheduled_for' => now(),
            'queued_at' => now(),
            'payload' => $payload,
        ]);
        $this->processor->process($delivery->id);

        return $delivery->fresh(['attemptHistory']) ?? $delivery;
    }

    /**
     * Connection/authentication check without sending.
     *
     * @return array{ok: bool, diagnostics: array<string, mixed>, error: string|null}
     */
    public function probe(TransportProfile $profile): array
    {
        $started = hrtime(true);
        try {
            $diagnostics = $this->transports->for($profile)->probe($profile);

            return ['ok' => true, 'diagnostics' => $diagnostics + ['method' => $profile->method], 'error' => null];
        } catch (TransportException $e) {
            return [
                'ok' => false,
                'diagnostics' => $e->diagnostics + [
                    'method' => $profile->method, 'classification' => $e->classification, 'error_code' => $e->errorCode,
                    'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                ],
                'error' => $e->getMessage(),
            ];
        }
    }
}

<?php

namespace App\OpnSense;

use Carbon\CarbonImmutable;

/**
 * Outcome of one OPNsense API call. "ok" means: HTTP 2xx, JSON parsed AND the payload
 * passed structural validation — HTTP 200 alone is not success (brief section 7).
 */
final class ApiResult
{
    /**
     * @param  array<mixed>|null  $payload
     */
    public function __construct(
        public readonly Endpoint $endpoint,
        public readonly CarbonImmutable $observedAt,
        public readonly ?int $httpStatus,
        public readonly int $durationMs,
        public readonly ?array $payload,
        public readonly ?string $errorClass,
        public readonly ?string $errorMessage,
    ) {}

    public function ok(): bool
    {
        return $this->errorClass === null;
    }

    /**
     * Observation envelope (ADR-0002) as used by direct mode and the collector protocol.
     *
     * @return array<string, mixed>
     */
    public function toRecord(int $firewallId, string $recordId, ?array $payloadOverride = null): array
    {
        return [
            'record_id' => $recordId,
            'firewall_id' => $firewallId,
            'kind' => $this->ok() ? $this->endpoint->value : 'poll_error',
            'endpoint' => $this->endpoint->value,
            'observed_at' => $this->observedAt->toIso8601ZuluString(),
            'http_status' => $this->httpStatus,
            'duration_ms' => $this->durationMs,
            'error_class' => $this->errorClass,
            'error' => $this->errorMessage,
            'payload' => $this->ok() ? ($payloadOverride ?? $this->payload) : null,
        ];
    }
}

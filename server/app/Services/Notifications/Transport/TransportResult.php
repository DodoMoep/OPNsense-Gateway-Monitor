<?php

namespace App\Services\Notifications\Transport;

/**
 * Successful hand-over to the next hop. "Accepted" is not a delivery confirmation.
 */
final class TransportResult
{
    /**
     * @param  array<string, mixed>  $diagnostics  technical details without secrets
     */
    public function __construct(
        public readonly ?string $messageId = null,
        public readonly ?string $externalRequestId = null,
        public readonly ?int $httpStatus = null,
        public readonly int $durationMs = 0,
        public readonly array $diagnostics = [],
    ) {}
}

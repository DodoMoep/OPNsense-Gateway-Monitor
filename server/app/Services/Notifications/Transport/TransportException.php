<?php

namespace App\Services\Notifications\Transport;

use RuntimeException;
use Throwable;

/**
 * Classified send failure.
 *
 * - retryable: temporary (connection refused, timeout before sending, HTTP 429/5xx)
 * - permanent: configuration/permission problem (authentication, HTTP 400/403/404); retrying
 *   does not help until the configuration is fixed
 * - ambiguous: the message may have reached the server (connection lost after the data was
 *   transmitted). Never retried automatically to avoid duplicates.
 */
class TransportException extends RuntimeException
{
    public const RETRYABLE = 'retryable';

    public const PERMANENT = 'permanent';

    public const AMBIGUOUS = 'ambiguous';

    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function __construct(
        string $message,
        public readonly string $classification = self::RETRYABLE,
        public readonly ?int $retryAfter = null,
        public readonly ?int $httpStatus = null,
        public readonly ?string $externalRequestId = null,
        public readonly array $diagnostics = [],
        public readonly ?string $errorCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function retryable(string $message, ?Throwable $previous = null, array $diagnostics = [], ?int $retryAfter = null, ?int $httpStatus = null, ?string $requestId = null): self
    {
        return new self($message, self::RETRYABLE, $retryAfter, $httpStatus, $requestId, $diagnostics, null, $previous);
    }

    public static function permanent(string $message, ?Throwable $previous = null, array $diagnostics = [], ?int $httpStatus = null, ?string $requestId = null, ?string $errorCode = null): self
    {
        return new self($message, self::PERMANENT, null, $httpStatus, $requestId, $diagnostics, $errorCode, $previous);
    }

    public static function ambiguous(string $message, ?Throwable $previous = null, array $diagnostics = [], ?string $requestId = null): self
    {
        return new self($message, self::AMBIGUOUS, null, null, $requestId, $diagnostics, null, $previous);
    }

    public function isRetryable(): bool
    {
        return $this->classification === self::RETRYABLE;
    }

    public function isAmbiguous(): bool
    {
        return $this->classification === self::AMBIGUOUS;
    }
}

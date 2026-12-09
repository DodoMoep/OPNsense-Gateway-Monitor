<?php

namespace App\OpnSense;

/**
 * Distinguishes failure causes (brief section 8). Values are stored in
 * firewall_capabilities.status / monitoring_runs.error_class.
 */
final class ErrorClass
{
    public const NETWORK = 'network_error';

    public const TIMEOUT = 'timeout';

    public const TLS = 'tls_error';

    public const AUTH = 'auth_error';

    public const FORBIDDEN = 'forbidden';

    public const NOT_FOUND = 'unsupported';

    public const RATE_LIMITED = 'rate_limited';

    public const SERVER = 'server_error';

    public const REDIRECT = 'redirect';

    public const FORMAT = 'format_error';

    public const API = 'api_error';

    public const BLOCKED = 'blocked_target';

    public const CONFIG = 'config_error';

    /** Error classes that mean the firewall itself was not reachable. */
    public const UNREACHABLE = [self::NETWORK, self::TIMEOUT, self::TLS];

    public static function fromHttpStatus(int $status): ?string
    {
        return match (true) {
            $status === 401 => self::AUTH,
            $status === 403 => self::FORBIDDEN,
            $status === 404 => self::NOT_FOUND,
            $status === 429 => self::RATE_LIMITED,
            $status >= 300 && $status < 400 => self::REDIRECT,
            $status >= 500 => self::SERVER,
            $status >= 400 => self::API,
            default => null,
        };
    }

    public static function isUnreachable(?string $class): bool
    {
        return in_array($class, self::UNREACHABLE, true);
    }
}

<?php

namespace App\Ingestion\Parsing;

/**
 * Parsed "ROUTING:" system log line.
 */
final class RoutingLogEntry
{
    public const SETTING_DEFAULT = 'setting_default';

    public const KEEPING_DEFAULT = 'keeping_default';

    public const IGNORING_DOWN = 'ignoring_down';

    public const KILLING_STATES = 'killing_states';

    public const OTHER = 'other';

    /**
     * @param  list<string>  $gatewayNames
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?string $addressFamily = null,
        public readonly ?string $ip = null,
        public readonly array $gatewayNames = [],
        public readonly ?string $script = null,
    ) {}
}

<?php

namespace App\OpnSense;

/**
 * Catalogue of the read-only OPNsense endpoints used (brief section 7, reference 26.7).
 * The kind is also the observation record kind (ADR-0002).
 */
enum Endpoint: string
{
    case GatewayStatus = 'gateway_status';
    case Routes = 'routes';
    case GatewayLog = 'gateway_log';
    case SystemLog = 'system_log';
    case GatewayConfig = 'gateway_config';
    case RoutingSettings = 'routing_settings';
    case GroupConfig = 'group_config';

    public function method(): string
    {
        return match ($this) {
            self::GatewayLog, self::SystemLog => 'POST',
            default => 'GET',
        };
    }

    public function path(): string
    {
        return match ($this) {
            self::GatewayStatus => '/api/routes/gateway/status',
            self::Routes => '/api/diagnostics/interface/get_routes',
            self::GatewayLog => '/api/diagnostics/log/core/gateways',
            self::SystemLog => '/api/diagnostics/log/core/system',
            self::GatewayConfig => '/api/routing/settings/search_gateway',
            self::RoutingSettings => '/api/routing/settings/get',
            self::GroupConfig => '/api/routing/group_settings/search',
        };
    }

    /** Interval key in config('ogm.intervals'). */
    public function intervalKey(): string
    {
        return $this->value;
    }

    public function logType(): ?string
    {
        return match ($this) {
            self::GatewayLog => 'gateways',
            self::SystemLog => 'system',
            default => null,
        };
    }

    public static function forLogType(string $logType): self
    {
        return $logType === 'system' ? self::SystemLog : self::GatewayLog;
    }

    public function label(): string
    {
        return __('capability.'.$this->value);
    }
}

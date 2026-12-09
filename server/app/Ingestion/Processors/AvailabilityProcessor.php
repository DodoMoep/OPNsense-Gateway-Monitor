<?php

namespace App\Ingestion\Processors;

use App\Ingestion\Timeline;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\FirewallAvailability;
use App\Models\FirewallCapability;
use App\Models\MonitoringRun;
use App\OpnSense\ErrorClass;
use App\Services\EventRecorder;
use Carbon\CarbonImmutable;

/**
 * Firewall reachability and capability bookkeeping from every poll outcome.
 *
 * Unreachability of the firewall is never interpreted as a gateway outage (brief section 11).
 */
class AvailabilityProcessor
{
    public function __construct(private readonly EventRecorder $events) {}

    public function observe(
        Firewall $firewall,
        string $endpoint,
        CarbonImmutable $at,
        string $source,
        ?string $errorClass,
        ?int $httpStatus,
        ?string $error,
        ?int $durationMs,
    ): void {
        MonitoringRun::query()->insert([
            'firewall_id' => $firewall->id,
            'kind' => mb_substr($endpoint, 0, 32),
            'source' => $source,
            'status' => $errorClass === null ? 'success' : 'failed',
            'http_status' => $httpStatus,
            'error_class' => $errorClass,
            'error' => $error !== null ? mb_substr($error, 0, 500) : null,
            'duration_ms' => $durationMs,
            'observed_at' => $at,
            'received_at' => now(),
        ]);

        $isNewest = $firewall->last_attempt_at === null || $at->greaterThanOrEqualTo($firewall->last_attempt_at);
        if ($isNewest) {
            FirewallCapability::query()->updateOrCreate(
                ['firewall_id' => $firewall->id, 'capability' => $endpoint],
                [
                    'status' => $errorClass ?? 'supported',
                    'http_status' => $httpStatus,
                    'message' => $error !== null ? mb_substr($error, 0, 500) : null,
                    'duration_ms' => $durationMs,
                    'checked_at' => $at,
                ],
            );
        }

        // Unsupported endpoints and format errors say nothing about reachability.
        $state = match (true) {
            $errorClass === null => 'reachable',
            ErrorClass::isUnreachable($errorClass) => 'unreachable',
            in_array($errorClass, [ErrorClass::AUTH, ErrorClass::FORBIDDEN, ErrorClass::SERVER, ErrorClass::RATE_LIMITED, ErrorClass::REDIRECT], true) => 'api_error',
            default => null,
        };
        if ($state === null) {
            return;
        }

        $stale = $firewall->interval('gateway_status') * (int) config('ogm.state.stale_factor');
        (new Timeline(FirewallAvailability::class, 'firewall_id'))->observe($firewall->id, $state, $at, $stale, [
            'source' => $source,
            'reason' => $errorClass ? mb_substr($errorClass.': '.($error ?? ''), 0, 255) : null,
        ]);

        if (! $isNewest) {
            return; // late data does not change the current state
        }

        $previous = $firewall->reachability;
        $changes = ['last_attempt_at' => $at];
        if ($state === 'reachable') {
            $changes += ['last_success_at' => $at, 'consecutive_failures' => 0, 'reachability' => 'reachable', 'last_error' => null, 'last_error_class' => null];
            if ($previous === 'unreachable' || $previous === 'api_error') {
                $this->events->record(
                    Event::FIREWALL_RECOVERED, $at, 'info', 'confirmed',
                    "{$firewall->name} reachable again",
                    "fw:{$firewall->id}:{$at->getTimestamp()}",
                    firewall: $firewall, details: ['source' => $source],
                );
            }
        } else {
            $failures = $firewall->consecutive_failures + 1;
            $changes += ['consecutive_failures' => $failures, 'last_error_class' => $errorClass, 'last_error' => $error];
            if ($state === 'api_error') {
                $changes['reachability'] = 'api_error';
                if ($previous !== 'api_error' && in_array($errorClass, [ErrorClass::AUTH, ErrorClass::FORBIDDEN], true)) {
                    $this->events->record(
                        Event::FIREWALL_API_ERROR, $at, 'critical', 'confirmed',
                        $errorClass === ErrorClass::AUTH
                            ? "{$firewall->name}: API authentication failed"
                            : "{$firewall->name}: API key lacks required permissions",
                        "fw:{$firewall->id}:api:{$errorClass}:{$at->getTimestamp()}",
                        firewall: $firewall, details: ['error_class' => $errorClass, 'source' => $source, 'error' => $error],
                    );
                }
            } elseif ($failures >= (int) config('ogm.state.firewall_unreachable_after_failures') && $previous !== 'unreachable') {
                $changes['reachability'] = 'unreachable';
                $since = FirewallAvailability::query()->where('firewall_id', $firewall->id)->where('state', 'unreachable')
                    ->orderByDesc('started_at')->value('started_at');
                $since = $since ? CarbonImmutable::parse($since, 'UTC') : $at;
                $this->events->record(
                    Event::FIREWALL_UNREACHABLE, $since, 'critical', 'confirmed',
                    "{$firewall->name} unreachable ({$errorClass})",
                    "fw:{$firewall->id}:{$since->getTimestamp()}",
                    firewall: $firewall, details: ['error_class' => $errorClass, 'source' => $source, 'error' => $error],
                );
            }
        }
        $firewall->forceFill($changes)->save();
    }
}

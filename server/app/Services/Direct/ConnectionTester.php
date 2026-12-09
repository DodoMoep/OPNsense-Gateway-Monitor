<?php

namespace App\Services\Direct;

use App\Models\Firewall;
use App\Models\FirewallCapability;
use App\OpnSense\ApiResult;
use App\OpnSense\Endpoint;
use App\OpnSense\OpnSenseClient;

/**
 * Connection test with capability matrix for all seven functions (brief section 8).
 * Log endpoints are probed with rowCount=1. Results are persisted per firewall.
 */
class ConnectionTester
{
    /**
     * @return array<string, array{status:string, http_status:?int, message:?string, duration_ms:int}>
     */
    public function test(Firewall $firewall, bool $persist = true): array
    {
        $client = OpnSenseClient::for($firewall);
        $matrix = [];
        foreach (Endpoint::cases() as $endpoint) {
            $result = $endpoint->logType() !== null
                ? $client->logs($endpoint->logType(), 1, 1, '')
                : $client->call($endpoint);
            $matrix[$endpoint->value] = self::entry($result);

            if ($persist) {
                FirewallCapability::query()->updateOrCreate(
                    ['firewall_id' => $firewall->id, 'capability' => $endpoint->value],
                    $matrix[$endpoint->value] + ['checked_at' => $result->observedAt],
                );
            }
        }

        return $matrix;
    }

    /**
     * @return array{status:string, http_status:?int, message:?string, duration_ms:int}
     */
    public static function entry(ApiResult $result): array
    {
        return [
            'status' => $result->errorClass ?? 'supported',
            'http_status' => $result->httpStatus,
            'message' => $result->errorMessage,
            'duration_ms' => $result->durationMs,
        ];
    }
}

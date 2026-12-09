<?php

use App\Http\Controllers\Api\V1\CollectorProtocolController;
use App\Http\Controllers\Api\V1\MonitoringController;
use App\Http\Controllers\Api\V1\SystemController;
use App\Http\Middleware\DecompressRequest;
use Illuminate\Support\Facades\Route;

/*
 * REST API v1 – see docs/api/openapi.yaml.
 */
Route::prefix('v1')->group(function () {
    // Collector protocol: separate authentication (collector access tokens).
    Route::post('collector/register', [CollectorProtocolController::class, 'register'])->middleware('throttle:collector-register');
    Route::middleware(['collector', 'throttle:collector', DecompressRequest::class])->prefix('collector')->group(function () {
        Route::get('configuration', [CollectorProtocolController::class, 'configuration']);
        Route::post('heartbeat', [CollectorProtocolController::class, 'heartbeat']);
        Route::post('batches', [CollectorProtocolController::class, 'storeBatch']);
        Route::get('batches/{batchId}', [CollectorProtocolController::class, 'showBatch']);
        Route::post('credentials/rotate', [CollectorProtocolController::class, 'rotate']);
    });

    // Unauthenticated readiness without details (for Zabbix web scenario / load balancers).
    Route::get('health', [SystemController::class, 'health']);

    // User API (Sanctum personal access tokens, tenant scoped).
    Route::middleware(['auth:sanctum', 'active', 'ability:read,monitoring:read', 'throttle:api'])->group(function () {
        Route::get('customers', [MonitoringController::class, 'customers']);
        Route::get('sites', [MonitoringController::class, 'sites']);
        Route::get('firewalls', [MonitoringController::class, 'firewalls']);
        Route::get('firewalls/{firewall}/status', [MonitoringController::class, 'firewallStatus']);
        Route::get('firewalls/{firewall}/gateways', [MonitoringController::class, 'firewallGateways']);
        Route::get('firewalls/{firewall}/default-gateways', [MonitoringController::class, 'defaultGateways']);
        Route::get('firewalls/{firewall}/gateway-groups', [MonitoringController::class, 'gatewayGroups']);
        Route::get('gateways/{gateway}/status', [MonitoringController::class, 'gatewayStatus']);
        Route::get('gateways/{gateway}/measurements', [MonitoringController::class, 'measurements']);
        Route::get('gateways/{gateway}/outages', [MonitoringController::class, 'outages']);
        Route::get('gateways/{gateway}/statistics', [MonitoringController::class, 'statistics']);
        Route::get('failover-events', [MonitoringController::class, 'failoverEvents']);
        Route::get('events', [MonitoringController::class, 'events']);
        Route::get('collectors', [MonitoringController::class, 'collectors']);
        Route::get('collectors/{collector}/status', [MonitoringController::class, 'collectorStatus']);
        Route::get('system/summary', [SystemController::class, 'summary']);
    });
});

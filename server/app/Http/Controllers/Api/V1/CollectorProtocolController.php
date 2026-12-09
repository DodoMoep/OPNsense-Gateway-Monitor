<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Collector;
use App\Models\CollectorBatch;
use App\Services\AuditLogger;
use App\Services\Collectors\CollectorConfigBuilder;
use App\Services\Collectors\CollectorSync;
use App\Services\Collectors\CollectorTokens;
use App\Support\ApiErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Collector protocol v1 (outbound HTTPS push from the collector only).
 */
class CollectorProtocolController extends Controller
{
    public function __construct(
        private readonly CollectorTokens $tokens,
        private readonly CollectorConfigBuilder $configs,
        private readonly CollectorSync $sync,
    ) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'registration_token' => ['required', 'string', 'max:128'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'version' => ['nullable', 'string', 'max:32'],
            'architecture' => ['nullable', 'string', 'max:32'],
            'protocol_version' => ['required', 'integer'],
        ]);
        if (! in_array((int) $data['protocol_version'], (array) config('ogm.collector.protocol_versions'), true)) {
            return ApiErrors::response(409, 'unsupported_protocol', 'Protocol version not supported by this server.', [
                'supported' => config('ogm.collector.protocol_versions'),
            ]);
        }

        $credential = $this->tokens->find($data['registration_token'], CollectorTokens::TYPE_REGISTRATION);
        if ($credential === null) {
            return ApiErrors::response(401, 'invalid_registration_token', 'Registration token is invalid, expired or already used.');
        }

        $result = DB::transaction(function () use ($credential, $data, $request) {
            $credential->forceFill(['used_at' => now()])->save();
            /** @var Collector $collector */
            $collector = $credential->collector()->lockForUpdate()->firstOrFail();
            // Re-registration replaces all previous access tokens.
            $collector->credentials()->where('type', CollectorTokens::TYPE_ACCESS)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $token = $this->tokens->issueAccessToken($collector);
            $collector->forceFill([
                'status' => 'active',
                'registered_at' => now(),
                'hostname' => $data['hostname'] ?? null,
                'version' => $data['version'] ?? null,
                'architecture' => $data['architecture'] ?? null,
                'protocol_version' => (int) $data['protocol_version'],
                'last_ip' => $request->ip(),
            ])->save();

            return [$collector, $token];
        });

        [$collector, $token] = $result;
        app(AuditLogger::class)->log('collector.registered', $collector, ['hostname' => $data['hostname'] ?? null], null, $collector->customer_id);

        return new JsonResponse([
            'collector_uuid' => $collector->uuid,
            'access_token' => $token,
            'heartbeat_interval' => (int) $collector->heartbeat_interval,
            'server_time' => now()->toIso8601ZuluString(),
        ], 201);
    }

    public function configuration(Request $request): JsonResponse|Response
    {
        /** @var Collector $collector */
        $collector = $request->attributes->get('collector');
        [$version, $config] = $this->configs->current($collector);
        $collector->forceFill(['last_config_fetch_at' => now()])->save();

        $etag = '"cfg-'.$version.'"';
        if ($request->header('If-None-Match') === $etag) {
            return response('', 304)->header('ETag', $etag);
        }
        $collector->configurations()->where('version', $version)->whereNull('delivered_at')->update(['delivered_at' => now()]);

        return (new JsonResponse($config))->header('ETag', $etag)->header('Cache-Control', 'no-store');
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'collector_uuid' => ['nullable', 'string', 'max:64'],
            'version' => ['nullable', 'string', 'max:32'],
            'protocol_version' => ['nullable', 'integer'],
            'architecture' => ['nullable', 'string', 'max:32'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'uptime_seconds' => ['nullable', 'integer', 'min:0'],
            'config_version' => ['nullable', 'integer', 'min:0'],
            'firewall_count' => ['nullable', 'integer', 'min:0'],
            'pending_records' => ['nullable', 'integer', 'min:0'],
            'buffer_bytes' => ['nullable', 'integer', 'min:0'],
            'oldest_pending_at' => ['nullable', 'date'],
            'last_sync_at' => ['nullable', 'date'],
            'free_disk_bytes' => ['nullable', 'integer', 'min:0'],
            'health' => ['nullable', 'string', 'max:16'],
            'health_details' => ['nullable', 'array'],
            'timestamp' => ['required', 'date'],
            'data_gaps' => ['nullable', 'array', 'max:100'],
            'completed_reimports' => ['nullable', 'array', 'max:100'],
        ]);
        /** @var Collector $collector */
        $collector = $request->attributes->get('collector');

        return new JsonResponse($this->sync->heartbeat($collector, $data, $request->ip()));
    }

    public function storeBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'batch_id' => ['required', 'uuid'],
            'checksum' => ['nullable', 'string', 'max:64'],
            'records' => ['required', 'array', 'max:'.(int) config('ogm.collector.max_batch_records')],
            'records.*.record_id' => ['required', 'uuid'],
            'records.*.firewall_id' => ['required', 'integer'],
            'records.*.kind' => ['required', 'string', 'max:32'],
            'records.*.observed_at' => ['required', 'string', 'max:40'],
        ]);
        /** @var Collector $collector */
        $collector = $request->attributes->get('collector');

        // Full record payloads are taken from the raw JSON (validated per record later).
        $records = $request->json('records', []);

        return new JsonResponse($this->sync->batch($collector, ['batch_id' => $data['batch_id'], 'checksum' => $data['checksum'] ?? null, 'records' => $records]));
    }

    public function showBatch(Request $request, string $batchId): JsonResponse
    {
        /** @var Collector $collector */
        $collector = $request->attributes->get('collector');
        $batch = CollectorBatch::query()->where('collector_id', $collector->id)->where('batch_uuid', $batchId)->first();
        if ($batch === null) {
            return ApiErrors::response(404, 'not_found', 'Batch unknown.');
        }

        return new JsonResponse(CollectorSync::response($batch));
    }

    public function rotate(Request $request): JsonResponse
    {
        /** @var Collector $collector */
        $collector = $request->attributes->get('collector');
        $token = $this->tokens->rotate($collector);
        app(AuditLogger::class)->log('collector.credentials_rotated', $collector, [], null, $collector->customer_id);

        return new JsonResponse(['access_token' => $token]);
    }
}

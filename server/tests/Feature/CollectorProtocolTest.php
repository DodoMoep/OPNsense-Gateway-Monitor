<?php

namespace Tests\Feature;

use App\Models\Collector;
use App\Models\CollectorBatch;
use App\Models\Firewall;
use App\Models\GatewayMeasurement;
use App\Models\IngestedRecord;
use App\Services\Collectors\CollectorTokens;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CollectorProtocolTest extends TestCase
{
    private Firewall $fw;

    private Collector $collector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:00:00Z'));
        $this->fw = $this->firewall();
        $this->collector = $this->collectorFor($this->fw);
        $this->collector->update(['status' => 'pending', 'registered_at' => null]);
    }

    private function register(): string
    {
        $token = app(CollectorTokens::class)->issueRegistrationToken($this->collector);
        $response = $this->postJson('/api/v1/collector/register', [
            'registration_token' => $token, 'hostname' => 'collector-test', 'version' => '1.0.0',
            'architecture' => 'arm64', 'protocol_version' => 1,
        ])->assertCreated()->assertJsonStructure(['collector_uuid', 'access_token', 'heartbeat_interval', 'server_time']);

        return $response->json('access_token');
    }

    private function batch(string $token, array $records, ?string $batchId = null): TestResponse
    {
        return $this->withToken($token)->postJson('/api/v1/collector/batches', [
            'batch_id' => $batchId ?? (string) Str::uuid(),
            'records' => $records,
        ]);
    }

    public function test_registration_token_is_single_use_and_expires(): void
    {
        $token = app(CollectorTokens::class)->issueRegistrationToken($this->collector);
        $payload = ['registration_token' => $token, 'protocol_version' => 1];
        $this->postJson('/api/v1/collector/register', $payload)->assertCreated();
        $this->postJson('/api/v1/collector/register', $payload)->assertUnauthorized()->assertJsonPath('error.code', 'invalid_registration_token');

        $expired = app(CollectorTokens::class)->issueRegistrationToken($this->collector);
        $this->travel(25)->hours();
        $this->postJson('/api/v1/collector/register', ['registration_token' => $expired, 'protocol_version' => 1])->assertUnauthorized();
        $this->postJson('/api/v1/collector/register', ['registration_token' => 'x', 'protocol_version' => 99])->assertStatus(409);
    }

    public function test_configuration_contains_assigned_firewall_and_supports_etag(): void
    {
        $token = $this->register();
        $response = $this->withToken($token)->getJson('/api/v1/collector/configuration')->assertOk();
        $this->assertSame($this->fw->id, $response->json('firewalls.0.id'));
        $this->assertSame('test-key', $response->json('firewalls.0.api_key'));
        $this->assertSame('Europe/Berlin', $response->json('firewalls.0.timezone'));
        $etag = $response->headers->get('ETag');

        $this->withToken($token)->withHeaders(['If-None-Match' => $etag])->get('/api/v1/collector/configuration')->assertStatus(304);

        // Stored snapshots never contain secrets.
        $stored = $this->collector->configurations()->first()->config;
        $this->assertStringStartsWith('sha256:', $stored['firewalls'][0]['api_key']);

        // Changing the firewall bumps the version.
        $this->fw->update(['timeout_seconds' => 30]);
        $this->withToken($token)->withHeaders(['If-None-Match' => $etag])->getJson('/api/v1/collector/configuration')->assertOk()->assertJsonPath('version', 2);
    }

    public function test_unauthenticated_and_revoked_tokens_are_rejected(): void
    {
        $this->getJson('/api/v1/collector/configuration')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
        $token = $this->register();
        app(CollectorTokens::class)->revokeAll($this->collector);
        $this->withToken($token)->getJson('/api/v1/collector/configuration')->assertUnauthorized();
    }

    public function test_heartbeat_updates_collector_state(): void
    {
        $token = $this->register();
        $this->withToken($token)->postJson('/api/v1/collector/heartbeat', [
            'version' => '1.0.0', 'protocol_version' => 1, 'architecture' => 'amd64', 'uptime_seconds' => 120,
            'config_version' => 1, 'firewall_count' => 1, 'pending_records' => 42, 'buffer_bytes' => 4096,
            'oldest_pending_at' => '2026-12-09T08:00:00Z', 'free_disk_bytes' => 10_000_000, 'health' => 'ok',
            'timestamp' => '2026-12-09T09:00:02Z',
        ])->assertOk()->assertJsonPath('rotate_credentials', false);

        $collector = $this->collector->fresh();
        $this->assertSame('synchronizing', $collector->connectivity);
        $this->assertSame(42, (int) $collector->pending_records);
        $this->assertSame(2000, $collector->clock_skew_ms);
    }

    public function test_batch_is_idempotent_when_ack_is_lost_scenario_i(): void
    {
        $token = $this->register();
        $status = $this->fixture('real-26.7/logs-and-status/GatewayStatus.json');
        $records = [
            $this->record($this->fw, 'gateway_status', $status, '2026-12-09T08:00:00Z', ['endpoint' => 'gateway_status']),
            $this->record($this->fw, 'gateway_status', $status, '2026-12-09T08:00:30Z', ['endpoint' => 'gateway_status']),
        ];
        $batchId = (string) Str::uuid();

        $this->batch($token, $records, $batchId)->assertOk()->assertJsonPath('accepted', 2)->assertJsonPath('status', 'processed');
        $this->assertSame(6, GatewayMeasurement::query()->count());

        // ACK lost: identical batch re-sent.
        $this->batch($token, $records, $batchId)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('accepted', 2);
        // Collector re-batched the same records under a new batch id.
        $this->batch($token, $records)->assertOk()->assertJsonPath('accepted', 0)->assertJsonPath('duplicates', 2);

        $this->assertSame(6, GatewayMeasurement::query()->count());
        $this->assertSame(2, IngestedRecord::query()->count());
        $this->withToken($token)->getJson('/api/v1/collector/batches/'.$batchId)->assertOk()->assertJsonPath('status', 'processed');
    }

    public function test_records_for_foreign_firewalls_are_rejected(): void
    {
        $token = $this->register();
        $foreign = $this->firewall();
        $this->batch($token, [
            $this->record($foreign, 'gateway_status', ['items' => []], '2026-12-09T08:00:00Z'),
            $this->record($this->fw, 'unknown_kind', [], '2026-12-09T08:00:00Z'),
            $this->record($this->fw, 'gateway_status', ['items' => []], '2030-01-01T00:00:00Z'),
        ])->assertOk()->assertJsonPath('rejected', 3)->assertJsonPath('errors.0.error', 'firewall_not_assigned');
        $this->assertSame(0, IngestedRecord::query()->count());
    }

    public function test_gzip_compressed_batch(): void
    {
        $token = $this->register();
        $body = gzencode(json_encode([
            'batch_id' => (string) Str::uuid(),
            'records' => [$this->record($this->fw, 'gateway_status', $this->fixture('real-26.7/logs-and-status/GatewayStatus.json'), '2026-12-09T08:00:00Z')],
        ]));
        $response = $this->call('POST', '/api/v1/collector/batches', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_CONTENT_ENCODING' => 'gzip',
        ], $body);
        $response->assertOk()->assertJsonPath('accepted', 1);
    }

    public function test_credential_rotation_revokes_old_token_after_first_use(): void
    {
        $old = $this->register();
        $this->collector->update(['rotation_requested' => true]);
        $this->withToken($old)->postJson('/api/v1/collector/heartbeat', ['timestamp' => now()->toIso8601ZuluString()])
            ->assertJsonPath('rotate_credentials', true);

        $new = $this->withToken($old)->postJson('/api/v1/collector/credentials/rotate')->assertOk()->json('access_token');
        $this->assertNotSame($old, $new);
        // Old token still valid until the new one is used (no lock-out on lost response).
        $this->withToken($old)->getJson('/api/v1/collector/configuration')->assertOk();
        $this->withToken($new)->getJson('/api/v1/collector/configuration')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($old)->getJson('/api/v1/collector/configuration')->assertUnauthorized();
        $this->assertFalse($this->collector->fresh()->rotation_requested);
    }

    public function test_disabled_collector_cannot_deliver(): void
    {
        $token = $this->register();
        $this->collector->update(['status' => 'disabled']);
        $this->batch($token, [])->assertForbidden()->assertJsonPath('error.code', 'collector_disabled');
        $this->assertSame(0, CollectorBatch::query()->count());
    }
}

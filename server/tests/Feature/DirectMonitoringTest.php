<?php

namespace Tests\Feature;

use App\Ingestion\IngestionService;
use App\Jobs\PollFirewall;
use App\Models\Firewall;
use App\Models\FirewallCapability;
use App\Models\GatewayMeasurement;
use App\Models\ImportRun;
use App\Models\RawLog;
use App\Models\SyncState;
use App\OpnSense\Endpoint;
use App\OpnSense\OpnSenseClient;
use App\Services\Direct\ConnectionTester;
use App\Services\Direct\LogImporter;
use App\Services\Direct\PollScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Mock OPNsense via Http::fake; payloads from the real anonymized 26.7 exports.
 */
class DirectMonitoringTest extends TestCase
{
    private Firewall $fw;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T08:50:00Z'));
        $this->fw = $this->firewall(['base_url' => 'https://fw.example:8443']);
    }

    public function test_status_poll_with_basic_auth_and_no_redirects(): void
    {
        Http::fake(['*/api/routes/gateway/status' => Http::response($this->fixtureRaw('real-26.7/logs-and-status/GatewayStatus.json'))]);

        (new PollFirewall($this->fw->id, 'gateway_status'))->handle(app(IngestionService::class), app(LogImporter::class));

        $this->assertSame(3, GatewayMeasurement::query()->count());
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://fw.example:8443/api/routes/gateway/status'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-key:test-secret'))
                && $request->method() === 'GET';
        });
        $this->assertSame('reachable', $this->fw->fresh()->reachability);
        $state = SyncState::query()->where('stream', 'poll:gateway_status')->sole();
        $this->assertSame(0, $state->consecutive_failures);
        $this->assertTrue($state->next_attempt_at->greaterThan(now()));
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function failures(): array
    {
        return [
            '401' => [401, 'auth_error'],
            '403' => [403, 'forbidden'],
            '404' => [404, 'unsupported'],
            '429' => [429, 'rate_limited'],
            '500' => [500, 'server_error'],
            '302' => [302, 'redirect'],
            'invalid json' => ['<html>login</html>', 'format_error'],
            'error body with 200' => ['{"errorMessage":"Endpoint not found"}', 'api_error'],
            'missing items' => ['{"status":"ok"}', 'format_error'],
        ];
    }

    #[DataProvider('failures')]
    public function test_http_failures_are_classified(mixed $response, string $expected): void
    {
        Http::fake(['*' => is_int($response) ? Http::response('', $response, $response === 302 ? ['Location' => 'https://evil.example/'] : []) : Http::response($response, 200)]);

        $result = OpnSenseClient::for($this->fw)->call(Endpoint::GatewayStatus);

        $this->assertFalse($result->ok());
        $this->assertSame($expected, $result->errorClass);
        Http::assertSentCount(1); // redirects are not followed
    }

    public function test_connection_failure_marks_firewall_unreachable_not_gateways_down(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $job = new PollFirewall($this->fw->id, 'gateway_status');
        $job->handle(app(IngestionService::class), app(LogImporter::class));
        $this->travel(40)->seconds();
        $job->handle(app(IngestionService::class), app(LogImporter::class));

        $fw = $this->fw->fresh();
        $this->assertSame('unreachable', $fw->reachability);
        $this->assertContains($fw->last_error_class, ['network_error', 'timeout']);
        $state = SyncState::query()->where('stream', 'poll:gateway_status')->sole();
        $this->assertSame(2, $state->consecutive_failures);
        $this->assertTrue($state->next_attempt_at->greaterThan(now()->addSeconds(4)), 'backoff');
    }

    public function test_connection_test_builds_capability_matrix(): void
    {
        Http::fake([
            '*/api/routes/gateway/status' => Http::response($this->fixtureRaw('real-26.7/logs-and-status/GatewayStatus.json')),
            '*/api/diagnostics/interface/get_routes' => Http::response($this->fixtureRaw('real-26.7/logs-and-status/RoutingTable.json')),
            '*/api/diagnostics/log/core/gateways' => Http::response($this->fixtureRaw('real-26.7/logs-and-status/gateways_limit_10.json')),
            '*/api/diagnostics/log/core/system' => Http::response('', 403),
            '*/api/routing/settings/search_gateway' => Http::response($this->fixtureRaw('real-26.7/configuration/GatewaySearch.json')),
            '*/api/routing/settings/get' => Http::response($this->fixtureRaw('real-26.7/configuration/RoutingSettings.json')),
            '*/api/routing/group_settings/search' => Http::response('{"errorMessage":"Endpoint not found"}', 404),
        ]);

        $matrix = app(ConnectionTester::class)->test($this->fw);

        $this->assertSame('supported', $matrix['gateway_status']['status']);
        $this->assertSame('supported', $matrix['routes']['status']);
        $this->assertSame('supported', $matrix['gateway_log']['status']);
        $this->assertSame('forbidden', $matrix['system_log']['status']);
        $this->assertSame('supported', $matrix['gateway_config']['status']);
        $this->assertSame('supported', $matrix['routing_settings']['status']);
        $this->assertSame('unsupported', $matrix['group_config']['status']);
        $this->assertSame(7, FirewallCapability::query()->count());
        // Only read-only methods: GET and POST to log search endpoints.
        Http::assertNotSent(fn (Request $r) => ! in_array($r->method(), ['GET', 'POST'], true)
            || ($r->method() === 'POST' && ! str_contains($r->url(), '/api/diagnostics/log/core/')));
    }

    public function test_historical_and_incremental_log_import_with_real_pages(): void
    {
        $pages = [
            1 => $this->fixtureRaw('real-26.7/logs-and-status/gateways_limit_100.json'),
            2 => $this->fixtureRaw('real-26.7/logs-and-status/gateways_page_2.json'),
            3 => $this->fixtureRaw('real-26.7/logs-and-status/gateways_page_3.json'),
        ];
        Http::fake(function (Request $request) use ($pages) {
            $page = (int) ($request->data()['current'] ?? 1);

            return Http::response($pages[$page] ?? '{"rows":[],"total_rows":0}');
        });
        config(['ogm.logs.page_size' => 100, 'ogm.logs.max_pages_initial' => 3, 'ogm.logs.initial_lookback_days' => 60]);

        $run = app(LogImporter::class)->import($this->fw, 'gateways', '', 'initial');

        $this->assertSame('partial', $run->status);
        $this->assertSame(3, $run->pages);
        $this->assertGreaterThan(290, $run->rows_new);
        $state = SyncState::query()->where('stream', 'log:gateways:')->sole();
        $this->assertSame('2026-12-09T07:57:30', $state->watermark_local);
        Http::assertSent(function (Request $r) {
            $body = json_decode($r->body(), true);

            return $r->method() === 'POST' && ($body['rowCount'] ?? null) === 100
                && ($body['searchPhrase'] ?? null) === '' && array_key_exists('sort', $body ?? []);
        });

        // Incremental run: page 1 again (overlap) -> no duplicates, watermark reached on page 1.
        $count = RawLog::query()->count();
        $run2 = app(LogImporter::class)->import($this->fw, 'gateways', '');
        $this->assertSame('incremental', $run2->mode);
        $this->assertTrue($run2->reached_watermark);
        $this->assertSame(1, $run2->pages);
        $this->assertSame(0, $run2->rows_new);
        $this->assertSame($count, RawLog::query()->count());
        $this->assertSame(2, ImportRun::query()->count());
    }

    public function test_scheduler_dispatches_unique_polls_spread_over_interval(): void
    {
        Queue::fake();
        $scheduler = app(PollScheduler::class);
        $scheduler->dispatchDue();
        Queue::assertNothingPushed(); // first call only schedules (spread offsets)

        $this->travel(1000)->seconds();
        $this->assertSame(7, $scheduler->dispatchDue());
        Queue::assertPushed(PollFirewall::class, 7);

        $this->assertSame(PollScheduler::offset($this->fw->id, Endpoint::GatewayStatus, 30), PollScheduler::offset($this->fw->id, Endpoint::GatewayStatus, 30));
        $this->assertLessThan(30, PollScheduler::offset($this->fw->id, Endpoint::GatewayStatus, 30));

        // Firewalls in collector mode are not polled by the server unless explicitly allowed.
        Queue::fake();
        $this->collectorFor($this->fw);
        $this->assertSame(0, $scheduler->dispatchDue());
    }

    public function test_backoff_has_jitter_and_upper_bound(): void
    {
        $now = CarbonImmutable::now();
        $this->assertSame(30, (int) $now->diffInSeconds(PollScheduler::nextAttempt($now, 30, 0), true));
        for ($i = 0; $i < 20; $i++) {
            $delay = (int) $now->diffInSeconds(PollScheduler::nextAttempt($now, 30, 15), true);
            $this->assertGreaterThanOrEqual(300, $delay);
            $this->assertLessThanOrEqual(600, $delay);
        }
    }
}

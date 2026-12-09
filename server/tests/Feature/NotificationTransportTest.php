<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Firewall;
use App\Models\NotificationDelivery;
use App\Models\NotificationIncident;
use App\Models\TransportProfile;
use App\Services\EventRecorder;
use App\Services\Notifications\DeliveryProcessor;
use App\Services\Notifications\NotificationScheduler;
use App\Services\Notifications\Transport\OutgoingMessage;
use App\Services\Notifications\Transport\SmtpTransport;
use App\Services\Notifications\Transport\TransportException;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException as SymfonyTransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\TestCase;

class NotificationTransportTest extends TestCase
{
    private Firewall $fw;

    private NotificationIncident $incident;

    private const TOKEN_URL = 'login.microsoftonline.com/*';

    private const GRAPH_URL = 'graph.microsoft.com/*';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T10:00:00Z'));
        $this->fw = $this->firewall(['name' => 'RGT-FW01']);
        app(EventRecorder::class)->record(Event::CONFIGURATION_CHANGED, CarbonImmutable::now(), 'info', 'confirmed',
            'Gateway configuration changed', 'cfg:1', firewall: $this->fw);
        $this->incident = NotificationIncident::query()->sole();
    }

    private function graph(array $extra = []): TransportProfile
    {
        return TransportProfile::create($extra + [
            'customer_id' => $this->fw->customer_id, 'name' => 'M365', 'method' => 'graph', 'is_enabled' => true,
            'config' => ['tenant_id' => 'contoso.onmicrosoft.com', 'client_id' => '11111111-2222-3333-4444-555555555555',
                'auth' => 'secret', 'client_secret' => 'super-secret-value', 'sender' => 'monitoring@contoso.example', 'save_to_sent' => true],
        ]);
    }

    private function delivery(TransportProfile $profile, array $recipients = ['to' => ['it@contoso.example'], 'cc' => [], 'bcc' => []]): NotificationDelivery
    {
        return NotificationDelivery::create([
            'dedup_key' => 'test:'.Str::uuid7(), 'notification_incident_id' => $this->incident->id, 'customer_id' => $this->fw->customer_id,
            'transport_profile_id' => $profile->id, 'method' => $profile->method, 'kind' => 'notice', 'locale' => 'de',
            'recipients' => $recipients, 'status' => NotificationDelivery::QUEUED, 'scheduled_for' => now(), 'queued_at' => now(),
        ]);
    }

    private function process(NotificationDelivery $delivery): ?string
    {
        return app(DeliveryProcessor::class)->process($delivery->id);
    }

    private static function token(): array
    {
        return ['token_type' => 'Bearer', 'expires_in' => 3599, 'access_token' => 'eyJ0eXAiOiJKV1Qi.fake.token'];
    }

    public function test_graph_send_is_accepted_and_token_is_cached(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(self::token()),
            self::GRAPH_URL => Http::response('', 202, ['request-id' => 'req-123']),
        ]);
        $profile = $this->graph();
        $first = $this->delivery($profile);
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($first));
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($this->delivery($profile)));

        $first->refresh();
        $this->assertSame(202, $first->http_status);
        $this->assertSame('req-123', $first->external_request_id);
        Http::assertSentCount(3); // one token request, two sendMail requests
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/oauth2/v2.0/token')
            && $r['client_secret'] === 'super-secret-value' && $r['scope'] === 'https://graph.microsoft.com/.default'
            && $r['grant_type'] === 'client_credentials');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/users/monitoring%40contoso.example/sendMail')
            && $r->hasHeader('Authorization', 'Bearer eyJ0eXAiOiJKV1Qi.fake.token')
            && $r['message']['toRecipients'][0]['emailAddress']['address'] === 'it@contoso.example'
            && $r['saveToSentItems'] === true && $r['message']['body']['contentType'] === 'HTML');
        // No secrets in the delivery log.
        $this->assertStringNotContainsString('super-secret-value', json_encode($first->attemptHistory()->get()->toArray()));
    }

    public function test_graph_401_refreshes_the_token_once(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()->push(self::token())->push(self::token()),
            self::GRAPH_URL => Http::sequence()->push(['error' => ['code' => 'InvalidAuthenticationToken']], 401)->push('', 202),
        ]);
        $delivery = $this->delivery($this->graph());
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($delivery));
        Http::assertSentCount(4);
    }

    public function test_graph_wrong_secret_is_a_permanent_authentication_error(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['error' => 'invalid_client', 'error_description' => "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: x"], 401),
            self::GRAPH_URL => Http::response('', 202),
        ]);
        $delivery = $this->delivery($this->graph());
        $this->assertSame(NotificationDelivery::FAILED, $this->process($delivery));
        $delivery->refresh();
        $this->assertStringContainsString('AADSTS7000215', $delivery->error);
        $this->assertSame('authentication', $delivery->attemptHistory()->first()->diagnostics['error_code']);
        $this->assertStringNotContainsString('super-secret-value', (string) $delivery->error);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'sendMail'));
    }

    public function test_graph_missing_permission_is_permanent(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(self::token()),
            self::GRAPH_URL => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied. Check credentials and try again.']], 403),
        ]);
        $delivery = $this->delivery($this->graph());
        $this->assertSame(NotificationDelivery::FAILED, $this->process($delivery));
        $attempt = $delivery->fresh()->attemptHistory()->first();
        $this->assertSame('permission', $attempt->diagnostics['error_code']);
        $this->assertSame('ErrorAccessDenied', $attempt->diagnostics['graph_error']);
        $this->assertSame(403, $attempt->http_status);
    }

    public function test_graph_rate_limit_honours_retry_after(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(self::token()),
            self::GRAPH_URL => Http::response(['error' => ['code' => 'ApplicationThrottled']], 429, ['Retry-After' => '120']),
        ]);
        $delivery = $this->delivery($this->graph());
        $this->assertSame(NotificationDelivery::RETRY_SCHEDULED, $this->process($delivery));
        $this->assertSame('2026-12-09T10:02:00Z', $delivery->fresh()->next_attempt_at->toIso8601ZuluString());
    }

    public function test_server_errors_are_retried_with_backoff_until_max_attempts(): void
    {
        config(['ogm.notifications.max_attempts' => 2, 'ogm.notifications.backoff_seconds' => [30, 120]]);
        Http::fake([
            self::TOKEN_URL => Http::response(self::token()),
            self::GRAPH_URL => Http::response(['error' => ['code' => 'ServiceUnavailable']], 500),
        ]);
        $delivery = $this->delivery($this->graph());
        $this->assertSame(NotificationDelivery::RETRY_SCHEDULED, $this->process($delivery));
        $this->assertSame('2026-12-09T10:00:30Z', $delivery->fresh()->next_attempt_at->toIso8601ZuluString());
        $this->travelTo(CarbonImmutable::parse('2026-12-09T10:01:00Z'));
        $this->assertSame(NotificationDelivery::FAILED, $this->process($delivery));
        $this->assertSame(2, $delivery->fresh()->attempts);
        $this->assertSame(['retry', 'failed'], $delivery->fresh()->attemptHistory()->pluck('outcome')->all());
        $this->assertSame(1, Event::query()->where('type', Event::NOTIFICATION_DELIVERY_FAILED)->count(), 'system event about the failure');
    }

    /**
     * Graph sendMail fake: given failures (connection error messages or [body, status]) in order, then 202.
     *
     * @param  list<string|array{0: array<string, mixed>, 1: int}>  $failures
     */
    private function graphResponses(array $failures): Closure
    {
        $calls = 0;

        return function (Request $request) use (&$calls, $failures) {
            $failure = $failures[$calls++] ?? null;
            if (is_string($failure)) {
                return Create::rejectionFor(new ConnectException($failure, $request->toPsrRequest()));
            }

            return $failure === null ? Http::response('', 202) : Http::response($failure[0], $failure[1]);
        };
    }

    public function test_connection_errors_before_and_after_sending_are_distinguished(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(self::token()),
            self::GRAPH_URL => $this->graphResponses([
                'cURL error 7: Failed to connect to graph.microsoft.com port 443: Connection refused',
                'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received',
            ]),
        ]);
        $profile = $this->graph();
        $notSent = $this->delivery($profile);
        $this->assertSame(NotificationDelivery::RETRY_SCHEDULED, $this->process($notSent));

        $unclear = $this->delivery($profile);
        $this->assertSame(NotificationDelivery::DELIVERY_UNKNOWN, $this->process($unclear));
        $this->assertNull($unclear->fresh()->next_attempt_at, 'unclear sends are never retried automatically');

        $this->travelTo(CarbonImmutable::parse('2026-12-09T11:00:00Z'));
        app(NotificationScheduler::class)->sweep(CarbonImmutable::now());
        $this->assertSame(NotificationDelivery::ACCEPTED, $notSent->fresh()->status, 'retried after the connection error');
        $this->assertSame(NotificationDelivery::DELIVERY_UNKNOWN, $unclear->fresh()->status, 'not retried by the scheduler');
        $this->assertTrue(app(DeliveryProcessor::class)->resend($unclear->fresh(), 1), 'operator may resend explicitly');
        $this->assertSame(NotificationDelivery::ACCEPTED, $unclear->fresh()->status);
        $this->assertSame(2, $unclear->fresh()->attempts);
        $this->assertSame(1, $unclear->fresh()->resolution['resent'][0]['by']);
    }

    public function test_fallback_profile_is_used_after_permanent_failure_but_not_after_unclear_send(): void
    {
        $server = TransportProfile::query()->where('is_default', true)->firstOrFail();
        Http::fake([
            self::TOKEN_URL => Http::response(self::token()),
            self::GRAPH_URL => $this->graphResponses([
                [['error' => ['code' => 'ErrorAccessDenied']], 403],
                'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received',
            ]),
        ]);
        $graph = $this->graph(['fallback_profile_id' => $server->id]);
        $delivery = $this->delivery($graph);
        $this->process($delivery);
        $delivery->refresh();
        $this->assertSame(NotificationDelivery::ACCEPTED, $delivery->status, 'sent via the server mail fallback');
        $this->assertSame($server->id, $delivery->transport_profile_id);
        $this->assertSame($graph->id, $delivery->resolution['fallback_from']);
        $this->assertSame(['failed', 'accepted'], $delivery->attemptHistory()->pluck('outcome')->all());

        $unclear = $this->delivery($graph);
        $this->assertSame(NotificationDelivery::DELIVERY_UNKNOWN, $this->process($unclear));
        $this->assertSame($graph->id, $unclear->fresh()->transport_profile_id, 'no fallback after unclear send');
    }

    public function test_smtp_errors_are_classified(): void
    {
        $smtp = app(SmtpTransport::class);
        $auth = new UnexpectedResponseException('Expected response code "235" but got code "535", with message "535 5.7.8 Authentication failed".', 535);
        $this->assertSame(TransportException::PERMANENT, $smtp->classify($auth)->classification);
        $this->assertSame('authentication', $smtp->classify($auth)->errorCode);

        $greylisted = new UnexpectedResponseException('Expected response code "250" but got code "451".', 451);
        $this->assertSame(TransportException::RETRYABLE, $smtp->classify($greylisted)->classification);

        $rejected = new UnexpectedResponseException('Expected response code "250" but got code "550", with message "550 5.1.1 User unknown".', 550);
        $this->assertSame(TransportException::PERMANENT, $smtp->classify($rejected)->classification);

        $lost = new SymfonyTransportException('Connection to "smtp.example:587" has been closed unexpectedly.');
        $lost->appendDebug("> MAIL FROM:<a@example.com>\n< 250 2.1.0 Ok\n> DATA\n< 354 End data with <CR><LF>.<CR><LF>\n");
        $this->assertSame(TransportException::AMBIGUOUS, $smtp->classify($lost)->classification);

        $refused = new SymfonyTransportException('Connection could not be established with host "tcp://192.0.2.10:587": Connection refused');
        $this->assertSame(TransportException::RETRYABLE, $smtp->classify($refused)->classification);
    }

    public function test_smtp_target_is_checked_against_ssrf_rules(): void
    {
        $profile = TransportProfile::create([
            'customer_id' => $this->fw->customer_id, 'name' => 'evil', 'method' => 'smtp', 'is_enabled' => true,
            'config' => ['host' => '169.254.169.254', 'port' => 25, 'encryption' => 'none'],
        ]);
        $delivery = $this->delivery($profile);
        $this->assertSame(NotificationDelivery::FAILED, $this->process($delivery));
        $this->assertStringContainsString('SMTP host not allowed', $delivery->fresh()->error);
    }

    public function test_server_mail_profile_prevents_header_injection_and_sends_to_all_fields(): void
    {
        $server = TransportProfile::query()->where('is_default', true)->firstOrFail();
        $delivery = $this->delivery($server, ['to' => ['a@example.com'], 'cc' => ['b@example.com'], 'bcc' => ['c@example.com']]);
        Event::query()->update(['summary' => "Changed\r\nBcc: evil@example.com"]);
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($delivery));
        $sent = app('mail.manager')->mailer()->getSymfonyTransport()->messages()->last();
        $email = $sent->getOriginalMessage();
        $this->assertSame(['a@example.com'], array_map(fn ($a) => $a->getAddress(), $email->getTo()));
        $this->assertSame(['b@example.com'], array_map(fn ($a) => $a->getAddress(), $email->getCc()));
        $this->assertContains('c@example.com', array_map(fn ($a) => $a->getAddress(), $sent->getEnvelope()->getRecipients()));
        $this->assertStringNotContainsString("\n", (string) $email->getSubject());
        $this->assertNotContains('evil@example.com', array_map(fn ($a) => $a->getAddress(), $sent->getEnvelope()->getRecipients()));
        $this->assertSame('auto-generated', $email->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
        $this->assertSame('ogm-delivery-'.$delivery->id, $email->getHeaders()->get('X-OGM-Reference')?->getBodyAsString());
        $this->assertSame("a\x20b", OutgoingMessage::cleanHeader("a\r\nb"));
    }

    public function test_webhook_status_codes(): void
    {
        Http::fake(['hooks.example/fail' => Http::response('x', 500), 'hooks.example/gone' => Http::response('x', 404)]);
        $retry = TransportProfile::create(['customer_id' => $this->fw->customer_id, 'name' => 'w1', 'method' => 'webhook', 'is_enabled' => true, 'config' => ['url' => 'https://hooks.example/fail']]);
        $gone = TransportProfile::create(['customer_id' => $this->fw->customer_id, 'name' => 'w2', 'method' => 'webhook', 'is_enabled' => true, 'config' => ['url' => 'https://hooks.example/gone']]);
        $this->assertSame(NotificationDelivery::RETRY_SCHEDULED, $this->process($this->delivery($retry, [])));
        $this->assertSame(NotificationDelivery::FAILED, $this->process($this->delivery($gone, [])));
    }

    public function test_rate_limit_and_recovery_after_restart(): void
    {
        $server = TransportProfile::query()->where('is_default', true)->firstOrFail();
        $server->update(['rate_limit_per_minute' => 1]);
        $first = $this->delivery($server);
        $second = $this->delivery($server);
        $this->assertSame(NotificationDelivery::ACCEPTED, $this->process($first));
        $this->assertSame(NotificationDelivery::QUEUED, $this->process($second), 'rate limited');
        $this->assertNotNull($second->fresh()->next_attempt_at);

        // A worker died while sending: the state is unknown, not "sent" and not retried.
        $stuck = $this->delivery($server);
        $stuck->forceFill(['status' => NotificationDelivery::SENDING, 'last_attempt_at' => now()->subMinutes(15)])->save();
        // A job got lost: re-dispatched by the scheduler.
        $lost = $this->delivery($server);
        $lost->forceFill(['queued_at' => now()->subMinutes(20), 'scheduled_for' => now()->subMinutes(20)])->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T10:05:00Z'));
        $server->update(['rate_limit_per_minute' => null]);
        [$redispatched, $unknown] = app(NotificationScheduler::class)->sweep(CarbonImmutable::now());
        $this->assertSame(1, $unknown);
        $this->assertSame(NotificationDelivery::DELIVERY_UNKNOWN, $stuck->fresh()->status);
        $this->assertGreaterThanOrEqual(1, $redispatched);
        $this->assertSame(NotificationDelivery::ACCEPTED, $lost->fresh()->status, 'sync queue processed the re-dispatched job');
    }
}

<?php

namespace App\Services\Notifications\Transport;

use App\Models\TransportProfile;
use App\Security\BlockedTargetException;
use App\Security\TargetGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Generic HTTP webhook (JSON). Optional HMAC-SHA256 signature over "timestamp.body" in
 * X-OGM-Signature. SSRF protection: resolved address is checked and pinned, no redirects.
 *
 * Profile config: url, secret.
 */
class WebhookTransport implements Transport
{
    public function __construct(private readonly TargetGuard $guard) {}

    public function send(TransportProfile $profile, OutgoingMessage $message): TransportResult
    {
        $body = (string) json_encode([
            'kind' => $message->kind,
            'subject' => $message->subject,
            'text' => $message->text,
        ] + $message->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->post($profile, $body);
    }

    public function probe(TransportProfile $profile): array
    {
        $url = (string) $profile->setting('url', '');
        $target = $this->target($profile, $url);

        return ['url' => preg_replace('/\?.*/', '?…', $url), 'resolved' => $target['ips'][0], 'note' => 'no request sent'];
    }

    private function post(TransportProfile $profile, string $body): TransportResult
    {
        $url = (string) $profile->setting('url', '');
        $target = $this->target($profile, $url);
        $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'opnsense-gateway-monitor/'.config('app.version')];
        $secret = (string) $profile->setting('secret', '');
        if ($secret !== '') {
            $timestamp = (string) time();
            $headers['X-OGM-Timestamp'] = $timestamp;
            $headers['X-OGM-Signature'] = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        }
        $options = ['allow_redirects' => false];
        if (! filter_var($target['host'], FILTER_VALIDATE_IP) && defined('CURLOPT_RESOLVE')) {
            $ip = $target['ips'][0];
            $options['curl'] = [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)]];
        }

        $started = hrtime(true);
        try {
            $response = Http::withHeaders($headers)->timeout(15)->connectTimeout(5)->withOptions($options)
                ->withBody($body, 'application/json')->post($url);
        } catch (ConnectionException $e) {
            if (GraphTransport::requestNotSent($e->getMessage())) {
                throw TransportException::retryable('Webhook not reachable: '.$e->getMessage(), $e);
            }

            throw TransportException::ambiguous('Webhook: connection lost after the request was sent', $e);
        }
        $status = $response->status();
        $requestId = $response->header('X-Request-Id') ?: null;
        if ($response->successful()) {
            return new TransportResult(externalRequestId: $requestId, httpStatus: $status,
                durationMs: (int) ((hrtime(true) - $started) / 1_000_000), diagnostics: ['webhook' => 'HTTP '.$status]);
        }
        $message = 'webhook responded HTTP '.$status;
        if ($status === 429 || $status >= 500) {
            throw TransportException::retryable($message, null, ['http_status' => $status],
                GraphTokenProvider::retryAfter($response->header('Retry-After')), $status, $requestId);
        }

        throw TransportException::permanent($message, null, ['http_status' => $status], $status, $requestId, 'rejected');
    }

    /**
     * @return array{scheme: string, host: string, port: int, ips: list<string>}
     */
    private function target(TransportProfile $profile, string $url): array
    {
        $allow = $profile->customer_id === null
            ? (bool) config('ogm.security.webhook_allow_private') || (bool) config('ogm.notifications.global_allow_private', true)
            : (bool) config('ogm.security.webhook_allow_private');
        try {
            return $this->guard->check($url, allowPrivate: $allow);
        } catch (BlockedTargetException $e) {
            throw TransportException::permanent('Webhook target not allowed: '.$e->getMessage(), $e, errorCode: 'blocked_target');
        }
    }
}

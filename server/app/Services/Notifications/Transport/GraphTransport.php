<?php

namespace App\Services\Notifications\Transport;

use App\Models\TransportProfile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Microsoft Graph sendMail (application permission Mail.Send, restricted to the intended
 * mailboxes with Exchange Online application RBAC). HTTP 202 = accepted, not delivered.
 *
 * Profile config: tenant_id, client_id, auth (secret|certificate), client_secret,
 * certificate, private_key, certificate_password, sender, save_to_sent.
 */
class GraphTransport implements Transport
{
    public function __construct(private readonly GraphTokenProvider $tokens) {}

    public function send(TransportProfile $profile, OutgoingMessage $message): TransportResult
    {
        $sender = $this->sender($profile);
        $limit = (int) config('ogm.notifications.graph.max_inline_bytes', 3 * 1024 * 1024);
        if ($message->attachmentBytes() > $limit) {
            throw TransportException::permanent(sprintf('Graph: attachments too large (%d bytes, limit %d)', $message->attachmentBytes(), $limit), errorCode: 'too_large');
        }

        $body = ['message' => $this->payload($profile, $message), 'saveToSentItems' => (bool) $profile->setting('save_to_sent', true)];
        $url = rtrim((string) config('ogm.notifications.graph.endpoint'), '/').'/users/'.rawurlencode($sender).'/sendMail';
        $started = hrtime(true);

        $response = $this->post($profile, $url, $body, false);
        if ($response->status() === 401) {
            // Token revoked or expired early: one retry with a fresh token.
            $this->tokens->forget($profile);
            $response = $this->post($profile, $url, $body, true);
        }
        $requestId = $response->header('request-id') ?: ($response->header('client-request-id') ?: null);
        $duration = (int) ((hrtime(true) - $started) / 1_000_000);

        if ($response->status() === 202) {
            return new TransportResult(
                externalRequestId: $requestId,
                httpStatus: 202,
                durationMs: $duration,
                diagnostics: ['graph' => 'accepted (HTTP 202)', 'sender' => $sender],
            );
        }

        throw $this->failure($response, $requestId);
    }

    public function probe(TransportProfile $profile): array
    {
        $started = hrtime(true);
        $this->tokens->token($profile, true);

        return [
            'tenant_id' => $profile->setting('tenant_id'),
            'client_id' => $profile->setting('client_id'),
            'auth' => $profile->setting('auth', 'secret'),
            'sender' => $this->sender($profile),
            'token' => 'acquired',
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'note' => 'Mail.Send and mailbox scope are only verified by a test message.',
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function post(TransportProfile $profile, string $url, array $body, bool $freshToken): Response
    {
        $token = $this->tokens->token($profile, $freshToken);
        $clientRequestId = (string) Str::uuid();
        try {
            return Http::withToken($token)->acceptJson()
                ->withHeaders(['client-request-id' => $clientRequestId, 'return-client-request-id' => 'true'])
                ->timeout((int) config('ogm.notifications.graph.timeout_seconds', 30))->connectTimeout(10)
                ->post($url, $body);
        } catch (ConnectionException $e) {
            $diagnostics = ['client_request_id' => $clientRequestId];
            if (self::requestNotSent($e->getMessage())) {
                throw TransportException::retryable('Graph not reachable: '.$e->getMessage(), $e, $diagnostics);
            }

            throw TransportException::ambiguous('Graph: connection lost after the request was sent: '.$e->getMessage(), $e, $diagnostics, $clientRequestId);
        }
    }

    /**
     * Connection errors that happen before the request is transmitted.
     */
    public static function requestNotSent(string $error): bool
    {
        return (bool) preg_match('/Could not resolve|Failed to connect|Connection refused|Connection timed out|Couldn\'t connect|SSL connect error|certificate|cURL error (6|7|35|60)\b/i', $error);
    }

    private function failure(Response $response, ?string $requestId): TransportException
    {
        $status = $response->status();
        $code = (string) $response->json('error.code', 'http_'.$status);
        $text = mb_substr((string) $response->json('error.message', ''), 0, 300);
        $diagnostics = ['http_status' => $status, 'graph_error' => $code, 'graph_message' => $text];
        $message = sprintf('Graph sendMail HTTP %d %s%s', $status, $code, $text !== '' ? ': '.$text : '');

        if ($status === 429 || $status === 503 || $status === 504 || $status >= 500) {
            return TransportException::retryable($message, null, $diagnostics, GraphTokenProvider::retryAfter($response->header('Retry-After')), $status, $requestId);
        }
        $errorCode = match (true) {
            $status === 401 => 'authentication',
            $status === 403 => 'permission', // Mail.Send missing or mailbox outside the RBAC scope
            $status === 404 => 'mailbox_not_found',
            $status === 413 => 'too_large',
            default => 'rejected',
        };

        return TransportException::permanent($message, null, $diagnostics, $status, $requestId, $errorCode);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(TransportProfile $profile, OutgoingMessage $message): array
    {
        $addresses = fn (array $list) => array_map(fn (string $a) => ['emailAddress' => ['address' => $a]], $list);
        $payload = [
            'subject' => OutgoingMessage::cleanHeader($message->subject),
            'body' => ['contentType' => 'HTML', 'content' => $message->html],
            'toRecipients' => $addresses($message->to),
        ];
        if ($message->cc !== []) {
            $payload['ccRecipients'] = $addresses($message->cc);
        }
        if ($message->bcc !== []) {
            $payload['bccRecipients'] = $addresses($message->bcc);
        }
        $replyTo = $message->replyTo ?: $profile->reply_to;
        if ($replyTo) {
            $payload['replyTo'] = $addresses([$replyTo]);
        }
        if ($profile->from_name) {
            // Graph usually shows the mailbox display name; the name is passed where supported.
            $payload['from'] = ['emailAddress' => ['address' => $this->sender($profile), 'name' => OutgoingMessage::cleanHeader($profile->from_name, 120)]];
        }
        if ($message->attachments !== []) {
            $payload['attachments'] = array_map(fn (array $a) => [
                '@odata.type' => '#microsoft.graph.fileAttachment',
                'name' => $a['name'],
                'contentType' => $a['mime'],
                'contentBytes' => base64_encode($a['content']),
            ], $message->attachments);
        }
        if ($message->reference !== null) {
            $payload['internetMessageHeaders'] = [['name' => 'X-OGM-Reference', 'value' => OutgoingMessage::cleanHeader($message->reference, 120)]];
        }

        return $payload;
    }

    private function sender(TransportProfile $profile): string
    {
        $sender = (string) ($profile->setting('sender') ?: $profile->from_address);
        if (! filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            throw TransportException::permanent('Graph: sender mailbox missing or invalid', errorCode: 'configuration');
        }

        return $sender;
    }
}

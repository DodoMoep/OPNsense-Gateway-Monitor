<?php

namespace App\Services\Notifications;

use App\Models\Firewall;
use App\Models\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Security\TargetGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * Delivery over SMTP or generic HTTP webhook. New channel types implement send<Type>().
 */
class ChannelSender
{
    public const TYPES = ['email', 'webhook'];

    public function __construct(private readonly TargetGuard $guard) {}

    public function send(NotificationChannel $channel, NotificationDelivery $delivery): void
    {
        $message = $this->message($delivery);
        match ($channel->type) {
            'email' => $this->sendEmail($channel, $message),
            'webhook' => $this->sendWebhook($channel, $message),
            default => throw new RuntimeException('unsupported channel type '.$channel->type),
        };
    }

    /**
     * @return array<string,mixed>
     */
    public function message(NotificationDelivery $delivery): array
    {
        $event = $delivery->event;
        if ($delivery->kind === 'summary') {
            $payload = $delivery->payload ?? [];
            $firewall = isset($payload['firewall_id']) ? Firewall::find($payload['firewall_id']) : null;

            return [
                'kind' => 'summary',
                'subject' => sprintf('[OGM] %s: %d events received after offline period', $firewall?->name ?? 'firewall', $payload['events'] ?? 0),
                'text' => sprintf("Firewall: %s\nEvents: %d\nPeriod: %s - %s (UTC)\nThe events were recorded locally and synchronized later; see the event list for details.",
                    $firewall?->name ?? '?', $payload['events'] ?? 0, $payload['first_at'] ?? '?', $payload['last_at'] ?? '?'),
                'data' => $payload,
            ];
        }
        if ($delivery->kind === 'test') {
            return ['kind' => 'test', 'subject' => '[OGM] Test notification', 'text' => 'Test notification from OPNsense Gateway Monitor.', 'data' => []];
        }
        if ($event === null) {
            throw new RuntimeException('delivery without event');
        }
        $prefix = match ($delivery->kind) {
            'repeat' => '[OGM][repeat] ',
            'escalation' => '[OGM][ESCALATION] ',
            'recovery' => '[OGM][recovered] ',
            default => '[OGM] ',
        };
        $location = trim(($event->customer?->name ?? '').' / '.($event->site?->name ?? '').' / '.($event->firewall?->name ?? ''), ' /');

        return [
            'kind' => $delivery->kind,
            'subject' => mb_substr($prefix.$event->summary, 0, 250),
            'text' => implode("\n", array_filter([
                $event->summary,
                'Type: '.$event->type,
                'Severity: '.$event->severity,
                'Confidence: '.$event->confidence,
                'Occurred (UTC): '.$event->occurred_at->toIso8601ZuluString(),
                $location !== '' ? 'Location: '.$location : null,
                $event->gateway ? 'Gateway: '.$event->gateway->name : null,
                $event->is_historical ? 'Note: reported late (historical data).' : null,
                url('/events/'.$event->id),
            ])),
            'data' => [
                'event_uuid' => $event->uuid,
                'type' => $event->type,
                'severity' => $event->severity,
                'confidence' => $event->confidence,
                'occurred_at' => $event->occurred_at->toIso8601ZuluString(),
                'customer' => $event->customer?->name,
                'site' => $event->site?->name,
                'firewall' => $event->firewall?->name,
                'gateway' => $event->gateway?->name,
                'details' => $event->details,
                'historical' => $event->is_historical,
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $message
     */
    private function sendEmail(NotificationChannel $channel, array $message): void
    {
        $recipients = array_values(array_filter((array) ($channel->config['recipients'] ?? []), fn ($r) => filter_var($r, FILTER_VALIDATE_EMAIL)));
        if ($recipients === []) {
            throw new RuntimeException('no valid recipients');
        }
        Mail::raw($message['text'], function ($mail) use ($recipients, $message) {
            $mail->to($recipients)->subject($message['subject']);
        });
    }

    /**
     * @param  array<string,mixed>  $message
     */
    private function sendWebhook(NotificationChannel $channel, array $message): void
    {
        $url = (string) ($channel->config['url'] ?? '');
        $target = $this->guard->check($url, allowPrivate: (bool) config('ogm.security.webhook_allow_private'));
        $body = json_encode(['kind' => $message['kind'], 'subject' => $message['subject'], 'text' => $message['text']] + $message['data'], JSON_UNESCAPED_SLASHES);
        $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'opnsense-gateway-monitor/'.config('app.version')];
        if (! empty($channel->config['secret'])) {
            $timestamp = (string) time();
            $headers['X-OGM-Timestamp'] = $timestamp;
            $headers['X-OGM-Signature'] = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, (string) $channel->config['secret']);
        }
        $options = ['allow_redirects' => false];
        if (! filter_var($target['host'], FILTER_VALIDATE_IP) && defined('CURLOPT_RESOLVE')) {
            $ip = $target['ips'][0];
            $options['curl'] = [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)]];
        }
        $response = Http::withHeaders($headers)->timeout(10)->connectTimeout(5)->withOptions($options)
            ->withBody($body, 'application/json')->post($url);
        if (! $response->successful()) {
            throw new RuntimeException('webhook responded HTTP '.$response->status());
        }
    }
}

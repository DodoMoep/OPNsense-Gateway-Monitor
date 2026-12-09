<?php

namespace App\Services\Notifications\Transport;

use App\Models\TransportProfile;
use App\OpnSense\CaStore;
use App\Security\BlockedTargetException;
use App\Security\TargetGuard;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * SMTP via Symfony Mailer: STARTTLS, implicit TLS or (with warning) unencrypted, optional
 * authentication, certificate verification incl. own CA, timeout.
 *
 * Profile config: use_server_settings | host, port, encryption (starttls|tls|none), username,
 * password, verify_peer, ca_pem, timeout, local_domain.
 */
class SmtpTransport implements Transport
{
    public function __construct(private readonly TargetGuard $guard) {}

    public function send(TransportProfile $profile, OutgoingMessage $message): TransportResult
    {
        $started = hrtime(true);
        $transport = $this->transport($profile);
        $email = $this->email($profile, $message);
        try {
            $sent = $transport->send($email);
        } catch (TransportExceptionInterface $e) {
            throw $this->classify($e);
        } finally {
            if ($transport instanceof EsmtpTransport) {
                try {
                    $transport->stop();
                } catch (Throwable) {
                    // connection already gone
                }
            }
        }

        $debug = $sent?->getDebug() ?? '';

        return new TransportResult(
            messageId: $sent?->getMessageId(),
            durationMs: (int) ((hrtime(true) - $started) / 1_000_000),
            diagnostics: ['smtp' => $this->lastResponse($debug), 'server' => $this->serverLabel($profile)],
        );
    }

    public function probe(TransportProfile $profile): array
    {
        $started = hrtime(true);
        $transport = $this->transport($profile);
        if (! $transport instanceof EsmtpTransport) {
            return ['server' => $this->serverLabel($profile), 'note' => 'server mailer '.config('mail.default').' (no connection test)'];
        }
        try {
            $transport->start(); // connect, EHLO, STARTTLS, AUTH
            $transport->stop();
        } catch (TransportExceptionInterface $e) {
            throw $this->classify($e);
        }

        return [
            'server' => $this->serverLabel($profile),
            'encryption' => $profile->setting('encryption', 'starttls'),
            'authenticated' => $profile->setting('username') ? true : false,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ];
    }

    public function transport(TransportProfile $profile): TransportInterface
    {
        if ($profile->setting('use_server_settings')) {
            $mailer = Mail::mailer();
            if (! $mailer instanceof Mailer) {
                throw TransportException::permanent('server mailer does not support direct sending');
            }

            return $mailer->getSymfonyTransport();
        }

        $host = (string) $profile->setting('host', '');
        $encryption = (string) $profile->setting('encryption', 'starttls');
        $port = (int) $profile->setting('port', $encryption === 'tls' ? 465 : 587);
        try {
            $target = $this->guard->checkHost($host, $port, self::allowPrivate($profile));
        } catch (BlockedTargetException $e) {
            throw TransportException::permanent('SMTP host not allowed: '.$e->getMessage(), $e);
        }
        $ip = $target['ips'][0];

        // Connect to the checked address (no DNS rebinding); TLS is verified against the host name.
        $transport = new EsmtpTransport(str_contains($ip, ':') ? '['.$ip.']' : $ip, $port, $encryption === 'tls');
        if (method_exists($transport, 'setAutoTls')) {
            $transport->setAutoTls($encryption === 'starttls');
        }
        if ($encryption === 'starttls' && method_exists($transport, 'setRequireTls')) {
            $transport->setRequireTls(true);
        }
        if ($profile->setting('username')) {
            $transport->setUsername((string) $profile->setting('username'));
            $transport->setPassword((string) $profile->setting('password', ''));
        }
        if ($profile->setting('local_domain')) {
            $transport->setLocalDomain((string) $profile->setting('local_domain'));
        }

        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout((float) $profile->setting('timeout', config('ogm.notifications.smtp_timeout_seconds', 20)));
            $verify = (bool) $profile->setting('verify_peer', true);
            $ssl = [
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
                'allow_self_signed' => false,
                'peer_name' => $target['host'],
                'SNI_enabled' => true,
            ];
            $ca = (string) $profile->setting('ca_pem', '');
            if ($ca !== '' && CaStore::isValid($ca)) {
                $ssl['cafile'] = CaStore::path($ca);
            }
            $stream->setStreamOptions(['ssl' => $ssl]);
        }

        return $transport;
    }

    public static function allowPrivate(TransportProfile $profile): bool
    {
        return $profile->customer_id === null
            ? (bool) config('ogm.notifications.global_allow_private', true)
            : (bool) config('ogm.notifications.customer_allow_private', false);
    }

    public function email(TransportProfile $profile, OutgoingMessage $message): Email
    {
        $fromAddress = $profile->from_address ?: (string) config('mail.from.address');
        $fromName = OutgoingMessage::cleanHeader($profile->from_name ?: (string) config('mail.from.name'), 120);

        $email = (new Email)
            ->from(new Address($fromAddress, $fromName))
            ->subject(OutgoingMessage::cleanHeader($message->subject))
            ->text($message->text)
            ->html($message->html);
        foreach ($message->to as $address) {
            $email->addTo($address);
        }
        foreach ($message->cc as $address) {
            $email->addCc($address);
        }
        foreach ($message->bcc as $address) {
            $email->addBcc($address);
        }
        $replyTo = $message->replyTo ?: $profile->reply_to;
        if ($replyTo) {
            $email->replyTo($replyTo);
        }
        foreach ($message->attachments as $attachment) {
            $email->attach($attachment['content'], $attachment['name'], $attachment['mime']);
        }
        if ($message->reference !== null) {
            $email->getHeaders()->addTextHeader('X-OGM-Reference', OutgoingMessage::cleanHeader($message->reference, 120));
        }
        $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');

        return $email;
    }

    /**
     * SMTP reply codes decide; a connection loss after "354" (data being transmitted) is
     * ambiguous because the server may have accepted the message.
     */
    public function classify(TransportExceptionInterface $e): TransportException
    {
        $debug = $e->getDebug();
        $diagnostics = ['smtp' => $this->lastResponse($debug)];
        $code = (int) $e->getCode();
        $message = 'SMTP: '.$this->sanitize($e->getMessage());

        if (in_array($code, [530, 534, 535, 538], true) || stripos($e->getMessage(), 'authenticate') !== false) {
            return TransportException::permanent($message, $e, $diagnostics, errorCode: 'authentication');
        }
        if ($code >= 500 && $code < 600) {
            return TransportException::permanent($message, $e, $diagnostics, errorCode: (string) $code);
        }
        if ($code >= 400 && $code < 500) {
            return TransportException::retryable($message, $e, $diagnostics);
        }
        if (preg_match('/^< 354/m', $debug) === 1) {
            return TransportException::ambiguous($message.' (connection lost after message transfer)', $e, $diagnostics);
        }
        if (stripos($e->getMessage(), 'certificate') !== false || stripos($e->getMessage(), 'TLS') !== false) {
            return TransportException::permanent($message, $e, $diagnostics, errorCode: 'tls');
        }

        return TransportException::retryable($message, $e, $diagnostics);
    }

    private function lastResponse(string $debug): string
    {
        $lines = array_values(array_filter(explode("\n", $debug), fn ($l) => str_starts_with($l, '< ')));

        return $this->sanitize(substr((string) end($lines), 2, 200));
    }

    private function sanitize(string $text): string
    {
        // AUTH exchanges are base64; never expose them.
        return (string) preg_replace('/(AUTH\s+\w+)\s+\S+/i', '$1 ***', mb_substr($text, 0, 500));
    }

    private function serverLabel(TransportProfile $profile): string
    {
        if ($profile->setting('use_server_settings')) {
            return 'server mailer ('.config('mail.default').')';
        }

        return $profile->setting('host').':'.$profile->setting('port');
    }
}

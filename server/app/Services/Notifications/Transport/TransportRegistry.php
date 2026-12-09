<?php

namespace App\Services\Notifications\Transport;

use App\Models\TransportProfile;
use Illuminate\Contracts\Container\Container;

/**
 * Maps profile methods to transport implementations. Additional methods (e.g. other mail
 * APIs) are added here without touching the notification logic.
 */
class TransportRegistry
{
    /** @var array<string, class-string<Transport>> */
    private array $map = [
        TransportProfile::SMTP => SmtpTransport::class,
        TransportProfile::GRAPH => GraphTransport::class,
        TransportProfile::WEBHOOK => WebhookTransport::class,
    ];

    public function __construct(private readonly Container $container) {}

    public function for(TransportProfile $profile): Transport
    {
        $class = $this->map[$profile->method] ?? null;
        if ($class === null) {
            throw TransportException::permanent('unsupported transport method '.$profile->method, errorCode: 'configuration');
        }

        /** @var Transport */
        return $this->container->make($class);
    }
}

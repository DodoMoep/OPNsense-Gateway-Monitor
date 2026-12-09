<?php

namespace App\Services\Notifications\Transport;

use App\Models\TransportProfile;

/**
 * Common interface of all send methods, independent of the notification logic.
 * New methods are registered in {@see TransportRegistry}.
 */
interface Transport
{
    /**
     * @throws TransportException
     */
    public function send(TransportProfile $profile, OutgoingMessage $message): TransportResult;

    /**
     * Connection and authentication check without sending (for the test page).
     *
     * @return array<string, mixed> diagnostics without secrets
     *
     * @throws TransportException
     */
    public function probe(TransportProfile $profile): array;
}

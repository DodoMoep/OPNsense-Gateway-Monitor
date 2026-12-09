<?php

namespace App\Services;

use App\Jobs\ProcessEventNotifications;
use App\Models\Collector;
use App\Models\Event;
use App\Models\Firewall;
use App\Models\Gateway;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates events idempotently (dedup_key) and hands them to the notification pipeline.
 */
class EventRecorder
{
    /** When true (historic import/rebuild) events are flagged historical. */
    private bool $forceHistorical = false;

    public function historical(bool $value): void
    {
        $this->forceHistorical = $value;
    }

    /**
     * @param  array<string,mixed>  $details
     */
    public function record(
        string $type,
        CarbonInterface $occurredAt,
        string $severity,
        string $confidence,
        string $summary,
        string $dedupKey,
        ?Firewall $firewall = null,
        ?Gateway $gateway = null,
        ?Collector $collector = null,
        array $details = [],
        ?Model $subject = null,
        ?int $rawLogId = null,
    ): ?Event {
        $dedupKey = mb_substr($type.':'.$dedupKey, 0, 191);
        if (Event::query()->where('dedup_key', $dedupKey)->exists()) {
            return null;
        }

        $customerId = $firewall->customer_id ?? $collector?->customer_id;
        $siteId = $firewall->site_id ?? $collector?->site_id;
        if ($customerId === null && ! in_array($type, Event::SYSTEM_TYPES, true)) {
            return null;
        }

        $receivedAt = CarbonImmutable::now('UTC');
        $historical = $this->forceHistorical
            || $receivedAt->diffInSeconds(CarbonImmutable::parse($occurredAt), true) > (int) config('ogm.state.historical_threshold_seconds');

        $event = new Event([
            'uuid' => (string) Str::uuid7(),
            'customer_id' => $customerId,
            'site_id' => $siteId,
            'firewall_id' => $firewall?->id,
            'gateway_id' => $gateway?->id,
            'collector_id' => $collector?->id,
            'type' => $type,
            'severity' => $severity,
            'confidence' => $confidence,
            'occurred_at' => $occurredAt,
            'received_at' => $receivedAt,
            'is_historical' => $historical,
            'summary' => mb_substr($summary, 0, 500),
            'details' => $details ?: null,
            'dedup_key' => $dedupKey,
            'subject_type' => $subject ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
            'raw_log_id' => $rawLogId,
        ]);

        try {
            $event->save();
        } catch (UniqueConstraintViolationException) {
            return null; // concurrent insert of the same event
        }

        ProcessEventNotifications::dispatch($event->id)->afterCommit();

        return $event;
    }

    /**
     * System event without customer (failed jobs/tasks, notification problems).
     * Deduplicated per key; only global rules and unrestricted users see it.
     *
     * @param  array<string,mixed>  $details
     */
    public function system(string $type, string $summary, string $dedupKey, array $details = [], string $severity = 'warning'): ?Event
    {
        try {
            return $this->record($type, CarbonImmutable::now('UTC'), $severity, 'confirmed', $summary, 'sys:'.$dedupKey, details: $details);
        } catch (Throwable) {
            // Database unavailable: nothing more we can do here; the failure is logged by the caller.
            return null;
        }
    }
}

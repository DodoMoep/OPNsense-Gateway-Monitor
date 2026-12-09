<?php

namespace App\Services;

use App\Models\Collector;
use App\Models\DataGap;
use App\Models\Event;
use App\Models\Firewall;
use Carbon\CarbonImmutable;

/**
 * Detects and maintains data gaps (brief sections 10, 17, 18).
 *
 * Gaps are derived from the continuity of observations. Late data (collector sync) that
 * falls into a gap shrinks or splits it, so a gap that was open while a collector was
 * offline disappears once the buffered data arrives.
 */
class DataGapService
{
    public function __construct(private readonly EventRecorder $events) {}

    /**
     * Register an observation of $dataType at $at; $previous is the latest observation of the
     * same type before $at (null if none) and $next the earliest after $at.
     */
    public function observe(Firewall $firewall, string $dataType, CarbonImmutable $at, ?CarbonImmutable $previous, ?CarbonImmutable $next, int $thresholdSeconds): void
    {
        // 1) Gaps that contain this observation are split/shrunk.
        $containing = DataGap::query()->where('firewall_id', $firewall->id)->where('data_type', $dataType)
            ->where('started_at', '<', $at)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $at))
            ->get();
        foreach ($containing as $gap) {
            $originalEnd = $gap->ended_at ? CarbonImmutable::parse($gap->ended_at) : null;
            $gap->update(['ended_at' => $at, 'status' => 'closed']);
            if ($gap->started_at->diffInSeconds($at, true) <= $thresholdSeconds) {
                $gap->delete();
            }
            // Remaining part after this observation.
            if ($next !== null && $next->diffInSeconds($at, true) > $thresholdSeconds) {
                DataGap::create([
                    'firewall_id' => $firewall->id,
                    'data_type' => $dataType,
                    'started_at' => $at,
                    'ended_at' => $originalEnd ?? $next,
                    'reason' => $gap->reason,
                    'reconstructable' => $gap->reconstructable,
                    'status' => 'closed',
                    'detected_at' => now(),
                ]);
            }
        }

        // 2) A new gap between the previous observation and this one.
        if ($previous !== null && $at->diffInSeconds($previous, true) > $thresholdSeconds) {
            $exists = DataGap::query()->where('firewall_id', $firewall->id)->where('data_type', $dataType)
                ->where('started_at', '<', $at)->where('ended_at', '>', $previous)->exists();
            if (! $exists) {
                $gap = DataGap::create([
                    'firewall_id' => $firewall->id,
                    'data_type' => $dataType,
                    'started_at' => $previous,
                    'ended_at' => $at,
                    'reason' => 'no_observations',
                    'reconstructable' => false,
                    'status' => 'closed',
                    'detected_at' => now(),
                ]);
                $this->events->record(
                    Event::DATA_GAP, $previous, 'warning', 'confirmed',
                    sprintf('No %s data for %ds', $dataType, $at->diffInSeconds($previous, true)),
                    "fw:{$firewall->id}:{$dataType}:{$previous->getTimestamp()}",
                    firewall: $firewall, details: ['data_type' => $dataType, 'from' => $previous->toIso8601ZuluString(), 'to' => $at->toIso8601ZuluString()],
                    subject: $gap,
                );
            }
        }
    }

    /**
     * Open-ended gap while no data arrives at all (e.g. collector offline). It is shrunk by
     * {@see observe()} once buffered data is synchronized.
     */
    public function openGap(Firewall $firewall, string $dataType, CarbonImmutable $since, string $reason, bool $reconstructable): void
    {
        $open = DataGap::query()->where('firewall_id', $firewall->id)->where('data_type', $dataType)->whereNull('ended_at')->exists();
        if ($open) {
            return;
        }
        DataGap::create([
            'firewall_id' => $firewall->id,
            'data_type' => $dataType,
            'started_at' => $since,
            'ended_at' => null,
            'reason' => $reason,
            'reconstructable' => $reconstructable,
            'status' => 'open',
            'detected_at' => now(),
        ]);
    }

    /**
     * Explicit gap reported by a collector (buffer limit reached, data dropped) or log import.
     */
    public function record(?Firewall $firewall, ?Collector $collector, string $dataType, CarbonImmutable $from, ?CarbonImmutable $to, string $reason, bool $reconstructable): DataGap
    {
        $gap = DataGap::query()->firstOrCreate([
            'firewall_id' => $firewall?->id,
            'collector_id' => $collector?->id,
            'data_type' => $dataType,
            'started_at' => $from,
        ], [
            'ended_at' => $to,
            'reason' => mb_substr($reason, 0, 255),
            'reconstructable' => $reconstructable,
            'status' => $to ? 'closed' : 'open',
            'detected_at' => now(),
        ]);

        if ($gap->wasRecentlyCreated && ($firewall || $collector)) {
            $this->events->record(
                Event::DATA_GAP, $from, 'warning', 'confirmed',
                sprintf('Data gap (%s): %s', $dataType, $reason),
                'gap:'.$gap->id,
                firewall: $firewall, collector: $collector,
                details: ['data_type' => $dataType, 'reason' => $reason, 'reconstructable' => $reconstructable],
                subject: $gap,
            );
        }

        return $gap;
    }
}

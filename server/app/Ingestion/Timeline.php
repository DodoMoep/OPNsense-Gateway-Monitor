<?php

namespace App\Ingestion;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Generic state timeline writer for segment tables
 * (gateway_status_history, firewall_availability_history, collector_availability_history).
 *
 * A segment covers [started_at, ended_at ?? last_observed_at]. Consecutive observations of
 * the same state further apart than $staleSeconds start a new segment, leaving an unknown
 * gap in between. Late observations inside a covered segment are counted but do not split it.
 *
 * @template TModel of Model
 */
final class Timeline
{
    /**
     * @param  class-string<TModel>  $modelClass
     */
    public function __construct(
        private readonly string $modelClass,
        private readonly string $foreignKey,
    ) {}

    /**
     * @param  array<string,mixed>  $attributes  extra columns for new segments
     * @return array{changed: bool, previous: ?string, segment: Model}
     */
    public function observe(int $ownerId, string $state, CarbonImmutable $at, int $staleSeconds, array $attributes = []): array
    {
        $class = $this->modelClass;

        /** @var Model|null $current */
        $current = $class::query()->where($this->foreignKey, $ownerId)
            ->where('started_at', '<=', $at)->orderByDesc('started_at')->orderByDesc('id')->first();

        if ($current !== null) {
            $lastObserved = CarbonImmutable::parse($current->getAttribute('last_observed_at'));
            $covered = $at->lessThanOrEqualTo($lastObserved);
            if ($covered) {
                // Late duplicate or out-of-order reading inside a known segment.
                $current->increment('observations', 1);

                return ['changed' => false, 'previous' => $current->getAttribute('state'), 'segment' => $current];
            }
            $contiguous = $at->diffInSeconds($lastObserved, true) <= $staleSeconds;
            if ($contiguous && $current->getAttribute('state') === $state) {
                $current->forceFill(['last_observed_at' => $at, 'ended_at' => null])->save();
                $current->increment('observations', 1);

                return ['changed' => false, 'previous' => $state, 'segment' => $current];
            }
            // Close the current segment: at the new observation if contiguous, otherwise at its
            // last observation (the time in between is unknown).
            if ($current->getAttribute('ended_at') === null || CarbonImmutable::parse($current->getAttribute('ended_at'))->greaterThan($at)) {
                $current->forceFill(['ended_at' => $contiguous ? $at : $lastObserved])->save();
            }
        }

        // A later segment directly after this observation with the same state can be extended back.
        /** @var Model|null $next */
        $next = $class::query()->where($this->foreignKey, $ownerId)
            ->where('started_at', '>', $at)->orderBy('started_at')->first();
        if ($next !== null && $next->getAttribute('state') === $state
            && CarbonImmutable::parse($next->getAttribute('started_at'))->diffInSeconds($at, true) <= $staleSeconds) {
            $next->forceFill(['started_at' => $at])->save();
            $next->increment('observations', 1);

            return ['changed' => false, 'previous' => $current?->getAttribute('state'), 'segment' => $next];
        }

        $endedAt = null;
        if ($next !== null && CarbonImmutable::parse($next->getAttribute('started_at'))->diffInSeconds($at, true) <= $staleSeconds) {
            $endedAt = $next->getAttribute('started_at');
        }

        $segment = $class::query()->create(array_merge($attributes, [
            $this->foreignKey => $ownerId,
            'state' => $state,
            'started_at' => $at,
            'last_observed_at' => $at,
            'ended_at' => $endedAt,
        ]));

        $previousState = $current?->getAttribute('state');
        $changed = $current !== null && $previousState !== $state
            && $at->diffInSeconds(CarbonImmutable::parse($current->getAttribute('last_observed_at')), true) <= $staleSeconds;

        return ['changed' => $changed, 'previous' => $previousState, 'segment' => $segment];
    }
}

<?php

namespace App\Services\Direct;

use App\Jobs\PollFirewall;
use App\Models\Firewall;
use App\Models\SyncState;
use App\OpnSense\Endpoint;
use Carbon\CarbonImmutable;

/**
 * Decides which direct-mode polls are due. Polls are spread over the interval by a stable
 * per-firewall offset, failures back off exponentially with jitter, and the PollFirewall job is
 * unique per firewall+endpoint so the same data type is never polled in parallel.
 */
class PollScheduler
{
    /**
     * @return int number of dispatched jobs
     */
    public function dispatchDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now('UTC');
        $count = 0;

        $firewalls = Firewall::query()->where('is_enabled', true)
            ->where(fn ($q) => $q->where('monitoring_mode', Firewall::MODE_DIRECT)
                ->orWhere(fn ($q) => $q->where('monitoring_mode', Firewall::MODE_COLLECTOR)->where('allow_parallel_collection', true)))
            ->get();

        foreach ($firewalls as $firewall) {
            if (! $firewall->hasCredentials()) {
                continue;
            }
            $states = SyncState::query()->where('firewall_id', $firewall->id)->where('source', 'direct')
                ->where('stream', 'like', 'poll:%')->get()->keyBy('stream');

            foreach (Endpoint::cases() as $endpoint) {
                $stream = 'poll:'.$endpoint->value;
                $state = $states->get($stream);
                if ($state === null) {
                    // First sighting: only schedule (spread by a stable offset), poll in a later tick.
                    SyncState::create([
                        'firewall_id' => $firewall->id, 'stream' => $stream, 'source' => 'direct',
                        'next_attempt_at' => $now->addSeconds(1 + self::offset($firewall->id, $endpoint, $firewall->interval($endpoint->intervalKey()))),
                    ]);

                    continue;
                }
                if ($state->next_attempt_at !== null && $now->lessThan($state->next_attempt_at)) {
                    continue;
                }
                PollFirewall::dispatch($firewall->id, $endpoint->value);
                $count++;
            }
        }

        return $count;
    }

    public static function offset(int $firewallId, Endpoint $endpoint, int $interval): int
    {
        return crc32($firewallId.':'.$endpoint->value) % max(1, $interval);
    }

    public static function nextAttempt(CarbonImmutable $now, int $interval, int $failures): CarbonImmutable
    {
        if ($failures <= 0) {
            return $now->addSeconds($interval);
        }
        $base = (int) config('ogm.http.backoff_base_seconds');
        $max = (int) config('ogm.http.backoff_max_seconds');
        $delay = min($max, $base * (2 ** min($failures - 1, 10)));
        $delay = max($interval, $delay);
        // Full jitter in [delay/2, delay].
        $jittered = random_int(intdiv($delay, 2), $delay);

        return $now->addSeconds($jittered);
    }
}

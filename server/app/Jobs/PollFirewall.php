<?php

namespace App\Jobs;

use App\Ingestion\IngestionService;
use App\Models\Firewall;
use App\Models\SyncState;
use App\OpnSense\Endpoint;
use App\OpnSense\OpnSenseClient;
use App\Services\Direct\LogImporter;
use App\Services\Direct\PollScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;

/**
 * Direct mode: polls one endpoint (data type) of one firewall.
 */
class PollFirewall implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(
        public readonly int $firewallId,
        public readonly string $endpoint,
    ) {
        $this->onQueue('polling');
    }

    public function uniqueId(): string
    {
        return $this->firewallId.':'.$this->endpoint;
    }

    public function handle(IngestionService $ingestion, LogImporter $importer): void
    {
        $firewall = Firewall::find($this->firewallId);
        $endpoint = Endpoint::tryFrom($this->endpoint);
        if ($firewall === null || $endpoint === null || ! $firewall->isPolledDirectly()) {
            return;
        }
        $stream = 'poll:'.$endpoint->value;
        $state = SyncState::query()->firstOrCreate(['firewall_id' => $firewall->id, 'stream' => $stream, 'source' => 'direct']);
        $now = CarbonImmutable::now('UTC');
        $ok = true;
        $error = null;

        if ($endpoint->logType() !== null) {
            foreach ((array) config('ogm.logs.streams') as [$logType, $phrase]) {
                if ($logType !== $endpoint->logType()) {
                    continue;
                }
                $run = $importer->import($firewall, $logType, $phrase);
                if ($run->status === 'failed') {
                    $ok = false;
                    $error = $run->error;
                    break;
                }
            }
        } else {
            $result = OpnSenseClient::for($firewall)->call($endpoint);
            $ingestion->ingest($firewall, [$result->toRecord($firewall->id, (string) Str::uuid7())], 'direct');
            $ok = $result->ok();
            $error = $result->ok() ? null : $result->errorClass.': '.$result->errorMessage;
        }

        $failures = $ok ? 0 : $state->consecutive_failures + 1;
        $state->update([
            'last_attempt_at' => $now,
            'last_success_at' => $ok ? $now : $state->last_success_at,
            'last_error' => $error !== null ? mb_substr($error, 0, 1000) : null,
            'consecutive_failures' => $failures,
            'next_attempt_at' => PollScheduler::nextAttempt($now, $firewall->interval($endpoint->intervalKey()), $failures),
        ]);
    }
}

<?php

namespace App\Jobs;

use App\Models\Firewall;
use App\Services\AuditLogger;
use App\Services\Direct\LogImporter;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;

/**
 * Manual / initial historical log import in direct mode. In collector mode the request is
 * delivered to the collector via its configuration.
 */
class ImportFirewallLogs implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(
        public readonly int $firewallId,
        public readonly ?string $from,
        public readonly ?int $userId,
    ) {
        $this->onQueue('polling');
    }

    public function uniqueId(): string
    {
        return 'import:'.$this->firewallId;
    }

    public static function request(Firewall $firewall, ?CarbonImmutable $from, ?int $userId): void
    {
        app(AuditLogger::class)->log('firewall.log_import_requested', $firewall, ['from' => $from?->toIso8601ZuluString()], $userId);

        if ($firewall->monitoring_mode === Firewall::MODE_COLLECTOR && ! $firewall->allow_parallel_collection) {
            $tz = $firewall->effectiveTimezone();
            $firewall->forceFill(['collector_reimport' => [
                'id' => (string) Str::uuid7(),
                'from_local' => ($from ?? CarbonImmutable::now()->subDays((int) config('ogm.logs.initial_lookback_days')))->setTimezone($tz)->format('Y-m-d\TH:i:s'),
                'requested_at' => now()->toIso8601ZuluString(),
            ]])->save();

            return;
        }
        dispatch(new self($firewall->id, $from?->toIso8601ZuluString(), $userId));
    }

    public function handle(LogImporter $importer): void
    {
        $firewall = Firewall::find($this->firewallId);
        if ($firewall === null) {
            return;
        }
        $from = $this->from ? CarbonImmutable::parse($this->from) : null;
        foreach ((array) config('ogm.logs.streams') as [$logType, $phrase]) {
            $importer->import($firewall, $logType, $phrase, $from ? 'manual' : 'initial', $from, $this->userId);
        }
    }
}

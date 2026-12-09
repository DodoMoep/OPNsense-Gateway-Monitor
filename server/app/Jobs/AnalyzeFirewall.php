<?php

namespace App\Jobs;

use App\Ingestion\DirtyState;
use App\Ingestion\IngestionService;
use App\Models\Firewall;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Re-runs derived analysis (outages, failover, groups, warnings) for a firewall.
 * Used as retry path and for manual "rebuild" from the UI.
 */
class AnalyzeFirewall implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $backoff = 60;

    /**
     * @param  array<string,string>  $routesFrom
     */
    public function __construct(
        public readonly int $firewallId,
        public readonly ?string $alarmsFrom,
        public readonly array $routesFrom,
        public readonly bool $statusChanged,
        public readonly bool $configChanged,
    ) {}

    public static function fromDirty(int $firewallId, DirtyState $dirty): self
    {
        return new self(
            $firewallId,
            $dirty->alarmsFrom?->toIso8601ZuluString(),
            array_map(fn (CarbonImmutable $c) => $c->toIso8601ZuluString(), $dirty->routesFrom),
            $dirty->statusChanged,
            $dirty->configChanged,
        );
    }

    public static function full(int $firewallId, CarbonImmutable $from): self
    {
        return new self($firewallId, $from->toIso8601ZuluString(), ['inet' => $from->toIso8601ZuluString(), 'inet6' => $from->toIso8601ZuluString()], true, true);
    }

    public function handle(IngestionService $ingestion): void
    {
        $firewall = Firewall::find($this->firewallId);
        if ($firewall === null) {
            return;
        }
        $dirty = new DirtyState;
        if ($this->alarmsFrom) {
            $dirty->alarms(CarbonImmutable::parse($this->alarmsFrom));
        }
        foreach ($this->routesFrom as $family => $from) {
            $dirty->routes($family, CarbonImmutable::parse($from));
        }
        $dirty->statusChanged = $this->statusChanged;
        $dirty->configChanged = $this->configChanged;

        $lock = Cache::lock('ogm:ingest:firewall:'.$firewall->id, 300);
        $lock->block(120, fn () => $ingestion->analyze($firewall, $dirty));
    }
}

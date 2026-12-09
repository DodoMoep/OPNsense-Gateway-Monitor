<?php

namespace App\Ingestion;

use Carbon\CarbonImmutable;

/**
 * Tracks which derived data must be recomputed after a set of records was ingested.
 */
final class DirtyState
{
    public ?CarbonImmutable $alarmsFrom = null;

    /** @var array<string, CarbonImmutable> address family => from */
    public array $routesFrom = [];

    public bool $statusChanged = false;

    public bool $configChanged = false;

    public function alarms(CarbonImmutable $from): void
    {
        $this->alarmsFrom = $this->alarmsFrom === null || $from->lessThan($this->alarmsFrom) ? $from : $this->alarmsFrom;
    }

    public function routes(string $family, CarbonImmutable $from): void
    {
        $current = $this->routesFrom[$family] ?? null;
        $this->routesFrom[$family] = $current === null || $from->lessThan($current) ? $from : $current;
    }

    public function isEmpty(): bool
    {
        return $this->alarmsFrom === null && $this->routesFrom === [] && ! $this->statusChanged && ! $this->configChanged;
    }
}

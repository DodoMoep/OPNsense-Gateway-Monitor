<?php

namespace App\Ingestion\Logs;

use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Converts offset-less firewall log timestamps to UTC (ADR-0004).
 *
 * Rows must be fed newest first (API order). For ambiguous local times (DST fall-back)
 * the offset is chosen so that UTC timestamps stay monotonically non-increasing.
 */
final class LocalTimeConverter
{
    private ?CarbonImmutable $previousUtc = null;

    public function __construct(private readonly DateTimeZone $zone) {}

    public static function normalize(string $timestamp): ?string
    {
        $timestamp = trim($timestamp);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})/', $timestamp, $m)) {
            return $m[1].'T'.$m[2];
        }

        return null;
    }

    /**
     * @return array{0: CarbonImmutable, 1: bool} UTC time and ambiguity flag
     */
    public function toUtc(string $local): array
    {
        // Timestamps that already carry an offset are taken as-is.
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', trim($local))) {
            $utc = CarbonImmutable::parse($local)->utc();
            $this->previousUtc = $utc;

            return [$utc, false];
        }

        $normalized = self::normalize($local) ?? $local;
        $candidates = $this->candidates($normalized);
        $ambiguous = count($candidates) > 1;

        $chosen = $candidates[0];
        if ($ambiguous && $this->previousUtc !== null) {
            // Prefer the latest candidate that does not exceed the previous (newer) row.
            $valid = array_filter($candidates, fn (CarbonImmutable $c) => $c->lessThanOrEqualTo($this->previousUtc));
            if ($valid !== []) {
                usort($valid, fn ($a, $b) => $b <=> $a);
                $chosen = $valid[0];
            }
        } elseif ($ambiguous) {
            // No context: choose the later instant (second occurrence) for the newest row.
            $chosen = end($candidates);
        }

        $this->previousUtc = $chosen;

        return [$chosen, $ambiguous || $this->nonExistent($normalized, $chosen)];
    }

    /**
     * @return list<CarbonImmutable> sorted ascending
     */
    private function candidates(string $local): array
    {
        $naive = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s', $local, 'UTC');
        if ($naive === false) {
            return [CarbonImmutable::parse($local, $this->zone)->utc()];
        }
        $out = [];
        // Try every offset used by the zone around that time; keep those that map back.
        $transitions = $this->zone->getTransitions($naive->getTimestamp() - 2 * 86400, $naive->getTimestamp() + 2 * 86400) ?: [];
        $offsets = array_unique(array_merge(
            array_map(fn ($t) => (int) $t['offset'], $transitions),
            [$this->zone->getOffset($naive)],
        ));
        foreach ($offsets as $offset) {
            $utc = $naive->subSeconds($offset);
            if ($utc->setTimezone($this->zone)->format('Y-m-d\TH:i:s') === $local) {
                $out[$utc->getTimestamp()] = $utc;
            }
        }
        if ($out === []) {
            // Non-existent local time (spring-forward gap): shift forward using the pre-gap offset.
            $offset = min($offsets);
            $out[] = $naive->subSeconds($offset);
        }
        ksort($out);

        return array_values($out);
    }

    private function nonExistent(string $local, CarbonImmutable $utc): bool
    {
        return $utc->setTimezone($this->zone)->format('Y-m-d\TH:i:s') !== $local;
    }

    /**
     * Naive local arithmetic used for watermark cut-offs (string domain).
     */
    public static function subtractSeconds(string $local, int $seconds): string
    {
        $naive = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s', self::normalize($local) ?? $local, 'UTC');

        return $naive === false ? $local : $naive->subSeconds($seconds)->format('Y-m-d\TH:i:s');
    }
}

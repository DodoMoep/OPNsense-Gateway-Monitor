<?php

namespace App\Ingestion\Logs;

use App\OpnSense\ApiResult;
use Closure;

/**
 * Paginated, idempotent log retrieval (brief section 10, ADR-0003/0004).
 *
 * Guarantees:
 * - stops at: empty page, short page, total_rows indicating no more pages, watermark minus
 *   overlap reached, identical consecutive page (anomaly) or max pages (anomaly);
 * - detects page shifts caused by new log lines arriving during the import and removes the
 *   duplicated boundary rows;
 * - assigns occurrence numbers for identical rows and drops the oldest (possibly split)
 *   second unless the end of the log was reached;
 * - returns nothing on error so that progress is only committed for complete windows.
 *
 * This algorithm is mirrored in collector/internal/logs/pager.go.
 */
final class LogPager
{
    /**
     * @param  Closure(int $page): ApiResult  $fetchPage
     */
    public function fetch(
        Closure $fetchPage,
        int $rowCount,
        int $maxPages,
        ?string $cutoffLocal,
    ): LogWindow {
        $all = [];
        $pages = 0;
        $fetched = 0;
        $anomalies = [];
        $reachedWatermark = false;
        $reachedEnd = false;
        $previousSignature = null;
        $previousPage = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $result = $fetchPage($page);
            if (! $result->ok()) {
                return new LogWindow([], $pages, $fetched, false, false, $anomalies, null, null, $result->errorMessage ?? 'request failed', $result->errorClass);
            }
            $pages++;
            $payload = $result->payload ?? [];
            $rows = array_values(array_filter($payload['rows'] ?? [], 'is_array'));
            $fetched += count($rows);

            if ($rows === []) {
                $reachedEnd = true;
                break;
            }

            $signature = hash('sha256', implode("\n", array_map(fn ($r) => Fingerprint::baseKey('', $r), $rows)));
            if ($signature === $previousSignature) {
                $anomalies[] = "identical_page:{$page}";
                break;
            }
            $previousSignature = $signature;

            $pageSize = count($rows);
            // Overlap: tail of previous page repeated at head of this page. OPNsense 26.7 repeats
            // exactly one row between page 1 and 2 (observed in fixtures); additional overlap
            // means new log lines arrived during the import (page shift).
            if ($previousPage !== []) {
                $shift = self::overlap($previousPage, $rows);
                if ($shift > 1 || ($shift === 1 && $page > 2)) {
                    $anomalies[] = "page_shift:{$page}:{$shift}";
                }
                $rows = array_slice($rows, $shift);
            }
            $previousPage = $rows;
            array_push($all, ...$rows);

            $oldest = self::oldest($rows);
            if ($cutoffLocal !== null && $oldest !== null && $oldest < $cutoffLocal) {
                $reachedWatermark = true;
                break;
            }
            if ($pageSize < $rowCount) {
                $reachedEnd = true;
                break;
            }
            $total = $payload['total_rows'] ?? $payload['total'] ?? null;
            if (is_numeric($total) && (int) $total <= $page * $rowCount) {
                $reachedEnd = true;
                break;
            }
            if ($page === $maxPages) {
                $anomalies[] = 'max_pages_reached';
            }
        }

        $rows = self::withOccurrences($all);
        $oldestLocal = self::oldest($rows);
        $newestLocal = self::newest($rows);

        if (! $reachedEnd && $oldestLocal !== null) {
            // The oldest second may be split across an unfetched page boundary.
            $rows = array_values(array_filter($rows, fn ($r) => LocalTimeConverter::normalize((string) $r['timestamp']) !== $oldestLocal));
            if ($rows === [] && $all !== []) {
                // Everything in one second: keep them (rare; documented limitation).
                $rows = self::withOccurrences($all);
                $anomalies[] = 'single_second_window';
            }
        }

        return new LogWindow($rows, $pages, $fetched, $reachedWatermark, $reachedEnd, $anomalies, $newestLocal, $oldestLocal);
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    public static function withOccurrences(array $rows): array
    {
        $counts = [];
        foreach ($rows as $i => $row) {
            $key = Fingerprint::baseKey('', $row);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $rows[$i]['occurrence'] = $counts[$key];
        }

        return $rows;
    }

    /**
     * @param  list<array<string,mixed>>  $previous
     * @param  list<array<string,mixed>>  $current
     */
    public static function overlap(array $previous, array $current): int
    {
        $max = min(count($previous), count($current));
        for ($k = $max; $k > 0; $k--) {
            $tail = array_slice($previous, -$k);
            $head = array_slice($current, 0, $k);
            $same = true;
            foreach ($tail as $i => $row) {
                if (Fingerprint::baseKey('', $row) !== Fingerprint::baseKey('', $head[$i])) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                return $k;
            }
        }

        return 0;
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     */
    public static function oldest(array $rows): ?string
    {
        $min = null;
        foreach ($rows as $row) {
            $ts = LocalTimeConverter::normalize((string) ($row['timestamp'] ?? ''));
            if ($ts !== null && ($min === null || $ts < $min)) {
                $min = $ts;
            }
        }

        return $min;
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     */
    public static function newest(array $rows): ?string
    {
        $max = null;
        foreach ($rows as $row) {
            $ts = LocalTimeConverter::normalize((string) ($row['timestamp'] ?? ''));
            if ($ts !== null && ($max === null || $ts > $max)) {
                $max = $ts;
            }
        }

        return $max;
    }
}

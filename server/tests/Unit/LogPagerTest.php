<?php

namespace Tests\Unit;

use App\Ingestion\Logs\LogPager;
use App\OpnSense\ApiResult;
use App\OpnSense\Endpoint;
use Carbon\CarbonImmutable;
use Closure;
use Tests\TestCase;

class LogPagerTest extends TestCase
{
    /**
     * @param  array<int, array<mixed>|null>  $pages  page => payload (null = error)
     */
    private function fetcher(array $pages, array &$calls = []): Closure
    {
        return function (int $page) use ($pages, &$calls) {
            $calls[] = $page;
            $payload = array_key_exists($page, $pages) ? $pages[$page] : ['rows' => [], 'total_rows' => 0];
            if ($payload === null) {
                return new ApiResult(Endpoint::GatewayLog, CarbonImmutable::now(), null, 1, null, 'timeout', 'timed out');
            }

            return new ApiResult(Endpoint::GatewayLog, CarbonImmutable::now(), 200, 1, $payload, null, null);
        };
    }

    public function test_real_fixture_pages_are_merged_without_duplicates(): void
    {
        // OPNsense 26.7 repeats the last row of page 1 as first row of page 2.
        $page1 = $this->fixture('real-26.7/logs-and-status/gateways_limit_100.json');
        $page2 = $this->fixture('real-26.7/logs-and-status/gateways_page_2.json');
        $page3 = $this->fixture('real-26.7/logs-and-status/gateways_page_3.json');
        $reference = $this->fixture('real-26.7/logs-and-status/gateways_limit_1000.json')['rows'];

        $window = (new LogPager)->fetch($this->fetcher([1 => $page1, 2 => $page2, 3 => $page3]), 100, 3, null);

        $this->assertFalse($window->failed());
        $this->assertContains('max_pages_reached', $window->anomalies);
        $this->assertNotContains('page_shift:2:1', $window->anomalies, 'single overlap on page 2 is expected behaviour, not an anomaly');
        // 300 rows fetched, 1 duplicate removed -> rows 1..299 of the reference, minus the oldest (possibly split) second.
        $lines = array_map(fn ($r) => $r['timestamp'].$r['line'], $window->rows);
        $expected = array_map(fn ($r) => $r['timestamp'].$r['line'], array_slice($reference, 0, 299));
        $oldest = min(array_column(array_slice($reference, 0, 299), 'timestamp'));
        $expected = array_values(array_filter($expected, fn ($l) => ! str_starts_with($l, $oldest)));
        $this->assertSame($expected, $lines);
    }

    public function test_stops_at_watermark_cutoff(): void
    {
        $page1 = $this->fixture('real-26.7/logs-and-status/gateways_limit_100.json');
        $calls = [];
        $window = (new LogPager)->fetch($this->fetcher([1 => $page1], $calls), 100, 50, '2026-12-09T00:00:00');

        $this->assertSame([1], $calls);
        $this->assertTrue($window->reachedWatermark);
    }

    public function test_short_page_and_total_rows_end_the_import(): void
    {
        $rows = [$this->row('2026-12-09T10:00:00', 'ALERT: A (Addr: 1.1.1.1 Alarm: none -> loss RTT: 1 ms RTTd: 1 ms Loss: 20 %)')];
        $calls = [];
        $window = (new LogPager)->fetch($this->fetcher([1 => ['rows' => $rows, 'total_rows' => 1]], $calls), 100, 10, null);
        $this->assertSame([1], $calls);
        $this->assertTrue($window->reachedEnd);
        $this->assertCount(1, $window->rows, 'end reached: oldest second is kept');
    }

    public function test_identical_pages_and_empty_responses_do_not_loop(): void
    {
        $rows = [];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = $this->row(sprintf('2026-12-09T10:00:%02d', 59 - $i), "line {$i}");
        }
        $calls = [];
        $window = (new LogPager)->fetch(function (int $p) use (&$calls, $rows) {
            $calls[] = $p;

            return new ApiResult(Endpoint::GatewayLog, CarbonImmutable::now(), 200, 1, ['rows' => $rows, 'total_rows' => 999999], null, null);
        }, 10, 100, null);

        $this->assertSame([1, 2], $calls);
        $this->assertContains('identical_page:2', $window->anomalies);

        $window = (new LogPager)->fetch($this->fetcher([1 => ['rows' => []]]), 10, 100, null);
        $this->assertTrue($window->reachedEnd);
        $this->assertSame([], $window->rows);
    }

    public function test_new_logs_during_import_shift_pages_and_are_deduplicated(): void
    {
        $all = [];
        for ($i = 0; $i < 30; $i++) {
            $all[] = $this->row(sprintf('2026-12-09T10:%02d:00', 59 - $i), "event {$i}");
        }
        $page1 = array_slice($all, 0, 10);
        // Two new lines arrived before page 2 was requested: page 2 starts two rows "later".
        $page2 = array_slice($all, 8, 10);
        $page3 = array_slice($all, 18, 10);
        $window = (new LogPager)->fetch($this->fetcher([
            1 => ['rows' => $page1, 'total_rows' => 11],
            2 => ['rows' => $page2, 'total_rows' => 21],
            3 => ['rows' => $page3, 'total_rows' => 28],
        ]), 10, 3, null);

        $this->assertContains('page_shift:2:2', $window->anomalies);
        $lines = array_column($window->rows, 'line');
        $this->assertSame(count($lines), count(array_unique($lines)));
        $this->assertCount(28, $lines);
    }

    public function test_error_returns_no_rows(): void
    {
        $page1 = $this->fixture('real-26.7/logs-and-status/gateways_limit_100.json');
        $window = (new LogPager)->fetch($this->fetcher([1 => $page1, 2 => null]), 100, 5, null);
        $this->assertTrue($window->failed());
        $this->assertSame('timeout', $window->errorClass);
        $this->assertSame([], $window->rows);
    }

    public function test_identical_real_events_get_occurrence_numbers(): void
    {
        $line = 'WAN2_STATIC 8.8.4.4: sendto error: 65';
        $rows = LogPager::withOccurrences([
            $this->row('2026-12-09T10:00:01', $line),
            $this->row('2026-12-09T10:00:01', $line),
            $this->row('2026-12-09T10:00:00', $line),
        ]);
        $this->assertSame([1, 2, 1], array_column($rows, 'occurrence'));
    }

    public function test_gap_detection_when_logs_rotated(): void
    {
        $rows = [$this->row('2026-12-09T10:00:00', 'a'), $this->row('2026-12-09T09:00:00', 'b')];
        $window = (new LogPager)->fetch($this->fetcher([1 => ['rows' => $rows, 'total_rows' => 2]]), 100, 10, '2026-12-01T00:00:00');
        $this->assertTrue($window->reachedEnd);
        $this->assertFalse($window->reachedWatermark);
        $this->assertTrue($window->hasGap('2026-12-01T01:15:00'));
        $this->assertFalse($window->hasGap('2026-12-09T09:30:00'));
    }
}

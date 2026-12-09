<?php

namespace Tests\Unit;

use App\Ingestion\Logs\LocalTimeConverter;
use DateTimeZone;
use Tests\TestCase;

class LocalTimeConverterTest extends TestCase
{
    public function test_winter_time_offset_matches_fixture_epoch(): void
    {
        // Fixture configctl line: "event @ 1796805440.14 ... 09:37:20" -> local CET.
        $converter = new LocalTimeConverter(new DateTimeZone('Europe/Berlin'));
        [$utc, $ambiguous] = $converter->toUtc('2026-12-09T09:37:20');

        $this->assertSame(1796805440, $utc->getTimestamp());
        $this->assertFalse($ambiguous);
    }

    public function test_ambiguous_fall_back_hour_keeps_monotonic_order(): void
    {
        // 2026-10-25: 03:00 CEST -> 02:00 CET; 02:30 exists twice.
        $converter = new LocalTimeConverter(new DateTimeZone('Europe/Berlin'));
        // Rows newest first: 02:10 (second pass, CET), 02:50 (first pass, CEST), 02:30 (first pass).
        [$a, $ambA] = $converter->toUtc('2026-10-25T02:10:00');
        [$b, $ambB] = $converter->toUtc('2026-10-25T02:50:00');
        [$c] = $converter->toUtc('2026-10-25T02:30:00');

        $this->assertTrue($ambA);
        $this->assertTrue($ambB);
        $this->assertSame('2026-10-25T01:10:00Z', $a->toIso8601ZuluString());
        $this->assertSame('2026-10-25T00:50:00Z', $b->toIso8601ZuluString());
        $this->assertSame('2026-10-25T00:30:00Z', $c->toIso8601ZuluString());
        $this->assertTrue($a->greaterThan($b) && $b->greaterThan($c));
    }

    public function test_non_existent_spring_forward_time_is_flagged(): void
    {
        $converter = new LocalTimeConverter(new DateTimeZone('Europe/Berlin'));
        [, $flag] = $converter->toUtc('2026-03-29T02:30:00');
        $this->assertTrue($flag);
    }

    public function test_timestamps_with_offset_are_respected(): void
    {
        $converter = new LocalTimeConverter(new DateTimeZone('Europe/Berlin'));
        [$utc] = $converter->toUtc('2026-12-09T09:37:20+00:00');
        $this->assertSame('2026-12-09T09:37:20Z', $utc->toIso8601ZuluString());
    }

    public function test_watermark_arithmetic_is_naive(): void
    {
        $this->assertSame('2026-12-09T06:42:30', LocalTimeConverter::subtractSeconds('2026-12-09T07:57:30', 4500));
        $this->assertSame('2026-12-09T07:57:30', LocalTimeConverter::normalize('2026-12-09 07:57:30.123'));
        $this->assertNull(LocalTimeConverter::normalize('garbage'));
    }
}

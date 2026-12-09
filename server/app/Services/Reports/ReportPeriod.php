<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Report periods (previous complete interval) and run times in the schedule's time zone.
 */
final class ReportPeriod
{
    /**
     * Previous complete period relative to $at (UTC boundaries returned).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function previous(string $interval, CarbonImmutable $at, string $timezone): array
    {
        $local = $at->setTimezone($timezone);
        [$start, $end] = match ($interval) {
            'daily' => [$local->startOfDay()->subDay(), $local->startOfDay()],
            'weekly' => [$local->startOfWeek(CarbonInterface::MONDAY)->subWeek(), $local->startOfWeek(CarbonInterface::MONDAY)],
            'monthly' => [$local->startOfMonth()->subMonthNoOverflow(), $local->startOfMonth()],
            'quarterly' => [$local->startOfQuarter()->subMonthsNoOverflow(3), $local->startOfQuarter()],
            'yearly' => [$local->startOfYear()->subYear(), $local->startOfYear()],
            default => throw new InvalidArgumentException('unknown interval '.$interval),
        };

        return [$start->utc(), $end->utc()];
    }

    /**
     * Next run time after $after: first day of the next period at the send time (local).
     */
    public static function nextRun(string $interval, string $sendTime, string $timezone, CarbonImmutable $after): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $sendTime.':0'));
        $local = $after->setTimezone($timezone);
        $start = match ($interval) {
            'daily' => $local->startOfDay(),
            'weekly' => $local->startOfWeek(CarbonInterface::MONDAY),
            'monthly' => $local->startOfMonth(),
            'quarterly' => $local->startOfQuarter(),
            'yearly' => $local->startOfYear(),
            default => throw new InvalidArgumentException('unknown interval '.$interval),
        };
        $candidate = $start->setTime($hour, $minute);
        while ($candidate->lte($local)) {
            $candidate = match ($interval) {
                'daily' => $candidate->addDay(),
                'weekly' => $candidate->addWeek(),
                'monthly' => $candidate->addMonthNoOverflow(),
                'quarterly' => $candidate->addMonthsNoOverflow(3),
                default => $candidate->addYear(),
            };
        }

        return $candidate->utc();
    }

    /**
     * Human readable period: "November 2026", "KW 49/2026", "Q4 2026", "09.12.2026", "2026".
     */
    public static function label(string $interval, CarbonImmutable $start, string $timezone, string $locale): string
    {
        $local = $start->setTimezone($timezone)->locale($locale);

        return match ($interval) {
            'daily' => $locale === 'de' ? $local->format('d.m.Y') : $local->format('Y-m-d'),
            'weekly' => ($locale === 'de' ? 'KW ' : 'Week ').$local->isoWeek().'/'.$local->isoWeekYear(),
            'monthly' => $local->translatedFormat('F Y'),
            'quarterly' => 'Q'.$local->quarter.' '.$local->year,
            default => (string) $local->year,
        };
    }
}

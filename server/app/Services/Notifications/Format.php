<?php

namespace App\Services\Notifications;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Locale- and time-zone-aware formatting for messages and reports.
 */
final class Format
{
    public function __construct(
        public readonly string $locale = 'de',
        public readonly string $timezone = 'Europe/Berlin',
    ) {}

    public function dateTime(?CarbonInterface $at): string
    {
        if ($at === null) {
            return $this->unknown();
        }
        $local = CarbonImmutable::instance($at)->setTimezone($this->timezone);

        return $this->locale === 'de' ? $local->format('d.m.Y H:i:s') : $local->format('Y-m-d H:i:s');
    }

    public function date(?CarbonInterface $at): string
    {
        if ($at === null) {
            return $this->unknown();
        }
        $local = CarbonImmutable::instance($at)->setTimezone($this->timezone);

        return $this->locale === 'de' ? $local->format('d.m.Y') : $local->format('Y-m-d');
    }

    public function time(?CarbonInterface $at): string
    {
        return $at === null ? $this->unknown() : CarbonImmutable::instance($at)->setTimezone($this->timezone)->format('H:i:s');
    }

    /**
     * "32 Minuten 43 Sekunden" / "32 minutes 43 seconds".
     */
    public function duration(?int $seconds): string
    {
        if ($seconds === null || $seconds < 0) {
            return $this->unknown();
        }
        $units = $this->locale === 'de'
            ? [[86400, 'Tag', 'Tage'], [3600, 'Stunde', 'Stunden'], [60, 'Minute', 'Minuten'], [1, 'Sekunde', 'Sekunden']]
            : [[86400, 'day', 'days'], [3600, 'hour', 'hours'], [60, 'minute', 'minutes'], [1, 'second', 'seconds']];
        $parts = [];
        foreach ($units as [$size, $one, $many]) {
            if ($seconds >= $size) {
                $n = intdiv($seconds, $size);
                $seconds -= $n * $size;
                $parts[] = $n.' '.($n === 1 ? $one : $many);
            }
            if (count($parts) === 2) {
                break; // two units are enough for readability
            }
        }

        return $parts === [] ? ($this->locale === 'de' ? '0 Sekunden' : '0 seconds') : implode(' ', $parts);
    }

    public function percent(?float $value, int $decimals = 2): string
    {
        if ($value === null) {
            return $this->unknown();
        }

        return number_format($value, $decimals, $this->locale === 'de' ? ',' : '.', $this->locale === 'de' ? '.' : ',').' %';
    }

    public function number(?float $value, int $decimals = 1, string $suffix = ''): string
    {
        if ($value === null) {
            return $this->unknown();
        }

        return number_format($value, $decimals, $this->locale === 'de' ? ',' : '.', $this->locale === 'de' ? '.' : ',').$suffix;
    }

    public function unknown(): string
    {
        return $this->locale === 'de' ? 'unbekannt' : 'unknown';
    }

    public function timezoneLabel(): string
    {
        return $this->timezone;
    }
}

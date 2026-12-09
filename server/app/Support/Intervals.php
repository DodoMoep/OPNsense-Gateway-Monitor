<?php

namespace App\Support;

/**
 * Integer interval arithmetic on [start, end) pairs of Unix timestamps.
 */
final class Intervals
{
    /**
     * @param  list<array{0:int,1:int}>  $intervals
     * @return list<array{0:int,1:int}>
     */
    public static function union(array $intervals): array
    {
        $intervals = array_values(array_filter($intervals, fn ($i) => $i[1] > $i[0]));
        usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);
        $out = [];
        foreach ($intervals as [$s, $e]) {
            if ($out !== [] && $s <= $out[count($out) - 1][1]) {
                $out[count($out) - 1][1] = max($out[count($out) - 1][1], $e);
            } else {
                $out[] = [$s, $e];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0:int,1:int}>  $intervals
     */
    public static function length(array $intervals): int
    {
        return array_sum(array_map(fn ($i) => $i[1] - $i[0], self::union($intervals)));
    }

    /**
     * @param  list<array{0:int,1:int}>  $intervals
     * @return list<array{0:int,1:int}>
     */
    public static function clip(array $intervals, int $from, int $to): array
    {
        $out = [];
        foreach ($intervals as [$s, $e]) {
            $s = max($s, $from);
            $e = min($e, $to);
            if ($e > $s) {
                $out[] = [$s, $e];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0:int,1:int}>  $a
     * @param  list<array{0:int,1:int}>  $b
     * @return list<array{0:int,1:int}>
     */
    public static function intersect(array $a, array $b): array
    {
        $a = self::union($a);
        $b = self::union($b);
        $out = [];
        $i = $j = 0;
        while ($i < count($a) && $j < count($b)) {
            $s = max($a[$i][0], $b[$j][0]);
            $e = min($a[$i][1], $b[$j][1]);
            if ($e > $s) {
                $out[] = [$s, $e];
            }
            if ($a[$i][1] < $b[$j][1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0:int,1:int}>  $a
     * @param  list<array{0:int,1:int}>  $b
     * @return list<array{0:int,1:int}> a minus b
     */
    public static function subtract(array $a, array $b): array
    {
        $result = self::union($a);
        foreach (self::union($b) as [$bs, $be]) {
            $next = [];
            foreach ($result as [$s, $e]) {
                if ($be <= $s || $bs >= $e) {
                    $next[] = [$s, $e];

                    continue;
                }
                if ($bs > $s) {
                    $next[] = [$s, $bs];
                }
                if ($be < $e) {
                    $next[] = [$be, $e];
                }
            }
            $result = $next;
        }

        return $result;
    }
}

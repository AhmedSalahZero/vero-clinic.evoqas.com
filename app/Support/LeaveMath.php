<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Working days for leave, written once and checked against tests/Fixtures/leave_cases.json. No database.
 *
 * A leave of several days is counted in WORKING days: the clinic's weekly days off (0 = Sunday … 5 = Friday, 6 = Saturday) and its
 * official holidays are not taken from the person's balance. Days are counted inside a calendar year for the yearly balance.
 */
final class LeaveMath
{
    /** @param array<int, int> $weeklyOff @param array<int, string> $holidays 'YYYY-MM-DD' */
    public static function isOff(string $date, array $weeklyOff, array $holidays): bool
    {
        return in_array(Carbon::parse($date)->dayOfWeek, $weeklyOff, true) || in_array(Carbon::parse($date)->toDateString(), $holidays, true);
    }

    /** Working days from a day to a day, both included. A backwards range is nothing. */
    public static function workingDays(string $from, string $to, array $weeklyOff, array $holidays): int
    {
        $a = Carbon::parse($from)->startOfDay();
        $b = Carbon::parse($to)->startOfDay();

        if ($b->lessThan($a)) {
            return 0;
        }

        $n = 0;
        for ($d = $a->copy(); $d->lessThanOrEqualTo($b); $d = $d->copy()->addDay()) {
            if (! self::isOff($d->toDateString(), $weeklyOff, $holidays)) {
                $n++;
            }
        }

        return $n;
    }

    /** Only the part of a leave that falls inside one calendar year. */
    public static function daysInYear(string $from, string $to, int $year, array $weeklyOff, array $holidays): int
    {
        $start = Carbon::parse($from)->max(Carbon::create($year, 1, 1));
        $end   = Carbon::parse($to)->min(Carbon::create($year, 12, 31));

        return self::workingDays($start->toDateString(), $end->toDateString(), $weeklyOff, $holidays);
    }

    /** Do two stretches of days share a day? Touching ends count (they share that day). */
    public static function overlaps(string $fromA, string $toA, string $fromB, string $toB): bool
    {
        return Carbon::parse($fromA)->lessThanOrEqualTo(Carbon::parse($toB)) && Carbon::parse($fromB)->lessThanOrEqualTo(Carbon::parse($toA));
    }

    /** What is left of a yearly allowance. Never below nothing. */
    public static function remaining(int $entitlement, int $used): int
    {
        return max(0, $entitlement - $used);
    }
}

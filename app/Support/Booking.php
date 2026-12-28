<?php

namespace App\Support;

/**
 * The arithmetic of booking, with no database: does a stretch of time overlap another, does it fit
 * inside the working hours, and which start times are still free. Times are minutes since midnight.
 *
 * Touching is not overlapping: 09:00–09:20 and 09:20–09:40 can both be booked.
 */
final class Booking
{
    public static function overlaps(int $aStart, int $aEnd, int $bStart, int $bEnd): bool
    {
        return $aStart < $bEnd && $bStart < $aEnd;
    }

    /**
     * Does [start, end) sit completely inside one working stretch?
     *
     * @param array<int, array{0:string,1:string}> $windows e.g. [["09:00","13:00"],["14:00","17:00"]]
     */
    public static function fits(array $windows, int $start, int $end): bool
    {
        foreach ($windows as [$from, $to]) {
            if ($start >= Schedule::minutes($from) && $end <= Schedule::minutes($to)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every start time that is still free for a visit of `$duration` minutes.
     *
     * @param array<int, array{0:string,1:string}> $windows   working stretches
     * @param int                                  $slotMinutes the grid the clinic books on (10, 20, 30 …)
     * @param array<int, array{0:int,1:int}>       $busy       stretches already taken [startMin, endMin]
     * @param int                                  $notBefore  earliest allowed start (the current time, today)
     * @return string[] e.g. ["09:00", "09:20", …]
     */
    public static function freeStarts(array $windows, int $slotMinutes, int $duration, array $busy, int $notBefore = 0): array
    {
        if ($slotMinutes < 5 || $duration < 1) {
            return [];
        }

        $free = [];

        foreach ($windows as [$from, $to]) {
            for ($t = Schedule::minutes($from); $t + $duration <= Schedule::minutes($to); $t += $slotMinutes) {
                if ($t < $notBefore) {
                    continue;
                }

                $taken = false;
                foreach ($busy as [$bs, $be]) {
                    if (self::overlaps($t, $t + $duration, $bs, $be)) {
                        $taken = true;
                        break;
                    }
                }

                if (! $taken) {
                    $free[] = Schedule::clock($t);
                }
            }
        }

        return $free;
    }
}

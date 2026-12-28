<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * The path of a patient through the clinic, with no database:
 * waiting → vitals → in consultation → billing → done.
 */
final class QueueFlow
{
    public const STAGES = ['waiting', 'vitals', 'inconsult', 'billing', 'done'];

    /** After this many minutes a wait is shown in red. Exactly 20 is still fine. */
    public const LONG_WAIT = 20;

    /** The next stage, or null when the patient is done. */
    public static function next(string $status): ?string
    {
        $i = array_search($status, self::STAGES, true);

        return $i === false ? null : (self::STAGES[$i + 1] ?? null);
    }

    /** What the linked appointment shows while the patient is at each stage. */
    public static function appointmentStatus(string $queueStatus): string
    {
        return match ($queueStatus) {
            'waiting', 'vitals' => 'arrived',
            'inconsult'         => 'inconsult',
            'billing', 'done'   => 'done',
            default             => 'booked',
        };
    }

    /** Whole minutes since arrival; never negative. */
    public static function waitMinutes(Carbon|string $arrived, Carbon|string $now): int
    {
        $from = Carbon::parse($arrived);
        $to   = Carbon::parse($now);

        return max(0, (int) floor($from->diffInSeconds($to, false) / 60));
    }

    public static function isLong(int $minutes): bool
    {
        return $minutes > self::LONG_WAIT;
    }
}

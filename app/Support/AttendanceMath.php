<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * What each day of a month is for one person — written once and checked against tests/Fixtures/attendance_cases.json. No database.
 *
 * Everyone is PRESENT on a working day unless marked absent. In this order, a day is:
 *   none     before the person joined, after he left, or while he was away before coming back
 *   off      a weekly day off or an official holiday
 *   leave    covered by approved leave
 *   future   a working day that has not come yet
 *   absent   marked absent
 *   present  everything else
 * Overtime counts on any day the person was with the clinic (also a day off); late minutes only on a day he was present.
 */
final class AttendanceMath
{
    /**
     * @param  array{join: string, end: ?string, away?: array<int, array{from: string, to: string}>}  $employee
     * @param  array<int, int>  $weeklyOff
     * @param  array<int, string>  $holidays
     * @param  array<int, array{from: string, to: string}>  $leaves  approved leave only
     * @param  array<string, array{status: string, late: int, overtime: float}>  $marks  by date
     * @return array{days: array<string, array{status: string, late: int, overtime: float}>, totals: array<string, int|float>}
     */
    public static function month(string $month, array $employee, array $weeklyOff, array $holidays, array $leaves, array $marks, string $today): array
    {
        $first  = Carbon::parse($month.'-01')->startOfDay();
        $last   = $first->copy()->endOfMonth()->startOfDay();
        $join   = Carbon::parse($employee['join'])->startOfDay();
        $end    = ! empty($employee['end']) ? Carbon::parse($employee['end'])->startOfDay() : null;
        $today  = Carbon::parse($today)->startOfDay();

        $days   = [];
        $totals = ['present' => 0, 'absent' => 0, 'leave' => 0, 'off' => 0, 'future' => 0, 'none' => 0, 'late_minutes' => 0, 'overtime_hours' => 0.0];

        for ($d = $first->copy(); $d->lessThanOrEqualTo($last); $d = $d->copy()->addDay()) {
            $date = $d->toDateString();
            $mark = $marks[$date] ?? null;

            if ($d->lessThan($join) || ($end && $d->greaterThan($end)) || self::within($date, $employee['away'] ?? [])) {
                $status = 'none';
            } elseif (LeaveMath::isOff($date, $weeklyOff, $holidays)) {
                $status = 'off';
            } elseif (self::within($date, $leaves)) {
                $status = 'leave';
            } elseif ($d->greaterThan($today)) {
                $status = 'future';
            } elseif ($mark && $mark['status'] === 'absent') {
                $status = 'absent';
            } else {
                $status = 'present';
            }

            $late     = $status === 'present' && $mark ? (int) $mark['late'] : 0;
            $overtime = $status !== 'none' && $status !== 'future' && $mark ? (float) $mark['overtime'] : 0.0;

            $days[$date] = ['status' => $status, 'late' => $late, 'overtime' => $overtime];
            $totals[$status]++;
            $totals['late_minutes'] += $late;
            $totals['overtime_hours'] = round($totals['overtime_hours'] + $overtime, 1);
        }

        return ['days' => $days, 'totals' => $totals];
    }

    private static function within(string $date, array $periods): bool
    {
        foreach ($periods as $p) {
            if ($date >= $p['from'] && $date <= $p['to']) {
                return true;
            }
        }

        return false;
    }
}

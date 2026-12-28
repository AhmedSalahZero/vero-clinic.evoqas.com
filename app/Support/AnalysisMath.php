<?php

namespace App\Support;

/**
 * The small calculations behind the analysis reports — written once, checked against the hand-worked sheet tests/Fixtures/analysis_cases.json. No database.
 *
 *  · The PREVIOUS PERIOD of a report is the stretch of the same length right before it (a month is compared with the month before, 7 days with the 7 days before).
 *  · AGE GROUPS are whole years on the day of the report: 0–12, 13–25, 26–40, 41–60, 61 and over; no birth date, no group.
 *  · A PEAK-HOURS map counts arrivals by weekday and hour (Monday first).
 *  · RETENTION: of the patients whose first visit fell in a stretch, the share who came back within N days of that first visit.
 *  · TURNAROUND is the average time from the request to the result.
 */
final class AnalysisMath
{
    public const AGE_GROUPS = ['0-12', '13-25', '26-40', '41-60', '61+'];

    /**
     * The stretch of the same length immediately before this one.
     *
     * @return array{from: string, to: string}
     */
    public static function previousRange(string $from, string $to): array
    {
        $f    = new \DateTimeImmutable(substr($from, 0, 10));
        $t    = new \DateTimeImmutable(substr($to, 0, 10));
        $days = (int) $f->diff($t)->days + 1;

        return ['from' => $f->modify("-{$days} days")->format('Y-m-d'), 'to' => $f->modify('-1 day')->format('Y-m-d')];
    }

    /** Whole days in a stretch, both ends included. */
    public static function days(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable(substr($from, 0, 10)))->diff(new \DateTimeImmutable(substr($to, 0, 10)))->days + 1;
    }

    /** Every month that a stretch touches, oldest first: 'YYYY-MM'. */
    public static function monthsIn(string $from, string $to): array
    {
        $m   = (new \DateTimeImmutable(substr($from, 0, 7).'-01'));
        $end = (new \DateTimeImmutable(substr($to, 0, 7).'-01'));
        $out = [];

        while ($m <= $end) {
            $out[] = $m->format('Y-m');
            $m = $m->modify('+1 month');
        }

        return $out;
    }

    /** Whole years between a birth date and a day. */
    public static function age(?string $birth, string $today): ?int
    {
        if (! $birth) {
            return null;
        }

        $b = new \DateTimeImmutable(substr($birth, 0, 10));
        $t = new \DateTimeImmutable(substr($today, 0, 10));

        return $b > $t ? null : (int) $b->diff($t)->y;
    }

    public static function ageGroup(?string $birth, string $today): ?string
    {
        $a = self::age($birth, $today);

        return match (true) {
            $a === null => null,
            $a <= 12    => '0-12',
            $a <= 25    => '13-25',
            $a <= 40    => '26-40',
            $a <= 60    => '41-60',
            default     => '61+',
        };
    }

    /**
     * Counts of arrivals by weekday (0 = Monday … 6 = Sunday) and hour (0–23).
     *
     * @param  array<int, string>  $times  'Y-m-d H:i:s'
     * @return array<int, array<int, int>>  [weekday][hour]
     */
    public static function heat(array $times): array
    {
        $grid = array_fill(0, 7, array_fill(0, 24, 0));

        foreach ($times as $t) {
            $d = new \DateTimeImmutable($t);
            $grid[(int) $d->format('N') - 1][(int) $d->format('G')]++;
        }

        return $grid;
    }

    /** Average minutes between pairs of times [start, end]; pairs that run backwards or lack an end are left out. Null when nothing is left. */
    public static function averageMinutes(array $pairs): ?float
    {
        $mins = [];

        foreach ($pairs as [$start, $end]) {
            if (! $start || ! $end) {
                continue;
            }
            $m = ((new \DateTimeImmutable($end))->getTimestamp() - (new \DateTimeImmutable($start))->getTimestamp()) / 60;
            $m >= 0 && $mins[] = $m;
        }

        return $mins ? round(array_sum($mins) / count($mins), 1) : null;
    }

    /**
     * Of the patients whose first visit is listed, the share who came again within $days of it.
     *
     * @param  array<int|string, array{0: string, 1: ?string}>  $patients  patient => [first visit date, the next visit date or null]
     */
    public static function retention(array $patients, int $days): ?float
    {
        if (! $patients) {
            return null;
        }

        $back = 0;
        foreach ($patients as [$first, $next]) {
            if ($next !== null && (new \DateTimeImmutable($first))->modify("+{$days} days") >= new \DateTimeImmutable($next)) {
                $back++;
            }
        }

        return round($back / count($patients) * 100, 1);
    }

    /** "6 of 10" → 60.0; nothing to divide → null. */
    public static function percent(float $part, float $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }
}

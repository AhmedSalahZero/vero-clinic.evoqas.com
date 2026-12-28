<?php

namespace App\Support;

/**
 * The small calculations behind the dashboards — written once, checked against the hand-worked sheet tests/Fixtures/dashboard_cases.json. No database.
 *
 *  · A change is a percentage of the earlier figure, to one decimal; with nothing to compare to there is no percentage (null), never a made-up one.
 *  · A rate is a part of a whole, to one decimal; no whole, no rate.
 *  · "This month" runs from the 1st to today and is compared with the same stretch of the month before (so 5 days are not set against a full month);
 *    "year to date" is compared with the same dates a year earlier. A date that does not exist in the earlier month or year (the 31st, 29 February)
 *    is the last day of it.
 */
final class DashboardMath
{
    /** Percentage change from $before to $now, one decimal. Null when there is nothing to compare with. */
    public static function delta(float $now, float $before): ?float
    {
        if (abs($before) < 0.005) {
            return null;
        }

        return round(($now - $before) / abs($before) * 100, 1);
    }

    /** $part as a percentage of $whole, one decimal. Null when there is no whole. */
    public static function rate(float $part, float $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    /**
     * Each value as a percentage of the total (they need not add up to exactly 100 because of the rounding).
     *
     * @param  array<int|string, float|int>  $values
     * @return array<int|string, float>
     */
    public static function share(array $values): array
    {
        $total = array_sum($values);

        return array_map(fn ($v) => $total > 0 ? round($v / $total * 100, 1) : 0.0, $values);
    }

    /**
     * The stretch to show and the stretch to compare it with.
     *
     * @return array{from: string, to: string, prev_from: string, prev_to: string}
     */
    public static function ranges(string $period, string $today): array
    {
        $t = new \DateTimeImmutable(substr($today, 0, 10));

        if ($period === 'ytd') {
            $from = $t->setDate((int) $t->format('Y'), 1, 1);
            $prevFrom = $from->modify('-1 year');
            $prevTo = self::sameDay($t, (int) $t->format('Y') - 1, (int) $t->format('n'));
        } else {
            $from = $t->modify('first day of this month');
            $prevFrom = $from->modify('-1 month');
            $prevTo = self::sameDay($t, (int) $prevFrom->format('Y'), (int) $prevFrom->format('n'));
        }

        return ['from' => $from->format('Y-m-d'), 'to' => $t->format('Y-m-d'), 'prev_from' => $prevFrom->format('Y-m-d'), 'prev_to' => $prevTo->format('Y-m-d')];
    }

    /** The same day of another month, or the last day of it when that month is shorter. */
    private static function sameDay(\DateTimeImmutable $t, int $year, int $month): \DateTimeImmutable
    {
        $last = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, min((int) $t->format('j'), $last)));
    }

    /**
     * The last $count months up to and including $endMonth, oldest first.
     *
     * @return array<int, string>  'YYYY-MM'
     */
    public static function months(int $count, string $endMonth): array
    {
        $end = new \DateTimeImmutable(substr($endMonth, 0, 7).'-01');
        $out = [];

        for ($i = $count - 1; $i >= 0; $i--) {
            $out[] = $end->modify("-{$i} months")->format('Y-m');
        }

        return $out;
    }

    /** How much of the available time is booked, capped at 100. Null when there is no available time. */
    public static function utilization(int $bookedMinutes, int $availableMinutes): ?float
    {
        return $availableMinutes > 0 ? min(100.0, round($bookedMinutes / $availableMinutes * 100, 1)) : null;
    }

    /** Whole minutes since a person arrived; never below nothing. */
    public static function waitMinutes(?string $arrivedAt, string $now): int
    {
        if ($arrivedAt === null) {
            return 0;
        }

        return max(0, intdiv((new \DateTimeImmutable($now))->getTimestamp() - (new \DateTimeImmutable($arrivedAt))->getTimestamp(), 60));
    }

    /** "09:00" → 540 */
    public static function clockMinutes(string $clock): int
    {
        [$h, $m] = array_map('intval', explode(':', $clock));

        return $h * 60 + $m;
    }

    /** The minutes in a list of working stretches [["09:00","13:00"],["14:00","17:00"]]. */
    public static function stretchMinutes(array $windows): int
    {
        return array_sum(array_map(fn ($w) => max(0, self::clockMinutes($w[1]) - self::clockMinutes($w[0])), $windows));
    }

    /**
     * The biggest $n rows by a figure, biggest first (ties keep their order).
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function top(array $rows, int $n, string $key): array
    {
        usort($rows, fn ($a, $b) => $b[$key] <=> $a[$key]);

        return array_slice($rows, 0, $n);
    }
}

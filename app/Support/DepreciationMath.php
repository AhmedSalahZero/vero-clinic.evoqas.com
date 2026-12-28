<?php

namespace App\Support;

/**
 * Straight-line depreciation and the entries around an asset — written once, checked against the hand-worked sheet
 * tests/Fixtures/depreciation_cases.json. No database.
 *
 *  · The amount to write off is cost − salvage value − what was already written off before the asset was registered.
 *  · It is spread evenly over the life in months. A month is charged for every month the clinic owns the asset at the END of the month:
 *    from the start month up to the month before it is sold or scrapped.
 *  · Monthly amount = amount ÷ life, rounded to the cent; the LAST month takes what is left, so the total is always exactly the amount.
 *  · "Catch-up": running depreciation up to a month charges every month not yet charged, in one amount per asset.
 *  · Selling or scrapping removes the cost and the wear from the books; the difference between what it fetched and what it was worth in the
 *    books is a gain or a loss.
 */
final class DepreciationMath
{
    public const ACCOUNTS = ['medical' => '1300', 'furniture' => '1310'];

    /** The nth month of the schedule for a month (1 = the start month); 0 before the start. */
    public static function monthIndex(string $start, string $month): int
    {
        [$y1, $m1] = array_map('intval', explode('-', $start));
        [$y2, $m2] = array_map('intval', explode('-', $month));

        return max(0, ($y2 - $y1) * 12 + ($m2 - $m1) + 1);
    }

    /** 2026-03 → 2026-02 */
    public static function previousMonth(string $month): string
    {
        [$y, $m] = array_map('intval', explode('-', $month));

        return $m === 1 ? sprintf('%04d-12', $y - 1) : sprintf('%04d-%02d', $y, $m - 1);
    }

    public static function monthly(float $depreciable, int $lifeMonths): float
    {
        return $lifeMonths > 0 ? round($depreciable / $lifeMonths, 2) : 0.0;
    }

    /** Everything written off by the end of the nth month. */
    public static function cumulative(float $depreciable, int $lifeMonths, int $n): float
    {
        if ($n <= 0 || $depreciable <= 0 || $lifeMonths <= 0) {
            return 0.0;
        }

        if ($n >= $lifeMonths) {
            return round($depreciable, 2);
        }

        return min(round($depreciable, 2), round(self::monthly($depreciable, $lifeMonths) * $n, 2));
    }

    /** What is still to be charged to bring the asset up to a month, given what has been charged so far. */
    public static function due(float $depreciable, int $lifeMonths, string $start, string $month, float $posted): float
    {
        return max(0.0, round(self::cumulative($depreciable, $lifeMonths, self::monthIndex($start, $month)) - $posted, 2));
    }

    public static function depreciable(float $cost, float $salvage, float $openingAccumulated): float
    {
        return max(0.0, round($cost - $salvage - $openingAccumulated, 2));
    }

    public static function bookValue(float $cost, float $openingAccumulated, float $posted): float
    {
        return round($cost - $openingAccumulated - $posted, 2);
    }

    /** Buying an asset: the cost against what paid for it (cash, bank, or the owner's own money). */
    public static function purchaseLines(string $category, float $cost, string $paidFrom): array
    {
        return [
            ['account' => self::ACCOUNTS[$category] ?? '1300', 'debit' => round($cost, 2), 'credit' => 0.0],
            ['account' => ['cash' => '1000', 'bank' => '1010', 'owner' => '3100'][$paidFrom] ?? '1000', 'debit' => 0.0, 'credit' => round($cost, 2)],
        ];
    }

    /** One depreciation run (or one branch of it): the cost against the wear. */
    public static function runLines(float $total): array
    {
        return [['account' => '5400', 'debit' => round($total, 2), 'credit' => 0.0], ['account' => '1390', 'debit' => 0.0, 'credit' => round($total, 2)]];
    }

    /**
     * Selling or scrapping: the wear written off so far leaves the books with the cost; what it fetched comes in; the difference is a gain or a loss.
     * $accumulatedBefore is everything written off up to now (opening + posted); $catchUp is the depreciation charged now, up to the disposal.
     *
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function disposalLines(string $category, float $cost, float $accumulatedBefore, float $catchUp, float $proceeds, ?string $proceedsTo): array
    {
        $accumulated = round($accumulatedBefore + $catchUp, 2);
        $book        = round($cost - $accumulated, 2);
        $diff        = round($proceeds - $book, 2);

        $rows = [
            ['5400', $catchUp, 0.0],
            ['1390', $accumulatedBefore, 0.0],
            [$proceedsTo === 'bank' ? '1010' : '1000', $proceeds, 0.0],
            ['5940', $diff < 0 ? -$diff : 0.0, 0.0],
            [self::ACCOUNTS[$category] ?? '1300', 0.0, round($cost, 2)],
            ['4110', 0.0, $diff > 0 ? $diff : 0.0],
        ];

        $out = [];
        foreach ($rows as [$account, $debit, $credit]) {
            if ($debit > 0 || $credit > 0) {
                $out[] = ['account' => $account, 'debit' => round($debit, 2), 'credit' => round($credit, 2)];
            }
        }

        return $out;
    }
}

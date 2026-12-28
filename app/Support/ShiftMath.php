<?php

namespace App\Support;

/** A cashier's drawer, with no database: what should be in it, what was counted, and how a difference is posted. */
final class ShiftMath
{
    /** The notes and coins counted for a currency (largest first). */
    public const DENOMINATIONS = [
        'EGP' => [200, 100, 50, 20, 10, 5, 1, 0.5, 0.25],
        'default' => [100, 50, 20, 10, 5, 1],
    ];

    public static function denominations(string $currency): array
    {
        return self::DENOMINATIONS[strtoupper($currency)] ?? self::DENOMINATIONS['default'];
    }

    /** Expected cash = the opening float + cash received − cash paid out. */
    public static function expected(float $openingFloat, float $cashIn, float $cashOut): float
    {
        return round($openingFloat + $cashIn - $cashOut, 2);
    }

    /** What the drawer holds when each kind of note and coin is counted: ["200" => 3, "50" => 2] → 700. */
    public static function counted(array $counts): float
    {
        $sum = 0.0;
        foreach ($counts as $value => $number) {
            $sum += (float) $value * max(0, (int) $number);
        }

        return round($sum, 2);
    }

    /** counted − expected: a minus is a shortage, a plus is an overage. */
    public static function variance(float $counted, float $expected): float
    {
        return round($counted - $expected, 2);
    }

    /**
     * The entry for a difference. A shortage debits "Cash over/short" and credits cash; an overage the other way.
     * No difference, no entry.
     *
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function entry(float $variance): array
    {
        if (abs($variance) < 0.005) {
            return [];
        }

        $amount = round(abs($variance), 2);

        return $variance < 0
            ? [['account' => '5910', 'debit' => $amount, 'credit' => 0.0], ['account' => '1000', 'debit' => 0.0, 'credit' => $amount]]
            : [['account' => '1000', 'debit' => $amount, 'credit' => 0.0], ['account' => '5910', 'debit' => 0.0, 'credit' => $amount]];
    }
}

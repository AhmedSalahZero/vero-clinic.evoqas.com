<?php

namespace App\Support;

/** The small sums behind the auditor's screens, with no database. A balance is always debits minus credits (debit positive). */
final class LedgerMath
{
    /**
     * Put a running balance on a list of movements.
     *
     * @param array<int, array{debit: float|int|string, credit: float|int|string}> $rows in the order they happened
     *
     * @return array{rows: array<int, array>, closing: float}
     */
    public static function running(float $opening, array $rows): array
    {
        $balance = round($opening, 2);
        $out     = [];

        foreach ($rows as $row) {
            $balance = round($balance + (float) $row['debit'] - (float) $row['credit'], 2);
            $out[]   = $row + ['balance' => $balance];
        }

        return ['rows' => $out, 'closing' => $balance];
    }

    /** A balance shown on the side it belongs to: positive is a debit, negative a credit. */
    public static function sides(float $balance): array
    {
        $balance = round($balance, 2);

        return ['debit' => $balance > 0 ? $balance : 0.0, 'credit' => $balance < 0 ? round(-$balance, 2) : 0.0];
    }

    /**
     * The trial balance: every account on its own side, the two totals, and whether they agree.
     *
     * @param array<int, array{code: string, balance: float|int|string}> $accounts
     */
    public static function trial(array $accounts): array
    {
        $rows = [];
        $debit = $credit = 0.0;

        foreach ($accounts as $a) {
            $s = self::sides((float) $a['balance']);
            if ($s['debit'] == 0.0 && $s['credit'] == 0.0) {
                continue;
            }
            $rows[] = $a + $s;
            $debit  = round($debit + $s['debit'], 2);
            $credit = round($credit + $s['credit'], 2);
        }

        return ['rows' => $rows, 'debit' => $debit, 'credit' => $credit, 'balanced' => abs($debit - $credit) <= 0.004, 'difference' => round($debit - $credit, 2)];
    }

    /**
     * Does a reversal mirror its original? Same accounts, each amount on the opposite side.
     *
     * @param array<string, array{debit: float, credit: float}> $original by account code
     * @param array<string, array{debit: float, credit: float}> $reversal by account code
     */
    public static function mirrors(array $original, array $reversal): bool
    {
        $codes = array_unique(array_merge(array_keys($original), array_keys($reversal)));

        foreach ($codes as $code) {
            $o = $original[$code] ?? ['debit' => 0.0, 'credit' => 0.0];
            $r = $reversal[$code] ?? ['debit' => 0.0, 'credit' => 0.0];

            if (abs((float) $o['debit'] - (float) $r['credit']) > 0.004 || abs((float) $o['credit'] - (float) $r['debit']) > 0.004) {
                return false;
            }
        }

        return true;
    }
}

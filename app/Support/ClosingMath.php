<?php

namespace App\Support;

/**
 * The rules of closing, with no database in it so they can be checked against a hand-worked sheet (closing_entries_cases.json).
 * A month is identified by "YYYY-MM". Today is passed in, never read.
 */
final class ClosingMath
{
    public const RETAINED = '3900';

    /** The state of each month of a year: closed, open (it has started) or future (it has not started yet). */
    public static function monthStates(int $year, array $closed, string $today): array
    {
        $now = substr($today, 0, 7);
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%04d-%02d', $year, $m);
            $out[$key] = in_array($key, $closed, true) ? 'closed' : ($key > $now ? 'future' : 'open');
        }

        return $out;
    }

    /** A month can be closed once it has ended (the current month is still in progress). */
    public static function hasEnded(string $month, string $today): bool
    {
        return $month < substr($today, 0, 7);
    }

    /** The first later month that is closed, or null: while there is one, this month cannot be reopened. */
    public static function reopenBlockedBy(string $month, array $closed): ?string
    {
        $later = array_filter($closed, fn ($m) => $m > $month);
        sort($later);

        return $later[0] ?? null;
    }

    /**
     * The year-end entry. Every income and expense account is brought to zero and the profit goes to retained earnings.
     *
     * @param list<array{code:string,net:float}> $rows debit-minus-credit total of each income and expense account for the year
     * @return array{lines:list<array{account:string,debit:float,credit:float}>,profit:float,total:float}
     */
    public static function yearEntry(array $rows): array
    {
        $lines  = [];
        $profit = 0.0;

        usort($rows, fn ($a, $b) => strcmp((string) $a['code'], (string) $b['code']));
        foreach ($rows as $r) {
            $net = round((float) $r['net'], 2);
            if (abs($net) < 0.005) {
                continue;
            }
            $profit -= $net;
            $lines[] = ['account' => (string) $r['code'], 'debit' => $net < 0 ? -$net : 0.0, 'credit' => $net > 0 ? $net : 0.0];
        }

        $profit = round($profit, 2);
        if (abs($profit) >= 0.005) {
            $lines[] = ['account' => self::RETAINED, 'debit' => $profit < 0 ? -$profit : 0.0, 'credit' => $profit > 0 ? $profit : 0.0];
        }

        return ['lines' => $lines, 'profit' => $profit, 'total' => round(array_sum(array_column($lines, 'debit')), 2)];
    }
}

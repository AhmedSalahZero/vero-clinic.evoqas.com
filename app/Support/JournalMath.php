<?php

namespace App\Support;

/** The rules every journal entry must obey before it is posted, with no database. */
final class JournalMath
{
    /**
     * Why a set of lines cannot be posted, or null when it can.
     * Reasons: too_few_lines, bad_amount (negative), both_sides (a line with a debit and a credit), empty_line, unbalanced.
     *
     * @param array<int, array{debit: float|int|string, credit: float|int|string}> $lines
     */
    public static function problem(array $lines): ?string
    {
        if (count($lines) < 2) {
            return 'too_few_lines';
        }

        $debit = 0.0;
        $credit = 0.0;

        foreach ($lines as $line) {
            $d = round((float) $line['debit'], 2);
            $c = round((float) $line['credit'], 2);

            if ($d < 0 || $c < 0) {
                return 'bad_amount';
            }
            if ($d > 0 && $c > 0) {
                return 'both_sides';
            }
            if ($d == 0 && $c == 0) {
                return 'empty_line';
            }

            $debit += $d;
            $credit += $c;
        }

        return abs(round($debit, 2) - round($credit, 2)) > 0.004 ? 'unbalanced' : null;
    }

    /** The same lines with debit and credit swapped: the entry that undoes them. */
    public static function reversed(array $lines): array
    {
        return array_map(fn ($l) => ['account' => $l['account'], 'debit' => (float) $l['credit'], 'credit' => (float) $l['debit']], $lines);
    }
}

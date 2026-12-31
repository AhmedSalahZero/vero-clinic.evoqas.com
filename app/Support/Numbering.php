<?php

namespace App\Support;

/** Document numbers: PREFIX-YYYY-MM-NNNNN, the sequence restarting every month (INV-2026-11-00001). */
final class Numbering
{
    public const PREFIXES = ['INV', 'RC', 'CN', 'SH', 'JV', 'CL', 'IP', 'PK', 'EX', 'BL', 'PY', 'ST', 'TX', 'AJ', 'LAB', 'RAD', 'CM', 'DP', 'PR', 'SP', 'DR', 'MV'];

    public static function format(string $prefix, int $year, int $month, int $seq): string
    {
        return sprintf('%s-%04d-%02d-%05d', $prefix, $year, $month, $seq);
    }

    /** @return array{prefix: string, year: int, month: int, seq: int}|null */
    public static function parse(string $number): ?array
    {
        if (! preg_match('/^([A-Z]{2,3})-(\d{4})-(\d{2})-(\d{5,})$/', $number, $m)) {
            return null;
        }

        return ['prefix' => $m[1], 'year' => (int) $m[2], 'month' => (int) $m[3], 'seq' => (int) $m[4]];
    }

    /** 2026, 11 → 202611: the key of a month's sequence. */
    public static function ym(int $year, int $month): int
    {
        return $year * 100 + $month;
    }
}

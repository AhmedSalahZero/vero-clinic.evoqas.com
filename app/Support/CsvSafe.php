<?php

namespace App\Support;

/**
 * A spreadsheet runs any cell that starts with = + - @ (or a tab / return) as a formula.
 * A name typed by one person must never become a program in the accountant's Excel,
 * so such a cell is written with a leading apostrophe and is shown as plain text.
 * (Real .xlsx files made by XlsxWriter store text as text and need no such care;
 *  this is for the .csv files.)
 */
final class CsvSafe
{
    public static function cell($value)
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }

    /** @param array<int,mixed> $row */
    public static function row(array $row): array
    {
        return array_map([self::class, 'cell'], $row);
    }
}

<?php

namespace App\Support;

/**
 * Is a lab value normal, low or high? One small rule, kept in one place and checked against the hand-written
 * answer sheet tests/Fixtures/lab_flag_cases.json.
 *
 *  · A value is judged only when it is a plain number (Arabic digits and a decimal comma are understood).
 *    Words such as "Positive" or "<0.5" are never judged: the result is null ("no mark").
 *  · The two ends of the normal range are normal themselves (a hemoglobin of exactly 12 with range 12–16 is normal).
 *  · A range may have only one end (for example "below 5.7"): then only that side is checked.
 *  · No range at all → no mark.
 */
final class ResultFlags
{
    public const LOW = 'low';
    public const HIGH = 'high';
    public const NORMAL = 'normal';

    /** The number typed, or null when it is not a plain number. "1,5" is 1.5; "1,200" is 1200 (a comma before exactly three digits is a thousands comma). */
    public static function number(?string $value): ?float
    {
        if ($value === null) {
            return null;
        }

        $v = strtr(trim($value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => ',', ' ' => '',
        ]);

        if ($v === '') {
            return null;
        }

        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $v)) {
            $v = str_replace(',', '', $v);                       // 1,200  or  12,345.5
        } elseif (preg_match('/^-?\d+,\d+$/', $v)) {
            $v = str_replace(',', '.', $v);                      // 1,5
        }

        return preg_match('/^-?\d+(\.\d+)?$/', $v) ? (float) $v : null;
    }

    /** 'low' | 'high' | 'normal' | null (no mark). */
    public static function flag(?string $value, ?float $low, ?float $high): ?string
    {
        $n = self::number($value);

        if ($n === null || ($low === null && $high === null)) {
            return null;
        }

        if ($low !== null && $n < $low) {
            return self::LOW;
        }

        if ($high !== null && $n > $high) {
            return self::HIGH;
        }

        return self::NORMAL;
    }

    /** The normal range as people read it: "12 – 16", "below 5.7" is shown by the screen from the two ends. */
    public static function range(?float $low, ?float $high): string
    {
        $fmt = fn (float $n) => rtrim(rtrim(number_format($n, 4, '.', ''), '0'), '.');

        return match (true) {
            $low !== null && $high !== null => $fmt($low).' – '.$fmt($high),
            $low !== null                   => '≥ '.$fmt($low),
            $high !== null                  => '≤ '.$fmt($high),
            default                         => '',
        };
    }
}

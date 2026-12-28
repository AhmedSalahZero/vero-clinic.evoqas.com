<?php

namespace App\Support;

/**
 * Body mass index and the "needs a look" marks on the vitals panel. No database.
 *
 * The marks use the usual ADULT reference ranges and are only a prompt for the nurse and doctor, never a
 * diagnosis. They are not shown for children (under 14), whose ranges depend on age; the clinic's doctors
 * should confirm the limits below (they are kept in one place on purpose).
 */
final class Vitals
{
    /** Below this age no range is applied. */
    public const ADULT_FROM = 14;

    /** Weight in kg and height in cm → BMI with one decimal; null when either is missing. */
    public static function bmi(?float $weight, ?int $heightCm): ?float
    {
        if (! $weight || ! $heightCm || $weight <= 0 || $heightCm <= 0) {
            return null;
        }

        $m = $heightCm / 100;

        return round($weight / ($m * $m), 1);
    }

    /**
     * 'warn' when the value is outside the usual adult range, 'ok' inside it, null when nothing can be said
     * (no value, a child, or a measurement with no range).
     *
     * @param string $kind bp | pulse | temperature | spo2 | bmi
     * @param array|float|int|null $value for 'bp' an array [systolic, diastolic]; otherwise a number
     */
    public static function flag(string $kind, mixed $value, ?int $ageYears): ?string
    {
        if ($ageYears === null || $ageYears < self::ADULT_FROM || $value === null) {
            return null;
        }

        return match ($kind) {
            'bp' => self::bp($value),
            'pulse' => is_numeric($value) ? (($value < 50 || $value > 100) ? 'warn' : 'ok') : null,
            'temperature' => is_numeric($value) ? (($value >= 38.0 || $value < 35.0) ? 'warn' : 'ok') : null,
            'spo2' => is_numeric($value) ? ($value < 95 ? 'warn' : 'ok') : null,
            'bmi' => is_numeric($value) ? (($value < 18.5 || $value >= 25.0) ? 'warn' : 'ok') : null,
            default => null,
        };
    }

    private static function bp(mixed $value): ?string
    {
        if (! is_array($value) || count($value) < 2 || ! is_numeric($value[0]) || ! is_numeric($value[1])) {
            return null;
        }

        [$sys, $dia] = $value;

        return ($sys >= 140 || $dia >= 90 || $sys < 90 || $dia < 60) ? 'warn' : 'ok';
    }
}

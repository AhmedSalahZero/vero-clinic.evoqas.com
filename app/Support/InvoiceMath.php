<?php

namespace App\Support;

/**
 * The money of an invoice, with no database, so it can be checked against hand-worked numbers.
 *
 * Order of the arithmetic (agreed with the finance expert):
 *  1. each line: amount = quantity × price, without VAT;
 *  2. the discount is taken off the subtotal and shared across the lines in proportion to their amounts;
 *  3. VAT (taxable lines only) is worked out on what is left of each line after its share of the discount;
 *  4. total = subtotal − discount + VAT;
 *  5. for an insured patient the total is split: the patient pays the co-pay % of what the contract covers (rounded
 *     to the whole pound) plus whatever is not covered, and the insurer pays the rest;
 *  6. withholding tax = the rate × the insurer's share WITHOUT its VAT.
 * Every amount is rounded to two decimals.
 */
final class InvoiceMath
{
    /**
     * @param array<int, array{amount: float|int|string, taxable: bool, covered?: bool}> $lines amount = quantity × price, without VAT
     * @param array{type?: string, value?: float|int|string} $discount  type "percent" or "amount"
     * @param float|null $copayPercent null = the patient pays everything himself (no insurer)
     * @return array{
     *   subtotal: float, discount: float, vat: float, total: float,
     *   lines: array<int, array{discount: float, vat: float, total: float}>,
     *   covered: float, uncovered: float, patient: float, insurer: float, insurer_vat: float, insurer_base: float, wht: float
     * }
     */
    public static function calculate(array $lines, float $vatRate, array $discount = [], ?float $copayPercent = null, float $whtRate = 0.0): array
    {
        $amounts  = array_map(fn ($l) => round((float) $l['amount'], 2), $lines);
        $subtotal = round(array_sum($amounts), 2);

        $discountAmount = self::discountAmount($subtotal, $discount['type'] ?? 'percent', (float) ($discount['value'] ?? 0));

        // the discount shared out in proportion; the last line takes the rounding left over
        $shares = [];
        $left   = $discountAmount;
        $last   = count($amounts) - 1;
        foreach ($amounts as $i => $amount) {
            $share = $i === $last ? $left : ($subtotal > 0 ? round($discountAmount * $amount / $subtotal, 2) : 0.0);
            $share = min($share, $amount);
            $shares[$i] = round($share, 2);
            $left = round($left - $shares[$i], 2);
        }

        $out   = [];
        $vat   = 0.0;
        $cover = ['covered' => 0.0, 'covered_vat' => 0.0];

        foreach ($lines as $i => $line) {
            $lineVat   = ! empty($line['taxable']) ? round(($amounts[$i] - $shares[$i]) * $vatRate / 100, 2) : 0.0;
            $lineTotal = round($amounts[$i] - $shares[$i] + $lineVat, 2);
            $out[$i]   = ['discount' => $shares[$i], 'vat' => $lineVat, 'total' => $lineTotal];
            $vat      += $lineVat;

            if ($line['covered'] ?? true) {
                $cover['covered']     += $lineTotal;
                $cover['covered_vat'] += $lineVat;
            }
        }

        $discountAmount = round(array_sum($shares), 2);
        $vat            = round($vat, 2);
        $total          = round($subtotal - $discountAmount + $vat, 2);

        if ($copayPercent === null) {
            $covered = 0.0;
            $coveredVat = 0.0;
            $patient = $total;
            $insurer = 0.0;
        } else {
            $covered    = round($cover['covered'], 2);
            $coveredVat = round($cover['covered_vat'], 2);
            $split      = Coverage::split($covered, round($total - $covered, 2), $copayPercent);
            $patient    = $split['patient'];
            $insurer    = $split['insurer'];
        }

        // the part of the insurer's share that is VAT, in proportion to the VAT inside what is covered
        $insurerVat  = ($covered > 0 && $insurer > 0) ? round($insurer * $coveredVat / $covered, 2) : 0.0;
        $insurerBase = round($insurer - $insurerVat, 2);
        $wht         = ($insurer > 0 && $whtRate > 0) ? round($insurerBase * $whtRate / 100, 2) : 0.0;

        return [
            'subtotal' => $subtotal, 'discount' => $discountAmount, 'vat' => $vat, 'total' => $total, 'lines' => $out,
            'covered' => $covered, 'uncovered' => round($total - $covered, 2), 'patient' => $patient, 'insurer' => $insurer,
            'insurer_vat' => $insurerVat, 'insurer_base' => $insurerBase, 'wht' => $wht,
        ];
    }

    /** What a discount comes to: a percent of the subtotal, or an amount; never more than the subtotal. */
    public static function discountAmount(float $subtotal, string $type, float $value): float
    {
        if ($subtotal <= 0 || $value <= 0) {
            return 0.0;
        }

        $amount = $type === 'amount' ? $value : $subtotal * min($value, 100) / 100;

        return round(min($amount, $subtotal), 2);
    }

    /** The discount as a percent of the subtotal, for the limit check. */
    public static function discountPercent(float $subtotal, float $discountAmount): float
    {
        return $subtotal > 0 ? round($discountAmount / $subtotal * 100, 2) : 0.0;
    }

    /** An amount in the main currency shown in another one: rate = main currency per 1 unit of the other. */
    public static function toForeign(float $main, float $rate): float
    {
        return $rate > 0 ? round($main / $rate, 2) : 0.0;
    }

    public static function toMain(float $foreign, float $rate): float
    {
        return round($foreign * $rate, 2);
    }
}

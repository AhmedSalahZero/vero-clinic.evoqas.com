<?php

namespace App\Support;

/**
 * What a doctor earns on ONE invoice — written once, checked against the hand-worked answer sheet
 * tests/Fixtures/commission_cases.json. No database.
 *
 *  · Only money really collected counts: the share of the invoice collected so far (patient payments and insurer payments, less anything
 *    given back) divided by what the invoice is worth after credit notes — never more than all of it.
 *  · The fees that count are the services of the chosen categories, AFTER the discount and BEFORE VAT.
 *  · A service with a fixed fee in the contract earns that fee (times the quantity done) instead of the percentage.
 *  · Credit notes take their lines out of the base and out of the quantity.
 *  · The percentage is applied to the collected base rounded to the cent, so the cents always add up.
 */
final class CommissionMath
{
    /** The share collected: 0 … 1. An invoice credited down to nothing earns nothing. */
    public static function ratio(float $collected, float $effectiveTotal): float
    {
        if ($effectiveTotal <= 0.004) {
            return 0.0;
        }

        return min(1.0, max(0.0, $collected / $effectiveTotal));
    }

    /** What the invoice is worth now: both shares, less what was credited. */
    public static function effectiveTotal(float $patientShare, float $insurerShare, float $credited, float $insurerCredited): float
    {
        return round(max(0, $patientShare + $insurerShare - $credited - $insurerCredited), 2);
    }

    /** What has been collected: the patient's payments (less refunds) and the insurer's payments. */
    public static function collected(float $paid, float $insurerPaid): float
    {
        return round(max(0, $paid + $insurerPaid), 2);
    }

    /**
     * @param  array<int, array{service_id: ?int, category: string, amount: float, discount: float, quantity: int, credit_amount?: float, credit_discount?: float, credit_quantity?: int}>  $lines
     * @param  array{percent: ?float, categories: array<int, string>, fees: array<int|string, float>}  $terms
     * @return array{ratio: float, base: float, counted: float, percent_part: float, fee_part: float, commission: float}
     */
    public static function invoice(array $lines, array $terms, float $collected, float $effectiveTotal): array
    {
        $ratio = self::ratio($collected, $effectiveTotal);
        $fees  = $terms['fees'] ?? [];
        $cats  = $terms['categories'] ?? [];
        $base  = 0.0;
        $fee   = 0.0;
        $feeNet = 0.0;

        foreach ($lines as $l) {
            $net  = max(0.0, ((float) $l['amount'] - (float) $l['discount']) - ((float) ($l['credit_amount'] ?? 0) - (float) ($l['credit_discount'] ?? 0)));
            $left = max(0, (int) $l['quantity'] - (int) ($l['credit_quantity'] ?? 0));

            if ($l['service_id'] !== null && array_key_exists($l['service_id'], $fees)) {
                $fee += (float) $fees[$l['service_id']] * $left;
                $feeNet += $net;
            } elseif (in_array($l['category'], $cats, true)) {
                $base += $net;
            }
        }

        $counted     = round(($base + $feeNet) * $ratio, 2);      // what was collected for everything he earns on, to show next to what he earned
        $base        = round($base * $ratio, 2);
        $percentPart = isset($terms['percent']) && $terms['percent'] !== null ? round($base * (float) $terms['percent'] / 100, 2) : 0.0;
        $feePart     = round($fee * $ratio, 2);

        return ['ratio' => round($ratio, 6), 'base' => $base, 'counted' => $counted, 'percent_part' => $percentPart, 'fee_part' => $feePart, 'commission' => round($percentPart + $feePart, 2)];
    }
}

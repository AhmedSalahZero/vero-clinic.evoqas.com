<?php

namespace App\Support;

/** A credit note, with no database: the part of an invoice line that is credited, the entry, and what the patient has overpaid. */
final class CreditMath
{
    /**
     * The part of a line's amount (or discount, or VAT) that goes back when `$creditQty` of its quantity is credited.
     * Crediting everything that is left takes exactly what is left, so the pieces always add up to the line to the cent.
     */
    public static function portion(int $lineQty, float $lineTotal, int $alreadyQty, float $alreadyTotal, int $creditQty): float
    {
        $remaining = $lineQty - $alreadyQty;

        if ($creditQty >= $remaining) {
            return round($lineTotal - $alreadyTotal, 2);
        }

        return round($lineTotal * $creditQty / $lineQty, 2);
    }

    /**
     * The entry of a credit note — the mirror of the invoice's: debit revenue (before discount) and VAT, credit the discount and
     * the patient's receivable (what he no longer owes).
     *
     * @param array<int, array{category: string, amount: float|int|string}> $lines
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function lines(array $lines, float $discount, float $vat, float $insurer = 0.0): array
    {
        $revenue = [];
        foreach ($lines as $l) {
            $account = InvoicePosting::REVENUE[$l['category']] ?? InvoicePosting::REVENUE['cons'];
            $revenue[$account] = round(($revenue[$account] ?? 0) + (float) $l['amount'], 2);
        }
        ksort($revenue);

        $gross = array_sum($revenue);
        $net   = round($gross - $discount + $vat, 2);
        $insurer = round(min($insurer, $net), 2);   // the part of it the insurer no longer owes

        $out = [];
        foreach ($revenue as $account => $amount) {
            $out[] = ['account' => (string) $account, 'debit' => round($amount, 2), 'credit' => 0.0];
        }
        if ($vat > 0) {
            $out[] = ['account' => InvoicePosting::VAT_PAYABLE, 'debit' => round($vat, 2), 'credit' => 0.0];
        }
        if ($discount > 0) {
            $out[] = ['account' => InvoicePosting::DISCOUNTS, 'debit' => 0.0, 'credit' => round($discount, 2)];
        }
        if ($net - $insurer > 0.004) {
            $out[] = ['account' => InvoicePosting::PATIENT_RECEIVABLE, 'debit' => 0.0, 'credit' => round($net - $insurer, 2)];
        }
        if ($insurer > 0.004) {
            $out[] = ['account' => InvoicePosting::INSURER_RECEIVABLE, 'debit' => 0.0, 'credit' => $insurer];
        }

        return $out;
    }

    /**
     * What an insured invoice comes to between the patient and the insurer once these lines are what is left of it — the same split
     * as when it was issued (co-pay on what is covered, rounded to the whole pound; what is not covered paid by the patient).
     *
     * @param array<int, array{total: float|int|string, covered: bool}> $remaining each remaining line: its total with VAT, after its discount
     * @return array{patient: float, insurer: float}
     */
    public static function shares(array $remaining, float $copayPercent): array
    {
        $covered = $uncovered = 0.0;
        foreach ($remaining as $l) {
            $l['covered'] ? $covered += (float) $l['total'] : $uncovered += (float) $l['total'];
        }

        return Coverage::split(round($covered, 2), round($uncovered, 2), $copayPercent);
    }

    /**
     * The withholding tax of an insured invoice from what is left of it: the rate on the insurer's share WITHOUT the VAT inside it
     * (the VAT of what the contract covers, in proportion). The same working as when the invoice was issued.
     *
     * @param array<int, array{total: float|int|string, vat: float|int|string, covered: bool}> $remaining
     */
    public static function insurerTax(array $remaining, float $insurerShare, float $whtRate): float
    {
        $covered = $vat = 0.0;
        foreach ($remaining as $l) {
            if ($l['covered']) {
                $covered += (float) $l['total'];
                $vat += (float) $l['vat'];
            }
        }

        if ($insurerShare <= 0 || $whtRate <= 0) {
            return 0.0;
        }

        $vatPart = $covered > 0 ? round($insurerShare * $vat / $covered, 2) : 0.0;

        return round(round($insurerShare - $vatPart, 2) * $whtRate / 100, 2);
    }

    /** After a credit note the patient may have paid more than he now owes: the part to give back (never negative). */
    public static function overpaid(float $patientShare, float $creditedTotal, float $paid): float
    {
        return round(max(0, $paid - ($patientShare - $creditedTotal)), 2);
    }
}

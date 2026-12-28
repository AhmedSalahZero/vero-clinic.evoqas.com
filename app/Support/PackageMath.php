<?php

namespace App\Support;

/**
 * Prepaid packages, with no database. A package is sold for its VALUE (the price without VAT); until its sessions are given
 * that value is not revenue but a liability, "unearned" (account 2300, patient credits and advances). Each session given moves its
 * share of the value to revenue. Shares are worked out cumulatively, so they always add up to the value to the cent.
 */
final class PackageMath
{
    /** How much of the value is revenue once this many of the sessions have been given. */
    public static function recognized(int $total, float $value, int $used): float
    {
        if ($used >= $total) {
            return round($value, 2);
        }

        return round($value * max(0, $used) / $total, 2);
    }

    /** The revenue of the next session, when `$usedBefore` have already been given. */
    public static function sessionValue(int $total, float $value, int $usedBefore): float
    {
        return round(self::recognized($total, $value, $usedBefore + 1) - self::recognized($total, $value, $usedBefore), 2);
    }

    /**
     * The revenue of the next session when the sessions already given are worth `$recognizedSoFar` in all. The last session takes exactly
     * what is left, so the package always ends at its value even if a session in the middle was voided and given again.
     */
    public static function nextSessionValue(int $total, float $value, int $usedBefore, float $recognizedSoFar): float
    {
        return $usedBefore + 1 >= $total
            ? max(0.0, round($value - $recognizedSoFar, 2))
            : self::sessionValue($total, $value, $usedBefore);
    }

    /**
     * An invoice line of several packages becomes one package each, the line's amount, discount and VAT shared out, the last taking the rounding.
     *
     * @return array<int, array{amount: float, discount: float, vat: float}>
     */
    public static function splitUnits(float $amount, float $discount, float $vat, int $quantity): array
    {
        $out = [];
        $left = ['amount' => round($amount, 2), 'discount' => round($discount, 2), 'vat' => round($vat, 2)];

        for ($i = 1; $i <= $quantity; $i++) {
            $unit = $i === $quantity
                ? $left
                : ['amount' => round($amount / $quantity, 2), 'discount' => round($discount / $quantity, 2), 'vat' => round($vat / $quantity, 2)];

            $out[] = $unit;
            foreach ($left as $k => $v) {
                $left[$k] = round($v - $unit[$k], 2);
            }
        }

        return $out;
    }

    /**
     * Sessions that may be given by now when sessions must follow payments: the share paid, in whole sessions.
     * (With the rule off, all of them.)
     */
    public static function sessionsAllowed(int $total, float $paidFraction, bool $needPayment): int
    {
        if (! $needPayment) {
            return $total;
        }

        return max(0, min($total, (int) floor($total * min(1.0, max(0.0, $paidFraction)) + 0.000001)));
    }

    /** What the invoice's payments cover: paid and credited, over what the patient owes. */
    public static function paidFraction(float $patientShare, float $paid, float $credited): float
    {
        return $patientShare > 0.004 ? min(1.0, max(0.0, ($paid + $credited) / $patientShare)) : 1.0;
    }

    /** The entry of a session given: the unearned value becomes revenue of the service's category. */
    public static function sessionLines(string $category, float $value): array
    {
        return [
            ['account' => InvoicePosting::PACKAGES, 'debit' => round($value, 2), 'credit' => 0.0],
            ['account' => InvoicePosting::REVENUE[$category] ?? InvoicePosting::REVENUE['cons'], 'debit' => 0.0, 'credit' => round($value, 2)],
        ];
    }

    /**
     * Cancelling a package: the sessions not given go back to the patient as credit — what he paid for them: the unused part of the
     * value, less its share of the discount, plus its share of the VAT.
     *
     * @return array{unused: float, discount: float, vat: float, credit: float}
     */
    public static function cancel(float $value, float $discount, float $vat, float $recognized): array
    {
        $unused = max(0.0, round($value - $recognized, 2));
        $share  = $value > 0 ? $unused / $value : 0.0;

        $d = round($discount * $share, 2);
        $v = round($vat * $share, 2);

        return ['unused' => $unused, 'discount' => $d, 'vat' => $v, 'credit' => round($unused - $d + $v, 2)];
    }

    /**
     * The entry that goes with it. The unearned value already sits in 2300; the credit that replaces it is worth the unused value less
     * the discount share plus the VAT share, so the VAT is taken back off VAT payable and the discount off discounts allowed.
     *
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function cancelLines(float $discountShare, float $vatShare): array
    {
        $out = [];

        if ($vatShare > 0) {
            $out[] = ['account' => InvoicePosting::VAT_PAYABLE, 'debit' => round($vatShare, 2), 'credit' => 0.0];
        }

        $net = round($vatShare - $discountShare, 2);        // how much more the liability becomes
        if ($net < 0) {
            $out[] = ['account' => InvoicePosting::PACKAGES, 'debit' => round(-$net, 2), 'credit' => 0.0];
        }
        if ($discountShare > 0) {
            $out[] = ['account' => InvoicePosting::DISCOUNTS, 'debit' => 0.0, 'credit' => round($discountShare, 2)];
        }
        if ($net > 0) {
            $out[] = ['account' => InvoicePosting::PACKAGES, 'debit' => 0.0, 'credit' => $net];
        }

        return $out;
    }
}

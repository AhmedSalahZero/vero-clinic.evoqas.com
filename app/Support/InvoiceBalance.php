<?php

namespace App\Support;

/** How much of an invoice the patient still owes, and what to call it. */
final class InvoiceBalance
{
    /** What the patient still owes: his share less what he paid and what was credited. Never below nothing. */
    public static function due(float $patientShare, float $paid, float $credited): float
    {
        return round(max(0, $patientShare - $paid - $credited), 2);
    }

    /**
     * unpaid | partial | paid, or "insurer" when the patient has nothing to pay and the insurer has, or "free" when there is nothing at all.
     */
    public static function status(float $total, float $patientShare, float $insurerShare, float $paid, float $credited): string
    {
        if ($total <= 0.004) {
            return 'free';
        }
        if ($patientShare <= 0.004) {
            return $insurerShare > 0.004 ? 'insurer' : 'free';
        }

        $due = self::due($patientShare, $paid, $credited);

        if ($due <= 0.004) {
            return 'paid';
        }

        return $paid > 0.004 ? 'partial' : 'unpaid';
    }
}

<?php

namespace App\Services;

use App\Models\CreditNote;
use App\Models\PatientPackage;
use App\Models\Payment;

/** What the clinic holds for a patient: advances paid, plus credit-note money kept as credit and what a cancelled package gave back, less what was used or given back. */
class PatientCredit
{
    public static function balance(int $patientId): float
    {
        $in  = (float) Payment::query()->where('patient_id', $patientId)->where('status', 'posted')->where('type', 'advance')->sum('amount')
             + (float) CreditNote::query()->where('patient_id', $patientId)->where('settlement', 'credit')->sum('refund_amount')
             + (float) PatientPackage::query()->where('patient_id', $patientId)->where('status', 'cancelled')->sum('released');   // the sessions not given of a cancelled package
        $out = (float) Payment::query()->where('patient_id', $patientId)->where('status', 'posted')->where('type', 'credit_applied')->sum('amount')
             + (float) Payment::query()->where('patient_id', $patientId)->where('status', 'posted')->where('type', 'refund')->where('source', 'credit')->sum('amount');

        return round($in - $out, 2);
    }
}

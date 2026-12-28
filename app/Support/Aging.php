<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** How late an amount is: from its due date (the invoice date plus the insurer's credit days) to a day, in the usual buckets. */
final class Aging
{
    public const BUCKETS = ['current', 'd1_30', 'd31_60', 'd61_90', 'over_90'];

    /** Days past the due date: zero or less means not yet due. */
    public static function daysPastDue(string $invoiceDate, int $termsDays, string $asOf): int
    {
        $due = Carbon::parse($invoiceDate)->startOfDay()->addDays(max(0, $termsDays));

        return (int) $due->diffInDays(Carbon::parse($asOf)->startOfDay(), false);
    }

    public static function bucket(int $daysPastDue): string
    {
        return match (true) {
            $daysPastDue <= 0  => 'current',
            $daysPastDue <= 30 => 'd1_30',
            $daysPastDue <= 60 => 'd31_60',
            $daysPastDue <= 90 => 'd61_90',
            default            => 'over_90',
        };
    }
}

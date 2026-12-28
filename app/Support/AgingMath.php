<?php

namespace App\Support;

/** Who owes how much and how late: amounts with a due date, grouped by the party and by the five bands. No database. */
final class AgingMath
{
    /**
     * @param list<array{party:int|string,due:string,amount:float}> $items an amount still open, and the day it was due
     * @return array{rows:array<string,array{buckets:array<string,float>,total:float}>,totals:array<string,float>,total:float}
     */
    public static function bands(array $items, string $asOf): array
    {
        $zero   = array_fill_keys(Aging::BUCKETS, 0.0);
        $rows   = [];
        $totals = $zero;

        foreach ($items as $i) {
            $amount = round((float) $i['amount'], 2);
            if ($amount < 0.005) {
                continue;
            }
            $key    = (string) $i['party'];
            $bucket = Aging::bucket(Aging::daysPastDue($i['due'], 0, $asOf));

            $rows[$key] ??= ['buckets' => $zero, 'total' => 0.0];
            $rows[$key]['buckets'][$bucket] = round($rows[$key]['buckets'][$bucket] + $amount, 2);
            $rows[$key]['total']            = round($rows[$key]['total'] + $amount, 2);
            $totals[$bucket]                = round($totals[$bucket] + $amount, 2);
        }

        return ['rows' => $rows, 'totals' => $totals, 'total' => round(array_sum($totals), 2)];
    }
}

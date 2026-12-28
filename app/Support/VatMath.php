<?php

namespace App\Support;

/**
 * The VAT return of a month (decision D-10): VAT on sales is a credit, VAT on purchases a debit, and the return is sales minus purchases.
 * A positive position is paid, a negative one is a balance in the clinic's favour carried forward. No database.
 */
final class VatMath
{
    private static function r(float $v): float
    {
        $v = round($v, 2);

        return $v == 0.0 ? 0.0 : $v;
    }

    /**
     * @param float $output       VAT charged on sales in the month, less VAT given back on credit notes
     * @param float $input        VAT paid on purchases and expenses in the month
     * @param float $broughtForward  what was still owed (positive) or in our favour (negative) at the start of the month
     * @param float $paid         VAT paid to the tax office during the month
     */
    public static function month(float $output, float $input, float $broughtForward, float $paid): array
    {
        $net      = self::r($output - $input);
        $position = self::r($broughtForward + $net - $paid);

        return [
            'output' => self::r($output), 'input' => self::r($input), 'net' => $net, 'brought_forward' => self::r($broughtForward), 'paid' => self::r($paid),
            'position' => $position, 'to_pay' => max(0.0, $position), 'carry_forward' => max(0.0, self::r(-$position)),
        ];
    }

    /**
     * Sales of the month by kind: what is taxed and what is exempt, each after its discount.
     *
     * @param list<array{taxable:bool,amount:float,discount:float}> $lines
     */
    public static function sales(array $lines): array
    {
        $taxable = $exempt = 0.0;
        foreach ($lines as $l) {
            $net = (float) $l['amount'] - (float) $l['discount'];
            $l['taxable'] ? $taxable += $net : $exempt += $net;
        }

        return ['taxable' => self::r($taxable), 'exempt' => self::r($exempt)];
    }
}

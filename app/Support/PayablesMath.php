<?php

namespace App\Support;

/**
 * The sums of a supplier bill and of an expense, with no database.
 *  · VAT is on the net amount and is an input tax (debit 1150); withholding tax is on the net amount too, and we keep it back from the
 *    supplier for the tax authority (credit 2150). The supplier is owed net + VAT − withholding.
 */
final class PayablesMath
{
    public const SUPPLIERS = '2000';
    public const VAT_INPUT = '1150';
    public const WHT_PAYABLE = '2150';

    /** @return array{net: float, vat: float, wht: float, payable: float} */
    public static function bill(array $lineAmounts, float $vatRate, float $whtRate): array
    {
        $net = round(array_sum(array_map(fn ($a) => max(0.0, round((float) $a, 2)), $lineAmounts)), 2);
        $vat = round($net * max(0, $vatRate) / 100, 2);
        $wht = round($net * max(0, $whtRate) / 100, 2);

        return ['net' => $net, 'vat' => $vat, 'wht' => $wht, 'payable' => round($net + $vat - $wht, 2)];
    }

    /** unpaid | part | paid */
    public static function status(float $payable, float $paid): string
    {
        if ($paid <= 0.004) {
            return 'unpaid';
        }

        return $paid >= $payable - 0.004 ? 'paid' : 'part';
    }

    public static function balance(float $payable, float $paid): float
    {
        return round(max(0, $payable - $paid), 2);
    }

    /**
     * The entry of a bill.
     *
     * @param array<string, float> $netByAccount expense account code => net amount
     *
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function billLines(array $netByAccount, float $vat, float $wht, float $payable): array
    {
        ksort($netByAccount);
        $out = [];

        foreach ($netByAccount as $code => $net) {
            if ($net > 0) {
                $out[] = ['account' => (string) $code, 'debit' => round($net, 2), 'credit' => 0.0];
            }
        }
        if ($vat > 0) {
            $out[] = ['account' => self::VAT_INPUT, 'debit' => $vat, 'credit' => 0.0];
        }
        $out[] = ['account' => self::SUPPLIERS, 'debit' => 0.0, 'credit' => $payable];
        if ($wht > 0) {
            $out[] = ['account' => self::WHT_PAYABLE, 'debit' => 0.0, 'credit' => $wht];
        }

        return $out;
    }

    /** The entry of an expense paid at once in cash or from the bank, or from a drawer that was already counted short by it (5910). */
    public static function expenseLines(string $account, float $net, float $vat, string $from): array
    {
        $money = ['cash' => '1000', 'shortage' => '5910'][$from] ?? '1010';
        $out   = [['account' => $account, 'debit' => round($net, 2), 'credit' => 0.0]];

        if ($vat > 0) {
            $out[] = ['account' => self::VAT_INPUT, 'debit' => round($vat, 2), 'credit' => 0.0];
        }
        $out[] = ['account' => $money, 'debit' => 0.0, 'credit' => round($net + $vat, 2)];

        return $out;
    }

    /** The entry of paying a supplier, or of the cash of an expense of the whole clinic (it may come from a drawer counted short by it, 5910). */
    public static function paymentLines(float $amount, string $from): array
    {
        return [['account' => self::SUPPLIERS, 'debit' => round($amount, 2), 'credit' => 0.0], ['account' => ['cash' => '1000', 'shortage' => '5910'][$from] ?? '1010', 'debit' => 0.0, 'credit' => round($amount, 2)]];
    }
}

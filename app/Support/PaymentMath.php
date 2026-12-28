<?php

namespace App\Support;

/**
 * What a payment does, with no database.
 *
 *  received  the main-currency value of what the patient handed over (amount × rate for another currency)
 *  cleared   how much of the invoice it settles: normally the same; when it is paid in the invoice's own foreign
 *            currency, it settles the amount at the INVOICE's rate and the difference is a realised exchange difference
 *  fx        received − cleared: positive is a gain, negative a loss
 *
 * Example (agreed): invoiced USD 100 at 50 = 5,000; paid USD 100 at 52 = 5,200 → cleared 5,000, gain 200.
 */
final class PaymentMath
{
    /** @return array{received: float, cleared: float, fx: float} */
    public static function settle(float $amount, string $payCurrency, float $payRate, string $mainCurrency, string $invoiceCurrency, float $invoiceRate): array
    {
        $foreignPayment = $payCurrency !== $mainCurrency;
        $received       = $foreignPayment ? round($amount * $payRate, 2) : round($amount, 2);

        $sameForeign = $foreignPayment && $payCurrency === $invoiceCurrency;
        $cleared     = $sameForeign ? round($amount * $invoiceRate, 2) : $received;

        return ['received' => $received, 'cleared' => $cleared, 'fx' => round($received - $cleared, 2)];
    }

    /**
     * The journal entry of a payment of an invoice.
     *
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function lines(string $method, float $received, float $cleared, float $fx): array
    {
        $money = $method === 'cash' ? '1000' : '1010';

        $out = [['account' => $money, 'debit' => $received, 'credit' => 0.0]];

        if ($fx < 0) {
            $out[] = ['account' => '5930', 'debit' => round(-$fx, 2), 'credit' => 0.0];        // exchange loss
        }

        $out[] = ['account' => '1100', 'debit' => 0.0, 'credit' => $cleared];

        if ($fx > 0) {
            $out[] = ['account' => '4100', 'debit' => 0.0, 'credit' => $fx];                   // exchange gain
        }

        return $out;
    }

    /** Where the money sits: the drawer for cash, the bank for anything else. */
    public static function moneyAccount(string $method): string
    {
        return $method === 'cash' ? '1000' : '1010';
    }
}

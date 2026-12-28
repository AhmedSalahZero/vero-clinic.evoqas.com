<?php

namespace App\Support;

/**
 * "Cash and bank never go negative" for a payment that may be dated in the past, with no database.
 * The payment must fit in the balance ON ITS DATE, and it must not push any LATER day below zero either.
 */
final class NegativeGuard
{
    /**
     * @param float                                        $balanceOnDate what the account holds at the end of the payment's date (before the payment)
     * @param array<int, array{date: string, net: float}>  $laterDays     the net movement of each later day that has movements, oldest first
     *
     * @return array{date: string, available: float}|null null when the payment may go ahead; otherwise the first day it fails and the most that could be paid
     */
    public static function problem(float $balanceOnDate, float $amount, string $date, array $laterDays): ?array
    {
        if ($amount > $balanceOnDate + 0.004) {
            return ['date' => $date, 'available' => round(max(0, $balanceOnDate), 2)];
        }

        $running = round($balanceOnDate - $amount, 2);

        foreach ($laterDays as $day) {
            $running = round($running + (float) $day['net'], 2);

            if ($running < -0.004) {
                return ['date' => $day['date'], 'available' => round(max(0, $amount + $running), 2)];
            }
        }

        return null;
    }
}

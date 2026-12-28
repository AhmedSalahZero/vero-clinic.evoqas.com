<?php

namespace App\Support;

/**
 * Insurance claims, with no database, so every number can be checked against hand-worked answers.
 *
 * A claim line is one invoice in a claim:  claimed = what was asked for;  approved = what the insurer accepted (nothing
 * recorded yet means all of it is expected);  rejected = claimed − approved;  paid = what the insurer has paid (the receivable
 * it cleared, before the withholding tax it deducted);  written off = what was given up on.
 * A write-off first takes away the rejected part; anything beyond that takes away from what was approved but not paid.
 */
final class ClaimMath
{
    /** @return array{payable: float, rejected_left: float, outstanding: float} */
    public static function line(float $claimed, ?float $approved, float $paid, float $writtenOff): array
    {
        $approved = $approved ?? $claimed;
        $rejected = max(0.0, round($claimed - $approved, 2));

        $payable      = max(0.0, round($approved - $paid - max(0.0, $writtenOff - $rejected), 2));
        $rejectedLeft = max(0.0, round($rejected - $writtenOff, 2));

        return ['payable' => $payable, 'rejected_left' => $rejectedLeft, 'outstanding' => round($payable + $rejectedLeft, 2)];
    }

    /**
     * The status of a claim that has been sent, from its lines. Drafts stay drafts.
     * Each line: state (open|returned), claimed, approved (null = not answered yet), paid, written_off.
     *
     * @param array<int, array{state: string, claimed: float, approved: ?float, paid: float, written_off: float}> $lines
     */
    public static function status(string $current, array $lines): string
    {
        if ($current === 'draft') {
            return 'draft';
        }

        $open = array_values(array_filter($lines, fn ($l) => $l['state'] === 'open'));

        if ($open === []) {
            return 'cancelled';
        }

        $payable = $rejectedLeft = $outstanding = 0.0;
        $unanswered = false;

        foreach ($open as $l) {
            $x = self::line($l['claimed'], $l['approved'], $l['paid'], $l['written_off']);
            $payable += $x['payable'];
            $rejectedLeft += $x['rejected_left'];
            $outstanding += $x['outstanding'];
            $unanswered = $unanswered || $l['approved'] === null;
        }

        if ($outstanding <= 0.004) {
            return 'settled';
        }
        if ($unanswered && in_array($current, ['submitted', 'pending'], true)) {
            return $current;
        }

        return $payable > 0.004 ? 'approved' : ($rejectedLeft > 0.004 ? 'rejected' : 'settled');
    }

    /**
     * Share a payment over the lines, first line first, never more than each can take.
     *
     * @param array<int, float> $payables line id => what it can still take
     * @return array{allocation: array<int, float>, left: float} what each line takes, and what no line could take
     */
    public static function allocate(array $payables, float $gross): array
    {
        $left  = round($gross, 2);
        $out   = [];

        foreach ($payables as $id => $payable) {
            $take      = round(min($left, $payable), 2);
            $out[$id]  = $take;
            $left      = round($left - $take, 2);
        }

        return ['allocation' => $out, 'left' => $left];
    }

    /**
     * The withholding tax that goes with a payment on one invoice: the invoice's tax in proportion to the part of the insurer's
     * share cleared so far, less what was already withheld — so however many payments it takes, the tax adds up exactly.
     */
    public static function withholding(float $invoiceTax, float $insurerShare, float $clearedBefore, float $withheldBefore, float $clearedNow): float
    {
        if ($invoiceTax <= 0 || $insurerShare <= 0) {
            return 0.0;
        }

        $cumulative = round($invoiceTax * min(1.0, ($clearedBefore + $clearedNow) / $insurerShare), 2);

        return max(0.0, round($cumulative - $withheldBefore, 2));
    }

    /**
     * Share an amount in proportion to weights; the last takes the rounding left over.
     *
     * @param array<int, float> $weights
     * @return array<int, float>
     */
    public static function spread(array $weights, float $total): array
    {
        $sum   = array_sum($weights);
        $left  = round($total, 2);
        $out   = [];
        $keys  = array_keys($weights);
        $last  = end($keys);

        foreach ($weights as $key => $w) {
            $share     = $key === $last ? $left : ($sum > 0 ? round($total * $w / $sum, 2) : 0.0);
            $out[$key] = $share;
            $left      = round($left - $share, 2);
        }

        return $out;
    }

    /**
     * The entry of an insurer's payment: the bank gets what reached it, the withholding tax becomes a receivable from the tax
     * authority, and the insurer's receivable is cleared in full.
     *
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function paymentLines(float $gross, float $withheld): array
    {
        $net = round($gross - $withheld, 2);
        $out = [];

        if ($net > 0) {
            $out[] = ['account' => '1010', 'debit' => $net, 'credit' => 0.0];
        }
        if ($withheld > 0) {
            $out[] = ['account' => '1160', 'debit' => round($withheld, 2), 'credit' => 0.0];
        }
        $out[] = ['account' => '1110', 'debit' => 0.0, 'credit' => round($gross, 2)];

        return $out;
    }

    /** Giving up on part of what an insurer owes: a rejection or a short payment becomes a loss. */
    public static function writeOffLines(float $amount): array
    {
        return [['account' => '5920', 'debit' => round($amount, 2), 'credit' => 0.0], ['account' => '1110', 'debit' => 0.0, 'credit' => round($amount, 2)]];
    }
}

<?php

namespace App\Support;

/**
 * How an asset purchase is paid for — written once, checked against the hand-worked sheet tests/Fixtures/funding_cases.json. No database.
 *
 *  · A purchase is paid NOW (cash, bank, the owner's money), ON CREDIT from a supplier (a payment plan), or through a BANK LOAN (a repayment
 *    schedule); the credit and the loan can come with a part paid now (a down payment).
 *  · A payment plan is a list of rows, each a PERCENTAGE of what is on credit or a fixed AMOUNT, with a due date. The rows must add up to
 *    exactly what is on credit (a cent or two of rounding on the last row is allowed; more than that is refused, never guessed).
 *  · Equal installments are just a way to fill the rows: the amount is split evenly, the last one takes what is left, the dates follow every
 *    N days or months.
 *  · Money paid on a bill goes to the OLDEST installment first.
 *  · A loan repayment row has a principal and an interest part; the principal parts must add up to the loan.
 */
final class FundingMath
{
    public const ACCOUNTS_PAID = ['cash' => '1000', 'bank' => '1010', 'owner' => '3100'];

    /**
     * Turn the rows of a payment plan into amounts and due dates (oldest first).
     *
     * @param  array<int, array{mode: string, value: float|int|string, due_date: string}>  $rows
     * @return array{rows: array<int, array{due_date: string, amount: float}>, problem: ?string}  problem: empty | negative | sum
     */
    public static function plan(float $total, array $rows): array
    {
        $total = round($total, 2);
        if (! $rows) {
            return ['rows' => [], 'problem' => 'empty'];
        }

        $out = [];
        foreach ($rows as $r) {
            $v = (float) $r['value'];
            if ($v <= 0) {
                return ['rows' => [], 'problem' => 'negative'];
            }
            $out[] = ['due_date' => $r['due_date'], 'amount' => $r['mode'] === 'percent' ? round($total * $v / 100, 2) : round($v, 2)];
        }

        usort($out, fn ($a, $b) => strcmp($a['due_date'], $b['due_date']));

        $diff = round($total - array_sum(array_column($out, 'amount')), 2);
        if (abs($diff) > 0.02) {
            return ['rows' => $out, 'problem' => 'sum'];
        }
        if (abs($diff) > 0.004) {
            $out[count($out) - 1]['amount'] = round($out[count($out) - 1]['amount'] + $diff, 2);         // only the cents of rounding
        }

        return ['rows' => $out, 'problem' => null];
    }

    /**
     * Equal installments: the amount split evenly, the last one takes what is left; the first is due on $firstDue, then every N days or months.
     *
     * @return array<int, array{due_date: string, amount: float}>
     */
    public static function equalRows(float $total, int $count, string $firstDue, string $unit, int $every): array
    {
        $count = max(1, $count);
        $each  = round($total / $count, 2);
        $rows  = [];
        $sum   = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $amount = $i === $count - 1 ? round($total - $sum, 2) : $each;
            $sum    = round($sum + $amount, 2);
            $rows[] = ['due_date' => $unit === 'days' ? self::addDays($firstDue, $every * $i) : self::addMonths($firstDue, $every * $i), 'amount' => $amount];
        }

        return $rows;
    }

    /**
     * Share what has been paid between the installments, oldest first.
     *
     * @param  array<int, float|int>  $amounts
     * @return array<int, array{amount: float, paid: float, remaining: float}>
     */
    public static function allocate(array $amounts, float $paid): array
    {
        $left = max(0.0, round($paid, 2));
        $out  = [];

        foreach ($amounts as $a) {
            $a    = round((float) $a, 2);
            $part = min($a, $left);
            $left = round($left - $part, 2);
            $out[] = ['amount' => $a, 'paid' => $part, 'remaining' => round($a - $part, 2)];
        }

        return $out;
    }

    /**
     * A loan's repayment rows: principal and interest each, the principal adding up to the loan.
     *
     * @param  array<int, array{due_date: string, principal: float|int|string, interest?: float|int|string|null}>  $rows
     * @return array{rows: array<int, array{due_date: string, principal: float, interest: float}>, principal: float, interest: float, problem: ?string}  problem: empty | negative | sum
     */
    public static function loanRows(float $loan, array $rows): array
    {
        if (! $rows) {
            return ['rows' => [], 'principal' => 0.0, 'interest' => 0.0, 'problem' => 'empty'];
        }

        $out = [];
        foreach ($rows as $r) {
            $p = round((float) $r['principal'], 2);
            $i = round((float) ($r['interest'] ?? 0), 2);
            if ($p <= 0 || $i < 0) {
                return ['rows' => [], 'principal' => 0.0, 'interest' => 0.0, 'problem' => 'negative'];
            }
            $out[] = ['due_date' => $r['due_date'], 'principal' => $p, 'interest' => $i];
        }

        usort($out, fn ($a, $b) => strcmp($a['due_date'], $b['due_date']));
        $principal = round(array_sum(array_column($out, 'principal')), 2);

        return ['rows' => $out, 'principal' => $principal, 'interest' => round(array_sum(array_column($out, 'interest')), 2), 'problem' => abs($principal - round($loan, 2)) > 0.004 ? 'sum' : null];
    }

    /** Equal loan repayments: the principal split evenly (the last takes what is left) and the total interest split evenly the same way. */
    public static function equalLoanRows(float $loan, float $totalInterest, int $count, string $firstDue, int $everyMonths): array
    {
        $principals = self::equalRows($loan, $count, $firstDue, 'months', $everyMonths);
        $interests  = self::equalRows($totalInterest, $count, $firstDue, 'months', $everyMonths);

        return array_map(fn ($p, $i) => ['due_date' => $p['due_date'], 'principal' => $p['amount'], 'interest' => $i['amount']], $principals, $interests);
    }

    /**
     * The entry for buying an asset: the cost, against what paid for it now (cash, bank or the owner), what is owed to the supplier and what the bank lent.
     *
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function purchaseLines(string $category, float $cost, float $paidNow, ?string $paidFrom, float $credit, float $loan): array
    {
        $rows = [[DepreciationMath::ACCOUNTS[$category] ?? '1300', round($cost, 2), 0.0]];

        if ($paidNow > 0) {
            $rows[] = [self::ACCOUNTS_PAID[$paidFrom] ?? '1000', 0.0, round($paidNow, 2)];
        }
        if ($credit > 0) {
            $rows[] = ['2000', 0.0, round($credit, 2)];
        }
        if ($loan > 0) {
            $rows[] = ['2500', 0.0, round($loan, 2)];
        }

        return array_map(fn ($r) => ['account' => $r[0], 'debit' => $r[1], 'credit' => $r[2]], $rows);
    }

    /** Paying one loan repayment: the principal off the loan, the interest as a cost, against cash or the bank. */
    public static function loanPaymentLines(float $principal, float $interest, string $from): array
    {
        $rows = [['2500', round($principal, 2), 0.0]];
        if ($interest > 0) {
            $rows[] = ['5370', round($interest, 2), 0.0];
        }
        $rows[] = [$from === 'bank' ? '1010' : '1000', 0.0, round($principal + $interest, 2)];

        return array_map(fn ($r) => ['account' => $r[0], 'debit' => $r[1], 'credit' => $r[2]], $rows);
    }

    /** 2026-12-01 + 1 month = 2027-01-01; the 31st stays inside shorter months (31 Jan + 1 month = 28 Feb). */
    public static function addMonths(string $date, int $months): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', substr($date, 0, 10)));
        $index = $y * 12 + ($m - 1) + $months;
        $y2    = intdiv($index, 12);
        $m2    = $index % 12 + 1;
        $last  = (int) date('t', mktime(0, 0, 0, $m2, 1, $y2));

        return sprintf('%04d-%02d-%02d', $y2, $m2, min($d, $last));
    }

    public static function addDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable(substr($date, 0, 10)))->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }
}

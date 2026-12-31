<?php

namespace App\Support;

/**
 * One person's pay for one month, and the entry it makes — written once, checked against the hand-worked sheet
 * tests/Fixtures/payroll_cases.json. No database.
 *
 *  · A part month (joined or left inside it) earns basic salary and allowances in proportion to the calendar days employed.
 *  · A doctor's fixed monthly amount comes in already counted for the days of its terms: it is added to the allowances as it is.
 *  · A day's pay is the full basic salary divided by the days-per-month number (30 by default). An hour is that divided by the hours in a day.
 *  · Absent days and unpaid-leave days are taken off at a day's pay (never more than the basic earned). Late minutes only when the clinic says so.
 *  · Overtime is paid at the hourly pay times the overtime multiplier.
 *  · Social insurance is a percentage of the insurance salary (the basic salary unless another is given), in proportion for a part month;
 *    the employee's share comes off his pay, the employer's share is a cost of the clinic.
 *  · Net pay = gross − the employee's insurance − income tax − fixed deductions − this month's other deduction.
 *  · Every figure is rounded to the cent where it is worked out, and the total is the sum of the rounded figures.
 */
final class PayrollMath
{
    /**
     * @param  array{basic: float, allowances: float, fixed_deductions: float, insured: bool, insurance_base: ?float, employee_percent: float, employer_percent: float,
     *         monthly?: float, income_tax: float, bonus: float, other_deduction: float, absent_days: float, unpaid_days: float, late_minutes: int, overtime_hours: float,
     *         employed_days: int, month_days: int, divisor: float, hours_per_day: float, overtime_multiplier: float, deduct_late: bool}  $in
     * @return array<string, float|bool>
     */
    public static function line(array $in): array
    {
        $ratio   = $in['month_days'] > 0 ? min(1.0, max(0.0, $in['employed_days'] / $in['month_days'])) : 0.0;
        $divisor = $in['divisor'] > 0 ? $in['divisor'] : 30.0;
        $hours   = $in['hours_per_day'] > 0 ? $in['hours_per_day'] : 8.0;

        $basic     = round($in['basic'] * $ratio, 2);
        $allowance = round(round($in['allowances'] * $ratio, 2) + ($in['monthly'] ?? 0), 2);
        $dayRate   = $in['basic'] / $divisor;
        $hourRate  = $dayRate / $hours;

        $absence  = min($basic, round(($in['absent_days'] + $in['unpaid_days']) * $dayRate, 2));
        $late     = $in['deduct_late'] ? round(min($basic - $absence, $in['late_minutes'] / 60 * $hourRate), 2) : 0.0;
        $overtime = round($in['overtime_hours'] * $hourRate * $in['overtime_multiplier'], 2);
        $bonus    = round($in['bonus'], 2);
        $gross    = round($basic + $allowance + $overtime + $bonus - $absence - $late, 2);

        $base       = ($in['insurance_base'] ?? $in['basic']) * $ratio;
        $employeeIn = $in['insured'] ? round($base * $in['employee_percent'] / 100, 2) : 0.0;
        $employerIn = $in['insured'] ? round($base * $in['employer_percent'] / 100, 2) : 0.0;

        $tax   = round($in['income_tax'], 2);
        $fixed = round($in['fixed_deductions'], 2);
        $other = round($in['other_deduction'], 2);
        $net   = round($gross - $employeeIn - $tax - $fixed - $other, 2);

        return [
            'basic' => $basic, 'allowances' => $allowance, 'overtime_pay' => $overtime, 'bonus' => $bonus, 'absence_deduction' => $absence, 'late_deduction' => $late,
            'gross' => $gross, 'employee_insurance' => $employeeIn, 'employer_insurance' => $employerIn, 'income_tax' => $tax, 'fixed_deductions' => $fixed,
            'other_deduction' => $other, 'net' => $net, 'employer_cost' => round($gross + $employerIn, 2), 'negative' => $net < 0,
        ];
    }

    /**
     * The entry for a group of people (one branch): what the salaries cost against what is owed to the staff, the insurance authority,
     * the tax office and for deductions held. Debits equal credits by construction. Accounts with nothing in them are left out.
     *
     * @param  array{gross: float, employer_insurance: float, employee_insurance: float, income_tax: float, deductions: float, net: float}  $t
     * @return array<int, array{account: string, debit: float, credit: float}>
     */
    public static function entryLines(array $t): array
    {
        $rows = [
            ['5200', round($t['gross'], 2), 0.0],
            ['5210', round($t['employer_insurance'], 2), 0.0],
            ['2200', 0.0, round($t['net'], 2)],
            ['2210', 0.0, round($t['employee_insurance'] + $t['employer_insurance'], 2)],
            ['2220', 0.0, round($t['income_tax'], 2)],
            ['2230', 0.0, round($t['deductions'], 2)],
        ];

        $out = [];
        foreach ($rows as [$account, $debit, $credit]) {
            if ($debit > 0 || $credit > 0) {
                $out[] = ['account' => $account, 'debit' => $debit, 'credit' => $credit];
            }
        }

        return $out;
    }
}

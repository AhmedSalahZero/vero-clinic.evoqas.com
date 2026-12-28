<?php

namespace Tests\Unit;

use App\Support\PayrollMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** One person's pay and the entry it makes, against the hand-worked sheet tests/Fixtures/payroll_cases.json. No database. */
class PayrollMathTest extends TestCase
{
    public function test_every_case_on_the_sheet_comes_out_as_worked_by_hand(): void
    {
        $sheet = Fixtures::load('payroll_cases');

        foreach ($sheet['cases'] as $case) {
            $got = PayrollMath::line(array_merge($sheet['defaults'], $case['in']));

            foreach ($case['out'] as $key => $expected) {
                if (is_bool($expected)) {
                    $this->assertSame($expected, $got[$key], $case['name'].' — '.$key);
                } else {
                    $this->assertEqualsWithDelta($expected, $got[$key], 0.001, $case['name'].' — '.$key);
                }
            }
        }
    }

    public function test_an_ordinary_case_is_not_flagged_negative(): void
    {
        $sheet = Fixtures::load('payroll_cases');

        $this->assertFalse(PayrollMath::line($sheet['defaults'])['negative']);
    }

    public function test_the_entry_has_the_lines_of_the_sheet_and_always_balances(): void
    {
        foreach (Fixtures::load('payroll_cases')['entries'] as $case) {
            $lines = PayrollMath::entryLines($case['totals']);
            $got   = array_map(fn ($l) => [$l['account'], $l['debit'], $l['credit']], $lines);

            $this->assertEquals($case['lines'], $got, $case['name']);
            $this->assertEqualsWithDelta(array_sum(array_column($lines, 'debit')), array_sum(array_column($lines, 'credit')), 0.001, $case['name'].' — debits equal credits');
        }
    }

    public function test_the_entry_balances_for_whatever_a_real_line_produces(): void
    {
        $d = Fixtures::load('payroll_cases')['defaults'];
        $l = PayrollMath::line(array_merge($d, ['basic' => 8000, 'allowances' => 1000, 'insured' => true, 'overtime_hours' => 4, 'absent_days' => 1, 'bonus' => 500, 'income_tax' => 300, 'fixed_deductions' => 150, 'other_deduction' => 25]));

        $lines = PayrollMath::entryLines(['gross' => $l['gross'], 'employer_insurance' => $l['employer_insurance'], 'employee_insurance' => $l['employee_insurance'], 'income_tax' => $l['income_tax'],
            'deductions' => $l['fixed_deductions'] + $l['other_deduction'], 'net' => $l['net']]);

        $this->assertEqualsWithDelta(array_sum(array_column($lines, 'debit')), array_sum(array_column($lines, 'credit')), 0.001);
    }
}

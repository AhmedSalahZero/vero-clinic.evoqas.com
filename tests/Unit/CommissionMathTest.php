<?php

namespace Tests\Unit;

use App\Support\CommissionMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** What a doctor earns on one invoice, against the hand-worked sheet tests/Fixtures/commission_cases.json. No database. */
class CommissionMathTest extends TestCase
{
    public function test_every_case_on_the_sheet_comes_out_as_worked_by_hand(): void
    {
        $sheet = Fixtures::load('commission_cases');

        foreach ($sheet['cases'] as $case) {
            $terms = $sheet['terms'][$case['terms']];
            $fees = [];
            foreach ($terms['fees'] as $id => $fee) {
                $fees[(int) $id] = (float) $fee;
            }
            $terms['fees'] = $fees;

            $got = CommissionMath::invoice($case['lines'], $terms, (float) $case['collected'], (float) $case['total']);

            $this->assertEqualsWithDelta($case['ratio'], $got['ratio'], 0.000001, $case['name'].' — share collected');
            $this->assertEqualsWithDelta($case['base'], $got['base'], 0.001, $case['name'].' — base');
            if (isset($case['counted'])) {
                $this->assertEqualsWithDelta($case['counted'], $got['counted'], 0.001, $case['name'].' — fees collected');
            }
            $this->assertEqualsWithDelta($case['commission'], $got['commission'], 0.001, $case['name'].' — commission');
        }
    }

    public function test_what_an_invoice_is_worth_is_both_shares_less_the_credit_notes_and_never_below_nothing(): void
    {
        foreach (Fixtures::load('commission_cases')['effective_total'] as $c) {
            $this->assertEqualsWithDelta($c['total'], CommissionMath::effectiveTotal($c['patient_share'], $c['insurer_share'], $c['credited'], $c['insurer_credited']), 0.001);
        }
    }

    public function test_what_was_collected_is_the_patient_and_the_insurer_together(): void
    {
        foreach (Fixtures::load('commission_cases')['collected'] as $c) {
            $this->assertEqualsWithDelta($c['paid'] + $c['insurer_paid'], CommissionMath::collected($c['paid'], $c['insurer_paid']), 0.001);
        }
    }

    public function test_the_percentage_is_applied_to_the_base_rounded_to_the_cent(): void
    {
        $terms = ['percent' => 33.33, 'categories' => ['cons'], 'fees' => []];
        $line  = [['service_id' => 1, 'category' => 'cons', 'amount' => 0.03, 'discount' => 0, 'quantity' => 1]];

        $this->assertEqualsWithDelta(0.01, CommissionMath::invoice($line, $terms, 0.03, 0.03)['commission'], 0.0001, '33.33% of 3 cents is 0.0099…, which is a cent to the nearest cent');
    }
}

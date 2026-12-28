<?php

namespace Tests\Unit;

use App\Support\CreditMath;
use App\Support\InvoiceBalance;
use App\Support\JournalMath;
use App\Support\RefundLimits;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * Credit notes, what the patient still owes and who may give money back, against the hand-worked sheet
 * (tests/Fixtures/credit_note_cases.json). No database.
 */
class CreditMathTest extends TestCase
{
    public function test_the_part_of_a_line_that_is_credited(): void
    {
        foreach (Fixtures::load('credit_note_cases')['portions'] as $case) {
            $this->assertEqualsWithDelta(
                $case['portion'],
                CreditMath::portion($case['qty'], (float) $case['total'], $case['already_qty'], (float) $case['already_total'], $case['credit_qty']),
                0.001,
                ($case['why'] ?? json_encode($case))
            );
        }
    }

    public function test_crediting_a_line_in_pieces_always_adds_up_to_the_whole_line(): void
    {
        foreach ([[3, 100.0], [7, 99.99], [6, 1000.0], [4, 126.0], [9, 9.99]] as [$qty, $total]) {
            $sum = 0.0;
            for ($done = 0; $done < $qty; $done++) {
                $sum += CreditMath::portion($qty, $total, $done, $sum, 1);
            }

            $this->assertEqualsWithDelta($total, $sum, 0.0001, "{$qty} pieces of {$total}");
        }
    }

    public function test_every_credit_note_makes_the_entry_the_sheet_says(): void
    {
        foreach (Fixtures::load('credit_note_cases')['entries'] as $case) {
            $entry = CreditMath::lines($case['lines'], (float) $case['discount'], (float) $case['vat'], (float) ($case['insurer'] ?? 0));

            $this->assertSame(count($case['entry']), count($entry), $case['name'].' — '.json_encode($entry));

            foreach ($case['entry'] as $i => [$account, $debit, $credit]) {
                $this->assertSame($account, $entry[$i]['account'], "{$case['name']} — line {$i}");
                $this->assertEqualsWithDelta($debit, $entry[$i]['debit'], 0.001, "{$case['name']} — {$account} debit");
                $this->assertEqualsWithDelta($credit, $entry[$i]['credit'], 0.001, "{$case['name']} — {$account} credit");
            }

            $this->assertNull(JournalMath::problem($entry), $case['name'].' — must balance');
        }
    }

    public function test_an_insured_invoice_is_split_again_from_what_is_left_of_it(): void
    {
        foreach (Fixtures::load('credit_note_cases')['insured'] as $c) {
            $before = CreditMath::shares($c['before'], (float) $c['copay']);
            $after  = CreditMath::shares($c['after'], (float) $c['copay']);

            $this->assertEqualsWithDelta($c['patient_before'], $before['patient'], 0.001, $c['name'].' — patient before');
            $this->assertEqualsWithDelta($c['insurer_before'], $before['insurer'], 0.001, $c['name'].' — insurer before');
            $this->assertEqualsWithDelta($c['patient_after'], $after['patient'], 0.001, $c['name'].' — patient after');
            $this->assertEqualsWithDelta($c['insurer_after'], $after['insurer'], 0.001, $c['name'].' — insurer after');

            $patient = round($before['patient'] - $after['patient'], 2);
            $insurer = round($before['insurer'] - $after['insurer'], 2);
            $this->assertEqualsWithDelta($c['patient_reduction'], $patient, 0.001, $c['name'].' — patient owes less by');
            $this->assertEqualsWithDelta($c['insurer_reduction'], $insurer, 0.001, $c['name'].' — insurer owes less by');

            $this->assertEqualsWithDelta($c['tax_before'], CreditMath::insurerTax($c['before'], $before['insurer'], (float) $c['wht_rate']), 0.001, $c['name'].' — the tax before');
            $this->assertEqualsWithDelta($c['tax_after'], CreditMath::insurerTax($c['after'], $after['insurer'], (float) $c['wht_rate']), 0.001, $c['name'].' — the tax follows what the insurer still owes');

            $taken = array_sum(array_column($c['before'], 'total')) - array_sum(array_column($c['after'], 'total'));
            $this->assertEqualsWithDelta($taken, $patient + $insurer, 0.001, $c['name'].' — the two reductions are exactly what was taken back');
        }
    }

    public function test_the_part_of_what_was_paid_that_has_to_be_given_back(): void
    {
        foreach (Fixtures::load('credit_note_cases')['overpaid'] as $case) {
            $this->assertEqualsWithDelta($case['overpaid'], CreditMath::overpaid($case['share'], $case['credited'], $case['paid']), 0.001, $case['why'] ?? json_encode($case));
        }
    }

    public function test_what_the_patient_still_owes_and_what_to_call_the_invoice(): void
    {
        foreach (Fixtures::load('credit_note_cases')['status'] as $case) {
            $this->assertSame($case['status'], InvoiceBalance::status($case['total'], $case['patient'], $case['insurer'], $case['paid'], $case['credited']), $case['why'] ?? json_encode($case));
            $this->assertEqualsWithDelta($case['due'], InvoiceBalance::due($case['patient'], $case['paid'], $case['credited']), 0.001, json_encode($case));
        }
    }

    public function test_who_may_give_how_much_money_back(): void
    {
        $fx = Fixtures::load('credit_note_cases')['refund_limits'];
        $this->assertSame((float) $fx['default_staff'], RefundLimits::DEFAULT_STAFF);

        foreach ($fx['cases'] as $case) {
            $this->assertSame($case['allowed'], RefundLimits::permits($case['role'], (float) $case['amount'], $case['staff_limit'] === null ? null : (float) $case['staff_limit']), json_encode($case));
        }
    }
}

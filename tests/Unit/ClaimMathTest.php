<?php

namespace Tests\Unit;

use App\Support\Aging;
use App\Support\ClaimMath;
use App\Support\JournalMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** Insurance claims and aging against the hand-worked sheets (tests/Fixtures/claim_cases.json, aging_cases.json). No database. */
class ClaimMathTest extends TestCase
{
    public function test_what_each_invoice_in_a_claim_still_waits_for(): void
    {
        foreach (Fixtures::load('claim_cases')['lines'] as $c) {
            $x = ClaimMath::line($c['claimed'], $c['approved'], $c['paid'], $c['written_off']);

            foreach (['payable', 'rejected_left', 'outstanding'] as $k) {
                $this->assertEqualsWithDelta($c[$k], $x[$k], 0.001, ($c['why'] ?? json_encode($c)).' — '.$k);
            }
        }
    }

    public function test_the_status_of_a_claim(): void
    {
        foreach (Fixtures::load('claim_cases')['status'] as $c) {
            $this->assertSame($c['status'], ClaimMath::status($c['current'], $c['lines']), $c['name']);
        }
    }

    public function test_a_payment_is_shared_over_the_invoices_first_first(): void
    {
        foreach (Fixtures::load('claim_cases')['allocation'] as $c) {
            $r = ClaimMath::allocate($c['payables'], (float) $c['gross']);

            $this->assertEqualsWithDelta($c['left'], $r['left'], 0.001, ($c['why'] ?? json_encode($c)).' — left');
            foreach ($c['allocation'] as $i => $expected) {
                $this->assertEqualsWithDelta($expected, $r['allocation'][$i], 0.001, ($c['why'] ?? json_encode($c))." — line {$i}");
            }
        }
    }

    public function test_the_withholding_tax_of_a_payment_adds_up_exactly_however_many_payments_it_takes(): void
    {
        foreach (Fixtures::load('claim_cases')['withholding'] as $c) {
            $this->assertEqualsWithDelta($c['withheld'], ClaimMath::withholding($c['tax'], $c['share'], $c['cleared_before'], $c['withheld_before'], $c['cleared_now']), 0.001, $c['why'] ?? json_encode($c));
        }

        foreach ([3, 7, 11] as $parts) {                               // paid in several parts, the tax still comes to exactly 8
            $before = $tax = 0.0;
            for ($i = 0; $i < $parts; $i++) {
                $now  = $i === $parts - 1 ? round(912 - $before, 2) : round(912 / $parts, 2);
                $tax += ClaimMath::withholding(8, 912, $before, $tax, $now);
                $before += $now;
            }
            $this->assertEqualsWithDelta(8.0, $tax, 0.0001, "{$parts} payments");
        }
    }

    public function test_an_amount_is_spread_in_proportion_to_the_cent(): void
    {
        foreach (Fixtures::load('claim_cases')['spread'] as $c) {
            $r = ClaimMath::spread($c['weights'], (float) $c['total']);

            $this->assertEqualsWithDelta($c['total'], array_sum($r), 0.0001, 'the shares add up to the total');
            foreach ($c['shares'] as $i => $expected) {
                $this->assertEqualsWithDelta($expected, $r[$i], 0.001, $c['why'] ?? json_encode($c));
            }
        }
    }

    public function test_the_insurers_payment_and_a_write_off_post_as_the_sheet_says(): void
    {
        foreach (Fixtures::load('claim_cases')['payment_entries'] as $c) {
            $entry = ClaimMath::paymentLines($c['gross'], $c['withheld']);

            $this->assertSame(count($c['entry']), count($entry), $c['name']);
            foreach ($c['entry'] as $i => [$account, $debit, $credit]) {
                $this->assertSame($account, $entry[$i]['account'], "{$c['name']} — line {$i}");
                $this->assertEqualsWithDelta($debit, $entry[$i]['debit'], 0.001, "{$c['name']} — {$account} debit");
                $this->assertEqualsWithDelta($credit, $entry[$i]['credit'], 0.001, "{$c['name']} — {$account} credit");
            }
            $this->assertNull(JournalMath::problem($entry), $c['name'].' must balance');
        }

        foreach (Fixtures::load('claim_cases')['writeoff_entry'] as $c) {
            $entry = ClaimMath::writeOffLines($c['amount']);

            foreach ($c['entry'] as $i => [$account, $debit, $credit]) {
                $this->assertSame($account, $entry[$i]['account']);
                $this->assertEqualsWithDelta($debit, $entry[$i]['debit'], 0.001);
                $this->assertEqualsWithDelta($credit, $entry[$i]['credit'], 0.001);
            }
            $this->assertNull(JournalMath::problem($entry));
        }
    }

    public function test_how_late_an_amount_is(): void
    {
        $fx = Fixtures::load('aging_cases');

        foreach ($fx['cases'] as $c) {
            $days = Aging::daysPastDue($c['invoice_date'], $c['terms'], $fx['as_of']);

            $this->assertSame($c['days'], $days, json_encode($c));
            $this->assertSame($c['bucket'], Aging::bucket($days), json_encode($c));
        }

        $this->assertSame(['current', 'd1_30', 'd31_60', 'd61_90', 'over_90'], Aging::BUCKETS);
    }
}

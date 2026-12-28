<?php

namespace Tests\Unit;

use App\Support\JournalMath;
use App\Support\ShiftMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** A cashier's drawer against the hand-worked sheet (tests/Fixtures/shift_cases.json). No database. */
class ShiftMathTest extends TestCase
{
    public function test_the_cash_that_should_be_in_the_drawer(): void
    {
        foreach (Fixtures::load('shift_cases')['expected'] as $case) {
            $this->assertEqualsWithDelta($case['expected'], ShiftMath::expected($case['float'], $case['cash_in'], $case['cash_out']), 0.001, json_encode($case));
        }
    }

    public function test_a_difference_is_worked_out_and_posted_as_the_sheet_says(): void
    {
        foreach (Fixtures::load('shift_cases')['variance'] as $case) {
            $variance = ShiftMath::variance($case['counted'], $case['expected']);
            $this->assertEqualsWithDelta($case['variance'], $variance, 0.001, json_encode($case));

            $entry = ShiftMath::entry($variance);
            $this->assertSame(count($case['entry']), count($entry), json_encode($case));

            foreach ($case['entry'] as $i => [$account, $debit, $credit]) {
                $this->assertSame($account, $entry[$i]['account']);
                $this->assertEqualsWithDelta($debit, $entry[$i]['debit'], 0.001);
                $this->assertEqualsWithDelta($credit, $entry[$i]['credit'], 0.001);
            }
            if ($entry !== []) {
                $this->assertNull(JournalMath::problem($entry));
            }
        }
    }

    public function test_the_drawer_is_counted_by_notes_and_coins(): void
    {
        foreach (Fixtures::load('shift_cases')['counts'] as $case) {
            $this->assertEqualsWithDelta($case['total'], ShiftMath::counted($case['counts']), 0.001, $case['why'] ?? json_encode($case['counts']));
        }
    }

    public function test_the_notes_and_coins_offered_depend_on_the_currency(): void
    {
        foreach (Fixtures::load('shift_cases')['denominations'] as $currency => $list) {
            $this->assertEquals($list, ShiftMath::denominations($currency), $currency);
        }

        $this->assertEquals(ShiftMath::denominations('EGP'), ShiftMath::denominations('egp'), 'lower case is the same');
    }

    public function test_a_shortage_debits_cash_over_short_and_an_overage_credits_it(): void
    {
        $short = ShiftMath::entry(-50);
        $this->assertSame(['5910', 50.0, 0.0], [$short[0]['account'], $short[0]['debit'], $short[0]['credit']]);
        $this->assertSame(['1000', 0.0, 50.0], [$short[1]['account'], $short[1]['debit'], $short[1]['credit']]);

        $over = ShiftMath::entry(20);
        $this->assertSame(['1000', 20.0, 0.0], [$over[0]['account'], $over[0]['debit'], $over[0]['credit']]);
        $this->assertSame(['5910', 0.0, 20.0], [$over[1]['account'], $over[1]['debit'], $over[1]['credit']]);

        $this->assertSame([], ShiftMath::entry(0));
        $this->assertSame([], ShiftMath::entry(0.004), 'less than a cent is no difference');
    }
}

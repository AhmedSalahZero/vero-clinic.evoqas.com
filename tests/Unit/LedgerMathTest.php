<?php

namespace Tests\Unit;

use App\Support\LedgerMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** The auditor's small sums against the hand-worked sheet (tests/Fixtures/ledger_cases.json). No database. */
class LedgerMathTest extends TestCase
{
    public function test_the_running_balance(): void
    {
        foreach (Fixtures::load('ledger_cases')['running'] as $case) {
            $r = LedgerMath::running((float) $case['opening'], $case['rows']);

            $this->assertEqualsWithDelta($case['closing'], $r['closing'], 0.001, $case['why']);
            $this->assertSame(count($case['balances']), count($r['rows']), $case['why']);
            foreach ($case['balances'] as $i => $balance) {
                $this->assertEqualsWithDelta($balance, $r['rows'][$i]['balance'], 0.001, $case['why']);
            }
        }
    }

    public function test_a_balance_goes_on_the_side_it_belongs_to(): void
    {
        foreach (Fixtures::load('ledger_cases')['sides'] as $case) {
            $s = LedgerMath::sides((float) $case['balance']);
            $this->assertEqualsWithDelta($case['debit'], $s['debit'], 0.001);
            $this->assertEqualsWithDelta($case['credit'], $s['credit'], 0.001);
        }
    }

    public function test_the_trial_balance(): void
    {
        foreach (Fixtures::load('ledger_cases')['trial'] as $case) {
            $t = LedgerMath::trial($case['accounts']);

            $this->assertEqualsWithDelta($case['debit'], $t['debit'], 0.001, $case['why']);
            $this->assertEqualsWithDelta($case['credit'], $t['credit'], 0.001, $case['why']);
            $this->assertSame($case['balanced'], $t['balanced'], $case['why']);
            $this->assertEqualsWithDelta($case['difference'], $t['difference'], 0.001, $case['why']);
            $this->assertCount($case['rows'], $t['rows'], $case['why']);
        }
    }

    public function test_a_reversal_must_be_the_exact_opposite(): void
    {
        foreach (Fixtures::load('ledger_cases')['mirrors'] as $case) {
            $this->assertSame($case['mirrors'], LedgerMath::mirrors($case['original'], $case['reversal']), $case['why']);
        }
    }
}

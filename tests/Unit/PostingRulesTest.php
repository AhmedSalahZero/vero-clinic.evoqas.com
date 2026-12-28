<?php

namespace Tests\Unit;

use App\Support\DiscountLimits;
use App\Support\JournalMath;
use App\Support\Numbering;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** When an entry may be posted, how documents are numbered and how big a discount each role may give. No database. */
class PostingRulesTest extends TestCase
{
    public function test_an_entry_may_be_posted_only_when_the_sheet_says_so(): void
    {
        foreach (Fixtures::load('journal_rules')['cases'] as $case) {
            $lines = array_map(fn ($l) => ['debit' => $l[0], 'credit' => $l[1]], $case['lines']);

            $this->assertSame($case['problem'], JournalMath::problem($lines), $case['name']);
        }
    }

    public function test_reversing_swaps_debit_and_credit_and_nets_to_nothing(): void
    {
        $entry    = [['account' => '1100', 'debit' => 1710.0, 'credit' => 0.0], ['account' => '4040', 'debit' => 0.0, 'credit' => 1500.0], ['account' => '2100', 'debit' => 0.0, 'credit' => 210.0]];
        $reversed = JournalMath::reversed($entry);

        $this->assertSame([['account' => '1100', 'debit' => 0.0, 'credit' => 1710.0], ['account' => '4040', 'debit' => 1500.0, 'credit' => 0.0], ['account' => '2100', 'debit' => 210.0, 'credit' => 0.0]], $reversed);
        $this->assertNull(JournalMath::problem($reversed), 'the reversal balances too');

        $net = [];
        foreach (array_merge($entry, $reversed) as $l) {
            $net[$l['account']] = round(($net[$l['account']] ?? 0) + $l['debit'] - $l['credit'], 2);
        }
        $this->assertSame(['1100' => 0.0, '4040' => 0.0, '2100' => 0.0], $net, 'every account is back to nothing');
    }

    public function test_document_numbers_follow_the_agreed_pattern(): void
    {
        $this->assertSame('INV-2026-11-00001', Numbering::format('INV', 2026, 11, 1));
        $this->assertSame('INV-2026-01-00012', Numbering::format('INV', 2026, 1, 12));
        $this->assertSame('INV-2026-11-12345', Numbering::format('INV', 2026, 11, 12345));
        $this->assertSame('INV-2026-11-100000', Numbering::format('INV', 2026, 11, 100000), 'a sixth digit when needed');
        $this->assertSame('RC-2027-03-00007', Numbering::format('RC', 2027, 3, 7));
        $this->assertSame('SH-2026-11-00001', Numbering::format('SH', 2026, 11, 1));
        $this->assertSame(202611, Numbering::ym(2026, 11));
        $this->assertSame(202601, Numbering::ym(2026, 1));
    }

    public function test_a_number_can_be_read_back(): void
    {
        $this->assertSame(['prefix' => 'INV', 'year' => 2026, 'month' => 11, 'seq' => 1], Numbering::parse('INV-2026-11-00001'));
        $this->assertSame(['prefix' => 'JV', 'year' => 2027, 'month' => 1, 'seq' => 345], Numbering::parse('JV-2027-01-00345'));

        foreach (['INV-26-11-00001', 'INV-2026-11-1', 'inv-2026-11-00001', 'INV202611-00001', '', 'INV-2026-11-ABCDE'] as $bad) {
            $this->assertNull(Numbering::parse($bad), "«{$bad}»");
        }
    }

    public function test_the_discount_each_role_may_give_follows_the_sheet(): void
    {
        $fx = Fixtures::load('discount_limits');

        foreach ($fx['cases'] as $case) {
            $this->assertSame($case['default'], DiscountLimits::permits($case['role'], $case['percent'], $fx['defaults']['staff'], $fx['defaults']['manager']), "{$case['role']} {$case['percent']}% (defaults)");
            $this->assertSame($case['custom'], DiscountLimits::permits($case['role'], $case['percent'], $fx['custom']['staff'], $fx['custom']['manager']), "{$case['role']} {$case['percent']}% (custom limits)");
        }
    }

    public function test_the_built_in_limits_are_ten_and_thirty_percent(): void
    {
        $this->assertSame(10.0, DiscountLimits::allowedPercent('receptionist'));
        $this->assertSame(30.0, DiscountLimits::allowedPercent('branch_manager'));
        $this->assertSame(100.0, DiscountLimits::allowedPercent('owner'));
    }
}

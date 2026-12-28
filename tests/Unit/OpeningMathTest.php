<?php

namespace Tests\Unit;

use App\Support\JournalMath;
use App\Support\OpeningMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** The opening balances against the hand-worked sheet (tests/Fixtures/opening_balance_cases.json). No database. */
class OpeningMathTest extends TestCase
{
    private function shape(array $entries): array
    {
        return array_map(fn ($e) => ['branch_id' => $e['branch_id'], 'lines' => array_map(fn ($l) => [$l['account'], (float) $l['debit'], (float) $l['credit']], $e['lines'])], $entries);
    }

    public function test_every_case_gives_the_entries_the_sheet_expects(): void
    {
        foreach (Fixtures::load('opening_balance_cases')['cases'] as $case) {
            $built = OpeningMath::build($case['input']);

            $expected = array_map(fn ($e) => ['branch_id' => $e['branch_id'], 'lines' => array_map(fn ($l) => [$l[0], (float) $l[1], (float) $l[2]], $e['lines'])], $case['entries']);
            $this->assertEquals($expected, $this->shape($built['entries']), $case['why']);
            $this->assertEqualsWithDelta($case['assets'], $built['assets'], 0.001, $case['why']);
            $this->assertEqualsWithDelta($case['equity'], $built['equity'], 0.001, $case['why']);
            $this->assertEqualsWithDelta($case['liabilities'] ?? 0, $built['liabilities'], 0.001, $case['why']);
        }
    }

    public function test_every_entry_balances_and_the_owners_share_is_what_the_clinic_has(): void
    {
        foreach (Fixtures::load('opening_balance_cases')['cases'] as $case) {
            $built = OpeningMath::build($case['input']);

            foreach ($built['entries'] as $entry) {
                $this->assertNull(JournalMath::problem($entry['lines']), $case['why']);
            }
            $this->assertEqualsWithDelta($built['assets'] - $built['liabilities'], $built['equity'], 0.001, $case['why']);
        }
    }

    public function test_writing_off_more_than_the_cost_is_refused(): void
    {
        foreach (Fixtures::load('opening_balance_cases')['too_much_written_off'] as $case) {
            $this->expectException(\InvalidArgumentException::class);
            OpeningMath::build($case['input']);
        }
    }
}

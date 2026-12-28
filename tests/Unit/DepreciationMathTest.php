<?php

namespace Tests\Unit;

use App\Support\DepreciationMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** Depreciation and the entries around an asset, against the hand-worked sheet tests/Fixtures/depreciation_cases.json. No database. */
class DepreciationMathTest extends TestCase
{
    private function rows(array $lines): array
    {
        return array_map(fn ($l) => [$l['account'], $l['debit'], $l['credit']], $lines);
    }

    public function test_every_schedule_on_the_sheet_comes_out_as_worked_by_hand(): void
    {
        foreach (Fixtures::load('depreciation_cases')['schedules'] as $s) {
            $depreciable = DepreciationMath::depreciable($s['cost'], $s['salvage'], $s['opening']);

            foreach ($s['checks'] as [$month, $expected]) {
                $got = DepreciationMath::cumulative($depreciable, $s['life'], DepreciationMath::monthIndex($s['start'], $month));
                $this->assertEqualsWithDelta($expected, $got, 0.001, "{$s['name']} — up to {$month}");
            }
        }
    }

    public function test_what_is_due_catches_up_every_month_not_yet_charged(): void
    {
        foreach (Fixtures::load('depreciation_cases')['due'] as $c) {
            $this->assertEqualsWithDelta($c['due'], DepreciationMath::due($c['depreciable'], $c['life'], $c['start'], $c['month'], $c['posted']), 0.001, $c['name']);
        }
    }

    public function test_the_months_of_the_schedule_are_counted_from_the_start(): void
    {
        $this->assertSame(0, DepreciationMath::monthIndex('2026-04', '2026-03'));
        $this->assertSame(1, DepreciationMath::monthIndex('2026-04', '2026-04'));
        $this->assertSame(10, DepreciationMath::monthIndex('2026-04', '2027-01'));
        $this->assertSame(25, DepreciationMath::monthIndex('2026-01', '2028-01'));
    }

    public function test_the_previous_month(): void
    {
        foreach (Fixtures::load('depreciation_cases')['previous_month'] as [$month, $expected]) {
            $this->assertSame($expected, DepreciationMath::previousMonth($month));
        }
    }

    public function test_the_sum_of_the_months_is_always_exactly_the_amount(): void
    {
        foreach ([[1000, 7], [1000, 6], [9999.99, 11], [100, 3], [12345.67, 36], [0.05, 10]] as [$depreciable, $life]) {
            $sum = 0.0;
            for ($n = 1; $n <= $life; $n++) {
                $sum = round($sum + (DepreciationMath::cumulative($depreciable, $life, $n) - DepreciationMath::cumulative($depreciable, $life, $n - 1)), 2);
            }
            $this->assertEqualsWithDelta($depreciable, $sum, 0.001, "{$depreciable} over {$life}");
        }
    }

    public function test_book_value(): void
    {
        foreach (Fixtures::load('depreciation_cases')['book_value'] as $c) {
            $this->assertEqualsWithDelta($c['book'], DepreciationMath::bookValue($c['cost'], $c['opening'], $c['posted']), 0.001);
        }
    }

    public function test_the_entries_follow_the_sheet_and_always_balance(): void
    {
        $sheet = Fixtures::load('depreciation_cases');

        foreach ($sheet['purchase'] as $c) {
            $this->assertEquals($c['lines'], $this->rows(DepreciationMath::purchaseLines($c['category'], $c['cost'], $c['paid_from'])), $c['name']);
        }
        foreach ($sheet['run'] as $c) {
            $this->assertEquals($c['lines'], $this->rows(DepreciationMath::runLines($c['total'])));
        }
        foreach ($sheet['disposal'] as $c) {
            $lines = DepreciationMath::disposalLines($c['category'], $c['cost'], $c['before'], $c['catch_up'], $c['proceeds'], $c['to']);
            $this->assertEquals($c['lines'], $this->rows($lines), $c['name']);
            $this->assertEqualsWithDelta(array_sum(array_column($lines, 'debit')), array_sum(array_column($lines, 'credit')), 0.001, $c['name'].' — debits equal credits');
        }
    }
}

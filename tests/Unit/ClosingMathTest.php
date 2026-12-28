<?php

namespace Tests\Unit;

use App\Support\ClosingMath;
use PHPUnit\Framework\TestCase;

/** The closing rules against the hand-worked sheet in tests/Fixtures/closing_entries_cases.json. */
class ClosingMathTest extends TestCase
{
    private function sheet(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/closing_entries_cases.json'), true);
    }

    public function test_months_are_closed_open_or_not_yet(): void
    {
        foreach ($this->sheet()['month_states'] as $c) {
            $this->assertSame($c['states'], ClosingMath::monthStates($c['year'], $c['closed'], $c['today']), $c['why']);
            foreach ($c['can_close'] as $month => $can) {
                $this->assertSame($can, ClosingMath::hasEnded($month, $c['today']), "{$month}: {$c['why']}");
            }
        }
    }

    public function test_an_earlier_month_cannot_be_reopened_while_a_later_one_is_closed(): void
    {
        foreach ($this->sheet()['reopen_order'] as $c) {
            $this->assertSame($c['blocked_by'], ClosingMath::reopenBlockedBy($c['month'], $c['closed']), $c['why']);
        }
    }

    public function test_the_year_end_entry_matches_the_sheet_and_always_balances(): void
    {
        foreach ($this->sheet()['year_entry'] as $c) {
            $r = ClosingMath::yearEntry($c['rows']);
            $this->assertEqualsWithDelta($c['profit'], $r['profit'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['total'], $r['total'], 0.001, $c['why']);
            $this->assertCount(count($c['lines']), $r['lines'], $c['why']);
            foreach ($c['lines'] as $i => $l) {
                $this->assertSame($l[0], $r['lines'][$i]['account'], $c['why']);
                $this->assertEqualsWithDelta($l[1], $r['lines'][$i]['debit'], 0.001, $c['why']);
                $this->assertEqualsWithDelta($l[2], $r['lines'][$i]['credit'], 0.001, $c['why']);
            }
            $this->assertEqualsWithDelta(array_sum(array_column($r['lines'], 'debit')), array_sum(array_column($r['lines'], 'credit')), 0.001, 'balanced: '.$c['why']);
        }
    }
}

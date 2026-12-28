<?php

namespace Tests\Unit;

use App\Support\LeaveMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** Working days for leave, against the hand-worked sheet tests/Fixtures/leave_cases.json. No database. */
class LeaveMathTest extends TestCase
{
    public function test_working_days_follow_the_sheet(): void
    {
        foreach (Fixtures::load('leave_cases')['working_days'] as $c) {
            $this->assertSame($c['days'], LeaveMath::workingDays($c['from'], $c['to'], $c['off'], $c['holidays']), $c['name']);
        }
    }

    public function test_a_leave_across_new_year_is_split_between_the_two_years(): void
    {
        foreach (Fixtures::load('leave_cases')['by_year'] as $c) {
            $this->assertSame($c['days'], LeaveMath::daysInYear($c['from'], $c['to'], $c['year'], $c['off'], $c['holidays']), $c['name']);
        }
    }

    public function test_two_leaves_that_share_a_day_overlap(): void
    {
        foreach (Fixtures::load('leave_cases')['overlaps'] as $c) {
            $this->assertSame($c['overlap'], LeaveMath::overlaps($c['a'][0], $c['a'][1], $c['b'][0], $c['b'][1]), $c['why']);
            $this->assertSame($c['overlap'], LeaveMath::overlaps($c['b'][0], $c['b'][1], $c['a'][0], $c['a'][1]), $c['why'].' (the other way round)');
        }
    }

    public function test_what_is_left_of_the_yearly_allowance_is_never_below_nothing(): void
    {
        foreach (Fixtures::load('leave_cases')['remaining'] as $c) {
            $this->assertSame($c['left'], LeaveMath::remaining($c['entitlement'], $c['used']));
        }
    }
}

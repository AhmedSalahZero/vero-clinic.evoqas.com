<?php

namespace Tests\Unit;

use App\Support\AttendanceMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** What each day of a month is for one person, against the hand-worked sheet tests/Fixtures/attendance_cases.json. No database. */
class AttendanceMathTest extends TestCase
{
    public function test_every_case_on_the_sheet_comes_out_as_worked_by_hand(): void
    {
        $sheet = Fixtures::load('attendance_cases');
        $s     = $sheet['setup'];

        foreach ($sheet['cases'] as $case) {
            $got = AttendanceMath::month($s['month'], $case['employee'], $s['off'], $s['holidays'], $case['leaves'], $case['marks'], $s['today']);

            foreach ($case['days'] as $date => $status) {
                $this->assertSame($status, $got['days'][$date]['status'], $case['name'].' — '.$date);
            }
            foreach ($case['totals'] as $key => $expected) {
                $this->assertEqualsWithDelta($expected, $got['totals'][$key], 0.0001, $case['name'].' — total '.$key);
            }
            $this->assertCount(30, $got['days'], 'November has 30 days');
        }
    }

    public function test_the_days_of_a_month_add_up_to_the_month(): void
    {
        $got = AttendanceMath::month('2026-02', ['join' => '2026-01-01', 'end' => null], [5], [], [], [], '2026-02-10');

        $this->assertCount(28, $got['days']);
        $this->assertSame(28, $got['totals']['present'] + $got['totals']['off'] + $got['totals']['future']);
    }
}

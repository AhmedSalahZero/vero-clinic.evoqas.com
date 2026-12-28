<?php

namespace Tests\Unit;

use App\Support\ResultFlags;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** The lab marks (low / high / normal) against the hand-written sheet tests/Fixtures/lab_flag_cases.json. No database. */
class ResultFlagsTest extends TestCase
{
    public function test_numbers_are_read_the_way_a_person_writes_them(): void
    {
        foreach (Fixtures::load('lab_flag_cases')['numbers'] as [$typed, $expected]) {
            $got = ResultFlags::number($typed);

            if ($expected === null) {
                $this->assertNull($got, json_encode($typed));
            } else {
                $this->assertEqualsWithDelta($expected, $got, 0.0000001, json_encode($typed));
            }
        }
    }

    public function test_each_value_gets_the_mark_the_sheet_says(): void
    {
        foreach (Fixtures::load('lab_flag_cases')['flags'] as $case) {
            $low  = $case['low'] === null ? null : (float) $case['low'];
            $high = $case['high'] === null ? null : (float) $case['high'];

            $this->assertSame($case['flag'], ResultFlags::flag($case['value'], $low, $high), "{$case['value']} in {$case['low']}–{$case['high']}: {$case['why']}");
        }
    }

    public function test_the_range_is_written_the_way_people_read_it(): void
    {
        foreach (Fixtures::load('lab_flag_cases')['ranges'] as [$low, $high, $text]) {
            $this->assertSame($text, ResultFlags::range($low === null ? null : (float) $low, $high === null ? null : (float) $high));
        }
    }
}

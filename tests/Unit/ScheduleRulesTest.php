<?php

namespace Tests\Unit;

use App\Support\Schedule;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * A doctor's working week against hand-worked answers (tests/Fixtures/schedule_cases.json). No database.
 * Run:  php artisan test --filter=ScheduleRulesTest
 */
class ScheduleRulesTest extends TestCase
{
    private function day(array $fields, int $weekday = 0): array
    {
        return ['day' => $weekday] + $fields;
    }

    /** A normal week with one day replaced. */
    private function weekWith(array $day, int $index = 0): array
    {
        $week = Schedule::defaults();
        $week[$index] = ['day' => $index] + $day;

        return $week;
    }

    public function test_slots_follow_the_hand_worked_cases(): void
    {
        foreach (Fixtures::load('schedule_cases')['slots'] as $case) {
            $slots = Schedule::slots($this->day($case['day']), $case['slot']);

            $this->assertCount($case['count'], $slots, $case['name'].': how many');

            if ($case['count'] > 0) {
                $this->assertSame($case['first'], $slots[0], $case['name'].': first');
                $this->assertSame($case['last'], end($slots), $case['name'].': last');
            }
            foreach ($case['absent'] ?? [] as $time) {
                $this->assertNotContains($time, $slots, $case['name'].": {$time} must not be offered");
            }
            foreach ($case['present'] ?? [] as $time) {
                $this->assertContains($time, $slots, $case['name'].": {$time} must be offered");
            }
        }
    }

    public function test_the_working_stretches_have_the_break_taken_out(): void
    {
        foreach (Fixtures::load('schedule_cases')['windows'] as $case) {
            $this->assertSame($case['windows'], Schedule::windows($this->day($case['day'])));
        }
    }

    public function test_every_mistake_in_a_week_is_named_and_a_good_week_has_none(): void
    {
        foreach (Fixtures::load('schedule_cases')['problems'] as $case) {
            $found = Schedule::problems($this->weekWith($case['day']));

            if ($case['reason'] === null) {
                $this->assertSame([], $found, $case['name']);
            } else {
                $this->assertSame([0 => $case['reason']], $found, $case['name']);
            }
        }
    }

    public function test_the_default_week_is_saturday_to_thursday_nine_to_five(): void
    {
        $fx = Fixtures::load('schedule_cases')['default_week'];
        $week = Schedule::defaults();

        $this->assertCount(7, $week);
        $this->assertSame([], Schedule::problems($week));

        foreach ($week as $day) {
            $works = in_array($day['day'], $fx['working_days'], true);
            $this->assertSame($works, $day['on'], 'weekday '.$day['day']);
        }
        $this->assertFalse($week[$fx['day_off']]['on'], 'Friday is off');
        $this->assertSame($fx['from'], $week[6]['from']);
        $this->assertSame($fx['to'], $week[6]['to']);

        $perWeek = array_sum(array_map(fn ($d) => count(Schedule::slots($d, 20)), $week));
        $this->assertSame($fx['slots_per_week_at_20_minutes'], $perWeek);
    }

    public function test_whatever_is_submitted_becomes_exactly_seven_well_formed_days(): void
    {
        $week = Schedule::normalize([
            ['day' => 6, 'on' => true, 'from' => '9:5', 'to' => '17:00:00', 'break_from' => '', 'break_to' => null],
            ['day' => 3, 'on' => 1, 'from' => '25:00', 'to' => 'soon'],
            ['day' => 9, 'on' => true],
            'garbage',
        ]);

        $this->assertCount(7, $week);
        $this->assertSame(range(0, 6), array_column($week, 'day'));

        $this->assertTrue($week[6]['on']);
        $this->assertSame('09:05', $week[6]['from'], '"9:5" is read as 09:05');
        $this->assertSame('17:00', $week[6]['to'], 'seconds are dropped');
        $this->assertNull($week[6]['break_from'], 'an empty break is no break');

        $this->assertTrue($week[3]['on']);
        $this->assertSame('09:00', $week[3]['from'], 'an impossible time falls back to the default');
        $this->assertSame('17:00', $week[3]['to']);

        $this->assertFalse($week[0]['on'], 'a day that was not sent is off');
        $this->assertFalse($week[1]['on']);
    }

    public function test_normalizing_nothing_gives_a_week_with_every_day_off(): void
    {
        foreach ([null, []] as $nothing) {
            $week = Schedule::normalize($nothing);

            $this->assertCount(7, $week);
            $this->assertSame([false], array_values(array_unique(array_column($week, 'on'))));
        }
    }

    public function test_time_helpers_round_trip(): void
    {
        $this->assertSame(570, Schedule::minutes('09:30'));
        $this->assertSame(0, Schedule::minutes('00:00'));
        $this->assertSame(1439, Schedule::minutes('23:59'));
        $this->assertSame('09:30', Schedule::clock(570));
        $this->assertSame('00:05', Schedule::clock(5));

        foreach (['00:00', '06:45', '13:20', '23:59'] as $t) {
            $this->assertSame($t, Schedule::clock(Schedule::minutes($t)));
        }
    }

    public function test_the_slot_lengths_offered_and_a_silly_length_gives_no_slots(): void
    {
        $this->assertSame([10, 15, 20, 30, 45, 60], Schedule::SLOT_CHOICES);
        $this->assertSame([], Schedule::slots(Schedule::defaults()[6], 0));
        $this->assertSame([], Schedule::slots(Schedule::defaults()[6], 3));
    }
}

<?php

namespace Tests\Unit;

use App\Support\Booking;
use App\Support\Schedule;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * The arithmetic of booking against hand-worked answers (tests/Fixtures/booking_cases.json). No database.
 * Run:  php artisan test --filter=BookingRulesTest
 */
class BookingRulesTest extends TestCase
{
    private function m(array $pair): array
    {
        return [Schedule::minutes($pair[0]), Schedule::minutes($pair[1])];
    }

    public function test_overlap_follows_the_hand_worked_cases_and_touching_is_not_overlap(): void
    {
        foreach (Fixtures::load('booking_cases')['overlaps'] as $case) {
            [$a1, $a2] = $this->m($case['a']);
            [$b1, $b2] = $this->m($case['b']);

            $this->assertSame($case['overlap'], Booking::overlaps($a1, $a2, $b1, $b2), $case['why']);
            $this->assertSame($case['overlap'], Booking::overlaps($b1, $b2, $a1, $a2), $case['why'].' (the other way round)');
        }
    }

    public function test_a_visit_fits_only_inside_one_working_stretch(): void
    {
        foreach (Fixtures::load('booking_cases')['fits'] as $case) {
            [$from, $to] = $this->m($case['visit']);

            $this->assertSame($case['fits'], Booking::fits($case['windows'], $from, $to), $case['why']);
        }
    }

    public function test_the_free_start_times_follow_the_hand_worked_cases(): void
    {
        foreach (Fixtures::load('booking_cases')['free'] as $case) {
            $busy      = array_map(fn ($p) => $this->m($p), $case['busy']);
            $notBefore = isset($case['not_before']) ? Schedule::minutes($case['not_before']) : 0;

            $this->assertSame($case['free'], Booking::freeStarts($case['windows'], $case['grid'], $case['duration'], $busy, $notBefore), $case['name']);
        }
    }

    public function test_a_silly_grid_or_length_offers_nothing(): void
    {
        $windows = [['09:00', '17:00']];

        $this->assertSame([], Booking::freeStarts($windows, 0, 20, []));
        $this->assertSame([], Booking::freeStarts($windows, 3, 20, []));
        $this->assertSame([], Booking::freeStarts($windows, 20, 0, []));
    }

    public function test_a_default_day_with_a_lunch_break_offers_the_slots_of_the_schedule(): void
    {
        $day = ['day' => 6, 'on' => true, 'from' => '09:00', 'to' => '17:00', 'break_from' => '13:00', 'break_to' => '14:00'];

        $this->assertCount(21, Booking::freeStarts(Schedule::windows($day), 20, 20, []));   // the same 21 as the schedule sheet
    }
}

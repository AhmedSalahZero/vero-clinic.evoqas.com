<?php

namespace Tests\Unit;

use App\Support\DashboardMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** The small calculations behind the dashboards, against the hand-worked sheet tests/Fixtures/dashboard_cases.json. No database. */
class DashboardMathTest extends TestCase
{
    public function test_a_change_is_a_percentage_of_the_earlier_figure_and_never_invented(): void
    {
        foreach (Fixtures::load('dashboard_cases')['delta'] as $c) {
            $this->assertSame($c['out'], DashboardMath::delta($c['now'], $c['before']), "{$c['now']} against {$c['before']}");
        }
    }

    public function test_a_rate_is_a_part_of_a_whole(): void
    {
        foreach (Fixtures::load('dashboard_cases')['rate'] as $c) {
            $this->assertSame($c['out'], DashboardMath::rate($c['part'], $c['whole']), "{$c['part']} of {$c['whole']}");
        }
    }

    public function test_shares_are_percentages_of_the_total(): void
    {
        foreach (Fixtures::load('dashboard_cases')['share'] as $c) {
            $this->assertSame($c['out'], array_values(DashboardMath::share($c['values'])));
        }
    }

    public function test_the_stretch_shown_and_the_stretch_it_is_compared_with(): void
    {
        foreach (Fixtures::load('dashboard_cases')['ranges'] as $c) {
            $this->assertSame($c['out'], DashboardMath::ranges($c['period'], $c['today']), "{$c['period']} on {$c['today']}");
        }
    }

    public function test_the_last_months_oldest_first(): void
    {
        foreach (Fixtures::load('dashboard_cases')['months'] as $c) {
            $this->assertSame($c['out'], DashboardMath::months($c['count'], $c['end']));
        }
    }

    public function test_utilization_is_capped_and_needs_available_time(): void
    {
        foreach (Fixtures::load('dashboard_cases')['utilization'] as $c) {
            $this->assertSame($c['out'], DashboardMath::utilization($c['booked'], $c['available']));
        }
    }

    public function test_waiting_minutes_are_whole_and_never_negative(): void
    {
        foreach (Fixtures::load('dashboard_cases')['wait'] as $c) {
            $this->assertSame($c['out'], DashboardMath::waitMinutes($c['arrived'], $c['now']));
        }
    }

    public function test_working_stretches_add_up_in_minutes(): void
    {
        foreach (Fixtures::load('dashboard_cases')['stretches'] as $c) {
            $this->assertSame($c['out'], DashboardMath::stretchMinutes($c['windows']));
        }
    }

    public function test_the_biggest_rows_come_first(): void
    {
        foreach (Fixtures::load('dashboard_cases')['top'] as $c) {
            $this->assertSame($c['out'], array_column(DashboardMath::top($c['rows'], $c['take'], 'v'), 'n'));
        }
    }
}

<?php

namespace Tests\Unit;

use App\Support\AnalysisMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** The small calculations behind the analysis reports, against the hand-worked sheet tests/Fixtures/analysis_cases.json. No database. */
class AnalysisMathTest extends TestCase
{
    public function test_the_previous_period_is_the_stretch_of_the_same_length_right_before(): void
    {
        foreach (Fixtures::load('analysis_cases')['previous'] as $c) {
            $this->assertSame($c['out'], AnalysisMath::previousRange($c['from'], $c['to']), "{$c['from']} to {$c['to']}");
        }
    }

    public function test_days_and_months_of_a_stretch(): void
    {
        $sheet = Fixtures::load('analysis_cases');

        foreach ($sheet['days'] as [$from, $to, $n]) {
            $this->assertSame($n, AnalysisMath::days($from, $to));
        }
        foreach ($sheet['months'] as $c) {
            $this->assertSame($c['out'], AnalysisMath::monthsIn($c['from'], $c['to']));
        }
    }

    public function test_age_is_in_whole_years_and_falls_in_one_group(): void
    {
        foreach (Fixtures::load('analysis_cases')['age'] as $c) {
            $this->assertSame($c['years'], AnalysisMath::age($c['birth'], $c['today']), "born {$c['birth']}");
            $this->assertSame($c['group'], AnalysisMath::ageGroup($c['birth'], $c['today']), "born {$c['birth']}");
        }
    }

    public function test_the_peak_hours_map_counts_arrivals_by_weekday_and_hour(): void
    {
        $sheet = Fixtures::load('analysis_cases')['heat'];
        $grid  = AnalysisMath::heat($sheet['times']);

        $this->assertCount(7, $grid);
        $this->assertCount(24, $grid[0]);
        foreach ($sheet['cells'] as [$day, $hour, $count]) {
            $this->assertSame($count, $grid[$day][$hour], "weekday {$day} hour {$hour}");
        }
        $this->assertSame($sheet['total'], array_sum(array_map('array_sum', $grid)));
    }

    public function test_average_minutes_leave_out_what_is_missing_or_backwards(): void
    {
        foreach (Fixtures::load('analysis_cases')['minutes'] as $c) {
            $this->assertSame($c['out'], AnalysisMath::averageMinutes($c['pairs']));
        }
    }

    public function test_retention_is_the_share_who_came_back_in_time(): void
    {
        foreach (Fixtures::load('analysis_cases')['retention'] as $c) {
            $this->assertSame($c['out'], AnalysisMath::retention($c['patients'], $c['days']));
        }
    }

    public function test_a_percentage_needs_a_whole(): void
    {
        foreach (Fixtures::load('analysis_cases')['percent'] as [$part, $whole, $out]) {
            $this->assertSame($out, AnalysisMath::percent($part, $whole));
        }
    }
}

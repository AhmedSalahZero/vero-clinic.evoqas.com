<?php

namespace Tests\Unit;

use App\Models\ContractService;
use App\Models\InsurerContract;
use App\Models\Service;
use App\Support\Coverage;
use Illuminate\Support\Carbon;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * Who pays what under a contract, against the hand-worked sheet (tests/Fixtures/coverage_cases.json) that the
 * finance expert confirms. No database.
 */
class CoverageRulesTest extends TestCase
{
    public function test_the_invoice_is_split_as_agreed(): void
    {
        foreach (Fixtures::load('coverage_cases')['splits'] as $case) {
            $split = Coverage::split((float) $case['covered'], (float) $case['uncovered'], (float) $case['copay']);
            $why   = "{$case['covered']} covered, {$case['uncovered']} not, co-pay {$case['copay']}% — ".($case['why'] ?? '');

            $this->assertEqualsWithDelta($case['patient'], $split['patient'], 0.001, 'patient: '.$why);
            $this->assertEqualsWithDelta($case['insurer'], $split['insurer'], 0.001, 'insurer: '.$why);
            $this->assertEqualsWithDelta($case['covered'] + $case['uncovered'], $split['patient'] + $split['insurer'], 0.001, 'the two shares add up to the invoice: '.$why);
        }
    }

    public function test_the_patient_never_pays_more_than_the_covered_amount_plus_what_is_not_covered(): void
    {
        $split = Coverage::split(10.0, 0.0, 100.0);
        $this->assertEquals(10, $split['patient']);
        $this->assertEquals(0, $split['insurer']);
    }

    public function test_the_whole_unit_rounding_rounds_halves_up(): void
    {
        foreach ([[22.5, 23], [22.49, 22], [0.5, 1], [0.49, 0], [0, 0], [227.99, 228], [1.5, 2], [2.5, 3]] as [$in, $out]) {
            $this->assertEquals($out, Coverage::roundWhole($in), (string) $in);
        }
    }

    public function test_the_terms_of_a_service_follow_the_sheet(): void
    {
        foreach (Fixtures::load('coverage_cases')['terms'] as $case) {
            $this->assertEquals($case['expect'], Coverage::terms((float) $case['standard'], $case['line'], $case['unlisted_covered']), $case['why'] ?? '');
        }
    }

    public function test_the_same_terms_are_given_by_a_contract_object(): void
    {
        $service  = new Service(['price' => 3200]);
        $contract = new InsurerContract(['unlisted_covered' => true]);
        $line     = new ContractService(['price' => 2900, 'covered' => true, 'needs_approval' => true]);

        $this->assertSame(['price' => 2900.0, 'covered' => true, 'needs_approval' => true, 'listed' => true], $contract->termsFor($service, $line));
    }

    public function test_two_contracts_overlap_exactly_when_the_sheet_says(): void
    {
        foreach (Fixtures::load('coverage_cases')['overlaps'] as $case) {
            $this->assertSame($case['overlap'], Coverage::periodsOverlap($case['a'][0], $case['a'][1], $case['b'][0], $case['b'][1]), $case['why'] ?? '');
            $this->assertSame($case['overlap'], Coverage::periodsOverlap($case['b'][0], $case['b'][1], $case['a'][0], $case['a'][1]), 'the other way round: '.($case['why'] ?? ''));
        }
    }

    public function test_where_a_contract_stands_today(): void
    {
        $today = Carbon::parse('2026-11-01');
        $make  = fn (array $a) => new InsurerContract($a + ['is_active' => true]);

        $this->assertSame('active', $make(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])->state($today));
        $this->assertSame('active', $make(['starts_on' => '2026-01-01', 'ends_on' => null])->state($today));
        $this->assertSame('active', $make(['starts_on' => '2026-11-01', 'ends_on' => '2026-11-01'])->state($today), 'starts and ends today');
        $this->assertSame('upcoming', $make(['starts_on' => '2026-11-02', 'ends_on' => null])->state($today));
        $this->assertSame('expired', $make(['starts_on' => '2025-01-01', 'ends_on' => '2026-10-31'])->state($today));
        $this->assertSame('switched_off', $make(['starts_on' => '2026-01-01', 'ends_on' => null, 'is_active' => false])->state($today));
    }

    public function test_another_standard_price_is_used_when_it_is_given_and_the_price_of_the_contract_still_wins(): void
    {
        $service  = new Service(['price' => 140]);
        $contract = new InsurerContract(['unlisted_covered' => true]);
        $listed   = fn (?float $price) => new ContractService(['price' => $price, 'covered' => true, 'needs_approval' => false]);

        $this->assertEquals(405, $contract->termsFor($service, $listed(405), 120)['price']);
        $this->assertEquals(120, $contract->termsFor($service, $listed(null), 120)['price']);
        $this->assertEquals(140, $contract->termsFor($service, $listed(null))['price']);
    }
}

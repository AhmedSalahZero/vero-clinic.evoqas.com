<?php

namespace Tests\Unit;

use App\Models\VisitVital;
use App\Support\Vitals;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * BMI and the "needs a look" marks against the hand-written sheet (tests/Fixtures/vitals_ranges.json).
 * The limits are a first draft that the clinic's doctors must confirm. No database.
 */
class VitalsRulesTest extends TestCase
{
    public function test_bmi_follows_the_hand_worked_cases(): void
    {
        foreach (Fixtures::load('vitals_ranges')['bmi'] as $case) {
            $bmi = Vitals::bmi($case['weight'] === null ? null : (float) $case['weight'], $case['height']);

            if ($case['bmi'] === null) {
                $this->assertNull($bmi, json_encode($case));
            } else {
                $this->assertEqualsWithDelta($case['bmi'], $bmi, 0.001, json_encode($case));
            }
        }
    }

    public function test_the_marks_follow_the_hand_written_ranges(): void
    {
        foreach (Fixtures::load('vitals_ranges')['flags'] as $case) {
            $this->assertSame(
                $case['flag'],
                Vitals::flag($case['kind'], $case['value'], $case['age']),
                "{$case['kind']} ".json_encode($case['value'])." at age ".json_encode($case['age']).' — '.($case['why'] ?? '')
            );
        }
    }

    public function test_children_get_no_marks_at_all(): void
    {
        foreach (['pulse' => 200, 'spo2' => 80, 'temperature' => 41.0, 'bmi' => 40.0] as $kind => $value) {
            $this->assertNull(Vitals::flag($kind, $value, Vitals::ADULT_FROM - 1), $kind);
            $this->assertNotNull(Vitals::flag($kind, $value, Vitals::ADULT_FROM), $kind.' at 14');
        }
    }

    public function test_a_saved_set_of_vitals_works_out_its_own_bmi(): void
    {
        $this->assertSame(27.4, (new VisitVital(['weight' => 82, 'height' => 173]))->bmi());
        $this->assertNull((new VisitVital(['weight' => 82]))->bmi());
    }
}

<?php

namespace Tests\Unit;

use App\Models\Diagnosis;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** How the doctors' own diagnosis list tells one diagnosis from another. No database. */
class DiagnosisNamesTest extends TestCase
{
    public function test_spelling_differences_in_case_and_spaces_are_one_diagnosis(): void
    {
        foreach (Fixtures::load('diagnosis_names')['keys'] as [$typed, $key]) {
            $this->assertSame($key, Diagnosis::keyFor($typed), "«{$typed}»");
        }

        $this->assertSame(Diagnosis::keyFor('Essential Hypertension'), Diagnosis::keyFor("  essential\n  HYPERTENSION "));
    }

    public function test_the_stored_name_is_as_the_doctor_wrote_it_with_single_spaces(): void
    {
        foreach (Fixtures::load('diagnosis_names')['clean'] as [$typed, $clean]) {
            $this->assertSame($clean, Diagnosis::clean($typed), "«{$typed}»");
        }
    }

    public function test_two_different_diagnoses_stay_two(): void
    {
        $this->assertNotSame(Diagnosis::keyFor('Hypertension'), Diagnosis::keyFor('Hypotension'));
        $this->assertNotSame(Diagnosis::keyFor('Type 1 diabetes'), Diagnosis::keyFor('Type 2 diabetes'));
    }
}

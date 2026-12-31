<?php

namespace Tests\Unit;

use App\Support\AllergyCheck;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * The allergy alert against hand-written cases (tests/Fixtures/allergy_cases.json). The list of drug
 * families (config/allergy.php) is a short first draft for the clinic's doctors to review. No database.
 */
class AllergyCheckTest extends TestCase
{
    public function test_the_alert_raises_exactly_when_the_sheet_says_it_must(): void
    {
        foreach (Fixtures::load('allergy_cases')['cases'] as $case) {
            $found = AllergyCheck::clashes($case['allergies'], $case['drug']);

            $this->assertSame(
                $case['clash'],
                $found !== [],
                'allergic to «'.($case['allergies'] ?? 'null').'» / drug «'.$case['drug'].'» — '.($case['why'] ?? '').' → '.json_encode($found, JSON_UNESCAPED_UNICODE)
            );
        }
    }

    public function test_a_family_clash_says_which_family_and_a_word_clash_says_which_word(): void
    {
        $family = AllergyCheck::clashes('Penicillin', 'Amoxicillin 500 mg');
        $this->assertSame([['type' => 'family', 'word' => 'penicillin']], $family);

        $word = AllergyCheck::clashes('Brufen', 'Brufen 400');
        $this->assertSame([['type' => 'word', 'word' => 'brufen']], $word);
    }

    public function test_the_families_come_from_the_settings_and_can_be_replaced(): void
    {
        $this->assertArrayHasKey('penicillin', config('allergy.families'));
        $this->assertContains('amoxicillin', config('allergy.families.penicillin'));

        $mine = ['sulfa' => ['sulfamethoxazole', 'bactrim']];
        $this->assertNotSame([], AllergyCheck::clashes('Sulfa', 'Bactrim DS', $mine));
        $this->assertSame([], AllergyCheck::clashes('Sulfa', 'Bactrim DS', []), 'with no families only the same word counts');
    }

    /** The alert names the family in the language of the page, so a family added to the settings needs its two words. */
    public function test_every_family_has_its_name_in_both_languages(): void
    {
        foreach (array_keys(config('allergy.families')) as $family) {
            foreach (['en', 'ar'] as $lang) {
                $this->assertTrue(\Illuminate\Support\Facades\Lang::hasForLocale("ui.vs_family_{$family}", $lang), "vs_family_{$family} in {$lang}");
            }
        }
    }
}

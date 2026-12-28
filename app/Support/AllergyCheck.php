<?php

namespace App\Support;

/**
 * Does a prescribed drug clash with what the patient is recorded as allergic to? No database.
 *
 * Two ways to clash:
 *  - the same word: the allergy text contains a word (4+ letters) that is part of the drug name, or the other way round;
 *  - the same family: the allergy names a family in config/allergy.php and the drug belongs to it.
 */
final class AllergyCheck
{
    /**
     * Words that describe an allergy or a form of medicine, not a substance: "Penicillin tablets" must not
     * warn about every other drug that comes as tablets.
     */
    private const IGNORED = [
        'allergic', 'allergy', 'allergies', 'known', 'none', 'severe', 'mild', 'drug', 'drugs', 'reaction', 'reactions', 'history', 'patient',
        'tablet', 'tablets', 'capsule', 'capsules', 'injection', 'injections', 'syrup', 'cream', 'ointment', 'drops', 'sachet', 'suppository',
        'حساسية', 'أقراص', 'اقراص', 'حقن', 'حقنة', 'شراب', 'كريم', 'مرهم', 'قطرة', 'كبسولات', 'حبوب',
    ];

    /** @return array<int, array{type:string, word:string}> what matched; empty when the drug is fine */
    public static function clashes(?string $allergies, string $drug, ?array $families = null): array
    {
        $allergies = self::lower((string) $allergies);
        $drug      = self::lower($drug);

        if (trim($allergies) === '' || trim($drug) === '') {
            return [];
        }

        $found = [];

        foreach (self::words($allergies) as $word) {
            if (str_contains($drug, $word)) {
                $found[] = ['type' => 'word', 'word' => $word];
            }
        }

        // The whole drug name written inside the allergy ("allergic to Brufen").
        $name = trim(preg_replace('/\s+/u', ' ', $drug));
        if (mb_strlen($name) >= 4 && str_contains($allergies, $name) && ! in_array($name, array_column($found, 'word'), true)) {
            $found[] = ['type' => 'word', 'word' => $name];
        }

        foreach ($families ?? config('allergy.families', []) as $family => $members) {
            $named = str_contains($allergies, self::lower($family)) || array_filter($members, fn ($m) => str_contains($allergies, self::lower($m)));
            $inFamily = array_filter($members, fn ($m) => str_contains($drug, self::lower($m)));

            if ($named && $inFamily) {
                $found[] = ['type' => 'family', 'word' => $family];
            }
        }

        return $found;
    }

    /** Words of four letters or more, lower case. */
    private static function words(string $text): array
    {
        preg_match_all('/[\p{L}]{4,}/u', $text, $m);

        return array_values(array_diff(array_unique($m[0]), self::IGNORED));
    }

    private static function lower(string $s): string
    {
        return mb_strtolower($s);
    }
}

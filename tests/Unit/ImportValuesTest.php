<?php

namespace Tests\Unit;

use App\Support\ImportValues;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** How the cells of an imported file are read, against the hand-worked sheet tests/Fixtures/import_cases.json. No database. */
class ImportValuesTest extends TestCase
{
    public function test_numbers_are_read_the_way_a_person_writes_them(): void
    {
        foreach (Fixtures::load('import_cases')['number'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::number($in), "'{$in}'");
        }
        $this->assertSame(12.0, ImportValues::number(12));
        $this->assertSame(1.5, ImportValues::number(1.5));
        $this->assertNull(ImportValues::number(null));
    }

    public function test_dates_are_day_first_and_real(): void
    {
        foreach (Fixtures::load('import_cases')['date'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::date($in), "'{$in}'");
        }
    }

    public function test_a_real_excel_date_is_a_serial_number(): void
    {
        foreach (Fixtures::load('import_cases')['excel_dates'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::date($in), (string) $in);
        }
        $this->assertSame('2026-11-02', ImportValues::date('46328'), 'the same number typed as text');
    }

    public function test_phone_numbers_keep_their_digits(): void
    {
        foreach (Fixtures::load('import_cases')['phone'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::phone($in), "'{$in}'");
        }
        foreach (Fixtures::load('import_cases')['phone_numeric'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::phone($in));
        }
    }

    public function test_words_are_understood_in_english_and_arabic_and_never_guessed(): void
    {
        $sheet = Fixtures::load('import_cases');

        foreach ($sheet['gender'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::gender($in), "gender '{$in}'");
        }
        foreach ($sheet['bool'] as [$in, $out, $default]) {
            $this->assertSame($out, ImportValues::bool($in, $default), "yes/no '{$in}'");
        }
        foreach ($sheet['category'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::category($in), "category '{$in}'");
        }
        foreach ($sheet['source'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::source($in), "source '{$in}'");
        }
        foreach ($sheet['opening_kind'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::openingKind($in), "kind '{$in}'");
        }
        foreach ($sheet['equipment_group'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::equipmentGroup($in), "group '{$in}'");
        }
    }

    public function test_headings_match_whatever_the_spelling(): void
    {
        foreach (Fixtures::load('import_cases')['header'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::header($in), "'{$in}'");
        }
    }

    public function test_text_is_tidied(): void
    {
        foreach (Fixtures::load('import_cases')['text'] as [$in, $out]) {
            $this->assertSame($out, ImportValues::text($in));
        }
        $this->assertSame('محمد علي', ImportValues::text("\u{200F}محمد علي \u{200E}"));   // direction marks nobody sees
        $this->assertNull(ImportValues::text("\u{200F}"));
    }
}

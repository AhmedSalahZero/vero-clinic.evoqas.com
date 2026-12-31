<?php

namespace Tests\Unit;

use App\Models\Patient;
use App\Services\PatientPayerService;
use Illuminate\Support\Carbon;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * Small rules about patients that need no database: phone comparison, names, age, and what a payer keeps.
 * Run:  php artisan test --filter=PatientRulesTest
 */
class PatientRulesTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_phone_numbers_are_reduced_the_agreed_way(): void
    {
        foreach (Fixtures::load('phone_cases')['normalized'] as [$typed, $expected]) {
            $this->assertSame($expected, Patient::normalizePhone($typed), "«{$typed}»");
        }
    }

    public function test_the_same_phone_written_differently_is_the_same_person_and_other_numbers_are_not(): void
    {
        $fx = Fixtures::load('phone_cases');

        foreach ($fx['same_person'] as [$a, $b]) {
            $this->assertSame(Patient::normalizePhone($a), Patient::normalizePhone($b), "{$a} = {$b}");
        }
        foreach ($fx['different_people'] as [$a, $b]) {
            $this->assertNotSame(Patient::normalizePhone($a), Patient::normalizePhone($b), "{$a} ≠ {$b}");
        }
    }

    public function test_a_patient_with_one_name_is_shown_in_either_language(): void
    {
        $this->assertSame('Ahmed Hassan', (new Patient(['name' => 'Ahmed Hassan', 'name_ar' => null]))->displayName('ar'));
        $this->assertSame('أحمد حسن', (new Patient(['name' => null, 'name_ar' => 'أحمد حسن']))->displayName('en'));
        $this->assertSame('Ahmed Hassan', (new Patient(['name' => 'Ahmed Hassan', 'name_ar' => 'أحمد حسن']))->displayName('en'));
        $this->assertSame('أحمد حسن', (new Patient(['name' => 'Ahmed Hassan', 'name_ar' => 'أحمد حسن']))->displayName('ar'));
        $this->assertSame('', (new Patient)->displayName('en'));
    }

    public function test_age_counts_whole_years_and_turns_on_the_birthday(): void
    {
        Carbon::setTestNow('2026-11-01 10:00:00');

        $this->assertSame(31, (new Patient(['date_of_birth' => '1995-02-01']))->age);
        $this->assertSame(31, (new Patient(['date_of_birth' => '1995-11-01']))->age, 'on the birthday');
        $this->assertSame(30, (new Patient(['date_of_birth' => '1995-11-02']))->age, 'the day before the birthday');
        $this->assertSame(0, (new Patient(['date_of_birth' => '2026-06-01']))->age);
        $this->assertNull((new Patient)->age);
    }

    public function test_self_pay_keeps_no_insurance_details_and_the_others_keep_theirs(): void
    {
        $this->assertSame(
            ['payer_type' => 'cash', 'insurer_id' => null, 'insurer_name' => null, 'member_number' => null, 'card_expiry' => null],
            PatientPayerService::clean(['payer_type' => 'cash', 'insurer_id' => 5, 'insurer_name' => 'Ignored', 'member_number' => 'X', 'card_expiry' => '2027-01-01'])
        );

        $this->assertSame(
            ['payer_type' => 'insurance', 'insurer_id' => 5, 'insurer_name' => 'MedNet', 'member_number' => 'MN-1', 'card_expiry' => '2027-01-01'],
            PatientPayerService::clean(['payer_type' => 'insurance', 'insurer_id' => 5, 'insurer_name' => 'MedNet', 'member_number' => 'MN-1', 'card_expiry' => '2027-01-01'])
        );

        $this->assertSame('corporate', PatientPayerService::clean(['payer_type' => 'corporate', 'insurer_name' => 'Acme'])['payer_type']);
        $this->assertSame('cash', PatientPayerService::clean([])['payer_type'], 'nothing chosen means self-pay');
    }

    public function test_the_payer_fields_and_the_lists_of_choices_are_what_the_screens_offer(): void
    {
        $this->assertSame(['payer_type', 'insurer_id', 'insurer_name', 'member_number', 'card_expiry'], PatientPayerService::FIELDS);
        $this->assertSame(['cash', 'insurance', 'corporate'], Patient::PAYERS);
        $this->assertSame(['walkin', 'referral', 'facebook', 'google', 'insurance_list'], Patient::SOURCES);
        $this->assertSame(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], Patient::BLOOD);
    }

    /** A baby born 15 June is 3 months old on 8 October, not "0 years". */
    public function test_the_age_is_said_in_years_months_or_days(): void
    {
        foreach ([
            ['2026-06-15', '2026-10-08', 3, 'month'], ['2026-10-08', '2026-10-08', 0, 'day'], ['2026-10-07', '2026-10-08', 1, 'day'], ['2026-09-09', '2026-10-08', 29, 'day'],
            ['2026-09-08', '2026-10-08', 1, 'month'], ['2025-10-09', '2026-10-08', 11, 'month'], ['2025-10-08', '2026-10-08', 1, 'year'], ['2019-01-02', '2026-10-08', 7, 'year'],
        ] as [$born, $today, $n, $unit]) {
            Carbon::setTestNow("{$today} 23:30:00");
            $this->assertSame(['n' => $n, 'unit' => $unit], (new Patient(['date_of_birth' => $born]))->ageIn(), "born {$born}, on {$today}");
        }
        $this->assertNull((new Patient())->ageIn());
    }
}

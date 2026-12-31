<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesCommissions;
use Tests\TestCase;

/**
 * Phase 9, step 3 — "Export my data": the clinic owner's copy of the clinic's own records, as CSV files in one zip.
 */
class DataExportTest extends TestCase
{
    use RefreshDatabase, BillsPatients, MakesCommissions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    /** The zip of an export, opened. @return array{zip: \ZipArchive, path: string} */
    private function open($response): array
    {
        $response->assertOk();
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $path = tempnam(sys_get_temp_dir(), 'exp').'.zip';
        file_put_contents($path, $response->streamedContent());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'a real zip');

        return ['zip' => $zip, 'path' => $path];
    }

    private function csv(\ZipArchive $zip, string $name): array
    {
        $raw = $zip->getFromName($name);
        $this->assertNotFalse($raw, "the zip has {$name}");
        $this->assertStringStartsWith("\xEF\xBB\xBF", $raw, 'a byte-order mark, so Excel reads it as UTF-8');

        $h = fopen('php://temp', 'r+');
        fwrite($h, substr($raw, 3));
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            $rows[] = $r;
        }
        fclose($h);

        return $rows;
    }

    private function data(): void
    {
        $this->ownerWithShift();
        $this->patient(['name' => 'Sara Adel', 'allergies' => 'Penicillin', 'blood_group' => 'A+']);
        $this->patient(['name' => '=HYPERLINK("http://evil","x")']);
        $doctor = $this->doctor('Dr. Layla');
        $this->doctorsInvoice($doctor, [[$this->service(1000, 'cons'), 1]]);
    }

    // ── who ─────────────────────────────────────────────────────────────

    public function test_only_the_clinic_owner_can_open_the_page_or_download(): void
    {
        $this->signIn(UserRole::Owner);
        $this->get('/data-export')->assertOk()->assertInertia(fn (Assert $p) => $p->component('DataExport/Index')->has('groups', 8)->where('company', $this->company->name));
        $this->get('/data-export/download?groups[]=people')->assertOk();

        foreach ([UserRole::Accountant, UserRole::BranchManager, UserRole::HrOfficer, UserRole::Doctor, UserRole::Auditor, UserRole::Receptionist] as $role) {
            $this->signIn($role);
            $this->get('/data-export')->assertForbidden();
            $this->get('/data-export/download?groups[]=people')->assertForbidden();
        }
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/data-export')->assertRedirect('/login');
        $this->get('/data-export/download?groups[]=people')->assertRedirect('/login');
    }

    public function test_the_page_says_how_many_rows_each_group_holds(): void
    {
        $this->data();

        $this->get('/data-export')->assertInertia(fn (Assert $p) => $p->where('groups', function ($g) {
            $g = collect($g)->keyBy('key');

            return $g['people']['rows'] >= 2 && $g['billing']['rows'] >= 2 && $g['medical']['sensitive'] === true && $g['people']['sensitive'] === false
                && $g->keys()->all() === ['people', 'billing', 'accounting', 'purchasing', 'staff', 'assets', 'lab', 'medical'];
        }));
    }

    // ── what is in the zip ──────────────────────────────────────────────

    public function test_the_zip_holds_one_csv_per_table_and_a_readme_with_the_counts(): void
    {
        $this->data();

        ['zip' => $zip] = $this->open($this->get('/data-export/download?groups[]=people&groups[]=billing&groups[]=accounting'));

        $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->all();
        foreach (['README.txt', 'people/patients.csv', 'people/appointments.csv', 'billing/invoices.csv', 'billing/invoice_lines.csv', 'billing/payments.csv', 'billing/services.csv', 'accounting/accounts.csv', 'accounting/journal_entries.csv', 'accounting/journal_lines.csv'] as $expected) {
            $this->assertContains($expected, $names);
        }
        $this->assertNotContains('staff/users.csv', $names, 'a group that was not chosen is not in the zip');

        $readme = $zip->getFromName('README.txt');
        $this->assertStringContainsString($this->company->name, $readme);
        $this->assertStringContainsString('people, billing, accounting', $readme);
        $this->assertMatchesRegularExpression('/people\/patients\.csv\s+'.Patient::query()->count().'\b/', $readme, 'the row count of each file');
        $this->assertStringContainsString('medical records', $readme);
        $this->assertStringContainsString('not in this export', $readme);

        $invoices = $this->csv($zip, 'billing/invoices.csv');
        $this->assertCount(2, $invoices, 'the headings and the one invoice');
        $this->assertContains('number', $invoices[0]);
        $this->assertContains('patient_share', $invoices[0]);
        $zip->close();
    }

    public function test_only_this_clinics_rows_are_ever_exported(): void
    {
        $this->data();
        $other = $this->makeCompany();
        Patient::factory()->create(['company_id' => $other->id, 'name' => 'Stranger Danger']);

        ['zip' => $zip] = $this->open($this->get('/data-export/download?groups[]=people&groups[]=accounting&groups[]=staff'));

        $this->assertStringNotContainsString('Stranger Danger', $zip->getFromName('people/patients.csv'));
        foreach ($this->csv($zip, 'accounting/accounts.csv') as $i => $row) {
            $i > 0 && $this->assertSame((string) $this->company->id, $row[array_search('company_id', $this->csv($zip, 'accounting/accounts.csv')[0], true)], 'every account is ours');
        }
        $zip->close();
    }

    public function test_a_cell_that_could_run_as_a_formula_is_made_harmless(): void
    {
        $this->data();

        ['zip' => $zip] = $this->open($this->get('/data-export/download?groups[]=people'));
        $rows = $this->csv($zip, 'people/patients.csv');
        $name = array_search('name', $rows[0], true);

        $names = array_column($rows, $name);
        $this->assertContains("'=HYPERLINK(\"http://evil\",\"x\")", $names);
        $this->assertNotContains('=HYPERLINK("http://evil","x")', $names);
        $zip->close();
    }

    public function test_passwords_tokens_and_permission_lists_are_never_written(): void
    {
        $this->data();

        ['zip' => $zip] = $this->open($this->get('/data-export/download?groups[]=staff'));
        $head = $this->csv($zip, 'staff/users.csv')[0];

        $this->assertContains('email', $head);
        foreach (['password', 'remember_token', 'permissions'] as $secret) {
            $this->assertNotContains($secret, $head);
        }
        $this->assertStringNotContainsString('$2y$', $zip->getFromName('staff/users.csv'), 'no password hash');
        $zip->close();
    }

    // ── the medical records ─────────────────────────────────────────────

    public function test_the_clinical_columns_are_left_out_unless_the_medical_group_is_chosen_and_confirmed(): void
    {
        $this->data();

        ['zip' => $zip] = $this->open($this->get('/data-export/download?groups[]=people'));
        $head = $this->csv($zip, 'people/patients.csv')[0];
        foreach (['allergies', 'no_known_allergies', 'blood_group', 'chronic_conditions', 'surgeries', 'family_history'] as $clinical) {
            $this->assertNotContains($clinical, $head);
        }
        $this->assertNotContains('chief_complaint', $this->csv($zip, 'people/visits.csv')[0]);
        $this->assertStringNotContainsString('Penicillin', $zip->getFromName('people/patients.csv'));
        $zip->close();

        $this->get('/data-export/download?groups[]=people&groups[]=medical')->assertRedirect()->assertSessionHasErrors('confirm');   // never by accident

        ['zip' => $zip] = $this->open($this->get('/data-export/download?groups[]=people&groups[]=medical&confirm=1'));
        $this->assertContains('allergies', $this->csv($zip, 'people/patients.csv')[0]);
        $this->assertContains('no_known_allergies', $this->csv($zip, 'people/patients.csv')[0]);
        $this->assertStringContainsString('Penicillin', $zip->getFromName('people/patients.csv'));
        $this->assertContains('chief_complaint', $this->csv($zip, 'people/visits.csv')[0]);
        $this->assertStringContainsString('INCLUDES medical records', $zip->getFromName('README.txt'));
        $zip->close();
    }

    public function test_the_money_that_moved_without_a_bill_is_with_the_accounts(): void
    {
        $this->assertContains('money_movements', \App\Services\DataExportService::available()['accounting']);
    }

    // ── what is asked for, and the record of it ─────────────────────────

    public function test_what_is_asked_for_is_checked(): void
    {
        $this->signIn(UserRole::Owner);

        $this->get('/data-export/download')->assertSessionHasErrors('groups');
        $this->get('/data-export/download?groups[]=everything')->assertSessionHasErrors('groups.0');
        $this->get('/data-export/download?groups=people')->assertSessionHasErrors('groups');
    }

    public function test_every_export_is_written_in_the_audit_trail_with_what_it_held(): void
    {
        $this->data();

        $this->open($this->get('/data-export/download?groups[]=people&groups[]=assets'))['zip']->close();

        $log = \App\Models\AuditLog::query()->where('event', 'data.exported')->firstOrFail();
        $this->assertSame(['people', 'assets'], $log->properties['groups']);
        $this->assertGreaterThan(2, $log->properties['files']);
        $this->assertGreaterThanOrEqual(2, $log->properties['rows']);
    }

    public function test_an_empty_table_still_gets_its_headings(): void
    {
        $this->signIn(UserRole::Owner);

        ['zip' => $zip] = $this->open($this->get('/data-export/download?groups[]=assets'));
        $rows = $this->csv($zip, 'assets/fixed_assets.csv');

        $this->assertCount(1, $rows);
        $this->assertContains('cost', $rows[0]);
        $zip->close();
    }
}

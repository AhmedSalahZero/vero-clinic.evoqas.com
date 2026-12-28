<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Services\Audit;
use App\Support\CsvSafe;
use App\Support\XlsxWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/** What people type and upload: scripts, SQL, disguised files, oversize files, spreadsheet formulas. */
#[Group('security')]
class InputHandlingSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_script_typed_as_a_patient_name_is_never_sent_as_live_html(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        Patient::factory()->create(['company_id' => $owner->company_id, 'name' => '<script>alert(1)</script>']);

        $r = $this->actingAs($owner)->get('/patients');

        $r->assertOk();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $r->getContent(), '[SEC-XSS · HIGH] A script typed into a name reaches the page as live HTML.');
    }

    public function test_a_script_typed_into_the_search_box_is_not_echoed_as_live_html(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        $r = $this->actingAs($owner)->get('/patients?q='.urlencode('<script>alert(2)</script>'));

        $r->assertOk();
        $this->assertStringNotContainsString('<script>alert(2)</script>', $r->getContent());
    }

    public function test_sql_typed_into_the_search_box_changes_nothing(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        Patient::factory()->count(2)->create(['company_id' => $owner->company_id]);
        $other = Patient::factory()->create(['company_id' => $this->makeCompany()->id, 'name' => 'Other Clinic Person']);

        foreach (["' OR '1'='1", "x'; DROP TABLE patients; --", '%', '" OR ""="', "1 UNION SELECT * FROM users"] as $attack) {
            $r = $this->actingAs($owner)->get('/patients?q='.urlencode($attack));
            $this->assertLessThan(500, $r->getStatusCode(), "[SEC-SQL · CRITICAL] The search answered with an error for: {$attack}");
            $this->assertStringNotContainsString('Other Clinic Person', $r->getContent(), "[SEC-SQL · CRITICAL] The search showed another clinic's patient for: {$attack}");
        }

        $this->assertTrue(Schema::hasTable('patients'));
        $this->assertSame(3, Patient::withoutGlobalScopes()->count());
        $this->assertNotNull($other->fresh());
    }

    public function test_disguised_or_oversize_patient_documents_are_refused(): void
    {
        Storage::fake('local');
        $doctor = $this->makeUser(UserRole::Doctor);
        $patient = Patient::factory()->create(['company_id' => $doctor->company_id]);
        $this->actingAs($doctor);

        // Real files on disk (not the testing fakes), so the content is really looked at.
        $real = function (string $name, string $content): UploadedFile {
            $path = tempnam(sys_get_temp_dir(), 'up');
            file_put_contents($path, $content);

            return new UploadedFile($path, $name, 'application/pdf', null, true);
        };

        $attacks = [
            'a PHP program named .php' => $real('shell.php', '<?php system($_GET["c"]); ?>'),
            'a PHP program named .pdf' => $real('invoice.pdf', '<?php system($_GET["c"]); ?>'),
            'a web page with a script named .pdf' => $real('report.pdf', '<html><script>alert(1)</script></html>'),
            'a web page named .html' => $real('page.html', '<script>alert(1)</script>'),
            'a program (.exe)' => UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload'),
            'a 20 MB file' => UploadedFile::fake()->create('big.pdf', 20000, 'application/pdf'),
        ];

        foreach ($attacks as $what => $file) {
            $this->post("/patients/{$patient->id}/documents", ['file' => $file]);
            $this->assertTrue(session('errors') !== null && session('errors')->has('file'), "[SEC-UPLOAD · HIGH] {$what} was accepted as a patient document.");
        }

        $this->assertSame(0, PatientDocument::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles(), 'A refused upload left a file behind.');
    }

    public function test_a_spreadsheet_formula_in_a_text_cell_is_neutralised_in_csv(): void
    {
        $this->assertSame("'=HYPERLINK(\"http://evil\",\"x\")", CsvSafe::cell('=HYPERLINK("http://evil","x")'));
        $this->assertSame("'+1+1", CsvSafe::cell('+1+1'));
        $this->assertSame("'@SUM(A1)", CsvSafe::cell('@SUM(A1)'));
        $this->assertSame("'-2+3", CsvSafe::cell('-2+3'));
        $this->assertSame("'\t=1", CsvSafe::cell("\t=1"));

        // normal values are untouched
        $this->assertSame('Sara Adel', CsvSafe::cell('Sara Adel'));
        $this->assertSame('-5', CsvSafe::cell('-5'));
        $this->assertSame(12.5, CsvSafe::cell(12.5));
        $this->assertNull(CsvSafe::cell(null));
        $this->assertSame('', CsvSafe::cell(''));
        $this->assertSame(['a', "'=x", 3], CsvSafe::row(['a', '=x', 3]));
    }

    public function test_the_audit_log_csv_cannot_carry_a_formula(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $this->actingAs($owner);
        Audit::record('test.formula', '=HYPERLINK("http://evil.example","click")');

        $csv = $this->get('/audit-log/export')->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv, '[SEC-FORMULA · MEDIUM] The audit-log CSV wrote the text in a way a spreadsheet would run as a formula.');
        $this->assertDoesNotMatchRegularExpression('/(^|,)"?=HYPERLINK/m', $csv);
    }

    public function test_real_excel_files_store_text_as_text_never_as_a_formula(): void
    {
        $bytes = XlsxWriter::build([['name' => 'Test', 'rows' => [['=1+1', '=HYPERLINK("http://evil","x")', '@SUM(A1)']]]]);
        $tmp = tempnam(sys_get_temp_dir(), 'xl');
        file_put_contents($tmp, $bytes);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        $this->assertStringNotContainsString('<f>', $sheet, '[SEC-FORMULA · MEDIUM] An Excel cell was written as a formula.');
        $this->assertSame(3, substr_count($sheet, 't="inlineStr"'));
    }
}

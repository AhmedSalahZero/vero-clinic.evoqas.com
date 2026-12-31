<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ImportBatch;
use App\Models\Insurer;
use App\Models\Patient;
use App\Models\PatientPayer;
use App\Models\Service;
use App\Models\Supplier;
use App\Support\ImportValues;
use App\Support\SpreadsheetReader;
use App\Support\XlsxWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/**
 * Phase 9, step 3 — importing patients, services and opening-balance lines from Excel or CSV. Nothing is saved until the preview is confirmed.
 */
class ImportsTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    private const PATIENT_HEAD = ['Name', 'Arabic name', 'Gender', 'Phone', 'Date of birth', 'National ID', 'Email', 'Address', 'How they found us'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->startBilling();
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['insurance' => false, 'vat' => false])]);       // the plain clinic; a test switches on what it needs
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function upload(string $type, array $head, array $rows, string $name = 'list.xlsx'): TestResponse
    {
        $sheet = array_merge([array_map(fn ($h) => [$h, 'h'], $head)], $rows);

        return $this->post("/imports/{$type}/preview", ['file' => UploadedFile::fake()->createWithContent($name, XlsxWriter::build([['name' => 'Data', 'rows' => $sheet]]))]);
    }

    private function token(TestResponse $r): string
    {
        $r->assertRedirect();
        $this->assertSame(1, preg_match('/token=([a-f0-9]{32})/', (string) $r->headers->get('Location'), $m), 'the upload goes on to the preview');

        return $m[1];
    }

    private function props(string $url): array
    {
        $out = null;
        $this->get($url)->assertOk()->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];

            return $p;
        });

        return $out;
    }

    private function preview(string $type, string $token): array
    {
        return $this->props("/imports/{$type}?token={$token}")['preview'];
    }

    private function commit(string $type, string $token): TestResponse
    {
        return $this->post("/imports/{$type}/commit", ['token' => $token]);
    }

    private function patients(): array
    {
        return [
            ['Sara Adel', 'سارة عادل', 'F', '01001234567', '1990-05-21', '29005211234567', 'sara@example.com', 'Maadi', 'Google'],
            ['Omar Said', '', 'M', '01112345678', '21/05/1984', '', '', '', 'Referral'],
            ['Layla Hamdy', '', 'F', '01223334444', '', '', '', '', ''],              // already here
            ['Sara Again', '', 'F', '01001234567', '', '', '', '', ''],                // the same phone as the first row
            ['Bad Row', '', 'X', '', '', '', '', '', ''],                              // no phone, a gender that is not one
            ['Future Baby', '', 'M', '01005556666', '2999-01-01', '', '', '', ''],     // born in the future
        ];
    }

    // ── who may ─────────────────────────────────────────────────────────

    public function test_each_list_is_for_the_people_who_may_open_its_screen(): void
    {
        $map = [
            'owner' => [UserRole::Owner, ['patients', 'services', 'opening']], 'receptionist' => [UserRole::Receptionist, ['patients']], 'accountant' => [UserRole::Accountant, ['services', 'opening']],
            'auditor' => [UserRole::Auditor, []],
        ];

        foreach ($map as [$role, $allowed]) {
            $this->signIn($role);
            foreach (['patients', 'services', 'opening'] as $type) {
                $ok = in_array($type, $allowed, true);
                $this->get("/imports/{$type}")->assertStatus($ok ? 200 : 403);
                $this->get("/imports/{$type}/template")->assertStatus($ok ? 200 : 403);
                $this->post("/imports/{$type}/preview", [])->assertStatus($ok ? 302 : 403);
            }
        }
    }

    public function test_an_unknown_list_is_not_found_and_a_guest_is_sent_to_sign_in(): void
    {
        $this->signIn(UserRole::Owner);
        $this->get('/imports/doctors')->assertNotFound();
        $this->post('/imports/opening/commit', ['token' => str_repeat('a', 32)])->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->get('/imports/patients')->assertRedirect('/login');
    }

    // ── the template ────────────────────────────────────────────────────

    public function test_the_template_has_headings_an_example_and_notes_in_the_language_of_the_person(): void
    {
        $this->signIn(UserRole::Owner);
        $en = $this->get('/imports/patients/template');
        $en->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $en->headers->get('Content-Type'));

        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $en->getContent());
        $rows = SpreadsheetReader::read($path, 'xlsx')['rows'];
        $this->assertSame(['Name *', 'Arabic name', 'Gender *', 'Phone *', 'Date of birth', 'National ID', 'Email', 'Address', 'How they found us'], $rows[1]);
        $this->assertCount(3, $rows, 'the headings and two example rows');
        $zip = new \ZipArchive();
        $zip->open($path);
        $this->assertStringContainsString('Notes', $zip->getFromName('xl/workbook.xml'));
        $zip->close();
        @unlink($path);

        $this->signIn(UserRole::Owner, ['language' => 'ar']);
        file_put_contents($path, $this->get('/imports/patients/template')->getContent());
        $this->assertSame('الاسم *', SpreadsheetReader::read($path, 'xlsx')['rows'][1][0]);
        @unlink($path);
    }

    public function test_the_downloaded_template_can_be_uploaded_as_it_is_in_either_language(): void
    {
        $this->signIn(UserRole::Owner);

        foreach (['en', 'ar'] as $lang) {
            $this->signIn(UserRole::Owner, ['language' => $lang]);
            foreach (['patients' => 2, 'services' => 2] as $type => $new) {
                $bytes = $this->get("/imports/{$type}/template")->getContent();
                $token = $this->token($this->post("/imports/{$type}/preview", ['file' => UploadedFile::fake()->createWithContent("{$type}.xlsx", $bytes)]));
                $p = $this->preview($type, $token);

                $this->assertNull($p['fatal'], "{$lang} {$type}");
                $this->assertSame($new, $p['counts']['new'], "{$lang} {$type}: the example rows are valid");
                $this->assertSame([], $p['missing']);
            }
            $opening = $this->preview('opening', $this->token($this->post('/imports/opening/preview', ['file' => UploadedFile::fake()->createWithContent('o.xlsx', $this->get('/imports/opening/template')->getContent())])));
            $this->assertNull($opening['fatal'], "{$lang} opening: every heading is recognised");
            Patient::query()->delete();
        }
    }

    // ── patients ────────────────────────────────────────────────────────

    public function test_the_preview_marks_every_row_new_already_here_or_a_problem_and_saves_nothing(): void
    {
        $this->signIn(UserRole::Receptionist);
        $this->patient(['name' => 'Layla Hamdy', 'phone' => '01223334444', 'phone_normal' => Patient::normalizePhone('01223334444')]);
        $before = Patient::query()->count();

        $p = $this->preview('patients', $this->token($this->upload('patients', self::PATIENT_HEAD, $this->patients())));

        $this->assertSame(['new' => 2, 'duplicate' => 2, 'error' => 2, 'total' => 6], $p['counts']);
        $this->assertSame(['new', 'new', 'duplicate', 'duplicate', 'error', 'error'], array_column($p['rows'], 'status'));
        $this->assertSame([2, 3, 4, 5, 6, 7], array_column($p['rows'], 'line'), 'the row numbers of the file');
        $this->assertSame([null, null, 'phone_exists', 'phone_in_file', null, null], array_column($p['rows'], 'note'));
        $this->assertSame([['e' => 'invalid', 'col' => 'gender'], ['e' => 'required', 'col' => 'phone']], $p['rows'][4]['errors']);
        $this->assertSame([['e' => 'invalid', 'col' => 'date_of_birth']], $p['rows'][5]['errors']);
        $this->assertSame('1984-05-21', $p['rows'][1]['data']['date_of_birth'], 'day first');
        $this->assertSame(['google', 'referral'], [$p['rows'][0]['data']['source'], $p['rows'][1]['data']['source']]);
        $this->assertSame($before, Patient::query()->count(), 'nothing was saved by looking');
        $this->assertSame(0, ImportBatch::query()->count());
    }

    public function test_confirming_adds_only_the_new_rows_numbers_them_and_records_the_import(): void
    {
        $user = $this->signIn(UserRole::Receptionist);
        $this->patient(['name' => 'Layla Hamdy', 'phone' => '01223334444', 'phone_normal' => Patient::normalizePhone('01223334444')]);
        $token = $this->token($this->upload('patients', self::PATIENT_HEAD, $this->patients(), 'Patients Nov.xlsx'));

        $this->commit('patients', $token)->assertRedirect('/imports/patients')->assertSessionHas('import_result', ['added' => 2, 'duplicate' => 2, 'error' => 2, 'file' => 'Patients Nov.xlsx']);

        $this->assertSame(3, Patient::query()->count());
        $sara = Patient::query()->where('name', 'Sara Adel')->firstOrFail();
        $this->assertSame(['سارة عادل', 'F', '01001234567', '1990-05-21', 'google', 'cash'], [$sara->name_ar, $sara->gender, $sara->phone, $sara->date_of_birth->toDateString(), $sara->source, $sara->payer_type]);
        $this->assertSame(Patient::normalizePhone('01001234567'), $sara->phone_normal);
        $this->assertSame('29005211234567', $sara->national_id);
        $this->assertSame($user->id, $sara->created_by);
        $this->assertCount(3, array_unique(Patient::query()->pluck('code')->all()), 'each has its own number');
        $this->assertSame(1, PatientPayer::query()->where('patient_id', $sara->id)->count(), 'the first line of who pays, like a registered patient');

        $batch = ImportBatch::query()->firstOrFail();
        $this->assertSame(['patients', 'Patients Nov.xlsx', 6, 2, 2, 2, $user->id], [$batch->type, $batch->filename, $batch->rows_total, $batch->rows_added, $batch->rows_duplicate, $batch->rows_error, $batch->created_by]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'import.patients']);

        $this->get('/imports/patients')->assertInertia(fn (Assert $p) => $p->has('batches', 1)->where('batches.0.added', 2)->where('batches.0.by', $user->name)->where('result.added', 2));
    }

    public function test_the_same_file_cannot_be_added_twice(): void
    {
        $this->signIn(UserRole::Receptionist);
        $token = $this->token($this->upload('patients', self::PATIENT_HEAD, [$this->patients()[0]]));
        $this->commit('patients', $token)->assertSessionHasNoErrors();

        $this->commit('patients', $token)->assertSessionHasErrors('file');                       // the file is no longer kept
        $this->assertSame(1, Patient::query()->count());

        $again = $this->token($this->upload('patients', self::PATIENT_HEAD, [$this->patients()[0]]));
        $this->commit('patients', $again)->assertSessionHasErrors('file');                       // everything in it is already here
        $this->assertSame(1, Patient::query()->count());
    }

    public function test_a_file_that_cannot_be_used_is_said_so_and_nothing_is_added(): void
    {
        $this->signIn(UserRole::Receptionist);

        $missing = $this->preview('patients', $this->token($this->upload('patients', ['Name', 'Gender'], [['Sara', 'F']])));
        $this->assertSame('missing_columns', $missing['fatal']);
        $this->assertSame(['phone'], $missing['missing']);

        $garbage = $this->preview('patients', $this->token($this->post('/imports/patients/preview', ['file' => UploadedFile::fake()->createWithContent('x.xlsx', 'garbage')])));
        $this->assertSame('not_a_workbook', $garbage['fatal']);

        $rows = [];
        for ($i = 0; $i < SpreadsheetReader::MAX_ROWS + 1; $i++) {
            $rows[] = ["Person {$i}", 'F', '010'.str_pad((string) $i, 8, '0', STR_PAD_LEFT)];
        }
        $many = $this->preview('patients', $this->token($this->upload('patients', ['Name', 'Gender', 'Phone'], $rows)));
        $this->assertSame('too_many', $many['fatal']);

        $empty = $this->preview('patients', $this->token($this->upload('patients', ['Name', 'Gender', 'Phone'], [])));
        $this->assertSame('empty', $empty['fatal']);

        $token = $this->token($this->upload('patients', ['Name', 'Gender'], [['Sara', 'F']]));
        $this->commit('patients', $token)->assertSessionHasErrors('file');
        $this->assertSame(0, Patient::query()->count());
    }

    public function test_only_excel_and_csv_files_of_a_sensible_size_are_taken(): void
    {
        $this->signIn(UserRole::Receptionist);

        $this->post('/imports/patients/preview', ['file' => UploadedFile::fake()->create('list.pdf', 10)])->assertSessionHasErrors('file');
        $this->post('/imports/patients/preview', ['file' => UploadedFile::fake()->create('list.xlsx', 6000)])->assertSessionHasErrors('file');
        $this->post('/imports/patients/preview', [])->assertSessionHasErrors('file');
    }

    public function test_a_csv_with_arabic_headings_and_a_semicolon_is_read(): void
    {
        $this->signIn(UserRole::Receptionist);
        $csv = "\xEF\xBB\xBFالاسم;الجنس;الهاتف;تاريخ الميلاد\n".'سارة;أنثى;٠١٠٠١٢٣٤٥٦٧;٢١/٠٥/١٩٩٠'."\n";

        $p = $this->preview('patients', $this->token($this->post('/imports/patients/preview', ['file' => UploadedFile::fake()->createWithContent('p.csv', $csv)])));

        $this->assertSame(1, $p['counts']['new']);
        $this->assertSame(['سارة', 'F', '01001234567', '1990-05-21'], [$p['rows'][0]['data']['name'], $p['rows'][0]['data']['gender'], $p['rows'][0]['data']['phone'], $p['rows'][0]['data']['date_of_birth']]);
    }

    public function test_numbers_and_real_excel_dates_in_cells_are_understood(): void
    {
        $this->signIn(UserRole::Receptionist);

        $p = $this->preview('patients', $this->token($this->upload('patients', ['Name', 'Gender', 'Phone', 'Date of birth'], [['Nour', 'F', 1001234567.0, 32874.0]])));

        $this->assertSame(['1001234567', '1990-01-01'], [$p['rows'][0]['data']['phone'], $p['rows'][0]['data']['date_of_birth']], 'a phone typed as a number loses no digit; an Excel date is a date');
    }

    public function test_a_patient_needs_one_name_in_either_language(): void
    {
        $this->signIn(UserRole::Receptionist);

        $p = $this->preview('patients', $this->token($this->upload('patients', ['Arabic name', 'Gender', 'Phone'], [['سارة', 'F', '01001234567'], ['', 'F', '01001234568']])));

        $this->assertSame(['new', 'error'], array_column($p['rows'], 'status'));
        $this->assertSame([['e' => 'required', 'col' => 'name']], $p['rows'][1]['errors']);
    }

    public function test_insured_patients_are_matched_to_the_insurers_the_clinic_has(): void
    {
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['insurance' => true])]);
        $contract = $this->insurer('MedNet');
        $this->signIn(UserRole::Receptionist);
        $head = ['Name', 'Gender', 'Phone', 'Insurer', 'Member number'];

        $p = $this->preview('patients', $this->token($this->upload('patients', $head, [['Sara', 'F', '01001234567', 'mednet', 'M-77'], ['Omar', 'M', '01112345678', 'Nobody Ltd', ''], ['Layla', 'F', '01223334444', '', '']])));

        $this->assertSame(['new', 'error', 'new'], array_column($p['rows'], 'status'));
        $this->assertSame(['insurance', $contract->insurer_id, 'MedNet', 'M-77'], [$p['rows'][0]['data']['payer_type'], $p['rows'][0]['data']['insurer_id'], $p['rows'][0]['data']['insurer_name'], $p['rows'][0]['data']['member_number']]);
        $this->assertSame([['e' => 'not_found', 'col' => 'insurer']], $p['rows'][1]['errors']);
        $this->assertSame('cash', $p['rows'][2]['data']['payer_type']);

        $this->commit('patients', $this->token($this->upload('patients', $head, [['Sara', 'F', '01001234567', 'MedNet', 'M-77']])))->assertSessionHasNoErrors();
        $sara = Patient::query()->where('name', 'Sara')->firstOrFail();
        $this->assertSame(['insurance', $contract->insurer_id], [$sara->payer_type, $sara->insurer_id]);
        $this->assertSame('insurance', PatientPayer::query()->where('patient_id', $sara->id)->value('payer_type'));
    }

    public function test_another_clinics_patients_are_not_duplicates_and_its_file_is_not_ours(): void
    {
        $other = $this->makeCompany();
        Patient::factory()->create(['company_id' => $other->id, 'phone' => '01001234567', 'phone_normal' => Patient::normalizePhone('01001234567')]);
        $this->signIn(UserRole::Receptionist);
        $token = $this->token($this->upload('patients', self::PATIENT_HEAD, [$this->patients()[0]]));

        $this->assertSame('new', $this->preview('patients', $token)['rows'][0]['status'], 'only this clinic’s patients count');

        $this->actingAs($this->makeUser(UserRole::Owner, $other));
        $this->assertNull($this->props("/imports/patients?token={$token}")['preview'], 'the other clinic cannot open our file');
        $this->commit('patients', $token)->assertSessionHasErrors('file');
        $this->assertSame(1, Patient::query()->count(), 'the other clinic still has only its own patient');
    }

    // ── services ────────────────────────────────────────────────────────

    public function test_services_are_checked_and_added_with_their_defaults(): void
    {
        $this->signIn(UserRole::Owner);
        Service::factory()->create(['company_id' => $this->company->id, 'name' => 'Existing Svc']);
        $head = ['Name', 'Arabic name', 'Category', 'Price', 'Cost', 'Minutes', 'Taxable', 'In use'];
        $rows = [
            ['Consultation', 'كشف', 'Consultation', 300, 80, 20, 'No', 'Yes'],
            ['Complete blood count', '', 'Laboratory', '120', '', '', '', ''],
            ['existing svc', '', 'cons', 100, '', '', '', ''],
            ['Surgery', '', 'Surgery', 500, '', '', '', ''],
            ['Bad price', '', 'cons', 'abc', '', '', '', ''],
            ['Short', '', 'cons', 50, '', 3, '', ''],
            ['Taxed', '', 'Dental', 200, '', '', 'Yes', 'No'],
            ['Consultation', '', 'cons', 1, '', '', '', ''],
        ];
        $token = $this->token($this->upload('services', $head, $rows, 'prices.xlsx'));

        $p = $this->preview('services', $token);

        $this->assertSame(['new', 'new', 'duplicate', 'error', 'error', 'error', 'new', 'duplicate'], array_column($p['rows'], 'status'));
        $this->assertSame(['name_exists', 'name_in_file'], [$p['rows'][2]['note'], $p['rows'][7]['note']]);
        $this->assertSame([['e' => 'invalid', 'col' => 'category']], $p['rows'][3]['errors']);
        $this->assertSame([['e' => 'invalid', 'col' => 'price']], $p['rows'][4]['errors']);
        $this->assertSame([['e' => 'invalid', 'col' => 'duration']], $p['rows'][5]['errors']);
        $this->assertSame(1, Service::query()->count(), 'nothing is saved by looking');

        $this->commit('services', $token)->assertRedirect('/imports/services');

        $this->assertSame(4, Service::query()->count());
        $cbc = Service::query()->where('name', 'Complete blood count')->firstOrFail();
        $this->assertSame(['lab', 120.0, 20, true], [$cbc->category, (float) $cbc->price, $cbc->duration_minutes, (bool) $cbc->is_active]);
        $consult = Service::query()->where('name', 'Consultation')->firstOrFail();
        $this->assertSame(['كشف', 'cons', 300.0, 80.0], [$consult->name_ar, $consult->category, (float) $consult->price, (float) $consult->cost]);
        $taxed = Service::query()->where('name', 'Taxed')->firstOrFail();
        $this->assertFalse((bool) $taxed->taxable, 'VAT is not switched on for this clinic');
        $this->assertFalse((bool) $taxed->is_active);
        $this->assertCount(4, array_unique(Service::query()->pluck('code')->all()));
        $this->assertDatabaseHas('audit_logs', ['event' => 'import.services']);
    }

    // ── opening balances ────────────────────────────────────────────────

    public function test_opening_balance_lines_are_matched_checked_and_brought_to_the_screen_not_saved(): void
    {
        $this->signIn(UserRole::Owner);
        $sara = $this->patient(['code' => 'P-00012', 'name' => 'Sara Adel', 'phone_normal' => Patient::normalizePhone('01001230000')]);
        $omar = $this->patient(['name' => 'Omar Said']);
        $mednet = Insurer::factory()->create(['company_id' => $this->company->id, 'name' => 'MedNet']);
        $supply = Supplier::create(['company_id' => $this->company->id, 'name' => 'MedSupply']);
        $head = ['Kind', 'Name', 'Patient number', 'Amount', 'Group', 'Cost', 'Accumulated'];
        $rows = [
            ['Owing', '', 'P-00012', 450],
            ['Advance', 'Omar Said', '', 200],
            ['Insurer', 'MedNet', '', 18000],
            ['Supplier', 'MedSupply', '', 6500],
            ['Equipment', 'Ultrasound machine', '', '', 'Medical', 120000, 40000],
            ['Owing', '', 'P-99999', 100],
            ['Insurer', 'Nobody', '', 5],
            ['Supplier', 'MedSupply', '', 0],
            ['Equipment', 'Car', '', '', 'car', 10, 0],
            ['Equipment', 'Chair', '', '', '', 100, 500],
            ['Loan', 'Z', '', 1],
        ];
        $token = $this->token($this->upload('opening', $head, $rows));

        $p = $this->preview('opening', $token);

        $this->assertSame(['new' => 5, 'duplicate' => 0, 'error' => 6, 'total' => 11], $p['counts']);
        $this->assertSame([['e' => 'not_found', 'col' => 'code']], $p['rows'][5]['errors']);
        $this->assertSame([['e' => 'not_found', 'col' => 'name']], $p['rows'][6]['errors']);
        $this->assertSame([['e' => 'invalid', 'col' => 'amount']], $p['rows'][7]['errors']);
        $this->assertSame([['e' => 'invalid', 'col' => 'group']], $p['rows'][8]['errors']);
        $this->assertSame([['e' => 'invalid', 'col' => 'accumulated']], $p['rows'][9]['errors']);
        $this->assertSame([['e' => 'invalid', 'col' => 'kind']], $p['rows'][10]['errors']);

        $this->get("/opening-balances?import={$token}")->assertInertia(fn (Assert $a) => $a->component('OpeningBalance/Index')
            ->where('prefill.owing.0.patient.id', $sara->id)->where('prefill.owing.0.patient.code', 'P-00012')->where('prefill.owing.0.amount', fn ($v) => abs($v - 450) < 0.01)
            ->where('prefill.advances.0.patient.id', $omar->id)->where('prefill.insurers.0.id', $mednet->id)->where('prefill.suppliers.0.id', $supply->id)
            ->where('prefill.equipment.0', fn ($e) => $e['name'] === 'Ultrasound machine' && $e['group'] === 'medical' && abs($e['cost'] - 120000) < 0.01 && abs($e['accumulated'] - 40000) < 0.01)
            ->where('prefill.skipped', 6));

        $this->post('/imports/opening/commit', ['token' => $token])->assertNotFound();
        $this->get('/opening-balances')->assertInertia(fn (Assert $a) => $a->where('prefill', null));
        $this->get('/opening-balances?import='.str_repeat('0', 32))->assertInertia(fn (Assert $a) => $a->where('prefill', null));
        $this->assertSame(0, \App\Models\OpeningBalance::query()->count(), 'nothing saved');
    }

    public function test_a_written_off_amount_in_words_is_a_problem_and_an_empty_one_is_nothing(): void
    {
        $this->signIn(UserRole::Owner);
        $token = $this->token($this->upload('opening', ['Kind', 'Name', 'Group', 'Cost', 'Accumulated'], [
            ['Equipment', 'Old chair', 'Medical', 5000, 'about half'], ['Equipment', 'Lamp', 'Medical', 5000, 2500], ['Equipment', 'New bed', 'Medical', 5000, ''],
        ]));

        $rows = $this->preview('opening', $token)['rows'];

        $this->assertSame(['error', 'new', 'new'], array_column($rows, 'status'));
        $this->assertSame([['e' => 'invalid', 'col' => 'accumulated']], $rows[0]['errors']);
    }

    public function test_a_person_found_by_name_must_be_the_only_one_with_it(): void
    {
        $this->signIn(UserRole::Owner);
        $this->patient(['name' => 'Same Name']);
        $this->patient(['name' => 'Same Name']);

        $p = $this->preview('opening', $this->token($this->upload('opening', ['Kind', 'Name', 'Amount'], [['Owing', 'Same Name', 100], ['Owing', 'Nobody At All', 100]])));

        $this->assertSame([['e' => 'ambiguous', 'col' => 'name']], $p['rows'][0]['errors']);
        $this->assertSame([['e' => 'not_found', 'col' => 'name']], $p['rows'][1]['errors']);
    }

    public function test_every_word_the_screens_show_is_understood(): void
    {
        foreach (['en', 'ar'] as $l) {
            foreach (Service::CATEGORIES as $c) {
                foreach (['sv_cat_', 'im_cat_'] as $k) {
                    $this->assertSame($c, ImportValues::category(__('ui.'.$k.$c, [], $l)), __('ui.'.$k.$c, [], $l));
                }
            }
            foreach (Patient::SOURCES as $s) {
                foreach (['pt_src_', 'an_i_src_'] as $k) {
                    $this->assertSame($s, ImportValues::source(__('ui.'.$k.$s, [], $l)), __('ui.'.$k.$s, [], $l));
                }
            }
        }
    }

    public function test_the_payer_follows_the_kind_of_the_insurer_and_a_switched_off_one_is_refused(): void
    {
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['insurance' => true])]);
        Insurer::factory()->create(['company_id' => $this->company->id, 'name' => 'Nile Eng', 'type' => 'corporate']);
        Insurer::factory()->create(['company_id' => $this->company->id, 'name' => 'Sinai', 'is_active' => false]);
        Insurer::factory()->create(['company_id' => $this->company->id, 'name' => 'MedNet']);
        $this->signIn(UserRole::Receptionist);

        $token = $this->token($this->upload('patients', ['Name', 'Gender', 'Phone', 'Insurer', 'Member number'], [['A', 'F', '01001234567', 'Nile Eng', 'E-1'], ['B', 'F', '01001234568', 'Sinai', ''], ['C', 'F', '01001234569', 'MedNet', 'M-1']]));
        $rows  = $this->preview('patients', $token)['rows'];
        $this->assertSame(['corporate', 'E-1'], [$rows[0]['data']['payer_type'], $rows[0]['data']['member_number']]);
        $this->assertSame([['e' => 'switched_off', 'col' => 'insurer']], $rows[1]['errors']);
        $this->assertSame('insurance', $rows[2]['data']['payer_type']);

        $this->post('/imports/patients/commit', ['token' => $token]);
        $this->assertSame([['corporate', 'E-1'], ['insurance', 'M-1']], PatientPayer::query()->orderBy('id')->get()->map(fn ($p) => [$p->payer_type, $p->member_number])->all());
    }

    public function test_an_opening_balance_finds_the_patient_by_phone(): void
    {
        $with = fn (string $name, string $phone) => $this->patient(['name' => $name, 'phone' => $phone, 'phone_normal' => Patient::normalizePhone($phone)]);
        [$a, $b] = [$with('Mona Said', '01001234567'), $with('Mona Said', '01112345678')];
        $with('Twin 1', '01223334444');
        $with('Twin 2', '01223334444');
        $this->signIn(UserRole::Owner);

        $rows = $this->preview('opening', $this->token($this->upload('opening', ['Kind', 'Name', 'Patient number', 'Phone', 'Amount'], [
            ['Owing', 'Mona Said', '', '01112345678', 450],
            ['Owing', 'Mona Said', '', '+20 100 123 4567', 300],
            ['Owing', '', '', '٠١١١٢٣٤٥٦٧٨', 20],
            ['Owing', 'Mona Said', '', 1112345678, 20],
            ['Owing', '', $a->code, '01112345678', 5],                 // the number of the patient wins
            ['Owing', 'Mona Said', '', '01999999999', 5],
            ['Owing', 'X', '', '01223334444', 5],
            ['Owing', 'Mona Said', '', 'ask her', 5],
            ['Owing', 'Mona Said', '', '', 5],
        ])))['rows'];

        $this->assertSame([$b->id, $a->id, $b->id, $b->id, $a->id], array_map(fn ($r) => $r['data']['patient']['id'] ?? null, array_slice($rows, 0, 5)));
        $this->assertSame([[['e' => 'not_found', 'col' => 'phone']], [['e' => 'ambiguous', 'col' => 'phone']], [['e' => 'invalid', 'col' => 'phone']], [['e' => 'ambiguous', 'col' => 'name']]], array_column(array_slice($rows, 5), 'errors'));
    }

    public function test_a_column_of_allergies_is_named_as_ignored_and_saves_nothing(): void
    {
        $this->signIn(UserRole::Receptionist);
        $token = $this->token($this->upload('patients', ['Name', 'Gender', 'Phone', 'Allergies'], [['A', 'F', '01001234567', ''], ['B', 'F', '01001234568', 'None'], ['C', 'F', '01001234569', 'Penicillin']]));

        $this->assertStringContainsString('Allergies', json_encode(\Illuminate\Support\Arr::except($this->preview('patients', $token), ['rows'])));
        $this->post('/imports/patients/commit', ['token' => $token]);
        $this->assertSame([null, null, null], Patient::query()->orderBy('id')->pluck('allergies')->all());
    }
}

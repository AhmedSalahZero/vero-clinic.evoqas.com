<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Phase 4, step 1 — patients: who may open them, registration, duplicates, the profile and its documents. */
class PatientsTest extends TestCase
{
    use RefreshDatabase;

    private function data(array $over = []): array
    {
        return array_merge([
            'name' => 'Salma Adel', 'name_ar' => 'سلمى عادل', 'gender' => 'F', 'date_of_birth' => '1995-02-01',
            'phone' => '+20 100 123 4567', 'payer_type' => 'cash',
        ], $over);
    }

    private function patient($company, array $over = []): Patient
    {
        return Patient::factory()->create(array_merge(['company_id' => $company->id], $over));
    }

    // ── who may open it ────────────────────────────────────────────────

    public function test_front_desk_and_clinical_roles_may_open_patients_others_may_not(): void
    {
        $company = $this->makeCompany();

        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/patients')->assertOk();
        }
        foreach ([UserRole::Accountant, UserRole::Cashier, UserRole::Pharmacist, UserRole::HrOfficer, UserRole::Auditor] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/patients')->assertForbidden();
        }
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/patients')->assertForbidden();
    }

    public function test_a_person_can_be_given_patients_by_ticking_the_screen(): void
    {
        $company = $this->makeCompany();
        $cashier = $this->makeUser(UserRole::Cashier, $company, ['permissions' => ['cashier', 'patients']]);

        $this->actingAs($cashier)->get('/patients')->assertOk();
    }

    // ── registration ───────────────────────────────────────────────────

    public function test_registering_a_patient_gives_a_running_number_and_is_recorded(): void
    {
        $company = $this->makeCompany();
        $desk    = $this->makeUser(UserRole::Receptionist, $company);

        $this->actingAs($desk)->post('/patients', $this->data())->assertSessionHasNoErrors();
        $this->post('/patients', $this->data(['name' => 'Omar Zaki', 'name_ar' => null, 'phone' => '0111 222 3333']))->assertSessionHasNoErrors();

        $first = Patient::where('name', 'Salma Adel')->firstOrFail();
        $this->assertSame('P-10001', $first->code);
        $this->assertSame('P-10002', Patient::where('name', 'Omar Zaki')->firstOrFail()->code);
        $this->assertSame($company->id, $first->company_id);
        $this->assertSame($desk->id, $first->created_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'patient.created', 'company_id' => $company->id, 'subject_id' => $first->id]);
    }

    public function test_each_organization_numbers_its_own_patients(): void
    {
        $a = $this->makeCompany();
        $b = $this->makeCompany();

        $this->actingAs($this->makeUser(UserRole::Receptionist, $a))->post('/patients', $this->data());
        $this->actingAs($this->makeUser(UserRole::Receptionist, $b))->post('/patients', $this->data(['phone' => '0100 999 8888']));

        $this->assertSame(['P-10001'], Patient::withoutGlobalScopes()->where('company_id', $a->id)->pluck('code')->all());
        $this->assertSame(['P-10001'], Patient::withoutGlobalScopes()->where('company_id', $b->id)->pluck('code')->all());
    }

    public function test_only_a_name_a_phone_and_a_gender_are_required_and_one_name_is_enough(): void
    {
        $desk = $this->makeUser(UserRole::Receptionist);
        $this->actingAs($desk);

        $this->post('/patients', ['gender' => 'F', 'phone' => '0100'])->assertSessionHasErrors(['name', 'name_ar']);
        $this->post('/patients', ['name' => 'Ahmed', 'phone' => '0100'])->assertSessionHasErrors('gender');
        $this->post('/patients', ['name' => 'Ahmed', 'gender' => 'M'])->assertSessionHasErrors('phone');

        $this->post('/patients', ['name_ar' => 'أحمد حسن', 'gender' => 'M', 'phone' => '0100 555 1212'])->assertSessionHasNoErrors();
        $this->assertSame('أحمد حسن', Patient::firstOrFail()->name_ar);
    }

    public function test_a_future_birth_date_and_a_bad_email_are_refused(): void
    {
        $this->actingAs($this->makeUser(UserRole::Receptionist));

        $this->post('/patients', $this->data(['date_of_birth' => now()->addDay()->toDateString()]))->assertSessionHasErrors('date_of_birth');
        $this->post('/patients', $this->data(['email' => 'not-an-email']))->assertSessionHasErrors('email');
    }

    public function test_the_registering_branch_is_remembered(): void
    {
        $company = $this->makeCompany();
        $branch  = Branch::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $desk    = $this->makeUser(UserRole::Receptionist, $company, ['branch_id' => $branch->id]);

        $this->actingAs($desk)->post('/patients', $this->data());

        $this->assertSame($branch->id, Patient::firstOrFail()->branch_id);
    }

    // ── who pays ───────────────────────────────────────────────────────

    public function test_insurance_details_are_kept_only_when_the_organization_has_the_insurance_module(): void
    {
        $with    = $this->makeCompany(['features' => ['insurance' => true]]);
        $without = $this->makeCompany(['features' => ['insurance' => false]]);
        $mednet = \App\Models\Insurer::factory()->create(['company_id' => $with->id, 'name' => 'MedNet']);
        $other  = \App\Models\Insurer::factory()->create(['company_id' => $without->id, 'name' => 'MedNet']);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $with))->post('/patients', $this->data(['payer_type' => 'insurance', 'insurer_id' => $mednet->id, 'member_number' => 'M-1']))->assertSessionHasNoErrors();
        $p = Patient::withoutGlobalScopes()->where('company_id', $with->id)->firstOrFail();
        $this->assertSame('insurance', $p->payer_type);
        $this->assertSame($mednet->id, $p->insurer_id);
        $this->assertSame('MedNet', $p->insurer_name, 'the name on that day is kept next to the link');

        $this->actingAs($this->makeUser(UserRole::Receptionist, $without))->post('/patients', $this->data(['payer_type' => 'insurance', 'insurer_id' => $other->id, 'member_number' => 'M-1']))->assertSessionHasNoErrors();
        $q = Patient::withoutGlobalScopes()->where('company_id', $without->id)->firstOrFail();
        $this->assertSame('cash', $q->payer_type, 'no insurance module: always self-pay');
        $this->assertNull($q->insurer_name);
        $this->assertNull($q->insurer_id);
    }

    public function test_an_insured_patient_needs_an_insurer_when_registering(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => true]]);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company));

        $acme = \App\Models\Insurer::factory()->corporate()->create(['company_id' => $company->id, 'name' => 'Acme Co.']);

        $this->post('/patients', $this->data(['payer_type' => 'corporate']))->assertSessionHasErrors('insurer_id');
        $this->post('/patients', $this->data(['payer_type' => 'corporate', 'insurer_id' => $acme->id]))->assertSessionHasNoErrors();

        $this->assertSame('Acme Co.', Patient::firstOrFail()->insurer_name);
        $this->assertSame($acme->id, Patient::firstOrFail()->insurer_id);
    }

    public function test_only_my_organizations_switched_on_insurers_can_be_chosen(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => true]]);
        $theirs  = \App\Models\Insurer::factory()->create(['company_id' => $this->makeCompany()->id]);
        $off     = \App\Models\Insurer::factory()->create(['company_id' => $company->id, 'is_active' => false]);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company));

        $this->post('/patients', $this->data(['payer_type' => 'insurance', 'insurer_id' => $theirs->id]))->assertSessionHasErrors('insurer_id');
        $this->post('/patients', $this->data(['payer_type' => 'insurance', 'insurer_id' => $off->id]))->assertSessionHasErrors('insurer_id');
        $this->assertSame(0, Patient::count());
    }

    public function test_the_registration_page_offers_the_organizations_insurers(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => true]]);
        \App\Models\Insurer::factory()->create(['company_id' => $company->id, 'name' => 'MedNet']);
        \App\Models\Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Switched off', 'is_active' => false]);
        \App\Models\Insurer::factory()->create(['company_id' => $this->makeCompany()->id, 'name' => 'Elsewhere']);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->get('/patients/create')
            ->assertInertia(fn (Assert $p) => $p->has('insurers', 1)->where('insurers.0.name', 'MedNet'));
    }

    public function test_editing_the_details_never_changes_who_pays(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => true]]);
        $p = $this->patient($company, ['payer_type' => 'insurance', 'insurer_name' => 'MedNet', 'member_number' => 'X']);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))
            ->patch("/patients/{$p->id}", $this->data(['name' => 'Renamed', 'payer_type' => 'cash']))->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $p->fresh()->name);
        $this->assertSame('insurance', $p->fresh()->payer_type, 'the payer is changed with "Change payer", which keeps the history');
        $this->assertSame('MedNet', $p->fresh()->insurer_name);
    }

    // ── duplicates ─────────────────────────────────────────────────────

    public function test_the_same_phone_written_differently_is_found_as_a_duplicate(): void
    {
        $company = $this->makeCompany();
        $existing = $this->patient($company, ['name' => 'Existing One', 'phone' => '0100 123 4567', 'phone_normal' => Patient::normalizePhone('0100 123 4567')]);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))
            ->getJson('/patients/check-duplicate?phone='.urlencode('+20 100 123 4567'))
            ->assertOk()->assertJsonPath('matches.0.id', $existing->id)->assertJsonPath('matches.0.reason', 'phone');
    }

    public function test_duplicates_by_national_id_and_by_name_and_never_the_patient_being_edited(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company, ['name' => 'Karim Nassar', 'national_id' => '29001011234567']);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company));

        $this->getJson('/patients/check-duplicate?national_id=29001011234567')->assertJsonPath('matches.0.reason', 'nid');
        $this->getJson('/patients/check-duplicate?name='.urlencode('karim nassar'))->assertJsonPath('matches.0.reason', 'name');
        $this->getJson('/patients/check-duplicate?national_id=29001011234567&exclude='.$p->id)->assertJsonCount(0, 'matches');
        $this->getJson('/patients/check-duplicate?phone=12')->assertJsonCount(0, 'matches');
    }

    public function test_duplicates_are_only_looked_for_inside_the_organization(): void
    {
        $other = $this->makeCompany();
        $this->patient($other, ['phone' => '0100 123 4567', 'phone_normal' => Patient::normalizePhone('0100 123 4567')]);

        $this->actingAs($this->makeUser(UserRole::Receptionist))->getJson('/patients/check-duplicate?phone=0100%20123%204567')->assertJsonCount(0, 'matches');
    }

    // ── list ───────────────────────────────────────────────────────────

    public function test_the_list_shows_only_my_organization_and_searches_by_name_phone_and_code(): void
    {
        $mine  = $this->makeCompany();
        $other = $this->makeCompany();
        $this->patient($mine, ['name' => 'Hala Samir', 'phone' => '0101 555 0000', 'phone_normal' => '1015550000', 'seq' => 1, 'code' => 'P-10001']);
        $this->patient($mine, ['name' => 'Omar Nabil', 'name_ar' => 'عمر نبيل', 'seq' => 2, 'code' => 'P-10002']);
        $this->patient($other, ['name' => 'Hala Elsewhere']);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $mine));
        $this->get('/patients')->assertInertia(fn (Assert $p) => $p->component('Patients/Index')->has('patients.data', 2)->where('tiles.total', 2));
        $this->get('/patients?q=Hala')->assertInertia(fn (Assert $p) => $p->has('patients.data', 1)->where('patients.data.0.name', 'Hala Samir'));
        $this->get('/patients?q=0101555')->assertInertia(fn (Assert $p) => $p->has('patients.data', 1));
        $this->get('/patients?q=10002')->assertInertia(fn (Assert $p) => $p->has('patients.data', 1)->where('patients.data.0.code', 'P-10002'));
        $this->get('/patients?q='.urlencode('عمر'))->assertInertia(fn (Assert $p) => $p->has('patients.data', 1));
    }

    public function test_a_phone_typed_in_arabic_digits_finds_the_patient_in_every_search(): void
    {
        $company = $this->makeCompany();
        $this->patient($company, ['name' => 'Hala Samir', 'phone' => '0101 555 0000', 'phone_normal' => '1015550000', 'seq' => 1, 'code' => 'P-10001']);
        $this->patient($company, ['name' => 'Omar Nabil', 'phone' => '0122 333 4444', 'phone_normal' => '1223334444', 'seq' => 2, 'code' => 'P-10002']);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        foreach (['٠١٠١٥٥٥٠٠٠٠', '٠١٠١ ٥٥٥ ٠٠٠٠', '01015550000', '+20 101 5550000'] as $typed) {
            $q = urlencode($typed);
            $this->get("/patients?q={$q}")->assertInertia(fn (Assert $p) => $p->has('patients.data', 1)->where('patients.data.0.name', 'Hala Samir'));
            foreach (['/appointments/patients', '/billing/patients', '/lab/patients'] as $url) {
                $this->getJson("{$url}?q={$q}")->assertOk()->assertJsonCount(1, 'patients')->assertJsonPath('patients.0.name', 'Hala Samir');
            }
        }
    }

    public function test_the_payer_filter_and_the_counts(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => true]]);
        $this->patient($company, ['seq' => 1, 'code' => 'P-10001']);
        $this->patient($company, ['seq' => 2, 'code' => 'P-10002', 'payer_type' => 'insurance', 'insurer_name' => 'MedNet']);
        $this->patient($company, ['seq' => 3, 'code' => 'P-10003', 'payer_type' => 'corporate', 'insurer_name' => 'Acme']);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->get('/patients?payer=insurance')
            ->assertInertia(fn (Assert $p) => $p->has('patients.data', 1)->where('counts.all', 3)->where('counts.cash', 1)->where('counts.insurance', 1)->where('tiles.insured', 2));
    }

    public function test_the_branch_switcher_narrows_the_list(): void
    {
        $company = $this->makeCompany();
        $b1 = Branch::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $b2 = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Second']);
        $this->patient($company, ['branch_id' => $b1->id, 'seq' => 1, 'code' => 'P-10001']);
        $this->patient($company, ['branch_id' => $b2->id, 'seq' => 2, 'code' => 'P-10002']);

        $owner = $this->makeUser(UserRole::Owner, $company);
        $this->actingAs($owner)->withSession(['branch_id' => $b2->id])->get('/patients')->assertInertia(fn (Assert $p) => $p->has('patients.data', 1)->where('patients.data.0.code', 'P-10002'));
        $this->withSession(['branch_id' => 0])->get('/patients')->assertInertia(fn (Assert $p) => $p->has('patients.data', 2));
    }

    // ── the profile and clinical privacy ───────────────────────────────

    public function test_clinical_staff_see_the_medical_details_and_the_front_desk_does_not(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company, ['allergies' => 'Penicillin', 'chronic_conditions' => 'Hypertension', 'blood_group' => 'O+']);

        $this->actingAs($this->makeUser(UserRole::Doctor, $company))->get("/patients/{$p->id}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Patients/Show')->where('can_clinical', true)->where('patient.allergies', 'Penicillin')->where('tabs', ['ov', 'tl', 'mh', 'bill', 'doc']));

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->get("/patients/{$p->id}?tab=mh")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('can_clinical', false)->missing('patient.allergies')->missing('patient.blood_group')->where('tabs', ['ov', 'bill'])->where('tab', 'ov'));
    }

    public function test_the_front_desk_cannot_write_clinical_fields(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company, ['allergies' => 'Penicillin']);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->patch("/patients/{$p->id}", $this->data(['allergies' => 'Nothing', 'blood_group' => 'A+']))->assertSessionHasNoErrors();

        $this->assertSame('Penicillin', $p->fresh()->allergies, 'unchanged');
        $this->assertNull($p->fresh()->blood_group);
    }

    public function test_the_doctor_can_write_clinical_fields(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company);

        $this->actingAs($this->makeUser(UserRole::Doctor, $company))->patch("/patients/{$p->id}", $this->data(['allergies' => 'Latex', 'blood_group' => 'B+', 'surgeries' => 'Appendectomy 2014']))->assertSessionHasNoErrors();

        $this->assertSame('Latex', $p->fresh()->allergies);
        $this->assertSame('Appendectomy 2014', $p->fresh()->surgeries);
    }

    public function test_another_organizations_patient_does_not_exist_for_me(): void
    {
        $theirs = $this->patient($this->makeCompany());
        $this->actingAs($this->makeUser(UserRole::Owner));

        $this->get("/patients/{$theirs->id}")->assertNotFound();
        $this->get("/patients/{$theirs->id}/edit")->assertNotFound();
        $this->patch("/patients/{$theirs->id}", $this->data())->assertNotFound();
    }

    public function test_opening_a_patient_is_recorded_once_per_person_per_day(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company);
        $doctor = $this->makeUser(UserRole::Doctor, $company);

        $this->actingAs($doctor)->get("/patients/{$p->id}");
        $this->get("/patients/{$p->id}");
        $this->get("/patients/{$p->id}?tab=mh");

        $this->assertSame(1, AuditLog::where('event', 'patient.viewed')->where('user_id', $doctor->id)->where('subject_id', $p->id)->count());

        $nurse = $this->makeUser(UserRole::Nurse, $company);
        $this->actingAs($nurse)->get("/patients/{$p->id}");
        $this->assertSame(2, AuditLog::where('event', 'patient.viewed')->where('subject_id', $p->id)->count());
    }

    public function test_editing_records_what_changed_and_keeps_the_patient_number(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company, ['seq' => 1, 'code' => 'P-10001', 'name' => 'Old Name']);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->patch("/patients/{$p->id}", $this->data(['name' => 'New Name']))->assertRedirect("/patients/{$p->id}");

        $this->assertSame('New Name', $p->fresh()->name);
        $this->assertSame('P-10001', $p->fresh()->code);
        $this->assertDatabaseHas('audit_logs', ['event' => 'patient.updated', 'subject_id' => $p->id]);
    }

    // ── two people on the same file ────────────────────────────────────

    /** The owner opened the form, the doctor wrote Penicillin, then the owner saved a new address: both stay. */
    public function test_a_box_somebody_else_changed_meanwhile_is_not_put_back(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company, ['name' => 'Salma Adel', 'phone' => '0100 123 4567', 'phone_normal' => '1001234567', 'address' => 'Dokki']);
        $old = $this->data(['phone' => '0100 123 4567', 'allergies' => null, 'address' => 'Dokki']);

        $this->actingAs($this->makeUser(UserRole::Doctor, $company))->patch("/patients/{$p->id}", array_merge($old, ['allergies' => 'Penicillin', 'was' => ['allergies' => '']]))->assertSessionHasNoErrors();
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $this->patch("/patients/{$p->id}", array_merge($old, ['address' => 'Maadi', 'phone' => '0122 333 4444', 'was' => ['address' => 'Dokki', 'phone' => '0100 123 4567']]))->assertSessionHasNoErrors();
        $this->assertSame(['Penicillin', 'Maadi', '0122 333 4444', '1223334444'], array_values($p->fresh()->only(['allergies', 'address', 'phone', 'phone_normal'])));

        // an older form that did not touch the phone brings neither the phone nor its search form back
        $this->patch("/patients/{$p->id}", array_merge($old, ['email' => 'salma@example.com', 'was' => ['email' => '']]))->assertSessionHasNoErrors();
        $this->assertSame(['0122 333 4444', '1223334444', 'salma@example.com'], array_values($p->fresh()->only(['phone', 'phone_normal', 'email'])));

        // a page opened before this existed replaces everything, as before
        $this->patch("/patients/{$p->id}", $old)->assertSessionHasNoErrors();
        $this->assertSame([null, 'Dokki'], array_values($p->fresh()->only(['allergies', 'address'])));
    }

    public function test_the_same_box_changed_by_two_people_is_refused_once_and_says_what_it_holds_now(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company, ['allergies' => 'Penicillin', 'date_of_birth' => '1995-02-01', 'gender' => 'F']);
        $this->actingAs($this->makeUser(UserRole::Doctor, $company));
        $send = fn (array $over, array $was) => $this->from("/patients/{$p->id}/edit")->patch("/patients/{$p->id}", $this->data($over + ['was' => $was]));

        $send(['allergies' => 'Latex', 'address' => 'Maadi'], ['allergies' => '', 'address' => ''])
            ->assertSessionHasErrors(['allergies' => __('ui.pt_changed_meanwhile', ['now' => 'Penicillin']), 'clash' => 'allergies']);
        $this->assertSame(['Penicillin', null], [$p->fresh()->allergies, $p->fresh()->address], 'refused as a whole');

        $send(['allergies' => 'Penicillin, latex', 'address' => 'Maadi'], ['allergies' => 'Penicillin', 'address' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['Penicillin, latex', 'Maadi'], array_values($p->fresh()->only(['allergies', 'address'])));

        // a date is compared as a day, an emptied box is said as a dash, and for the gender the later one stays
        $send(['date_of_birth' => '1996-02-01', 'gender' => 'M'], ['date_of_birth' => '1995-02-01', 'gender' => 'F'])->assertSessionHasNoErrors();
        $this->assertSame(['1996-02-01', 'M'], [$p->fresh()->date_of_birth->toDateString(), $p->fresh()->gender]);
        $p->update(['address' => null]);
        $send(['address' => 'Giza'], ['address' => 'Maadi'])->assertSessionHasErrors(['address' => __('ui.pt_changed_meanwhile', ['now' => '—'])]);
    }

    /** Text copied from a file can carry a direction mark nobody sees, and the form takes it off what is sent. */
    public function test_a_name_with_an_invisible_mark_can_be_corrected(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company, ['name' => "\u{200F}محمد علي"]);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company));

        $this->patch("/patients/{$p->id}", $this->data(['name' => 'محمد علي حسن', 'was' => ['name' => "\u{200F}محمد علي"]]))->assertSessionHasNoErrors();
        $this->assertSame('محمد علي حسن', $p->fresh()->name);
        $this->patch("/patients/{$p->id}", $this->data(['name' => 'محمود', 'was' => ['name' => 'محمد علي']]))->assertSessionHasErrors('name');
    }

    public function test_the_front_desk_never_reads_an_allergy_in_the_reason_of_a_refusal(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company, ['allergies' => 'Penicillin']);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))
            ->patch("/patients/{$p->id}", $this->data(['allergies' => 'x', 'no_known_allergies' => true, 'was' => ['allergies' => '', 'no_known_allergies' => false]]))->assertSessionHasNoErrors();
        $this->assertSame(['Penicillin', false], array_values($p->fresh()->only(['allergies', 'no_known_allergies'])));
    }

    // ── asked about allergies or not ───────────────────────────────────

    public function test_asked_and_none_known_is_kept_and_a_written_allergy_always_wins(): void
    {
        $company = $this->makeCompany();
        $doctor = $this->makeUser(UserRole::Doctor, $company);
        $this->actingAs($doctor)->post('/patients', $this->data(['no_known_allergies' => true]))->assertSessionHasNoErrors();
        $p = Patient::firstOrFail();
        $this->assertTrue($p->no_known_allergies);
        foreach (["/patients/{$p->id}", "/patients/{$p->id}/edit"] as $page) {
            $this->get($page)->assertInertia(fn (Assert $a) => $a->where('patient.no_known_allergies', true));
        }

        $this->patch("/patients/{$p->id}", $this->data(['allergies' => 'Latex', 'was' => ['allergies' => '']]))->assertSessionHasNoErrors();
        $this->assertFalse($p->fresh()->no_known_allergies, 'somebody wrote one');
        $this->patch("/patients/{$p->id}", $this->data(['no_known_allergies' => true, 'was' => ['no_known_allergies' => false]]))->assertSessionHasNoErrors();
        $this->assertSame(['Latex', false], array_values($p->fresh()->only(['allergies', 'no_known_allergies'])), 'ticked on a page that did not show it yet');

        $this->patch("/patients/{$p->id}", $this->data(['allergies' => '', 'no_known_allergies' => true, 'was' => ['allergies' => 'Latex', 'no_known_allergies' => false]]))->assertSessionHasNoErrors();
        $this->assertTrue($p->fresh()->no_known_allergies);

        $this->post('/patients', $this->data(['name' => 'Omar', 'phone' => '0111 222 3333', 'allergies' => 'Aspirin', 'no_known_allergies' => true]))->assertSessionHasNoErrors();
        $this->assertFalse(Patient::where('name', 'Omar')->firstOrFail()->no_known_allergies);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->get("/patients/{$p->id}")->assertInertia(fn (Assert $a) => $a->missing('patient.no_known_allergies'));
        $this->get("/patients/{$p->id}/edit")->assertInertia(fn (Assert $a) => $a->missing('patient.no_known_allergies'));
    }

    // ── what is typed ──────────────────────────────────────────────────

    public function test_a_phone_needs_six_digits_and_an_old_one_never_blocks_the_file(): void
    {
        $company = $this->makeCompany();
        $this->actingAs($this->makeUser(UserRole::Doctor, $company));

        foreach (['no phone', '12345', '٠١٢٣٤'] as $bad) {
            $this->post('/patients', $this->data(['phone' => $bad]))->assertSessionHasErrors(['phone' => __('ui.pt_phone_digits')]);
        }
        $this->post('/patients', $this->data(['phone' => '٠١٠٠ ٥٥٥ ١٢١٢']))->assertSessionHasNoErrors();

        $p = $this->patient($company, ['phone' => 'no phone']);
        $this->patch("/patients/{$p->id}", $this->data(['phone' => 'no phone', 'allergies' => 'Latex']))->assertSessionHasNoErrors();
        $this->assertSame('Latex', $p->fresh()->allergies);
        $this->patch("/patients/{$p->id}", $this->data(['phone' => 'still none']))->assertSessionHasErrors('phone');
    }

    public function test_a_box_sent_as_a_list_is_refused_like_any_other_wrong_value(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => true]]);
        $p = $this->patient($company);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->post('/patients', $this->data(['phone' => ['0100 123 4567']]))->assertSessionHasErrors('phone');
        $this->patch("/patients/{$p->id}", $this->data(['phone' => ['0100 123 4567']]))->assertSessionHasErrors('phone');
        $this->patch("/patients/{$p->id}", $this->data(['phone' => ['0100 123 4567'], 'was' => ['phone' => ['x']]]))->assertSessionHasErrors('phone');
        $this->patch("/patients/{$p->id}", $this->data(['was' => 'nonsense']))->assertSessionHasNoErrors();
        $this->assertSame(1, Patient::count());
    }

    /** Nonsense about an insurer is refused when an insurer pays, and thrown away unread when the patient pays himself. */
    public function test_the_insurer_boxes_are_checked_when_an_insurer_pays_and_never_stored_otherwise(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => true]]);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $wrong = ['insurer_id' => 'abc', 'member_number' => ['x'], 'card_expiry' => 'soon'];

        foreach (['insurance', 'corporate'] as $type) {
            $this->post('/patients', $this->data(['payer_type' => $type] + $wrong))->assertSessionHasErrors(['insurer_id', 'member_number', 'card_expiry']);
        }
        $this->post('/patients', $this->data(['payer_type' => ['insurance']] + $wrong))->assertSessionHasErrors('payer_type');
        $this->assertSame(0, Patient::count());

        $this->post('/patients', $this->data(['payer_type' => 'cash'] + $wrong))->assertSessionHasNoErrors();
        $p = Patient::firstOrFail();
        $this->patch("/patients/{$p->id}", $this->data(['payer_type' => 'insurance'] + $wrong))->assertSessionHasNoErrors();
        $this->assertSame(['cash', null, null, null, null], array_values($p->fresh()->only(['payer_type', 'insurer_id', 'insurer_name', 'member_number', 'card_expiry'])));
    }

    public function test_a_blood_group_is_only_the_two_letters_without_a_mark(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company);
        $this->actingAs($this->makeUser(UserRole::Doctor, $company));

        $this->patch("/patients/{$p->id}", $this->data(['blood_group' => "A\u{200E}-"]))->assertSessionHasErrors('blood_group');
        $this->patch("/patients/{$p->id}", $this->data(['blood_group' => 'A-']))->assertSessionHasNoErrors();
        $this->assertSame('A-', $p->fresh()->blood_group);
    }

    public function test_the_insurer_has_its_arabic_name_on_the_list_and_the_file_without_a_question_per_row(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => true]]);
        $insurer = \App\Models\Insurer::factory()->create(['company_id' => $company->id, 'name' => 'MedNet Egypt', 'name_ar' => 'ميدنت مصر', 'type' => 'insurance']);
        $insured = ['payer_type' => 'insurance', 'insurer_id' => $insurer->id, 'insurer_name' => 'MedNet Egypt'];
        $p = $this->patient($company, $insured);
        $this->actingAs($this->makeUser(UserRole::Doctor, $company));

        $count = function (string $url) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->get($url)->assertOk();

            return count(DB::getQueryLog());
        };
        $count('/patients');
        $one = $count('/patients');
        $this->get('/patients')->assertInertia(fn (Assert $a) => $a->where('patients.data.0.insurer_name_ar', 'ميدنت مصر'));
        $this->get("/patients/{$p->id}")->assertInertia(fn (Assert $a) => $a->where('patient.insurer_name_ar', 'ميدنت مصر')->where('payers.0.insurer_name_ar', 'ميدنت مصر'));

        \App\Models\PatientPayer::create(['company_id' => $company->id, 'patient_id' => $p->id, 'starts_on' => '2026-01-01'] + $insured);
        $this->get("/patients/{$p->id}")->assertInertia(fn (Assert $a) => $a->where('payers.0.insurer_name_ar', 'ميدنت مصر'));

        foreach (range(1, 6) as $i) {
            $this->patient($company, $insured);
        }
        $this->assertSame($one, $count('/patients'));
        $this->patient($company, ['payer_type' => 'insurance', 'insurer_name' => 'Old name only']);
        $this->get('/patients')->assertInertia(fn (Assert $a) => $a->where('patients.data.0.insurer_name_ar', null)->where('patients.data.0.insurer_name', 'Old name only'));
    }

    public function test_the_file_and_the_list_say_the_age_of_a_baby_in_months(): void
    {
        $company = $this->makeCompany();
        $p = $this->patient($company, ['date_of_birth' => now()->subMonths(3)->subDays(2)->toDateString()]);
        $this->actingAs($this->makeUser(UserRole::Doctor, $company))->get("/patients/{$p->id}")->assertInertia(fn (Assert $a) => $a->where('patient.age', 0)->where('patient.age_in', ['n' => 3, 'unit' => 'month']));
        $this->get('/patients')->assertInertia(fn (Assert $a) => $a->where('patients.data.0.age_in.unit', 'month'));
    }

    // ── documents ──────────────────────────────────────────────────────

    public function test_clinical_staff_can_upload_download_and_remove_documents(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $p = $this->patient($company);
        $doctor = $this->makeUser(UserRole::Doctor, $company);

        $this->actingAs($doctor)->post("/patients/{$p->id}/documents", ['file' => UploadedFile::fake()->create('cbc-report.pdf', 120, 'application/pdf')])->assertSessionHasNoErrors();

        $doc = PatientDocument::firstOrFail();
        $this->assertSame('cbc-report.pdf', $doc->name);
        $this->assertSame($company->id, $doc->company_id);
        Storage::disk('local')->assertExists($doc->path);
        $this->assertStringStartsWith("companies/{$company->id}/patients/{$p->id}/", $doc->path);

        $this->get("/patients/{$p->id}/documents/{$doc->id}")->assertOk()->assertDownload('cbc-report.pdf');

        $this->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page->has('documents', 1));

        $this->delete("/patients/{$p->id}/documents/{$doc->id}")->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($doc->path);
        $this->assertSame(0, PatientDocument::count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'patient.document_removed']);
    }

    public function test_the_front_desk_cannot_touch_documents(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $p = $this->patient($company);
        $desk = $this->makeUser(UserRole::Receptionist, $company);

        $this->actingAs($desk)->post("/patients/{$p->id}/documents", ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertForbidden();

        $doc = PatientDocument::create(['company_id' => $company->id, 'patient_id' => $p->id, 'name' => 'x.pdf', 'path' => 'x', 'size' => 1]);
        $this->get("/patients/{$p->id}/documents/{$doc->id}")->assertForbidden();
        $this->delete("/patients/{$p->id}/documents/{$doc->id}")->assertForbidden();
    }

    public function test_only_safe_file_types_and_sizes_are_accepted(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $p = $this->patient($company);
        $this->actingAs($this->makeUser(UserRole::Doctor, $company));

        $this->post("/patients/{$p->id}/documents", ['file' => UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload')])->assertSessionHasErrors('file');
        $this->post("/patients/{$p->id}/documents", ['file' => UploadedFile::fake()->create('huge.pdf', 20000, 'application/pdf')])->assertSessionHasErrors('file');
        $this->post("/patients/{$p->id}/documents", [])->assertSessionHasErrors('file');
        $this->assertSame(0, PatientDocument::count());
    }

    public function test_a_document_cannot_be_reached_through_another_patient(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $one = $this->patient($company);
        $two = $this->patient($company);
        $doc = PatientDocument::create(['company_id' => $company->id, 'patient_id' => $one->id, 'name' => 'a.pdf', 'path' => 'a', 'size' => 1]);

        $this->actingAs($this->makeUser(UserRole::Doctor, $company))->get("/patients/{$two->id}/documents/{$doc->id}")->assertNotFound();
    }

    public function test_deleting_an_organization_removes_its_patients_and_their_files(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany(['name' => 'Doomed']);
        $p = $this->patient($company);
        $this->actingAs($this->makeUser(UserRole::Doctor, $company))->post("/patients/{$p->id}/documents", ['file' => UploadedFile::fake()->create('r.pdf', 10, 'application/pdf')]);
        $path = PatientDocument::firstOrFail()->path;
        Storage::disk('local')->assertExists($path);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('patients')->where('company_id', $company->id)->count());
        $this->assertSame(0, DB::table('patient_documents')->where('company_id', $company->id)->count());
        Storage::disk('local')->assertMissing($path);
    }

    public function test_people_who_already_had_a_stored_list_keep_clinical_access_after_the_upgrade(): void
    {
        // The new "Clinical record" permission is on for clinical staff by role …
        $doctor = $this->makeUser(UserRole::Doctor, null, ['permissions' => ['patients', 'clinical']]);
        $this->assertTrue(\App\Support\Navigation::can($doctor, 'clinical'));

        // … and off for the front desk, even if the Organization Admin ticks other screens for them.
        $desk = $this->makeUser(UserRole::Receptionist, null, ['permissions' => ['patients', 'appointments']]);
        $this->assertFalse(\App\Support\Navigation::can($desk, 'clinical'));

        // The Organization Admin can always.
        $this->assertTrue(\App\Support\Navigation::can($this->makeUser(UserRole::Owner), 'clinical'));
    }

    public function test_the_clinical_permission_can_be_ticked_for_a_person_on_the_user_page(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/users', [
            'name' => 'Nurse Nadia', 'email' => 'nadia@clinic.test', 'role' => 'nurse', 'language' => 'en',
            'password' => 'Strong#Pass1', 'password_confirmation' => 'Strong#Pass1', 'permissions' => ['patients', 'clinical'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['patients', 'clinical'], User::where('email', 'nadia@clinic.test')->firstOrFail()->permissions);
    }
}

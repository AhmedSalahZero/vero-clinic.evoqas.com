<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\Patient;
use App\Models\QueueEntry;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitDiagnosis;
use App\Models\VisitPrescription;
use App\Models\VisitService;
use App\Models\VisitVital;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Phase 4, step 5 — the visit. "Now" is frozen at Monday 2 Nov 2026, 10:00. */
class VisitsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->company = $this->makeCompany();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function doctor(): User
    {
        return $this->makeUser(UserRole::Doctor, $this->company);
    }

    private function patient(array $over = []): Patient
    {
        return Patient::factory()->create(array_merge(['company_id' => $this->company->id, 'date_of_birth' => '1980-01-01'], $over));
    }

    private function entry(User $doctor, Patient $patient, string $status = 'inconsult', array $over = []): QueueEntry
    {
        return QueueEntry::create(array_merge([
            'company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'queue_date' => '2026-11-02',
            'status' => $status, 'arrived_at' => '2026-11-02 09:30:00',
        ], $over));
    }

    /** A visit in progress: the patient has been sent to the doctor and the doctor opened it. */
    private function visit(?User $doctor = null, ?Patient $patient = null, string $status = 'inconsult'): Visit
    {
        $doctor ??= $this->doctor();
        $patient ??= $this->patient();

        return Visit::create([
            'company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-02', 'status' => 'open',
            'queue_entry_id' => $this->entry($doctor, $patient, $status)->id,
        ]);
    }

    private function nurse(): User
    {
        return $this->makeUser(UserRole::Nurse, $this->company);
    }

    // ── who ────────────────────────────────────────────────────────────

    public function test_only_people_with_the_clinical_record_may_open_a_visit(): void
    {
        $visit = $this->visit();

        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Doctor, UserRole::Nurse] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get("/visits/{$visit->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Visits/Show'));
        }
        foreach ([UserRole::Receptionist, UserRole::Cashier, UserRole::Accountant] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get("/visits/{$visit->id}")->assertForbidden();
        }

        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company, ['permissions' => ['patients', 'clinical']]))->get("/visits/{$visit->id}")->assertOk();
    }

    public function test_the_front_desk_cannot_open_or_change_a_visit_in_any_way(): void
    {
        $visit = $this->visit();
        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company));

        $this->post("/queue/{$visit->queue_entry_id}/visit")->assertForbidden();
        $this->patchJson("/visits/{$visit->id}", ['plan' => 'x'])->assertForbidden();
        $this->post("/visits/{$visit->id}/vitals", ['pulse' => 70])->assertForbidden();
        $this->post("/visits/{$visit->id}/diagnoses", ['name' => 'x'])->assertForbidden();
        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => []])->assertForbidden();
        $this->post("/visits/{$visit->id}/finish")->assertForbidden();
        $this->getJson('/diagnoses/search?q=a')->assertForbidden();
        $this->getJson('/drugs/search?q=am')->assertForbidden();
    }

    public function test_another_organizations_visit_does_not_exist_for_me(): void
    {
        $other = Company::factory()->create();
        $theirs = Visit::create(['company_id' => $other->id, 'patient_id' => Patient::factory()->create(['company_id' => $other->id])->id, 'doctor_id' => $this->makeUser(UserRole::Doctor, $other)->id, 'visit_date' => '2026-11-02']);
        $this->actingAs($this->doctor());

        $this->get("/visits/{$theirs->id}")->assertNotFound();
        $this->patchJson("/visits/{$theirs->id}", ['plan' => 'x'])->assertNotFound();
        $this->post("/visits/{$theirs->id}/finish")->assertNotFound();
    }

    // ── starting ───────────────────────────────────────────────────────

    public function test_opening_from_the_queue_starts_the_visit_once_and_carries_the_service_over(): void
    {
        $doctor = $this->doctor();
        $service = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'ECG', 'price' => 300]);
        $appointment = Appointment::factory()->at('2026-11-02 09:30')->create(['company_id' => $this->company->id, 'doctor_id' => $doctor->id, 'patient_id' => ($p = $this->patient())->id]);
        $entry = $this->entry($doctor, $p, 'inconsult', ['service_id' => $service->id, 'appointment_id' => $appointment->id]);

        $this->actingAs($doctor)->post("/queue/{$entry->id}/visit")->assertRedirect();

        $visit = Visit::firstOrFail();
        $this->assertSame($p->id, $visit->patient_id);
        $this->assertSame($doctor->id, $visit->doctor_id);
        $this->assertSame($entry->id, $visit->queue_entry_id);
        $this->assertSame($appointment->id, $visit->appointment_id);
        $this->assertSame('open', $visit->status);
        $this->assertSame('2026-11-02', $visit->visit_date->toDateString());
        $this->assertSame($this->company->id, $visit->company_id);

        $line = VisitService::firstOrFail();
        $this->assertSame('ECG', $line->name);
        $this->assertEquals(300, $line->unit_price);
        $this->assertSame(1, $line->quantity);
        $this->assertDatabaseHas('audit_logs', ['event' => 'visit.started', 'company_id' => $this->company->id, 'subject_id' => $visit->id]);

        Cache::flush();
        $this->post("/queue/{$entry->id}/visit")->assertRedirect(route('visits.show', $visit));
        $this->assertSame(1, Visit::count(), 'opening again does not start a second visit');
        $this->assertSame(1, VisitService::count());
    }

    public function test_a_nurse_opens_the_visit_at_the_vitals_stage_and_someone_who_left_cannot(): void
    {
        $doctor = $this->doctor();
        $waiting = $this->entry($doctor, $this->patient(), 'vitals');
        $left = $this->entry($doctor, $this->patient(), 'left');
        $this->actingAs($this->nurse());

        $this->post("/queue/{$waiting->id}/visit")->assertRedirect();
        $this->post("/queue/{$left->id}/visit")->assertNotFound();
        $this->assertSame(1, Visit::count());
    }

    public function test_the_visit_page_carries_the_patient_the_previous_visit_and_the_settings(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient(['allergies' => 'Penicillin']);
        $old = Visit::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-09-15', 'status' => 'finished', 'chief_complaint' => 'Cough']);
        VisitDiagnosis::create(['company_id' => $this->company->id, 'visit_id' => $old->id, 'name' => 'Allergic rhinitis']);
        $visit = $this->visit($doctor, $p);

        $this->actingAs($doctor)->get("/visits/{$visit->id}?tab=r")->assertInertia(fn (Assert $page) => $page
            ->where('tab', 'r')->where('visit.status', 'open')->where('visit.queue_status', 'inconsult')->where('patient.allergies', 'Penicillin')
            ->where('previous.date', '2026-09-15')->where('previous.diagnoses', ['Allergic rhinitis'])
            ->where('features.lab', true)->has('follow_up_choices', 5)->has('sick_leave_choices')->where('vitals', null));

        $this->get("/visits/{$visit->id}?tab=nonsense")->assertInertia(fn (Assert $page) => $page->where('tab', 'c'));
    }

    // ── notes ──────────────────────────────────────────────────────────

    public function test_the_notes_are_saved_as_the_doctor_types(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);

        $this->actingAs($doctor)->patchJson("/visits/{$visit->id}", [
            'chief_complaint' => 'Morning headache', 'examination' => 'Alert, chest clear', 'plan' => 'Low-salt diet', 'follow_up_days' => 30, 'sick_leave_days' => 2,
        ])->assertOk()->assertJsonPath('saved_at', '10:00');

        $visit->refresh();
        $this->assertSame('Morning headache', $visit->chief_complaint);
        $this->assertSame('Alert, chest clear', $visit->examination);
        $this->assertSame('Low-salt diet', $visit->plan);
        $this->assertSame(30, $visit->follow_up_days);
        $this->assertSame(2, $visit->sick_leave_days);

        $this->patchJson("/visits/{$visit->id}", ['chief_complaint' => 'x', 'follow_up_days' => null, 'sick_leave_days' => null])->assertOk();
        $this->assertNull($visit->fresh()->follow_up_days, 'no follow-up');
        $this->assertSame(0, $visit->fresh()->sick_leave_days, 'no sick leave');
    }

    public function test_the_notes_rules(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $this->actingAs($doctor);

        $this->patchJson("/visits/{$visit->id}", ['follow_up_days' => 0])->assertStatus(422);
        $this->patchJson("/visits/{$visit->id}", ['follow_up_days' => 400])->assertStatus(422);
        $this->patchJson("/visits/{$visit->id}", ['sick_leave_days' => 91])->assertStatus(422);
        $this->patchJson("/visits/{$visit->id}", ['chief_complaint' => str_repeat('a', 5001)])->assertStatus(422);
    }

    // ── vitals ─────────────────────────────────────────────────────────

    public function test_the_nurse_records_vitals_and_the_page_shows_them_with_marks_and_the_bmi(): void
    {
        $visit = $this->visit();
        $nurse = $this->nurse();

        $this->actingAs($nurse)->post("/visits/{$visit->id}/vitals", [
            'bp_systolic' => 148, 'bp_diastolic' => 92, 'pulse' => 76, 'temperature' => 36.8, 'spo2' => 98, 'weight' => 82, 'height' => 173,
        ])->assertSessionHasNoErrors();

        $v = VisitVital::firstOrFail();
        $this->assertSame($visit->id, $v->visit_id);
        $this->assertSame($visit->patient_id, $v->patient_id);
        $this->assertSame($nurse->id, $v->taken_by);
        $this->assertSame('2026-11-02 10:00:00', $v->taken_at->toDateTimeString());
        $this->assertDatabaseHas('audit_logs', ['event' => 'visit.vitals', 'subject_id' => $visit->id]);

        $this->get("/visits/{$visit->id}")->assertInertia(fn (Assert $p) => $p
            ->where('vitals.bp_systolic', 148)->where('vitals.bmi', 27.4)->where('vitals.by', $nurse->name)->where('vitals.at', '10:00')
            ->where('vitals.flags.bp', 'warn')->where('vitals.flags.pulse', 'ok')->where('vitals.flags.temperature', 'ok')->where('vitals.flags.spo2', 'ok')->where('vitals.flags.bmi', 'warn'));
    }

    public function test_recording_again_corrects_the_set_and_only_one_set_is_kept(): void
    {
        $visit = $this->visit();
        $this->actingAs($this->nurse());

        $this->post("/visits/{$visit->id}/vitals", ['pulse' => 76, 'weight' => 82, 'height' => 173])->assertSessionHasNoErrors();
        Cache::flush();
        $this->post("/visits/{$visit->id}/vitals", ['pulse' => 88])->assertSessionHasNoErrors();

        $this->assertSame(1, VisitVital::count());
        $v = VisitVital::firstOrFail();
        $this->assertSame(88, $v->pulse);
        $this->assertNull($v->weight, 'what was left out of the second recording is cleared with it');
    }

    public function test_children_get_no_marks(): void
    {
        $visit = $this->visit(null, $this->patient(['date_of_birth' => '2020-01-01']));
        $this->actingAs($this->nurse())->post("/visits/{$visit->id}/vitals", ['pulse' => 130, 'temperature' => 39.0])->assertSessionHasNoErrors();

        $this->get("/visits/{$visit->id}")->assertInertia(fn (Assert $p) => $p->where('vitals.flags.pulse', null)->where('vitals.flags.temperature', null));
    }

    public function test_the_vitals_rules(): void
    {
        $visit = $this->visit();
        $this->actingAs($this->nurse());

        $this->post("/visits/{$visit->id}/vitals", [])->assertSessionHasErrors('bp_systolic');
        $this->post("/visits/{$visit->id}/vitals", ['bp_systolic' => 120])->assertSessionHasErrors('bp_diastolic');
        $this->post("/visits/{$visit->id}/vitals", ['bp_diastolic' => 80])->assertSessionHasErrors('bp_diastolic');
        $this->post("/visits/{$visit->id}/vitals", ['bp_systolic' => 80, 'bp_diastolic' => 90])->assertSessionHasErrors('bp_diastolic');
        $this->post("/visits/{$visit->id}/vitals", ['pulse' => 400])->assertSessionHasErrors('pulse');
        $this->post("/visits/{$visit->id}/vitals", ['temperature' => 90])->assertSessionHasErrors('temperature');
        $this->post("/visits/{$visit->id}/vitals", ['spo2' => 120])->assertSessionHasErrors('spo2');
        $this->post("/visits/{$visit->id}/vitals", ['weight' => 0])->assertSessionHasErrors('weight');
        $this->post("/visits/{$visit->id}/vitals", ['height' => 500])->assertSessionHasErrors('height');
        $this->assertSame(0, VisitVital::count());
    }

    // ── diagnosis, built by the doctors ────────────────────────────────

    public function test_a_doctor_writes_a_diagnosis_and_it_joins_the_organizations_list(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);

        $this->actingAs($doctor)->post("/visits/{$visit->id}/diagnoses", ['name' => '  Essential   Hypertension ', 'code' => 'I10'])->assertSessionHasNoErrors();

        $dx = Diagnosis::firstOrFail();
        $this->assertSame('Essential Hypertension', $dx->name);
        $this->assertSame('essential hypertension', $dx->key);
        $this->assertSame('I10', $dx->code);
        $this->assertSame(1, $dx->uses);
        $this->assertSame($this->company->id, $dx->company_id);
        $this->assertSame($doctor->id, $dx->created_by);

        $row = VisitDiagnosis::firstOrFail();
        $this->assertSame($visit->id, $row->visit_id);
        $this->assertSame($dx->id, $row->diagnosis_id);
        $this->assertSame('Essential Hypertension', $row->name);
        $this->get("/visits/{$visit->id}")->assertInertia(fn (Assert $p) => $p->has('diagnoses', 1)->where('diagnoses.0.code', 'I10'));
    }

    public function test_the_same_diagnosis_written_another_way_is_the_same_entry_and_is_not_added_twice_to_a_visit(): void
    {
        $doctor = $this->doctor();
        $first = $this->visit($doctor);
        $second = $this->visit($doctor);
        $this->actingAs($doctor);

        $this->post("/visits/{$first->id}/diagnoses", ['name' => 'Essential hypertension']);
        Cache::flush();
        $this->post("/visits/{$first->id}/diagnoses", ['name' => 'ESSENTIAL HYPERTENSION']);       // again on the same visit: nothing new
        Cache::flush();
        $this->post("/visits/{$second->id}/diagnoses", ['name' => 'essential  hypertension', 'code' => 'I10']);   // another visit, written differently

        $this->assertSame(1, Diagnosis::count(), 'one entry in the list');
        $this->assertSame(2, Diagnosis::firstOrFail()->uses);
        $this->assertSame('Essential hypertension', Diagnosis::firstOrFail()->name, 'the first spelling is kept');
        $this->assertSame('I10', Diagnosis::firstOrFail()->code, 'a code added later is kept for the next doctor');
        $this->assertSame(1, VisitDiagnosis::where('visit_id', $first->id)->count());
        $this->assertSame(1, VisitDiagnosis::where('visit_id', $second->id)->count());
    }

    public function test_removing_a_diagnosis_from_a_visit_keeps_it_in_the_list(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $this->actingAs($doctor)->post("/visits/{$visit->id}/diagnoses", ['name' => 'Migraine']);
        $row = VisitDiagnosis::firstOrFail();

        $this->delete("/visits/{$visit->id}/diagnoses/{$row->id}")->assertSessionHasNoErrors();

        $this->assertSame(0, VisitDiagnosis::count());
        $this->assertSame(1, Diagnosis::count(), 'the list remembers it for the next doctor');
        $this->assertSame(0, Diagnosis::firstOrFail()->uses);
    }

    public function test_the_doctors_list_is_offered_while_typing_most_used_first_and_only_my_organizations(): void
    {
        $this->company->forceFill([])->save();
        foreach ([['Hypertension', 'I10', 9], ['Hypotension', null, 2], ['Migraine', 'G43', 5], ['Hypothyroidism', 'E03', 4]] as [$name, $code, $uses]) {
            Diagnosis::create(['company_id' => $this->company->id, 'name' => $name, 'key' => Diagnosis::keyFor($name), 'code' => $code, 'uses' => $uses]);
        }
        $other = Company::factory()->create();
        Diagnosis::create(['company_id' => $other->id, 'name' => 'Hypertension elsewhere', 'key' => 'hypertension elsewhere', 'uses' => 99]);
        $this->actingAs($this->doctor());

        $names = fn (string $q) => collect($this->getJson('/diagnoses/search?q='.urlencode($q))->assertOk()->json('diagnoses'))->pluck('name')->all();

        $this->assertSame(['Hypertension', 'Hypothyroidism', 'Hypotension'], $names('Hyp'));
        $this->assertSame(['Migraine'], $names('G43'), 'by code too');
        $this->assertSame(['Hypertension', 'Migraine', 'Hypothyroidism', 'Hypotension'], $names(''), 'nothing typed: the most used');
    }

    public function test_a_diagnosis_needs_words(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $this->actingAs($doctor);

        $this->post("/visits/{$visit->id}/diagnoses", ['name' => '   '])->assertSessionHasErrors('name');
        $this->post("/visits/{$visit->id}/diagnoses", ['name' => str_repeat('a', 201)])->assertSessionHasErrors('name');
        $this->assertSame(0, Diagnosis::count());
    }

    // ── prescription ───────────────────────────────────────────────────

    public function test_the_prescription_is_saved_whole_and_replaced_each_time(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $this->actingAs($doctor);

        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [
            ['drug' => 'Amlodipine 5 mg', 'dose' => '1 tab', 'frequency' => 'Once daily', 'duration' => '30 days'],
            ['drug' => 'Paracetamol', 'dose' => '500 mg', 'frequency' => 'When needed', 'duration' => null],
        ]])->assertOk();

        $this->assertSame(['Amlodipine 5 mg', 'Paracetamol'], VisitPrescription::orderBy('sort')->pluck('drug')->all());
        $this->assertSame($this->company->id, VisitPrescription::firstOrFail()->company_id);

        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => 'Paracetamol']]])->assertOk();
        $this->assertSame(['Paracetamol'], VisitPrescription::pluck('drug')->all());

        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => []])->assertOk();
        $this->assertSame(0, VisitPrescription::count());
    }

    public function test_the_allergy_alert_is_raised_for_a_drug_of_the_same_family(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor, $this->patient(['allergies' => 'Penicillin']));
        $this->actingAs($doctor);

        $r = $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => 'Paracetamol'], ['drug' => 'Amoxicillin 500 mg'], ['drug' => 'Augmentin']]])->assertOk();

        $this->assertSame([['type' => 'family', 'word' => 'penicillin']], $r->json('alerts.1'));
        $this->assertNotNull($r->json('alerts.2'));
        $this->assertNull($r->json('alerts.0'), 'the safe drug has no alert');

        $this->get("/visits/{$visit->id}?tab=r")->assertInertia(fn (Assert $p) => $p->where('alerts.1.0.type', 'family')->has('alerts', 2));
    }

    public function test_no_alert_for_a_patient_with_no_allergy_and_a_prescription_is_never_blocked(): void
    {
        $doctor = $this->doctor();
        $clean = $this->visit($doctor, $this->patient(['allergies' => null]));
        $allergic = $this->visit($doctor, $this->patient(['allergies' => 'Penicillin']));
        $this->actingAs($doctor);

        $this->putJson("/visits/{$clean->id}/prescriptions", ['items' => [['drug' => 'Amoxicillin']]])->assertOk()->assertJsonPath('alerts', []);
        $this->putJson("/visits/{$allergic->id}/prescriptions", ['items' => [['drug' => 'Amoxicillin']]])->assertOk();   // an alert, not a block
        $this->assertSame(2, VisitPrescription::count());
    }

    public function test_the_prescription_rules(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $this->actingAs($doctor);

        $this->putJson("/visits/{$visit->id}/prescriptions", [])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => '']]])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => str_repeat('a', 151)]]])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => array_fill(0, 31, ['drug' => 'x'])])->assertStatus(422);
    }

    public function test_the_doctors_own_drug_list_is_offered_while_typing(): void
    {
        $doctor = $this->doctor();
        $v1 = $this->visit($doctor);
        $v2 = $this->visit($doctor);
        $this->actingAs($doctor);
        $this->putJson("/visits/{$v1->id}/prescriptions", ['items' => [['drug' => 'Amlodipine 5 mg'], ['drug' => 'Amoxicillin 500 mg']]]);
        $this->putJson("/visits/{$v2->id}/prescriptions", ['items' => [['drug' => 'amlodipine 5 MG']]]);

        $other = Company::factory()->create();
        $otherVisit = Visit::create(['company_id' => $other->id, 'patient_id' => Patient::factory()->create(['company_id' => $other->id])->id, 'doctor_id' => $this->makeUser(UserRole::Doctor, $other)->id, 'visit_date' => '2026-11-02']);
        VisitPrescription::create(['company_id' => $other->id, 'visit_id' => $otherVisit->id, 'drug' => 'Amlodipine elsewhere']);

        $found = $this->getJson('/drugs/search?q=aml')->assertOk()->json('drugs');
        $this->assertCount(1, $found, 'two spellings of the same drug are one suggestion');
        $this->assertSame('amlodipine 5 mg', mb_strtolower($found[0]));
        $this->assertSame([], $this->getJson('/drugs/search?q=a')->json('drugs'), 'too short');
    }

    public function test_printing_a_prescription_is_recorded(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);

        $this->actingAs($doctor)->postJson("/visits/{$visit->id}/prescription/printed")->assertOk();

        $this->assertDatabaseHas('audit_logs', ['event' => 'visit.rx_printed', 'subject_id' => $visit->id, 'company_id' => $this->company->id]);
    }

    // ── services and orders ────────────────────────────────────────────

    public function test_the_services_performed_keep_the_price_of_the_day(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $ecg = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'ECG', 'price' => 300]);
        $cbc = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'CBC', 'price' => 180, 'category' => 'lab']);
        $this->actingAs($doctor);

        $first = $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $ecg->id, 'quantity' => 2]]])->assertOk();
        $this->assertEquals(600, $first->json('services.0.total'));

        $ecg->update(['price' => 350]);   // the price list changes later
        $r = $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $ecg->id, 'quantity' => 3], ['service_id' => $cbc->id, 'quantity' => 1]]])->assertOk();

        $this->assertEquals(300, VisitService::where('service_id', $ecg->id)->firstOrFail()->unit_price, 'the line that was already there keeps its price');
        $this->assertEquals(180, VisitService::where('service_id', $cbc->id)->firstOrFail()->unit_price);
        $this->assertEquals(1080, collect($r->json('services'))->sum('total'));   // 3 × 300 + 180

        $ecg2 = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'ECG 2', 'price' => 400]);
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $ecg2->id, 'quantity' => 1]]])->assertOk();
        $this->assertSame(1, VisitService::count(), 'replaced, not added');
    }

    public function test_the_services_rules(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $off = Service::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        $theirs = Service::factory()->create(['company_id' => Company::factory()->create()->id]);
        $ok = Service::factory()->create(['company_id' => $this->company->id]);
        $this->actingAs($doctor);

        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $off->id, 'quantity' => 1]]])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $theirs->id, 'quantity' => 1]]])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $ok->id, 'quantity' => 0]]])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $ok->id, 'quantity' => 100]]])->assertStatus(422);
        $this->assertSame(0, VisitService::count());
    }

    public function test_orders_are_laboratory_and_imaging_only(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $cbc = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'CBC', 'category' => 'lab']);
        $xray = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'Chest X-ray', 'category' => 'rad']);
        $consult = Service::factory()->create(['company_id' => $this->company->id, 'category' => 'cons']);
        $this->actingAs($doctor);

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id, $xray->id, $cbc->id]])->assertOk()->assertJsonPath('count', 2);
        $this->assertSame(['lab', 'rad'], $visit->orders()->orderBy('id')->pluck('kind')->all());

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$consult->id]])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => []])->assertOk()->assertJsonPath('count', 0);
    }

    // ── two people on the same visit ───────────────────────────────────

    private function service(string $name, float $price, string $category = 'proc', array $over = []): Service
    {
        return Service::factory()->create(array_merge(['company_id' => $this->company->id, 'name' => $name, 'price' => $price, 'category' => $category], $over));
    }

    /** The nurse adds a dressing (150) while the doctor's page, opened before it, adds an ECG (300) to the consultation (450): the bill is 900. */
    public function test_two_people_each_add_a_service_and_both_are_on_the_bill(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        [$consult, $dressing, $ecg] = [$this->service('Consultation', 450), $this->service('Wound dressing', 150), $this->service('ECG', 300)];
        $this->actingAs($doctor)->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $consult->id, 'quantity' => 1]]])->assertOk();

        $this->actingAs($this->nurse())->putJson("/visits/{$visit->id}/services", ['touched' => [$dressing->id], 'items' => [
            ['service_id' => $consult->id, 'quantity' => 1], ['service_id' => $dressing->id, 'quantity' => 1],
        ]])->assertOk();
        $r = $this->actingAs($doctor)->putJson("/visits/{$visit->id}/services", ['touched' => [(string) $ecg->id], 'items' => [
            ['service_id' => $consult->id, 'quantity' => 1], ['service_id' => $ecg->id, 'quantity' => 1],
        ]])->assertOk();

        $this->assertSame(['Consultation', 'ECG', 'Wound dressing'], array_column($r->json('services'), 'name'), 'this screen first, then the others');
        $this->post("/visits/{$visit->id}/finish")->assertSessionHasNoErrors();
        $this->assertSame(900.0, (float) \App\Models\Invoice::query()->where('visit_id', $visit->id)->value('total'));
    }

    public function test_a_service_somebody_else_took_off_does_not_come_back_and_one_taken_off_here_goes(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        [$consult, $dressing, $ecg] = [$this->service('Consultation', 450), $this->service('Wound dressing', 150), $this->service('ECG', 300)];
        $row = fn (Service $s, int $n = 1) => ['service_id' => $s->id, 'quantity' => $n];
        $names = fn () => VisitService::orderBy('sort')->pluck('name')->all();
        $this->actingAs($doctor);
        $this->putJson("/visits/{$visit->id}/services", ['items' => [$row($consult), $row($dressing)]])->assertOk();
        $this->putJson("/visits/{$visit->id}/services", ['touched' => [$dressing->id], 'items' => [$row($consult)]])->assertOk();
        $this->assertSame(['Consultation'], $names());

        // the older screen still shows the dressing and adds an ECG
        $this->putJson("/visits/{$visit->id}/services", ['touched' => [$ecg->id], 'items' => [$row($consult), $row($dressing), $row($ecg)]])->assertOk();
        $this->assertSame(['Consultation', 'ECG'], $names());

        // both changed the quantity of the same service: the later one stays
        $this->putJson("/visits/{$visit->id}/services", ['touched' => [$ecg->id], 'items' => [$row($consult), $row($ecg, 3)]])->assertOk();
        $this->putJson("/visits/{$visit->id}/services", ['touched' => [$ecg->id], 'items' => [$row($consult), $row($ecg, 2)]])->assertOk();
        $this->assertSame(2, VisitService::where('service_id', $ecg->id)->value('quantity'));

        // a page opened before this existed sends no list of changes: it replaces, as before
        $this->putJson("/visits/{$visit->id}/services", ['items' => [$row($consult)]])->assertOk();
        $this->assertSame(['Consultation'], $names());
    }

    public function test_a_service_switched_off_while_it_is_on_the_visit_can_still_be_saved(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $other = $this->visit($doctor);
        [$old, $new] = [$this->service('Old ECG', 300), $this->service('Wound dressing', 150)];
        $items = [['service_id' => $old->id, 'quantity' => 1], ['service_id' => $new->id, 'quantity' => 1]];
        $this->actingAs($doctor)->putJson("/visits/{$visit->id}/services", ['items' => [$items[0]]])->assertOk();
        $old->update(['is_active' => false, 'price' => 999]);

        $r = $this->putJson("/visits/{$visit->id}/services", ['touched' => [$new->id], 'items' => $items])->assertOk();
        $this->assertEquals([300, 150], array_column($r->json('services'), 'unit_price'), 'at the price it had');
        $this->putJson("/visits/{$visit->id}/services", ['items' => $items])->assertOk();

        // on a visit that does not have it, it is refused by name
        foreach ([['items' => $items], ['items' => $items, 'touched' => [$old->id, $new->id]]] as $body) {
            $this->putJson("/visits/{$other->id}/services", $body)->assertStatus(422)->assertJsonPath('errors', ['items.0.service_id' => [__('ui.vs_service_off', ['name' => 'Old ECG'])]]);
        }
        $this->assertSame(0, VisitService::where('visit_id', $other->id)->count());

        // somebody else took it off: the list of the older screen is not refused for it
        $this->putJson("/visits/{$visit->id}/services", ['touched' => [$old->id], 'items' => [$items[1]]])->assertOk();
        $this->putJson("/visits/{$visit->id}/services", ['touched' => [$new->id], 'items' => [$items[0], ['service_id' => $new->id, 'quantity' => 2]]])->assertOk();
        $this->assertSame(['Wound dressing'], VisitService::where('visit_id', $visit->id)->pluck('name')->all());
    }

    public function test_two_people_order_tests_and_a_started_one_of_the_other_does_not_refuse_the_list(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        [$cbc, $tsh, $xray] = [$this->service('CBC', 180, 'lab'), $this->service('TSH', 250, 'lab'), $this->service('Chest X-ray', 350, 'rad')];
        $ordered = fn () => $visit->orders()->orderBy('id')->pluck('name')->all();

        $this->actingAs($this->nurse())->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id], 'touched' => [$cbc->id]])->assertOk();
        \App\Services\InvestigationService::start(\App\Models\Investigation::firstOrFail(), $doctor);

        $this->actingAs($doctor)->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$tsh->id, $xray->id], 'touched' => [(string) $tsh->id, (string) $xray->id]])
            ->assertOk()->assertJsonPath('count', 3)->assertJsonCount(3, 'orders');
        $this->assertSame(['CBC', 'TSH', 'Chest X-ray'], $ordered());

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id, $xray->id], 'touched' => [$tsh->id]])->assertOk();
        $this->assertSame(['CBC', 'Chest X-ray'], $ordered());

        // this person takes the started one off: refused, and nothing of the list is lost
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$xray->id], 'touched' => [$cbc->id]])->assertStatus(422)->assertJsonValidationErrors('service_ids');
        $this->assertSame(['CBC', 'Chest X-ray'], $ordered());
    }

    public function test_two_people_write_the_prescription_and_both_drugs_stay(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor, $this->patient(['allergies' => 'Penicillin']));
        $this->actingAs($doctor);
        $put = fn (array $items, ?array $touched) => $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => array_map(fn ($i) => (array) $i, $items)] + ($touched === null ? [] : ['touched' => $touched]));

        $put([['drug' => 'Amoxicillin']], ['Amoxicillin#1'])->assertOk();
        $r = $put([['drug' => 'Paracetamol', 'dose' => '500 mg']], ['Paracetamol#1'])->assertOk();
        $this->assertSame([['drug' => 'Paracetamol', 'dose' => '500 mg', 'frequency' => null, 'duration' => null], ['drug' => 'Amoxicillin', 'dose' => null, 'frequency' => null, 'duration' => null]], $r->json('items'));
        $this->assertSame('family', $r->json('alerts.1.0.type'), 'the alert follows the rows of the answer');

        // a taper has the same drug twice: changing the second leaves the first
        $put([['drug' => 'Prednisolone', 'dose' => '40 mg'], ['drug' => 'Prednisolone', 'dose' => '20 mg']], ['Prednisolone#1', 'Prednisolone#2'])->assertOk();
        $put([['drug' => 'Prednisolone', 'dose' => 'old'], ['drug' => 'Prednisolone', 'dose' => '10 mg']], ['Prednisolone#2'])->assertOk();
        $this->assertEqualsCanonicalizing(['40 mg', '10 mg'], VisitPrescription::where('drug', 'Prednisolone')->pluck('dose')->all());

        $put([], ['Paracetamol#1'])->assertOk();
        $this->assertSame(0, VisitPrescription::where('drug', 'Paracetamol')->count());
        $this->assertSame(1, VisitPrescription::where('drug', 'Amoxicillin')->count());
    }

    /** Text pasted from Arabic files carries marks that are not seen (RLM, LRM, zero width space); the framework takes them off, so the names of the rows must lose them too. */
    public function test_a_drug_with_marks_that_are_not_seen_is_saved(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $this->actingAs($doctor);

        foreach (["\u{200F}بنادول\u{200F}", "\u{200E}Panadol", "Brufen\u{200B} "] as $drug) {
            VisitPrescription::query()->delete();
            $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => $drug]], 'touched' => [$drug.'#1']])->assertOk();
            $this->assertSame([\Illuminate\Support\Str::trim($drug)], VisitPrescription::pluck('drug')->all());
        }

        // whatever the name of a row looks like, a drug on the screen is never answered as saved without being saved
        $r = $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => 'Brufen'], ['drug' => 'Zyrtec']], 'touched' => ['zyrtec #1']])->assertOk();
        $this->assertSame(['Brufen', 'Zyrtec'], array_column($r->json('items'), 'drug'));

        // added and removed again while no answer came: nothing to refuse
        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => 'Brufen'], ['drug' => 'Zyrtec']], 'touched' => ['Adol#1']])->assertOk();
        $this->assertSame(2, VisitPrescription::count());
    }

    public function test_a_row_without_the_name_of_the_drug_is_refused_with_the_reason_and_the_saved_rows_stay(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $this->actingAs($doctor)->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => 'Amlodipine 5 mg', 'dose' => '1 tablet']]])->assertOk();

        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => '', 'dose' => '1 tablet']], 'touched' => ['Amlodipine 5 mg#1', '#1']])
            ->assertStatus(422)->assertJsonPath('errors', ['items.0.drug' => [__('ui.vs_rx_name_missing')]]);
        $this->assertSame(['Amlodipine 5 mg'], VisitPrescription::pluck('drug')->all());
    }

    public function test_two_people_write_different_notes_and_the_same_box_is_refused_once_with_the_text_of_the_other(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $empty = ['chief_complaint' => '', 'examination' => '', 'plan' => '', 'follow_up_days' => null, 'sick_leave_days' => 0];
        $this->actingAs($this->nurse())->patchJson("/visits/{$visit->id}", ['chief_complaint' => 'Headache for 3 days', 'was' => ['chief_complaint' => '']] + $empty)->assertOk();

        $this->actingAs($doctor);
        $this->patchJson("/visits/{$visit->id}", ['plan' => 'Rest', 'follow_up_days' => 7, 'was' => ['plan' => '', 'follow_up_days' => null]] + $empty)->assertOk();
        $this->assertSame(['Headache for 3 days', 'Rest', 7], array_values($visit->fresh()->only(['chief_complaint', 'plan', 'follow_up_days'])));

        $mine = ['chief_complaint' => 'Migraine', 'was' => ['chief_complaint' => '']] + $empty;
        $this->patchJson("/visits/{$visit->id}", $mine)->assertStatus(422)
            ->assertJsonPath('errors', ['chief_complaint' => [__('ui.vs_wrote_meanwhile')]])->assertJsonPath('theirs', ['chief_complaint' => 'Headache for 3 days']);
        $this->assertSame('Headache for 3 days', $visit->fresh()->chief_complaint);

        $this->patchJson("/visits/{$visit->id}", ['chief_complaint' => 'Migraine, headache for 3 days', 'was' => ['chief_complaint' => 'Headache for 3 days ']] + $empty)->assertOk();
        $this->assertSame('Migraine, headache for 3 days', $visit->fresh()->chief_complaint);

        // the same text from both, and an answer that was lost and is sent again: nothing to ask
        $this->patchJson("/visits/{$visit->id}", ['chief_complaint' => 'Migraine, headache for 3 days', 'was' => ['chief_complaint' => '']] + $empty)->assertOk();
        // for the days the later person wins
        $this->patchJson("/visits/{$visit->id}", ['follow_up_days' => 30, 'was' => ['follow_up_days' => null]] + $empty)->assertOk();
        $this->assertSame(30, $visit->fresh()->follow_up_days);
        $this->patchJson("/visits/{$visit->id}", ['was' => []] + $empty)->assertOk();
        $this->assertSame('Rest', $visit->fresh()->plan, 'nothing changed here, nothing written');
    }

    public function test_the_doctor_adds_the_weight_and_the_blood_pressure_of_the_nurse_stays(): void
    {
        $visit = $this->visit();
        $none = array_fill_keys(['bp_systolic', 'bp_diastolic', 'pulse', 'temperature', 'spo2', 'weight', 'height'], '');
        $send = fn (array $boxes, array $was) => $this->from("/visits/{$visit->id}")->post("/visits/{$visit->id}/vitals", $boxes + ['was' => $was] + $none);
        $this->actingAs($this->nurse());
        $send(['bp_systolic' => 150, 'bp_diastolic' => 95], ['bp_systolic' => '', 'bp_diastolic' => ''])->assertSessionHasNoErrors();
        $send(['weight' => 70], ['weight' => ''])->assertSessionHasNoErrors();
        $this->assertSame([150, 95, 70.0], [VisitVital::first()->bp_systolic, VisitVital::first()->bp_diastolic, (float) VisitVital::first()->weight]);

        // the pressure is one box: the lower number alone is checked with the other as it is on this screen
        $send(['bp_systolic' => 90, 'bp_diastolic' => 95], ['bp_systolic' => 150, 'bp_diastolic' => 95])->assertSessionHasErrors('bp_diastolic');
        $send(['bp_systolic' => 130, 'bp_diastolic' => ''], ['bp_diastolic' => 95])->assertSessionHasErrors('bp_diastolic');
        $this->assertSame(150, VisitVital::first()->bp_systolic);
        $send(['bp_systolic' => '', 'bp_diastolic' => ''], ['bp_systolic' => 150, 'bp_diastolic' => 95])->assertSessionHasNoErrors();
        $this->assertNull(VisitVital::first()->bp_systolic);
        $send(['weight' => ''], ['weight' => 70])->assertSessionHasErrors('bp_systolic');           // nothing would be left

        // two people, one half each: the later one is kept as it was on his screen, never the two mixed
        $send(['bp_systolic' => 150, 'bp_diastolic' => 95], ['bp_systolic' => '', 'bp_diastolic' => ''])->assertSessionHasNoErrors();
        $send(['bp_systolic' => 130, 'bp_diastolic' => 95], ['bp_systolic' => 150])->assertSessionHasNoErrors();
        $send(['bp_systolic' => 150, 'bp_diastolic' => 80], ['bp_diastolic' => 95])->assertSessionHasNoErrors();
        $this->assertSame([150, 80], [VisitVital::first()->bp_systolic, VisitVital::first()->bp_diastolic]);
        $this->assertSame(1, VisitVital::count());
    }

    public function test_the_visit_page_says_whether_the_allergies_were_asked_about(): void
    {
        $doctor = $this->doctor();
        foreach ([[null, false], [null, true], ['Penicillin', false]] as [$text, $none]) {
            $visit = $this->visit($doctor, $this->patient(['allergies' => $text, 'no_known_allergies' => $none]));
            $this->actingAs($doctor)->get("/visits/{$visit->id}")->assertInertia(fn (Assert $p) => $p->where('patient.allergies', $text)->where('patient.no_known_allergies', $none));
        }
    }

    // ── finishing ──────────────────────────────────────────────────────

    public function test_finishing_sends_the_patient_to_billing_and_the_appointment_is_done(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $appointment = Appointment::factory()->at('2026-11-02 09:30')->status('inconsult')->create(['company_id' => $this->company->id, 'doctor_id' => $doctor->id, 'patient_id' => $p->id]);
        $entry = $this->entry($doctor, $p, 'inconsult', ['appointment_id' => $appointment->id]);
        $visit = Visit::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-02', 'queue_entry_id' => $entry->id, 'appointment_id' => $appointment->id]);
        $this->makeUser(UserRole::Receptionist, $this->company);

        $this->actingAs($doctor)->post("/visits/{$visit->id}/finish")->assertSessionHasNoErrors()->assertRedirect('/queue');

        $visit->refresh();
        $this->assertSame('finished', $visit->status);
        $this->assertSame('2026-11-02 10:00:00', $visit->finished_at->toDateTimeString());
        $this->assertSame($doctor->id, $visit->finished_by);
        $this->assertSame('billing', $entry->fresh()->status);
        $this->assertNotNull($entry->fresh()->billing_at);
        $this->assertSame('done', $appointment->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'visit.finished', 'subject_id' => $visit->id]);
    }

    public function test_a_visit_cannot_be_finished_before_the_patient_is_with_the_doctor(): void
    {
        $doctor = $this->doctor();
        $this->actingAs($doctor);

        foreach (['waiting', 'vitals'] as $stage) {
            $visit = $this->visit($doctor, null, $stage);
            $this->post("/visits/{$visit->id}/finish")->assertSessionHasErrors('visit');
            $this->assertSame('open', $visit->fresh()->status, $stage);
            Cache::flush();
        }
    }

    /** The desk may press "Finish → billing" on the board before the doctor is done writing, and a reopened visit is past the doctor too. */
    public function test_the_doctor_still_finishes_when_the_board_moved_the_patient_on_first(): void
    {
        $doctor = $this->doctor();
        $this->actingAs($doctor);

        foreach (['billing', 'done'] as $stage) {
            $visit = $this->visit($doctor, null, $stage);
            VisitService::create(['company_id' => $this->company->id, 'visit_id' => $visit->id, 'name' => 'Consultation', 'quantity' => 1, 'unit_price' => 300, 'sort' => 0]);
            $this->post("/visits/{$visit->id}/finish")->assertSessionHasNoErrors();

            $this->assertSame('finished', $visit->fresh()->status, $stage);
            $this->assertSame($stage, QueueEntry::query()->find($visit->queue_entry_id)->status, 'the patient stays where the board put him');
            $this->assertSame(300.0, (float) \App\Models\Invoice::query()->where('visit_id', $visit->id)->value('total'), 'the bill is made');
            Cache::flush();
        }
    }

    public function test_a_finished_visit_is_read_only_until_it_is_reopened(): void
    {
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $this->actingAs($doctor)->post("/visits/{$visit->id}/finish");
        Cache::flush();

        $this->patchJson("/visits/{$visit->id}", ['plan' => 'new'])->assertStatus(422);
        $this->post("/visits/{$visit->id}/vitals", ['pulse' => 70])->assertStatus(422);
        // in the browser the form asks for the vitals only: the reason comes as an error, or the form closes as if they were saved
        \Illuminate\Support\Facades\Cache::flush();
        $this->from("/visits/{$visit->id}")->post("/visits/{$visit->id}/vitals", ['pulse' => 71], ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertRedirect("/visits/{$visit->id}")->assertSessionHasErrors('refused');
        session()->forget('errors');
        $this->post("/visits/{$visit->id}/diagnoses", ['name' => 'x'])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => []])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/services", ['items' => []])->assertStatus(422);
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => []])->assertStatus(422);
        $this->post("/visits/{$visit->id}/finish")->assertStatus(422);

        $this->post("/visits/{$visit->id}/reopen")->assertSessionHasNoErrors();
        $this->assertSame('open', $visit->fresh()->status);
        $this->assertNull($visit->fresh()->finished_at);
        $this->assertDatabaseHas('audit_logs', ['event' => 'visit.reopened', 'subject_id' => $visit->id]);

        $this->patchJson("/visits/{$visit->id}", ['plan' => 'corrected'])->assertOk();
        Cache::flush();
        $this->post("/visits/{$visit->id}/reopen")->assertStatus(422);   // it is not finished any more
    }

    public function test_someone_without_the_queue_screen_goes_back_to_the_patient_after_finishing(): void
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company, ['permissions' => ['patients', 'clinical']]);
        $visit = Visit::create(['company_id' => $this->company->id, 'patient_id' => ($p = $this->patient())->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-02', 'queue_entry_id' => $this->entry($doctor, $p)->id]);

        $this->actingAs($doctor)->post("/visits/{$visit->id}/finish")->assertRedirect("/patients/{$p->id}");
    }

    // ── what the profile shows afterwards ──────────────────────────────

    public function test_the_profile_shows_the_timeline_the_bp_trend_and_recent_medicines_to_clinical_staff_only(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();

        $make = function (string $date, int $sys, int $dia, string $drug) use ($doctor, $p) {
            $v = Visit::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'doctor_id' => $doctor->id, 'visit_date' => $date, 'status' => 'finished', 'chief_complaint' => 'Headache', 'follow_up_days' => 30]);
            VisitVital::create(['company_id' => $this->company->id, 'visit_id' => $v->id, 'patient_id' => $p->id, 'bp_systolic' => $sys, 'bp_diastolic' => $dia, 'taken_at' => $date.' 10:00:00']);
            VisitDiagnosis::create(['company_id' => $this->company->id, 'visit_id' => $v->id, 'name' => 'Hypertension']);
            VisitPrescription::create(['company_id' => $this->company->id, 'visit_id' => $v->id, 'drug' => $drug]);

            return $v;
        };
        $make('2026-08-01', 150, 95, 'Old drug');
        $make('2026-10-20', 148, 92, 'Amlodipine');

        $this->actingAs($doctor)->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page
            ->where('summary.visits', 2)->where('summary.last_visit', '2026-10-20')
            ->has('history.visits', 2)->where('history.visits.0.date', '2026-10-20')->where('history.visits.0.bp', '148/92')->where('history.visits.0.diagnoses', ['Hypertension'])
            ->has('history.bp_trend', 2)->where('history.bp_trend.0.date', '2026-08-01')->where('history.bp_trend.1.sys', 148)   // oldest first, for the chart
            ->has('history.medications', 1)->where('history.medications.0.drug', 'Amlodipine'));   // the old one is outside the last 30 days

        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company))->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page
            ->where('history', null)->where('summary.visits', 2)->where('summary.last_visit', '2026-10-20'));   // the front desk sees the count, never the clinical history
    }

    public function test_an_unfinished_visit_is_not_counted_but_appears_in_the_timeline(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        Visit::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-02', 'status' => 'open']);

        $this->actingAs($doctor)->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page->where('summary.visits', 0)->where('summary.last_visit', null)->has('history.visits', 1)->where('history.visits.0.status', 'open'));
    }

    public function test_the_patients_list_shows_the_last_visit_and_the_number_of_visits(): void
    {
        $doctor = $this->doctor();
        $seen = $this->patient();
        $new = $this->patient();
        foreach (['2026-09-01', '2026-10-20'] as $d) {
            Visit::create(['company_id' => $this->company->id, 'patient_id' => $seen->id, 'doctor_id' => $doctor->id, 'visit_date' => $d, 'status' => 'finished']);
        }

        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company))->get('/patients')->assertInertia(function (Assert $p) use ($seen, $new) {
            $rows = collect($p->toArray()['props']['patients']['data'])->keyBy('id');
            $this->assertSame(2, $rows[$seen->id]['visits']);
            $this->assertSame('2026-10-20', $rows[$seen->id]['last_visit']);
            $this->assertSame(0, $rows[$new->id]['visits']);
            $this->assertNull($rows[$new->id]['last_visit']);
        });
    }

    public function test_the_queue_offers_to_open_the_visit_only_to_clinical_staff(): void
    {
        $this->entry($this->doctor(), $this->patient());

        $this->actingAs($this->nurse())->get('/queue')->assertInertia(fn (Assert $p) => $p->where('can_clinical', true));
        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company))->get('/queue')->assertInertia(fn (Assert $p) => $p->where('can_clinical', false));
    }

    public function test_deleting_an_organization_removes_every_visit_table(): void
    {
        $this->company->update(['name' => 'Doomed']);
        $doctor = $this->doctor();
        $visit = $this->visit($doctor);
        $this->actingAs($doctor);
        $this->post("/visits/{$visit->id}/vitals", ['pulse' => 70]);
        $this->post("/visits/{$visit->id}/diagnoses", ['name' => 'Migraine']);
        $this->putJson("/visits/{$visit->id}/prescriptions", ['items' => [['drug' => 'Panadol']]]);
        $svc = Service::factory()->create(['company_id' => $this->company->id, 'category' => 'lab']);
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $svc->id, 'quantity' => 1]]]);
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$svc->id]]);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$this->company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        foreach (['visits', 'visit_vitals', 'diagnoses', 'visit_diagnoses', 'visit_prescriptions', 'visit_services', 'visit_orders'] as $table) {
            $this->assertSame(0, DB::table($table)->where('company_id', $this->company->id)->count(), $table);
        }
    }
}

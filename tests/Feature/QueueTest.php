<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DoctorLeave;
use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Models\QueueEntry;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Support\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Phase 4, step 4 — today's queue and check-in. "Now" is frozen at Monday 2 Nov 2026, 10:00. */
class QueueTest extends TestCase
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

    private function doctor(array $user = []): User
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company, $user);
        DoctorProfile::create(['company_id' => $this->company->id, 'user_id' => $doctor->id, 'color' => 'c1', 'slot_minutes' => 20, 'schedule' => Schedule::defaults()]);

        return $doctor;
    }

    private function patient(): Patient
    {
        return Patient::factory()->create(['company_id' => $this->company->id]);
    }

    private function desk(): User
    {
        return $this->makeUser(UserRole::Receptionist, $this->company);
    }

    private function entry(User $doctor, Patient $patient, string $status = 'waiting', string $arrived = '2026-11-02 09:40:00', array $over = []): QueueEntry
    {
        return QueueEntry::create(array_merge([
            'company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'queue_date' => '2026-11-02',
            'status' => $status, 'arrived_at' => $arrived,
        ], $over));
    }

    private function appointment(User $doctor, Patient $patient, string $at = '2026-11-02 10:30', string $status = 'booked'): Appointment
    {
        return Appointment::factory()->at($at)->status($status)->create(['company_id' => $this->company->id, 'doctor_id' => $doctor->id, 'patient_id' => $patient->id]);
    }

    // ── who ────────────────────────────────────────────────────────────

    public function test_the_front_desk_and_clinical_roles_may_open_the_queue_others_may_not(): void
    {
        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get('/queue')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Queue/Index'));
        }
        foreach ([UserRole::Cashier, UserRole::Accountant, UserRole::Pharmacist, UserRole::Auditor] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get('/queue')->assertForbidden();
        }
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/queue')->assertForbidden();

        // anyone else can be given the screen
        $this->actingAs($this->makeUser(UserRole::Cashier, $this->company, ['permissions' => ['cashier', 'queue']]))->get('/queue')->assertOk();
    }

    // ── the board ──────────────────────────────────────────────────────

    public function test_the_board_shows_todays_people_by_stage_with_the_counts_and_the_longest_wait(): void
    {
        $d = $this->doctor();
        $this->entry($d, $this->patient(), 'waiting', '2026-11-02 09:25:00');   // 35 minutes
        $this->entry($d, $this->patient(), 'waiting', '2026-11-02 09:50:00');   // 10 minutes
        $this->entry($d, $this->patient(), 'vitals');
        $this->entry($d, $this->patient(), 'inconsult');
        $this->entry($d, $this->patient(), 'billing');
        $this->entry($d, $this->patient(), 'done');
        $this->entry($d, $this->patient(), 'done');

        $this->actingAs($this->desk())->get('/queue')->assertInertia(fn (Assert $p) => $p
            ->has('entries', 7)
            ->where('tiles.waiting', 2)->where('tiles.longest', 35)->where('tiles.inconsult', 1)->where('tiles.billing', 1)->where('tiles.done', 2)
            ->where('now', Carbon::now()->getTimestampMs()));
    }

    public function test_yesterdays_people_those_who_left_and_other_organizations_are_not_shown(): void
    {
        $d = $this->doctor();
        $this->entry($d, $this->patient(), 'waiting', '2026-11-02 09:40:00');
        $this->entry($d, $this->patient(), 'waiting', '2026-11-01 09:40:00', ['queue_date' => '2026-11-01']);
        $this->entry($d, $this->patient(), 'left');

        $other = Company::factory()->create();
        $theirDoctor = $this->makeUser(UserRole::Doctor, $other);
        $theirPatient = Patient::factory()->create(['company_id' => $other->id]);
        QueueEntry::create(['company_id' => $other->id, 'patient_id' => $theirPatient->id, 'doctor_id' => $theirDoctor->id, 'queue_date' => '2026-11-02', 'status' => 'waiting', 'arrived_at' => '2026-11-02 09:00:00']);

        $this->actingAs($this->desk())->get('/queue')->assertInertia(fn (Assert $p) => $p->has('entries', 1)->where('tiles.waiting', 1));
    }

    public function test_the_branch_switcher_narrows_the_board(): void
    {
        $b1 = Branch::withoutGlobalScopes()->where('company_id', $this->company->id)->first();
        $b2 = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Second']);
        $d = $this->doctor();
        $this->entry($d, $this->patient(), 'waiting', '2026-11-02 09:40:00', ['branch_id' => $b1->id]);
        $this->entry($d, $this->patient(), 'waiting', '2026-11-02 09:41:00', ['branch_id' => $b2->id]);

        $manager = $this->makeUser(UserRole::BranchManager, $this->company);
        $this->actingAs($manager)->withSession(['branch_id' => $b2->id])->get('/queue')->assertInertia(fn (Assert $p) => $p->has('entries', 1)->where('tiles.waiting', 1));
        $this->withSession(['branch_id' => 0])->get('/queue')->assertInertia(fn (Assert $p) => $p->has('entries', 2));
    }

    public function test_todays_booked_appointments_are_listed_as_expected_and_late_ones_are_marked(): void
    {
        $d = $this->doctor();
        $this->appointment($d, $this->patient(), '2026-11-02 09:30');                          // 30 minutes ago
        $this->appointment($d, $this->patient(), '2026-11-02 11:00');
        $this->appointment($d, $this->patient(), '2026-11-02 11:30', 'arrived');               // already here
        $this->appointment($d, $this->patient(), '2026-11-02 12:00', 'cancelled');
        $this->appointment($d, $this->patient(), '2026-11-03 09:00');                          // tomorrow

        $this->actingAs($this->desk())->get('/queue')->assertInertia(fn (Assert $p) => $p
            ->has('expected', 2)->where('expected.0.time', '09:30')->where('expected.0.late', true)->where('expected.1.time', '11:00')->where('expected.1.late', false));
    }

    public function test_only_my_organizations_doctors_are_offered_for_check_in(): void
    {
        $mine = $this->doctor();
        $other = Company::factory()->create();
        $this->makeUser(UserRole::Doctor, $other);
        $this->makeUser(UserRole::Owner, $other, ['sees_patients' => true]);

        $this->actingAs($this->desk())->get('/queue')->assertInertia(fn (Assert $p) => $p->has('doctors', 1)->where('doctors.0.id', $mine->id));
    }

    public function test_a_just_registered_patient_opens_the_check_in_window(): void
    {
        $this->doctor();
        $p = $this->patient();

        $this->actingAs($this->desk())->get("/queue?checkin={$p->id}")->assertInertia(fn (Assert $page) => $page->where('prefill.id', $p->id));
    }

    // ── checking in ────────────────────────────────────────────────────

    public function test_a_walk_in_is_checked_in_and_waits(): void
    {
        $d = $this->doctor();
        $p = $this->patient();
        $desk = $this->desk();
        $service = Service::factory()->create(['company_id' => $this->company->id]);

        $this->actingAs($desk)->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $d->id, 'service_id' => $service->id])->assertSessionHasNoErrors();

        $e = QueueEntry::firstOrFail();
        $this->assertSame('waiting', $e->status);
        $this->assertSame($this->company->id, $e->company_id);
        $this->assertSame('2026-11-02', $e->queue_date->toDateString());
        $this->assertSame('2026-11-02 10:00:00', $e->arrived_at->toDateTimeString());
        $this->assertNull($e->appointment_id);
        $this->assertSame($service->id, $e->service_id);
        $this->assertSame($desk->id, $e->created_by);
        $this->assertNotNull($e->branch_id);
        $this->assertDatabaseHas('audit_logs', ['event' => 'queue.checked_in', 'company_id' => $this->company->id, 'subject_id' => $e->id]);
    }

    public function test_the_same_person_cannot_be_in_the_queue_twice_but_can_return_after_finishing(): void
    {
        $d = $this->doctor();
        $p = $this->patient();
        $this->actingAs($this->desk());

        $this->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $d->id])->assertSessionHasNoErrors();
        $this->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $d->id, 'service_id' => ''])->assertSessionHasErrors('patient_id');
        $this->assertSame(1, QueueEntry::count());

        QueueEntry::query()->update(['status' => 'done']);
        \Illuminate\Support\Facades\Cache::flush();   // the double-click guard would otherwise treat this as the same click
        $this->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $d->id])->assertSessionHasNoErrors();   // a second visit later the same day
        $this->assertSame(2, QueueEntry::count());
    }

    public function test_checking_in_an_appointment_marks_it_arrived_and_uses_its_doctor_and_service(): void
    {
        $d = $this->doctor();
        $p = $this->patient();
        $a = $this->appointment($d, $p, '2026-11-02 10:20');
        $a->update(['service_id' => Service::factory()->create(['company_id' => $this->company->id])->id]);

        $this->actingAs($this->desk())->post('/queue/checkin', ['appointment_id' => $a->id])->assertSessionHasNoErrors();

        $e = QueueEntry::firstOrFail();
        $this->assertSame($a->id, $e->appointment_id);
        $this->assertSame($p->id, $e->patient_id);
        $this->assertSame($d->id, $e->doctor_id);
        $this->assertSame($a->service_id, $e->service_id);
        $this->assertSame('arrived', $a->fresh()->status);

        \Illuminate\Support\Facades\Cache::flush();
        $this->post('/queue/checkin', ['appointment_id' => $a->id])->assertStatus(422);   // no longer "booked"
    }

    public function test_only_a_booked_appointment_of_today_can_be_checked_in(): void
    {
        $d = $this->doctor();
        $this->actingAs($this->desk());

        foreach ([$this->appointment($d, $this->patient(), '2026-11-03 10:00'), $this->appointment($d, $this->patient(), '2026-11-02 11:00', 'cancelled'), $this->appointment($d, $this->patient(), '2026-11-02 11:20', 'done')] as $a) {
            $this->post('/queue/checkin', ['appointment_id' => $a->id])->assertStatus(422);
        }
        $this->assertSame(0, QueueEntry::count());
    }

    public function test_the_check_in_rules(): void
    {
        $d = $this->doctor();
        $nurse = $this->makeUser(UserRole::Nurse, $this->company);
        $off = $this->doctor(['is_active' => false]);
        $p = $this->patient();
        $inactive = Service::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        $other = Company::factory()->create();
        $theirPatient = Patient::factory()->create(['company_id' => $other->id]);
        $theirDoctor = $this->makeUser(UserRole::Doctor, $other);
        $theirAppointment = Appointment::factory()->at('2026-11-02 11:00')->create(['company_id' => $other->id, 'doctor_id' => $theirDoctor->id, 'patient_id' => $theirPatient->id]);
        $this->actingAs($this->desk());

        $this->post('/queue/checkin', ['doctor_id' => $d->id])->assertSessionHasErrors('patient_id');
        $this->post('/queue/checkin', ['patient_id' => $p->id])->assertSessionHasErrors('doctor_id');
        $this->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $nurse->id])->assertSessionHasErrors('doctor_id');
        $this->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $off->id])->assertSessionHasErrors('doctor_id');
        $this->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $theirDoctor->id])->assertSessionHasErrors('doctor_id');
        $this->post('/queue/checkin', ['patient_id' => $theirPatient->id, 'doctor_id' => $d->id])->assertSessionHasErrors('patient_id');
        $this->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $d->id, 'service_id' => $inactive->id])->assertSessionHasErrors('service_id');
        $this->post('/queue/checkin', ['appointment_id' => $theirAppointment->id])->assertSessionHasErrors('appointment_id');
        $this->assertSame(0, QueueEntry::count());
    }

    // ── moving on ──────────────────────────────────────────────────────

    public function test_a_patient_moves_through_every_stage_and_the_times_are_kept(): void
    {
        $d = $this->doctor();
        $e = $this->entry($d, $this->patient());
        $this->actingAs($this->desk());

        foreach ([['vitals', 'vitals_at', '10:00'], ['inconsult', 'consult_at', '10:05'], ['billing', 'billing_at', '10:30'], ['done', 'done_at', '10:40']] as [$stage, $column, $time]) {
            Carbon::setTestNow("2026-11-02 {$time}:00");
            $this->post("/queue/{$e->id}/move")->assertSessionHasNoErrors();

            $e->refresh();
            $this->assertSame($stage, $e->status);
            $this->assertSame("2026-11-02 {$time}:00", $e->{$column}->toDateTimeString(), $column);
            \Illuminate\Support\Facades\Cache::flush();
        }
        $this->assertDatabaseHas('audit_logs', ['event' => 'queue.moved', 'subject_id' => $e->id]);

        $this->post("/queue/{$e->id}/move")->assertStatus(422);   // done is the end
    }

    public function test_a_screen_that_is_behind_does_not_move_the_patient_a_second_step(): void
    {
        $e = $this->entry($this->doctor(), $this->patient());

        $this->actingAs($this->desk())->post("/queue/{$e->id}/move", ['from' => 'waiting'])->assertSessionHasNoErrors();
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($this->desk())->post("/queue/{$e->id}/move", ['from' => 'waiting'])->assertStatus(422);   // the other desk still sees him waiting
        $this->assertSame('vitals', $e->refresh()->status);
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($this->desk())->post("/queue/{$e->id}/move", ['from' => 'vitals'])->assertSessionHasNoErrors();
        $this->assertSame('inconsult', $e->refresh()->status);
    }

    /** In the browser a refusal is a notice on the page. An error page of the server would cover the queue, in English, and leave the old list behind it. */
    public function test_the_desk_that_is_behind_reads_why_on_its_own_page(): void
    {
        $e = $this->entry($this->doctor(), $this->patient(), 'vitals');

        $this->actingAs($this->desk())->from('/queue')->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post("/queue/{$e->id}/move", ['from' => 'waiting'])->assertRedirect('/queue')->assertSessionHasErrors(['refused' => __('ui.qu_already_moved')]);
        $this->assertSame('vitals', $e->refresh()->status);
    }

    public function test_the_appointment_follows_the_patient_through_the_queue(): void
    {
        $d = $this->doctor();
        $a = $this->appointment($d, $this->patient(), '2026-11-02 10:00');
        $this->actingAs($this->desk());
        $this->post('/queue/checkin', ['appointment_id' => $a->id]);
        $e = QueueEntry::firstOrFail();

        $expected = ['vitals' => 'arrived', 'inconsult' => 'inconsult', 'billing' => 'done', 'done' => 'done'];
        foreach ($expected as $stage => $appointmentStatus) {
            $this->post("/queue/{$e->id}/move");
            $this->assertSame($stage, $e->fresh()->status);
            $this->assertSame($appointmentStatus, $a->fresh()->status, "at {$stage}");
            \Illuminate\Support\Facades\Cache::flush();
        }
    }

    public function test_someone_can_be_taken_off_the_queue_before_the_consultation_and_their_appointment_comes_back(): void
    {
        $d = $this->doctor();
        $a = $this->appointment($d, $this->patient(), '2026-11-02 10:00');
        $p = $a->patient;
        $this->actingAs($this->desk());
        $this->post('/queue/checkin', ['appointment_id' => $a->id]);
        $e = QueueEntry::firstOrFail();

        $this->post("/queue/{$e->id}/leave")->assertSessionHasNoErrors();

        $this->assertSame('left', $e->fresh()->status);
        $this->assertNotNull($e->fresh()->left_at);
        $this->assertSame('booked', $a->fresh()->status, 'a mistaken check-in is undone');
        $this->get('/queue')->assertInertia(fn (Assert $page) => $page->has('entries', 0)->has('expected', 1));

        $this->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $d->id])->assertSessionHasNoErrors();   // can arrive again
    }

    public function test_nobody_is_removed_once_the_consultation_has_started(): void
    {
        $d = $this->doctor();
        $this->actingAs($this->desk());

        foreach (['inconsult', 'billing', 'done'] as $status) {
            $e = $this->entry($d, $this->patient(), $status);
            $this->post("/queue/{$e->id}/leave")->assertStatus(422);
            $this->assertSame($status, $e->fresh()->status);
        }
    }

    public function test_another_organizations_queue_cannot_be_touched(): void
    {
        $other = Company::factory()->create();
        $theirDoctor = $this->makeUser(UserRole::Doctor, $other);
        $theirPatient = Patient::factory()->create(['company_id' => $other->id]);
        $theirs = QueueEntry::create(['company_id' => $other->id, 'patient_id' => $theirPatient->id, 'doctor_id' => $theirDoctor->id, 'queue_date' => '2026-11-02', 'status' => 'waiting', 'arrived_at' => '2026-11-02 09:00:00']);
        $this->actingAs($this->desk());

        $this->post("/queue/{$theirs->id}/move")->assertNotFound();
        $this->post("/queue/{$theirs->id}/leave")->assertNotFound();
        $this->assertSame('waiting', $theirs->fresh()->status);
    }

    // ── around the queue ───────────────────────────────────────────────

    public function test_the_menu_shows_how_many_are_waiting(): void
    {
        $d = $this->doctor();
        $this->entry($d, $this->patient(), 'waiting');
        $this->entry($d, $this->patient(), 'waiting');
        $this->entry($d, $this->patient(), 'vitals');

        $this->actingAs($this->desk())->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('queue_waiting', 2));
        $this->actingAs($this->makeUser(UserRole::Cashier, $this->company))->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('queue_waiting', 0));
    }

    public function test_the_calendar_offers_check_in_only_to_people_who_may_use_the_queue(): void
    {
        $this->doctor();

        $this->actingAs($this->desk())->get('/appointments')->assertInertia(fn (Assert $p) => $p->where('can_checkin', true));
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company))->get('/appointments')->assertInertia(fn (Assert $p) => $p->where('can_checkin', true));   // the Organization Admin has every screen
        $this->actingAs($this->makeUser(UserRole::Doctor, $this->company, ['permissions' => ['patients', 'appointments']]))->get('/appointments')->assertInertia(fn (Assert $p) => $p->where('can_checkin', false));
    }

    public function test_saving_a_new_patient_can_continue_to_check_in(): void
    {
        $this->doctor();

        $this->actingAs($this->desk())->post('/patients', ['name' => 'New Person', 'gender' => 'M', 'phone' => '0100 555 8888', 'after' => 'checkin'])
            ->assertSessionHasNoErrors()->assertRedirectContains('/queue?checkin=');
    }

    public function test_deleting_an_organization_removes_its_queue(): void
    {
        $this->company->update(['name' => 'Doomed']);
        $this->entry($this->doctor(), $this->patient());

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$this->company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('queue_entries')->where('company_id', $this->company->id)->count());
    }

    // ── doctors who are away, branches that are switched off ────────────

    public function test_a_walk_in_for_a_doctor_on_leave_is_taken_with_a_warning(): void
    {
        [$away, $here] = [$this->doctor(), $this->doctor()];
        DoctorLeave::create(['company_id' => $this->company->id, 'user_id' => $away->id, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-03']);
        $this->actingAs($this->desk());

        $this->post('/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $away->id])->assertSessionHas('warning', __('ui.qu_checked_in_leave'));
        $this->post('/queue/checkin', ['appointment_id' => $this->appointment($away, $this->patient())->id])->assertSessionHas('warning');
        $this->post('/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $here->id])->assertSessionHas('success');
        $this->assertSame(3, QueueEntry::count());

        $this->get('/queue')->assertInertia(fn (Assert $p) => $p->where('doctors', fn ($x) => collect($x)->firstWhere('id', $away->id)['on_leave'] === true && collect($x)->firstWhere('id', $here->id)['on_leave'] === false));
    }

    public function test_a_walk_in_without_a_branch_goes_to_an_active_one(): void
    {
        Branch::query()->where('company_id', $this->company->id)->update(['is_active' => false]);
        Branch::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        $on = Branch::factory()->create(['company_id' => $this->company->id]);

        $this->actingAs($this->desk())->post('/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $this->doctor()->id])->assertSessionHasNoErrors();
        $this->assertSame($on->id, QueueEntry::query()->value('branch_id'));
    }

    public function test_a_walk_in_is_refused_when_the_branch_of_the_doctor_is_switched_off(): void
    {
        $off = Branch::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        $on  = Branch::factory()->create(['company_id' => $this->company->id]);
        [$closed, $open] = [$this->doctor(['branch_id' => $off->id]), $this->doctor(['branch_id' => $on->id])];
        $this->actingAs($this->desk());

        $this->post('/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $closed->id])->assertSessionHasErrors(['doctor_id' => __('ui.qu_branch_off')]);
        $this->assertSame(0, QueueEntry::count());
        $this->post('/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $open->id])->assertSessionHasNoErrors();

        // who was booked there before is still received
        $a = $this->appointment($closed, $this->patient());
        $a->update(['branch_id' => $off->id]);
        $this->post('/queue/checkin', ['appointment_id' => $a->id])->assertSessionHasNoErrors();
        $this->assertSame(2, QueueEntry::count());
    }

    public function test_opening_the_visit_again_at_once_lands_on_the_same_visit(): void
    {
        $doctor = $this->doctor();
        $entry  = $this->entry($doctor, $this->patient(), 'inconsult');
        $this->actingAs($doctor);

        $this->post("/queue/{$entry->id}/visit")->assertRedirect();
        $this->post("/queue/{$entry->id}/visit")->assertRedirect(route('visits.show', Visit::query()->value('id')))->assertSessionMissing('error');
        $this->assertSame(1, Visit::count());
    }
}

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
use App\Models\WaitingEntry;
use App\Support\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Phase 4, step 3 — the appointments calendar. "Now" is frozen at Sunday 1 Nov 2026, 08:00, so:
 * Mon 2 Nov is a normal working day, Fri 6 Nov is the day off, Sat 7 Nov works again.
 */
class AppointmentsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-01 08:00:00');
        $this->company = $this->makeCompany();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function doctor(array $profile = [], array $user = []): User
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company, $user);
        DoctorProfile::create(array_merge([
            'company_id' => $this->company->id, 'user_id' => $doctor->id, 'specialty' => 'Cardiology', 'color' => 'c2', 'slot_minutes' => 20, 'schedule' => Schedule::defaults(),
        ], $profile));

        return $doctor;
    }

    private function patient(array $over = []): Patient
    {
        return Patient::factory()->create(array_merge(['company_id' => $this->company->id], $over));
    }

    private function frontDesk(): User
    {
        return $this->makeUser(UserRole::Receptionist, $this->company);
    }

    private function payload(User $doctor, Patient $patient, array $over = []): array
    {
        return array_merge(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'date' => '2026-11-02', 'time' => '10:00', 'duration_minutes' => 20], $over);
    }

    private function appointment(User $doctor, Patient $patient, string $at, int $minutes = 20, string $status = 'booked'): Appointment
    {
        return Appointment::factory()->at($at, $minutes)->status($status)->create([
            'company_id' => $this->company->id, 'doctor_id' => $doctor->id, 'patient_id' => $patient->id,
        ]);
    }

    // ── who ────────────────────────────────────────────────────────────

    public function test_the_front_desk_and_clinical_roles_may_open_appointments_others_may_not(): void
    {
        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get('/appointments')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Appointments/Index'));
        }
        foreach ([UserRole::Cashier, UserRole::Accountant, UserRole::Pharmacist, UserRole::Auditor] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get('/appointments')->assertForbidden();
        }
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/appointments')->assertForbidden();
    }

    // ── the calendar ───────────────────────────────────────────────────

    public function test_the_day_shows_each_doctor_with_the_hours_and_the_appointments(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $this->appointment($doctor, $p, '2026-11-02 10:00');
        $this->appointment($doctor, $this->patient(), '2026-11-02 11:00', 20, 'cancelled');   // not shown

        $this->actingAs($this->frontDesk())->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $page) => $page
            ->where('date', '2026-11-02')->where('today', '2026-11-01')->where('view', 'day')
            ->has('doctors', 1)->where('doctors.0.id', $doctor->id)->where('doctors.0.color', 'c2')->where('doctors.0.works', true)
            ->where('doctors.0.windows', [['09:00', '17:00']])->where('hours', ['from' => 9, 'to' => 17])
            ->has('appointments', 1)->where('appointments.0.time', '10:00')->where('appointments.0.patient.id', $p->id));
    }

    public function test_an_unreadable_date_shows_today(): void
    {
        $this->doctor();

        foreach (['', 'tomorrow', '2026-13-45', '02/11/2026'] as $bad) {
            $this->actingAs($this->frontDesk())->get('/appointments?date='.urlencode($bad))->assertInertia(fn (Assert $p) => $p->where('date', '2026-11-01'));
        }
    }

    public function test_a_day_off_and_a_leave_day_are_marked_on_the_doctors_column(): void
    {
        $doctor = $this->doctor();
        DoctorLeave::create(['company_id' => $this->company->id, 'user_id' => $doctor->id, 'starts_on' => '2026-11-09', 'ends_on' => '2026-11-10']);
        $this->actingAs($this->frontDesk());

        $this->get('/appointments?date=2026-11-06')->assertInertia(fn (Assert $p) => $p->where('doctors.0.works', false)->where('doctors.0.on_leave', false)->where('doctors.0.windows', []));
        $this->get('/appointments?date=2026-11-09')->assertInertia(fn (Assert $p) => $p->where('doctors.0.works', false)->where('doctors.0.on_leave', true));
        $this->get('/appointments?date=2026-11-07')->assertInertia(fn (Assert $p) => $p->where('doctors.0.works', true));
    }

    public function test_the_shown_hours_follow_the_doctors_and_stretch_for_an_early_or_late_appointment(): void
    {
        $doctor = $this->doctor();
        $this->appointment($doctor, $this->patient(), '2026-11-02 18:00', 60);
        $this->actingAs($this->frontDesk());

        $this->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $p) => $p->where('hours.from', 9)->where('hours.to', 19));

        $late = $this->doctor(['schedule' => array_map(fn ($d) => ['day' => $d, 'on' => true, 'from' => '12:00', 'to' => '20:00', 'break_from' => null, 'break_to' => null], range(0, 6))]);
        $this->get('/appointments?date=2026-11-03')->assertInertia(fn (Assert $p) => $p->where('hours.from', 9)->where('hours.to', 20));
    }

    public function test_the_week_counts_appointments_per_doctor_per_day_and_leaves_out_cancelled_ones(): void
    {
        $doctor = $this->doctor();
        $this->appointment($doctor, $this->patient(), '2026-11-02 10:00');
        $this->appointment($doctor, $this->patient(), '2026-11-02 11:00');
        $this->appointment($doctor, $this->patient(), '2026-11-02 12:00', 20, 'cancelled');
        $this->appointment($doctor, $this->patient(), '2026-11-04 09:00');
        $this->appointment($doctor, $this->patient(), '2026-11-09 09:00');   // next week

        $this->actingAs($this->frontDesk())->get('/appointments?date=2026-11-03&view=week')->assertInertia(fn (Assert $p) => $p
            ->where('view', 'week')
            ->where('week_days.0.date', '2026-10-31')   // the week starts on Saturday
            ->where('week_days.6.date', '2026-11-06')
            ->where("week.{$doctor->id}.2026-11-02", 2)->where("week.{$doctor->id}.2026-11-04", 1)->missing("week.{$doctor->id}.2026-11-09"));
    }

    public function test_only_my_organizations_doctors_and_appointments_appear(): void
    {
        $mine = $this->doctor();
        $other = Company::factory()->create();
        $theirDoctor = $this->makeUser(UserRole::Doctor, $other);
        $theirPatient = Patient::factory()->create(['company_id' => $other->id]);
        Appointment::factory()->at('2026-11-02 10:00')->create(['company_id' => $other->id, 'doctor_id' => $theirDoctor->id, 'patient_id' => $theirPatient->id]);

        $this->actingAs($this->frontDesk())->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $p) => $p
            ->has('doctors', 1)->where('doctors.0.id', $mine->id)->has('appointments', 0));
    }

    public function test_the_page_still_opens_with_a_no_show_a_waiting_person_and_another_organization_around(): void
    {
        // Regression: the no-show and waiting lists once asked the database for a column that does not exist, and the page broke.
        $doctor = $this->doctor();
        $past = $this->appointment($doctor, $this->patient(), '2026-11-01 07:00');
        $past->update(['status' => 'noshow']);
        \App\Models\WaitingEntry::create(['company_id' => $this->company->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $doctor->id, 'status' => 'open']);
        $this->makeUser(UserRole::Doctor, Company::factory()->create());

        $this->actingAs($this->frontDesk())->get('/appointments?date=2026-11-01')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('doctors', 1)->has('noshows', 1)->where('noshows.0.doctor.name', $doctor->name)->has('waiting', 1)->where('waiting.0.doctor.name', $doctor->name)->where('waiting.0.doctor.id', $doctor->id)->where('waiting.0.doctor.branch_id', $doctor->branch_id));
    }

    public function test_a_switched_off_doctor_is_not_a_column_unless_they_still_have_that_day_booked(): void
    {
        $gone = $this->doctor([], ['is_active' => false]);
        $this->actingAs($this->frontDesk());
        $this->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $p) => $p->has('doctors', 0));

        $this->appointment($gone, $this->patient(), '2026-11-02 10:00');
        $this->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $p) => $p->has('doctors', 1)->has('appointments', 1));
    }

    public function test_the_branch_switcher_narrows_the_day(): void
    {
        $b1 = Branch::withoutGlobalScopes()->where('company_id', $this->company->id)->first();
        $b2 = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Second']);
        $d1 = $this->doctor([], ['branch_id' => $b1->id]);
        $d2 = $this->doctor([], ['branch_id' => $b2->id]);
        $this->appointment($d1, $this->patient(), '2026-11-02 10:00')->update(['branch_id' => $b1->id]);
        $this->appointment($d2, $this->patient(), '2026-11-02 11:00')->update(['branch_id' => $b2->id]);

        $owner = $this->makeUser(UserRole::Owner, $this->company);
        $this->actingAs($owner)->withSession(['branch_id' => $b2->id])->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $p) => $p
            ->has('doctors', 1)->where('doctors.0.id', $d2->id)->has('appointments', 1)->where('appointments.0.time', '11:00'));
        $this->withSession(['branch_id' => 0])->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $p) => $p->has('doctors', 2)->has('appointments', 2));
    }

    // ── booking ────────────────────────────────────────────────────────

    public function test_a_free_time_is_booked_and_recorded(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $desk = $this->frontDesk();
        $service = Service::factory()->create(['company_id' => $this->company->id]);

        $this->actingAs($desk)->post('/appointments', $this->payload($doctor, $p, ['service_id' => $service->id, 'notes' => 'Chest pain', 'reminder' => false]))
            ->assertSessionHasNoErrors()->assertRedirect('/appointments?date=2026-11-02');

        $a = Appointment::firstOrFail();
        $this->assertSame($this->company->id, $a->company_id);
        $this->assertSame('booked', $a->status);
        $this->assertSame('2026-11-02 10:00:00', $a->starts_at->toDateTimeString());
        $this->assertSame('2026-11-02 10:20:00', $a->ends_at->toDateTimeString());
        $this->assertSame($service->id, $a->service_id);
        $this->assertFalse($a->reminder);
        $this->assertSame('Chest pain', $a->notes);
        $this->assertSame($desk->id, $a->created_by);
        $this->assertNotNull($a->branch_id);
        $this->assertDatabaseHas('audit_logs', ['event' => 'appointment.booked', 'company_id' => $this->company->id, 'subject_id' => $a->id]);
    }

    public function test_back_to_back_appointments_are_allowed(): void
    {
        $doctor = $this->doctor();
        $this->actingAs($this->frontDesk());

        foreach (['09:00', '09:20', '09:40'] as $time) {
            $this->post('/appointments', $this->payload($doctor, $this->patient(), ['time' => $time]))->assertSessionHasNoErrors();
        }
        $this->assertSame(3, Appointment::count());
    }

    public function test_the_doctors_hours_and_other_bookings_are_enforced(): void
    {
        $doctor = $this->doctor(['schedule' => collect(Schedule::defaults())->map(fn ($d) => $d['day'] === 1 ? array_merge($d, ['break_from' => '13:00', 'break_to' => '14:00']) : $d)->all()]);
        $this->appointment($doctor, $this->patient(), '2026-11-02 10:00');
        $this->actingAs($this->frontDesk());
        $p = $this->patient();

        $bad = [
            ['time' => '10:10'],                               // overlaps the 10:00 appointment
            ['time' => '09:50', 'duration_minutes' => 30],     // runs into it
            ['time' => '08:40'],                               // before opening
            ['time' => '16:50'],                               // past closing
            ['time' => '13:10'],                               // in the break
            ['time' => '12:50', 'duration_minutes' => 30],     // runs into the break
            ['date' => '2026-11-06'],                          // Friday: day off
            ['date' => '2026-10-31', 'time' => '10:00'],       // yesterday
        ];

        foreach ($bad as $over) {
            $this->post('/appointments', $this->payload($doctor, $p, $over))->assertSessionHasErrors('time');
        }
        $this->assertSame(1, Appointment::count(), 'nothing was added');
    }

    public function test_a_time_later_today_is_fine_and_a_time_that_has_passed_is_not(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $this->actingAs($this->frontDesk());

        Carbon::setTestNow('2026-11-01 10:30:00');
        $this->post('/appointments', $this->payload($doctor, $p, ['date' => '2026-11-01', 'time' => '10:00']))->assertSessionHasErrors('time');
        $this->post('/appointments', $this->payload($doctor, $p, ['date' => '2026-11-01', 'time' => '10:40']))->assertSessionHasNoErrors();
    }

    public function test_leave_blocks_booking(): void
    {
        $doctor = $this->doctor();
        DoctorLeave::create(['company_id' => $this->company->id, 'user_id' => $doctor->id, 'starts_on' => '2026-11-03', 'ends_on' => '2026-11-04']);
        $this->actingAs($this->frontDesk());

        $this->post('/appointments', $this->payload($doctor, $this->patient(), ['date' => '2026-11-03']))->assertSessionHasErrors('time');
        $this->post('/appointments', $this->payload($doctor, $this->patient(), ['date' => '2026-11-04']))->assertSessionHasErrors('time');
        $this->post('/appointments', $this->payload($doctor, $this->patient(), ['date' => '2026-11-05']))->assertSessionHasNoErrors();
    }

    public function test_the_same_patient_cannot_be_in_two_places_at_once(): void
    {
        $one = $this->doctor();
        $two = $this->doctor();
        $p = $this->patient();
        $this->appointment($one, $p, '2026-11-02 10:00');
        $this->actingAs($this->frontDesk());

        $this->post('/appointments', $this->payload($two, $p, ['time' => '10:10']))->assertSessionHasErrors('time');
        $this->post('/appointments', $this->payload($two, $p, ['time' => '10:20']))->assertSessionHasNoErrors();
        $this->post('/appointments', $this->payload($two, $this->patient(), ['time' => '10:00']))->assertSessionHasNoErrors();   // a different patient with the other doctor
    }

    public function test_a_cancelled_or_no_show_appointment_frees_the_time_and_a_done_one_does_not(): void
    {
        $doctor = $this->doctor();
        $this->actingAs($this->frontDesk());

        $this->appointment($doctor, $this->patient(), '2026-11-02 09:00', 20, 'cancelled');
        $this->appointment($doctor, $this->patient(), '2026-11-02 10:00', 20, 'noshow');
        $this->appointment($doctor, $this->patient(), '2026-11-02 11:00', 20, 'done');
        $this->appointment($doctor, $this->patient(), '2026-11-02 12:00', 20, 'arrived');

        $this->post('/appointments', $this->payload($doctor, $this->patient(), ['time' => '09:00']))->assertSessionHasNoErrors();
        $this->post('/appointments', $this->payload($doctor, $this->patient(), ['time' => '10:00']))->assertSessionHasNoErrors();
        $this->post('/appointments', $this->payload($doctor, $this->patient(), ['time' => '11:00']))->assertSessionHasErrors('time');
        $this->post('/appointments', $this->payload($doctor, $this->patient(), ['time' => '12:00']))->assertSessionHasErrors('time');
    }

    public function test_the_form_rules(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $inactive = Service::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        $nurse = $this->makeUser(UserRole::Nurse, $this->company);
        $this->actingAs($this->frontDesk());

        $this->post('/appointments', $this->payload($doctor, $p, ['patient_id' => null]))->assertSessionHasErrors('patient_id');
        $this->post('/appointments', $this->payload($doctor, $p, ['doctor_id' => $nurse->id]))->assertSessionHasErrors('doctor_id');
        $this->post('/appointments', $this->payload($doctor, $p, ['service_id' => $inactive->id]))->assertSessionHasErrors('service_id');
        $this->post('/appointments', $this->payload($doctor, $p, ['time' => '25:00']))->assertSessionHasErrors('time');
        $this->post('/appointments', $this->payload($doctor, $p, ['date' => '02/11/2026']))->assertSessionHasErrors('date');
        $this->post('/appointments', $this->payload($doctor, $p, ['duration_minutes' => 2]))->assertSessionHasErrors('duration_minutes');
        $this->post('/appointments', $this->payload($doctor, $p, ['duration_minutes' => 999]))->assertSessionHasErrors('duration_minutes');
        $this->assertSame(0, Appointment::count());
    }

    public function test_a_switched_off_doctor_and_another_organizations_people_cannot_be_booked(): void
    {
        $off = $this->doctor([], ['is_active' => false]);
        $other = Company::factory()->create();
        $theirDoctor = $this->makeUser(UserRole::Doctor, $other);
        $theirPatient = Patient::factory()->create(['company_id' => $other->id]);
        $doctor = $this->doctor();
        $this->actingAs($this->frontDesk());

        $this->post('/appointments', $this->payload($off, $this->patient()))->assertSessionHasErrors('doctor_id');
        $this->post('/appointments', $this->payload($theirDoctor, $this->patient()))->assertSessionHasErrors('doctor_id');
        $this->post('/appointments', $this->payload($doctor, $theirPatient))->assertSessionHasErrors('patient_id');
    }

    public function test_a_doctor_without_a_saved_schedule_uses_the_default_week(): void
    {
        $old = $this->makeUser(UserRole::Doctor, $this->company);   // an old record, no profile
        $this->actingAs($this->frontDesk());

        $this->post('/appointments', $this->payload($old, $this->patient()))->assertSessionHasNoErrors();
        $this->post('/appointments', $this->payload($old, $this->patient(), ['date' => '2026-11-06']))->assertSessionHasErrors('time');   // Friday
    }

    public function test_a_person_waiting_for_a_slot_leaves_the_list_when_booked(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $other = $this->patient();
        $mine = WaitingEntry::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'status' => 'open']);
        $theirs = WaitingEntry::create(['company_id' => $this->company->id, 'patient_id' => $other->id, 'status' => 'open']);

        $this->actingAs($this->frontDesk())->post('/appointments', $this->payload($doctor, $p, ['waiting_id' => $mine->id]))->assertSessionHasNoErrors();

        $this->assertSame('booked', $mine->fresh()->status);
        $this->assertSame('open', $theirs->fresh()->status);
    }

    // ── changing, cancelling, no-shows ─────────────────────────────────

    public function test_an_appointment_can_be_moved_and_it_does_not_clash_with_itself(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $a = $this->appointment($doctor, $p, '2026-11-02 10:00');
        $this->actingAs($this->frontDesk());

        $this->patch("/appointments/{$a->id}", $this->payload($doctor, $p, ['time' => '10:10']))->assertSessionHasNoErrors();   // overlaps only itself
        $this->assertSame('10:10', $a->fresh()->starts_at->format('H:i'));
        $this->assertSame('10:30', $a->fresh()->ends_at->format('H:i'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'appointment.rescheduled', 'subject_id' => $a->id]);

        $this->appointment($doctor, $this->patient(), '2026-11-02 11:00');
        $this->patch("/appointments/{$a->id}", $this->payload($doctor, $p, ['time' => '11:00']))->assertSessionHasErrors('time');
        $this->assertSame('10:10', $a->fresh()->starts_at->format('H:i'));
    }

    public function test_an_appointment_can_move_to_another_doctor(): void
    {
        $one = $this->doctor();
        $two = $this->doctor();
        $p = $this->patient();
        $a = $this->appointment($one, $p, '2026-11-02 10:00');

        $this->actingAs($this->frontDesk())->patch("/appointments/{$a->id}", $this->payload($two, $p))->assertSessionHasNoErrors();

        $this->assertSame($two->id, $a->fresh()->doctor_id);
    }

    public function test_only_a_booked_appointment_can_be_changed(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $this->actingAs($this->frontDesk());

        foreach (['done', 'noshow', 'cancelled', 'inconsult'] as $status) {
            $a = $this->appointment($doctor, $p, '2026-11-03 10:00', 20, $status);
            $this->patch("/appointments/{$a->id}", $this->payload($doctor, $p, ['time' => '12:00']))->assertStatus(422);
        }
    }

    public function test_cancelling_frees_the_time_and_keeps_the_reason(): void
    {
        $doctor = $this->doctor();
        $a = $this->appointment($doctor, $this->patient(), '2026-11-02 10:00');
        $this->actingAs($this->frontDesk());

        $this->post("/appointments/{$a->id}/cancel", ['reason' => 'Patient travelling'])->assertSessionHasNoErrors();

        $a->refresh();
        $this->assertSame('cancelled', $a->status);
        $this->assertSame('Patient travelling', $a->cancel_reason);
        $this->assertNotNull($a->cancelled_at);
        $this->assertDatabaseHas('audit_logs', ['event' => 'appointment.cancelled', 'subject_id' => $a->id]);

        $this->post('/appointments', $this->payload($doctor, $this->patient()))->assertSessionHasNoErrors();   // the time is free again
    }

    public function test_a_finished_appointment_cannot_be_cancelled(): void
    {
        $a = $this->appointment($this->doctor(), $this->patient(), '2026-11-02 10:00', 20, 'done');

        $this->actingAs($this->frontDesk())->post("/appointments/{$a->id}/cancel")->assertStatus(422);
        $this->assertSame('done', $a->fresh()->status);
    }

    public function test_a_no_show_is_marked_only_once_the_time_has_started_and_then_followed_up(): void
    {
        $doctor = $this->doctor();
        $future = $this->appointment($doctor, $this->patient(), '2026-11-02 10:00');
        $past = $this->appointment($doctor, $this->patient(), '2026-11-01 07:00');
        $desk = $this->frontDesk();
        $this->actingAs($desk);

        $this->post("/appointments/{$future->id}/noshow")->assertStatus(422);
        $this->post("/appointments/{$past->id}/noshow")->assertSessionHasNoErrors();
        $this->assertSame('noshow', $past->fresh()->status);

        $this->get('/appointments?date=2026-11-01')->assertInertia(fn (Assert $p) => $p->has('noshows', 1)->where('noshows.0.id', $past->id)->where('noshows.0.called', false));

        $this->post("/appointments/{$past->id}/called")->assertSessionHasNoErrors();
        $this->assertNotNull($past->fresh()->noshow_called_at);
        $this->assertSame($desk->id, $past->fresh()->noshow_called_by);
        $this->get('/appointments?date=2026-11-01')->assertInertia(fn (Assert $p) => $p->where('noshows.0.called', true));

        $this->post("/appointments/{$future->id}/called")->assertStatus(422);   // only a no-show needs a call
    }

    public function test_another_organizations_appointment_does_not_exist_for_me(): void
    {
        $other = Company::factory()->create();
        $theirDoctor = $this->makeUser(UserRole::Doctor, $other);
        $theirs = Appointment::factory()->at('2026-11-02 10:00')->create(['company_id' => $other->id, 'doctor_id' => $theirDoctor->id, 'patient_id' => Patient::factory()->create(['company_id' => $other->id])->id]);
        $doctor = $this->doctor();
        $this->actingAs($this->frontDesk());

        $this->patch("/appointments/{$theirs->id}", $this->payload($doctor, $this->patient()))->assertNotFound();
        $this->post("/appointments/{$theirs->id}/cancel")->assertNotFound();
        $this->post("/appointments/{$theirs->id}/noshow")->assertNotFound();
        $this->assertSame('booked', $theirs->fresh()->status);
    }

    // ── waiting list ───────────────────────────────────────────────────

    public function test_people_are_added_to_and_removed_from_the_waiting_list(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $this->actingAs($this->frontDesk());

        $this->post('/appointments/waiting', ['patient_id' => $p->id, 'doctor_id' => $doctor->id, 'note' => 'Wants an earlier slot'])->assertSessionHasNoErrors();
        $this->post('/appointments/waiting', ['patient_id' => $this->patient()->id])->assertSessionHasNoErrors();   // any doctor

        $this->get('/appointments')->assertInertia(fn (Assert $page) => $page->has('waiting', 2)->where('waiting.0.note', 'Wants an earlier slot')->where('waiting.1.doctor', null));

        $entry = WaitingEntry::where('patient_id', $p->id)->firstOrFail();
        $this->delete("/appointments/waiting/{$entry->id}")->assertSessionHasNoErrors();
        $this->get('/appointments')->assertInertia(fn (Assert $page) => $page->has('waiting', 1));
        $this->assertDatabaseHas('audit_logs', ['event' => 'waiting.added', 'company_id' => $this->company->id]);
    }

    public function test_the_waiting_list_only_takes_my_organizations_patients_and_doctors(): void
    {
        $other = Company::factory()->create();
        $theirPatient = Patient::factory()->create(['company_id' => $other->id]);
        $theirDoctor = $this->makeUser(UserRole::Doctor, $other);
        $this->actingAs($this->frontDesk());

        $this->post('/appointments/waiting', ['patient_id' => $theirPatient->id])->assertSessionHasErrors('patient_id');
        $this->post('/appointments/waiting', ['patient_id' => $this->patient()->id, 'doctor_id' => $theirDoctor->id])->assertSessionHasErrors('doctor_id');
        $this->assertSame(0, WaitingEntry::count());
    }

    // ── answers for the booking window ─────────────────────────────────

    public function test_the_window_is_told_whether_a_time_is_free_and_which_times_are_free(): void
    {
        $doctor = $this->doctor();
        $this->appointment($doctor, $this->patient(), '2026-11-02 09:00');
        $this->actingAs($this->frontDesk());

        $free = $this->getJson("/appointments/availability?doctor_id={$doctor->id}&date=2026-11-02&time=10:00&duration=20")->assertOk();
        $free->assertJsonPath('ok', true)->assertJsonCount(0, 'problems');
        $this->assertContains('10:00', $free->json('slots'));
        $this->assertNotContains('09:00', $free->json('slots'), 'already taken');
        $this->assertContains('09:20', $free->json('slots'));
        $this->assertCount(23, $free->json('slots'), '24 slots a day minus the one taken');

        $busy = $this->getJson("/appointments/availability?doctor_id={$doctor->id}&date=2026-11-02&time=09:10&duration=20")->assertOk();
        $busy->assertJsonPath('ok', false)->assertJsonPath('problems.0.code', 'doctor_busy');
        $this->assertNotSame('', $busy->json('problems.0.message'));
    }

    public function test_the_window_says_why_a_day_has_no_times(): void
    {
        $doctor = $this->doctor();
        $this->actingAs($this->frontDesk());

        $friday = $this->getJson("/appointments/availability?doctor_id={$doctor->id}&date=2026-11-06&time=10:00&duration=20")->assertOk();
        $friday->assertJsonPath('ok', false)->assertJsonPath('problems.0.code', 'day_off')->assertJsonPath('slots', []);

        $past = $this->getJson("/appointments/availability?doctor_id={$doctor->id}&date=2026-10-30&time=10:00&duration=20")->assertOk();
        $past->assertJsonPath('slots', []);
        $this->assertContains('past', array_column($past->json('problems'), 'code'));
    }

    public function test_todays_free_times_start_after_now(): void
    {
        $doctor = $this->doctor();
        Carbon::setTestNow('2026-11-01 10:10:00');
        $this->actingAs($this->frontDesk());

        $slots = $this->getJson("/appointments/availability?doctor_id={$doctor->id}&date=2026-11-01&duration=20")->json('slots');

        $this->assertSame('10:20', $slots[0], 'the first slot on the grid after 10:10');
        $this->assertNotContains('10:00', $slots);
    }

    public function test_when_changing_an_appointment_its_own_time_still_counts_as_free(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $a = $this->appointment($doctor, $p, '2026-11-02 10:00');
        $this->actingAs($this->frontDesk());

        $this->getJson("/appointments/availability?doctor_id={$doctor->id}&date=2026-11-02&time=10:00&duration=20&patient_id={$p->id}")->assertJsonPath('ok', false);
        $this->getJson("/appointments/availability?doctor_id={$doctor->id}&date=2026-11-02&time=10:00&duration=20&patient_id={$p->id}&except={$a->id}")->assertJsonPath('ok', true);
    }

    public function test_patients_are_found_by_name_phone_or_number_inside_my_organization_only(): void
    {
        $mine = $this->patient(['name' => 'Salma Adel', 'phone' => '0100 123 4567', 'phone_normal' => '1001234567', 'code' => 'P-10001', 'seq' => 1]);
        Patient::factory()->create(['company_id' => Company::factory()->create()->id, 'name' => 'Salma Elsewhere']);
        $this->actingAs($this->frontDesk());

        $this->getJson('/appointments/patients?q=Salma')->assertJsonCount(1, 'patients')->assertJsonPath('patients.0.id', $mine->id);
        $this->getJson('/appointments/patients?q='.urlencode('+20 100 123 4567'))->assertJsonCount(1, 'patients');
        $this->getJson('/appointments/patients?q=P-10001')->assertJsonCount(1, 'patients');
        $this->getJson('/appointments/patients?q=S')->assertJsonCount(0, 'patients');   // too short to search
    }

    // ── around the calendar ────────────────────────────────────────────

    public function test_the_page_opens_the_booking_for_a_patient_who_was_just_registered(): void
    {
        $this->doctor();
        $p = $this->patient();

        $this->actingAs($this->frontDesk())->get("/appointments?patient={$p->id}")->assertInertia(fn (Assert $page) => $page->where('prefill.id', $p->id)->where('prefill.code', $p->code));
    }

    public function test_the_patient_profile_lists_upcoming_appointments_and_offers_to_book(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient();
        $this->appointment($doctor, $p, '2026-11-02 10:00');
        $this->appointment($doctor, $p, '2026-11-03 10:00', 20, 'cancelled');
        $this->appointment($doctor, $p, '2026-10-20 10:00', 20, 'done');

        $this->actingAs($this->frontDesk())->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page
            ->where('can_book', true)->has('upcoming', 1)->where('upcoming.0.date', '2026-11-02')->where('upcoming.0.time', '10:00'));
    }

    public function test_saving_a_new_patient_can_continue_to_booking(): void
    {
        $this->doctor();

        $this->actingAs($this->frontDesk())->post('/patients', ['name' => 'New Person', 'gender' => 'F', 'phone' => '0100 555 7777', 'after' => 'book'])->assertSessionHasNoErrors();

        $p = Patient::where('name', 'New Person')->firstOrFail();
        $this->get("/appointments?patient={$p->id}")->assertOk();
    }

    public function test_deleting_an_organization_removes_its_appointments_and_waiting_list(): void
    {
        $this->company->update(['name' => 'Doomed']);
        $doctor = $this->doctor();
        $p = $this->patient();
        $this->appointment($doctor, $p, '2026-11-02 10:00');
        WaitingEntry::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'status' => 'open']);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$this->company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        foreach (['appointments', 'waiting_entries'] as $table) {
            $this->assertSame(0, DB::table($table)->where('company_id', $this->company->id)->count(), $table);
        }
    }

    // ── what the desk is told ───────────────────────────────────────────

    public function test_the_calendar_says_who_pays_for_each_patient(): void
    {
        $doctor = $this->doctor();
        $p = $this->patient(['payer_type' => 'cash']);
        $this->appointment($doctor, $p, '2026-11-02 10:00');
        $this->appointment($doctor, $p, '2026-11-02 12:00', 20, 'noshow');
        WaitingEntry::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'status' => 'open']);

        $this->actingAs($this->frontDesk())->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $page) => $page
            ->where('appointments.0.patient.payer_type', 'cash')->where('noshows.0.patient.payer_type', 'cash')->where('waiting.0.patient.payer_type', 'cash'));
    }

    public function test_an_arrived_patient_leaves_the_queue_before_the_appointment_is_cancelled(): void
    {
        $a = $this->appointment($this->doctor(), $this->patient(), '2026-11-01 10:00');
        $this->actingAs($this->frontDesk())->post('/queue/checkin', ['appointment_id' => $a->id])->assertSessionHasNoErrors();

        $this->post("/appointments/{$a->id}/cancel")->assertStatus(422);
        $this->assertSame('arrived', $a->fresh()->status);

        $this->post('/queue/'.QueueEntry::query()->value('id').'/leave');
        $this->post("/appointments/{$a->id}/cancel", ['reason' => 'Went home'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $a->fresh()->status);
    }

    public function test_a_patient_waits_once_for_the_same_doctor(): void
    {
        [$d, $e, $p] = [$this->doctor(), $this->doctor(), $this->patient()];
        $this->actingAs($this->frontDesk());
        $wait = fn (array $o) => $this->post('/appointments/waiting', ['patient_id' => $p->id] + $o);

        $wait(['doctor_id' => $d->id])->assertSessionHasNoErrors();
        $wait(['doctor_id' => $d->id, 'note' => 'again'])->assertSessionHasErrors(['patient_id' => __('ui.ap_waiting_already')]);
        $wait(['doctor_id' => $e->id])->assertSessionHasNoErrors();
        $wait(['doctor_id' => ''])->assertSessionHasNoErrors();
        $wait(['doctor_id' => '', 'note' => 'again'])->assertSessionHasErrors('patient_id');

        WaitingEntry::query()->where('doctor_id', $d->id)->update(['status' => 'booked']);
        $wait(['doctor_id' => $d->id, 'note' => 'later'])->assertSessionHasNoErrors();
    }

    public function test_nobody_waits_for_a_doctor_who_was_switched_off(): void
    {
        $doctor = $this->doctor([], ['is_active' => false]);
        $p = $this->patient();
        WaitingEntry::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'doctor_id' => $doctor->id, 'status' => 'open']);

        $this->actingAs($this->frontDesk())->post('/appointments/waiting', ['patient_id' => $this->patient()->id, 'doctor_id' => $doctor->id])->assertSessionHasErrors('doctor_id');
        $this->assertSame(1, WaitingEntry::count());
        $this->get('/appointments')->assertInertia(fn (Assert $page) => $page->where('waiting.0.doctor.bookable', false));
    }

    public function test_a_booking_keeps_its_service_after_the_service_was_switched_off(): void
    {
        [$own, $other] = Service::factory()->count(2)->create(['company_id' => $this->company->id, 'is_active' => false])->all();
        [$d, $p] = [$this->doctor(), $this->patient()];
        $a = $this->appointment($d, $p, '2026-11-02 10:00');
        $a->update(['service_id' => $own->id]);
        $this->actingAs($this->frontDesk());

        $this->patch("/appointments/{$a->id}", $this->payload($d, $p, ['time' => '14:00', 'service_id' => $other->id]))->assertSessionHasErrors('service_id');
        $this->patch("/appointments/{$a->id}", $this->payload($d, $p, ['time' => '14:00', 'service_id' => $own->id]))->assertSessionHasNoErrors();
        $this->assertSame('14:00', $a->fresh()->starts_at->format('H:i'));
        $this->post('/appointments', $this->payload($d, $this->patient(), ['service_id' => $own->id]))->assertSessionHasErrors('service_id');
    }

    public function test_a_note_is_saved_after_the_hour_has_started(): void
    {
        [$d, $p] = [$this->doctor(), $this->patient()];
        $a = $this->appointment($d, $p, '2026-11-01 07:40');
        $this->actingAs($this->frontDesk());
        $same = $this->payload($d, $p, ['date' => '2026-11-01', 'time' => '07:40', 'notes' => 'late']);

        $this->patch("/appointments/{$a->id}", $same)->assertSessionHasNoErrors();
        $this->assertSame('late', $a->fresh()->notes);
        $this->patch("/appointments/{$a->id}", ['time' => '07:50'] + $same)->assertSessionHasErrors('time');

        DoctorLeave::create(['company_id' => $this->company->id, 'user_id' => $d->id, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-01']);
        $this->patch("/appointments/{$a->id}", ['notes' => 'called'] + $same)->assertSessionHasNoErrors();
        $this->assertSame('called', $a->fresh()->notes);
    }

    public function test_a_branch_that_is_switched_off_takes_no_booking(): void
    {
        $on  = Branch::factory()->create(['company_id' => $this->company->id]);
        $off = Branch::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        [$d, $p] = [$this->doctor(), $this->patient()];
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));

        $this->post('/appointments', $this->payload($d, $p, ['branch_id' => $off->id]))->assertSessionHasErrors(['branch_id' => __('ui.ap_branch_off')]);
        $this->post('/appointments', $this->payload($d, $p, ['branch_id' => $on->id]))->assertSessionHasNoErrors();

        // a booking that is already there can still be moved
        $q = $this->patient();
        $a = $this->appointment($d, $q, '2026-11-02 12:00');
        $a->update(['branch_id' => $off->id]);
        $this->patch("/appointments/{$a->id}", $this->payload($d, $q, ['time' => '13:00', 'branch_id' => $off->id]))->assertSessionHasNoErrors();
        $this->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $page) => $page->where('appointments.0.branch', null)->has('appointments.1.branch.name'));
    }

    public function test_a_manager_who_stopped_seeing_patients_keeps_his_booked_cards_on_the_calendar(): void
    {
        $m = $this->makeUser(UserRole::BranchManager, $this->company, ['sees_patients' => false]);
        $this->appointment($m, $this->patient(), '2026-11-02 11:00');

        $this->actingAs($this->frontDesk())->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $page) => $page
            ->has('appointments', 1)->has('doctors', 1)->where('doctors.0.id', $m->id)->where('doctors.0.bookable', false));
    }
}

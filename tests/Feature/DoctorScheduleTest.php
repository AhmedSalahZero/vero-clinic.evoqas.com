<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Company;
use App\Models\DoctorLeave;
use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use App\Support\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Phase 4, step 2 — when each doctor can be booked: weekly hours, slot length, colour and leave. */
class DoctorScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $over = [], array $doctor = []): array
    {
        return array_merge([
            'name' => 'Dr. New Doctor', 'email' => 'new.doctor@clinic.test', 'role' => 'doctor', 'language' => 'en',
            'password' => 'Strong#Pass1', 'password_confirmation' => 'Strong#Pass1',
            'doctor' => array_merge(['specialty' => 'Cardiology', 'specialty_ar' => 'القلب', 'color' => 'c2', 'slot_minutes' => 30, 'schedule' => Schedule::defaults()], $doctor),
        ], $over);
    }

    /** A doctor with a saved default week. */
    private function doctor(Company $company, array $profile = []): User
    {
        $doctor = $this->makeUser(UserRole::Doctor, $company);
        DoctorProfile::create(array_merge([
            'company_id' => $company->id, 'user_id' => $doctor->id, 'color' => 'c1', 'slot_minutes' => 20, 'schedule' => Schedule::defaults(),
        ], $profile));

        return $doctor;
    }

    // ── saving a doctor's calendar settings ────────────────────────────

    public function test_creating_a_doctor_saves_the_calendar_settings(): void
    {
        $company = $this->makeCompany();
        $this->actingAs($this->makeUser(UserRole::Owner, $company))->post('/users', $this->payload())->assertSessionHasNoErrors();

        $doctor  = User::where('email', 'new.doctor@clinic.test')->firstOrFail();
        $profile = DoctorProfile::where('user_id', $doctor->id)->firstOrFail();

        $this->assertSame($company->id, $profile->company_id);
        $this->assertSame('Cardiology', $profile->specialty);
        $this->assertSame('القلب', $profile->specialty_ar);
        $this->assertSame('c2', $profile->color);
        $this->assertSame(30, $profile->slot_minutes);
        $this->assertCount(7, $profile->schedule);
        $this->assertFalse($profile->schedule[5]['on'], 'Friday is off');
        $this->assertTrue($profile->schedule[6]['on']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'doctor.schedule_updated', 'company_id' => $company->id]);
    }

    public function test_the_form_for_a_new_person_starts_with_the_default_week(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner))->get('/users/create')->assertInertia(fn (Assert $p) => $p
            ->has('doctor.schedule', 7)->where('doctor.schedule.5.on', false)->where('doctor.schedule.6.on', true)
            ->where('doctor.schedule.6.from', '09:00')->where('doctor.schedule.6.to', '17:00')->where('doctor.slot_minutes', 20)
            ->where('slot_choices', [10, 15, 20, 30, 45, 60]));
    }

    public function test_a_doctor_needs_the_calendar_settings(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $payload = $this->payload();
        unset($payload['doctor']);

        $this->actingAs($owner)->post('/users', $payload)->assertSessionHasErrors('doctor');
        $this->assertDatabaseMissing('users', ['email' => 'new.doctor@clinic.test']);
    }

    public function test_other_roles_get_no_calendar_settings(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner))->post('/users', $this->payload(['role' => 'nurse']))->assertSessionHasNoErrors();

        $this->assertSame(0, DoctorProfile::count());
    }

    public function test_an_impossible_week_is_refused_and_names_the_day(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $week = Schedule::defaults();
        $week[1] = ['day' => 1, 'on' => true, 'from' => '17:00', 'to' => '09:00', 'break_from' => null, 'break_to' => null];

        $this->actingAs($owner)->post('/users', $this->payload([], ['schedule' => $week]))->assertSessionHasErrors('doctor.schedule.1.to');
        $this->assertDatabaseMissing('users', ['email' => 'new.doctor@clinic.test']);

        $week = Schedule::defaults();
        $week[6]['break_from'] = '13:00';   // half a break
        $this->post('/users', $this->payload([], ['schedule' => $week]))->assertSessionHasErrors('doctor.schedule.6.to');

        $week = Schedule::defaults();
        $week[6]['break_from'] = '16:00';
        $week[6]['break_to'] = '18:00';     // a break after closing
        $this->post('/users', $this->payload([], ['schedule' => $week]))->assertSessionHasErrors('doctor.schedule.6.to');
    }

    public function test_a_silly_slot_length_colour_or_time_is_refused(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner));

        $this->post('/users', $this->payload([], ['slot_minutes' => 25]))->assertSessionHasErrors('doctor.slot_minutes');
        $this->post('/users', $this->payload([], ['color' => 'c9']))->assertSessionHasErrors('doctor.color');

        $week = Schedule::defaults();
        $week[1]['from'] = '9am';
        $this->post('/users', $this->payload([], ['schedule' => $week]))->assertSessionHasErrors('doctor.schedule.1.from');

        $this->post('/users', $this->payload([], ['schedule' => array_slice(Schedule::defaults(), 0, 5)]))->assertSessionHasErrors('doctor.schedule');
        $this->assertSame(0, DoctorProfile::count());
    }

    public function test_a_doctor_may_work_no_days_at_all_for_now(): void
    {
        $week = array_map(fn ($d) => ['day' => $d, 'on' => false, 'from' => '09:00', 'to' => '17:00', 'break_from' => null, 'break_to' => null], range(0, 6));

        $this->actingAs($this->makeUser(UserRole::Owner))->post('/users', $this->payload([], ['schedule' => $week]))->assertSessionHasNoErrors();
        $this->assertSame([], DoctorProfile::firstOrFail()->slotsOn('2026-11-07'), 'no working day, no slots');
    }

    public function test_editing_updates_the_schedule_and_the_page_shows_what_was_saved(): void
    {
        $company = $this->makeCompany();
        $doctor  = $this->doctor($company);
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $week = Schedule::defaults();
        $week[6] = ['day' => 6, 'on' => true, 'from' => '10:00', 'to' => '18:00', 'break_from' => '14:00', 'break_to' => '15:00'];

        $this->actingAs($owner)->patch("/users/{$doctor->id}", [
            'name' => $doctor->name, 'role' => 'doctor', 'language' => 'en',
            'doctor' => ['specialty' => 'Dermatology', 'specialty_ar' => null, 'color' => 'c5', 'slot_minutes' => 45, 'schedule' => $week],
        ])->assertSessionHasNoErrors()->assertRedirect('/users');

        $profile = $doctor->fresh()->doctorProfile;
        $this->assertSame('Dermatology', $profile->specialty);
        $this->assertSame('c5', $profile->color);
        $this->assertSame(45, $profile->slot_minutes);
        $this->assertSame('14:00', $profile->schedule[6]['break_from']);
        $this->assertSame(1, DoctorProfile::where('user_id', $doctor->id)->count(), 'one profile per doctor');

        $this->get("/users/{$doctor->id}/edit")->assertInertia(fn (Assert $p) => $p
            ->where('doctor.specialty', 'Dermatology')->where('doctor.slot_minutes', 45)->where('doctor.schedule.6.break_to', '15:00'));
    }

    public function test_someone_who_becomes_a_doctor_gets_a_profile_and_a_doctor_who_changes_role_keeps_it(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $nurse   = $this->makeUser(UserRole::Nurse, $company);
        $this->actingAs($owner);

        $this->patch("/users/{$nurse->id}", ['name' => $nurse->name, 'role' => 'doctor', 'language' => 'en'] + ['doctor' => $this->payload()['doctor']])->assertSessionHasNoErrors();
        $this->assertSame(1, DoctorProfile::where('user_id', $nurse->id)->count());

        $this->patch("/users/{$nurse->id}", ['name' => $nurse->name, 'role' => 'nurse', 'language' => 'en'])->assertSessionHasNoErrors();
        $this->assertSame(1, DoctorProfile::where('user_id', $nurse->id)->count(), 'the profile is kept in case the person returns to being a doctor');
    }

    public function test_the_default_week_of_an_existing_doctor_without_a_profile_is_offered(): void
    {
        $company = $this->makeCompany();
        $doctor  = $this->makeUser(UserRole::Doctor, $company);   // an old record from before schedules existed

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get("/users/{$doctor->id}/edit")
            ->assertInertia(fn (Assert $p) => $p->has('doctor.schedule', 7)->where('doctor.schedule.5.on', false));
    }

    // ── leave ──────────────────────────────────────────────────────────

    public function test_leave_can_be_added_listed_and_removed(): void
    {
        $company = $this->makeCompany();
        $doctor  = $this->doctor($company);
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post("/users/{$doctor->id}/leaves", ['starts_on' => '2026-12-20', 'ends_on' => '2026-12-27', 'reason' => 'Conference'])->assertSessionHasNoErrors();

        $leave = DoctorLeave::firstOrFail();
        $this->assertSame($company->id, $leave->company_id);
        $this->assertSame($doctor->id, $leave->user_id);
        $this->assertSame($owner->id, $leave->created_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'doctor.leave_added', 'company_id' => $company->id]);

        $this->get("/users/{$doctor->id}/edit")->assertInertia(fn (Assert $p) => $p->has('leaves', 1)->where('leaves.0.reason', 'Conference')->where('leaves.0.starts_on', '2026-12-20'));

        $this->delete("/users/{$doctor->id}/leaves/{$leave->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, DoctorLeave::count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'doctor.leave_removed']);
    }

    public function test_one_day_of_leave_is_allowed_and_a_leave_ending_before_it_starts_is_not(): void
    {
        $company = $this->makeCompany();
        $doctor  = $this->doctor($company);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->post("/users/{$doctor->id}/leaves", ['starts_on' => '2026-12-20', 'ends_on' => '2026-12-20'])->assertSessionHasNoErrors();
        $this->post("/users/{$doctor->id}/leaves", ['starts_on' => '2026-12-20', 'ends_on' => '2026-12-19'])->assertSessionHasErrors('ends_on');
        $this->post("/users/{$doctor->id}/leaves", ['ends_on' => '2026-12-19'])->assertSessionHasErrors('starts_on');
        $this->assertSame(1, DoctorLeave::count());
    }

    public function test_leave_belongs_to_doctors_of_my_own_organization_and_to_the_organization_admin(): void
    {
        $mine   = $this->makeCompany();
        $theirs = $this->doctor($this->makeCompany());
        $nurse  = $this->makeUser(UserRole::Nurse, $mine);
        $doctor = $this->doctor($mine);

        $this->actingAs($this->makeUser(UserRole::Owner, $mine));
        $this->post("/users/{$theirs->id}/leaves", ['starts_on' => '2026-12-20', 'ends_on' => '2026-12-21'])->assertNotFound();
        $this->post("/users/{$nurse->id}/leaves", ['starts_on' => '2026-12-20', 'ends_on' => '2026-12-21'])->assertNotFound();

        $this->actingAs($this->makeUser(UserRole::Receptionist, $mine))->post("/users/{$doctor->id}/leaves", ['starts_on' => '2026-12-20', 'ends_on' => '2026-12-21'])->assertForbidden();
        $this->assertSame(0, DoctorLeave::count());
    }

    public function test_a_leave_cannot_be_removed_through_another_doctor(): void
    {
        $company = $this->makeCompany();
        $one = $this->doctor($company);
        $two = $this->doctor($company);
        $leave = DoctorLeave::create(['company_id' => $company->id, 'user_id' => $one->id, 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-21']);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->delete("/users/{$two->id}/leaves/{$leave->id}")->assertNotFound();
        $this->assertSame(1, DoctorLeave::count());
    }

    // ── what the calendar will ask ─────────────────────────────────────

    public function test_the_bookable_slots_follow_the_week_and_the_leave(): void
    {
        $company = $this->makeCompany();
        $doctor  = $this->doctor($company);                       // default week, 20-minute slots
        $profile = $doctor->doctorProfile;

        // 7 Nov 2026 is a Saturday, 6 Nov a Friday.
        $this->assertCount(24, $profile->slotsOn('2026-11-07'));
        $this->assertSame('09:00', $profile->slotsOn('2026-11-07')[0]);
        $this->assertSame([], $profile->slotsOn('2026-11-06'), 'Friday is off');
        $this->assertTrue($profile->worksOn('2026-11-07'));
        $this->assertFalse($profile->worksOn('2026-11-06'));

        DoctorLeave::create(['company_id' => $company->id, 'user_id' => $doctor->id, 'starts_on' => '2026-11-08', 'ends_on' => '2026-11-10']);

        $this->assertTrue($profile->worksOn('2026-11-07'), 'the day before the leave');
        $this->assertFalse($profile->worksOn('2026-11-08'), 'the first day of the leave');
        $this->assertFalse($profile->worksOn('2026-11-09'));
        $this->assertSame([], $profile->slotsOn('2026-11-10'), 'the last day of the leave');
        $this->assertTrue($profile->worksOn('2026-11-11'), 'the day after');
    }

    public function test_one_doctors_leave_does_not_affect_another(): void
    {
        $company = $this->makeCompany();
        $one = $this->doctor($company);
        $two = $this->doctor($company);
        DoctorLeave::create(['company_id' => $company->id, 'user_id' => $one->id, 'starts_on' => '2026-11-07', 'ends_on' => '2026-11-07']);

        $this->assertFalse($one->doctorProfile->worksOn('2026-11-07'));
        $this->assertTrue($two->doctorProfile->worksOn('2026-11-07'));
    }

    public function test_a_lunch_break_removes_its_slots(): void
    {
        $week = Schedule::defaults();
        $week[6]['break_from'] = '13:00';
        $week[6]['break_to']   = '14:00';
        $doctor = $this->doctor($this->makeCompany(), ['schedule' => $week]);

        $slots = $doctor->doctorProfile->slotsOn('2026-11-07');
        $this->assertCount(21, $slots);
        $this->assertNotContains('13:20', $slots);
        $this->assertContains('14:00', $slots);
    }

    public function test_deleting_an_organization_removes_its_services_schedules_and_leave(): void
    {
        $company = $this->makeCompany(['name' => 'Doomed']);
        $doctor  = $this->doctor($company);
        DoctorLeave::create(['company_id' => $company->id, 'user_id' => $doctor->id, 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-21']);
        Service::factory()->create(['company_id' => $company->id]);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        foreach (['services', 'doctor_profiles', 'doctor_leaves'] as $table) {
            $this->assertSame(0, DB::table($table)->where('company_id', $company->id)->count(), $table);
        }
    }

    // ── patients who are already booked ─────────────────────────────────

    private function booked(User $doctor, string $at, string $status = 'booked'): Appointment
    {
        return Appointment::factory()->at($at, 20)->status($status)->create([
            'company_id' => $doctor->company_id, 'doctor_id' => $doctor->id, 'patient_id' => Patient::factory()->create(['company_id' => $doctor->company_id])->id,
        ]);
    }

    public function test_leave_over_booked_appointments_says_how_many_patients_to_call(): void
    {
        $this->travelTo('2026-11-02 09:00:00');
        $company = $this->makeCompany();
        $doctor  = $this->doctor($company);
        $this->booked($doctor, '2026-11-18 11:00');
        $this->booked($doctor, '2026-11-18 12:00', 'cancelled');
        $this->booked($doctor, '2026-11-20 11:00');
        $this->booked($this->doctor($company), '2026-11-18 11:00');
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->post("/users/{$doctor->id}/leaves", ['starts_on' => '2026-11-17', 'ends_on' => '2026-11-19'])->assertSessionHas('warning', __('ui.ds_leave_booked', ['n' => 1]));
        $this->get("/users/{$doctor->id}/edit")->assertInertia(fn (Assert $p) => $p->where('leaves.0.booked', 1));
        $this->post("/users/{$doctor->id}/leaves", ['starts_on' => '2026-12-17', 'ends_on' => '2026-12-19'])->assertSessionHas('success', __('ui.ds_leave_added'));
    }

    public function test_a_changed_week_says_how_many_booked_patients_fall_outside_it(): void
    {
        $this->travelTo('2026-11-02 09:00:00');
        $company = $this->makeCompany();
        $doctor  = $this->doctor($company);
        $this->booked($doctor, '2026-11-08 11:00');                    // Sundays
        $this->booked($doctor, '2026-11-15 11:00');
        $this->booked($doctor, '2026-11-22 11:00', 'cancelled');
        $this->booked($doctor, '2026-11-01 11:00', 'noshow');
        $this->booked($doctor, '2026-11-09 16:40');                    // a Monday, ends at 17:00
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $save = fn (array $week, array $more = []) => $this->patch("/users/{$doctor->id}", $this->payload(['name' => $doctor->name] + $more, ['schedule' => $week]));

        $noSunday = Schedule::defaults();
        $noSunday[0]['on'] = false;
        $save($noSunday)->assertSessionHas('warning', __('ui.user_saved').' '.__('ui.ds_week_booked', ['n' => 2]));

        // the week did not change: nothing new to say
        $save($noSunday, ['phone' => '0100000001'])->assertSessionHas('success', __('ui.user_saved'));

        $shortMonday = Schedule::defaults();
        $shortMonday[1]['to'] = '16:50';
        $save($shortMonday)->assertSessionHas('warning', __('ui.user_saved').' '.__('ui.ds_week_booked', ['n' => 1]));
        $save(Schedule::defaults())->assertSessionHas('success');
    }
}

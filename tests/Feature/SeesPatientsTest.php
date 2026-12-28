<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Company;
use App\Models\DoctorLeave;
use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Models\User;
use App\Support\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** An Organization Admin or Branch Manager who also treats patients: "this person also sees patients". */
class SeesPatientsTest extends TestCase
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

    private function owner(array $over = []): User
    {
        return $this->makeUser(UserRole::Owner, $this->company, $over);
    }

    /** An owner who treats patients, with a saved week. */
    private function practisingOwner(): User
    {
        $owner = $this->owner(['sees_patients' => true]);
        DoctorProfile::create(['company_id' => $this->company->id, 'user_id' => $owner->id, 'specialty' => 'Cardiology', 'color' => 'c4', 'slot_minutes' => 30, 'schedule' => Schedule::defaults()]);

        return $owner;
    }

    private function newUser(array $over = [], array $doctor = []): array
    {
        return array_merge([
            'name' => 'Dr. Owner Two', 'email' => 'owner2@clinic.test', 'role' => 'owner', 'language' => 'en',
            'password' => 'Strong#Pass1', 'password_confirmation' => 'Strong#Pass1', 'sees_patients' => true,
            'doctor' => array_merge(['specialty' => 'Dentistry', 'specialty_ar' => null, 'color' => 'c5', 'slot_minutes' => 30, 'schedule' => Schedule::defaults()], $doctor),
        ], $over);
    }

    // ── the user page ──────────────────────────────────────────────────

    public function test_the_page_offers_the_option_only_for_the_roles_that_can_have_it(): void
    {
        $this->actingAs($this->owner())->get('/users/create')->assertInertia(fn (Assert $p) => $p->where('can_see_patients_roles', ['owner', 'branch_manager']));
    }

    public function test_an_owner_marked_as_seeing_patients_gets_a_schedule(): void
    {
        $this->actingAs($this->owner())->post('/users', $this->newUser())->assertSessionHasNoErrors();

        $second = User::where('email', 'owner2@clinic.test')->firstOrFail();
        $this->assertTrue($second->sees_patients);
        $this->assertTrue($second->isPracticing());

        $profile = DoctorProfile::where('user_id', $second->id)->firstOrFail();
        $this->assertSame('Dentistry', $profile->specialty);
        $this->assertSame(30, $profile->slot_minutes);
        $this->assertSame($this->company->id, $profile->company_id);
    }

    public function test_the_schedule_is_required_when_the_option_is_on_and_not_when_it_is_off(): void
    {
        $this->actingAs($this->owner());

        $payload = $this->newUser();
        unset($payload['doctor']);
        $this->post('/users', $payload)->assertSessionHasErrors('doctor');
        $this->assertDatabaseMissing('users', ['email' => 'owner2@clinic.test']);

        $this->post('/users', $this->newUser(['sees_patients' => false]))->assertSessionHasNoErrors();   // a plain admin: no schedule needed
        $second = User::where('email', 'owner2@clinic.test')->firstOrFail();
        $this->assertFalse($second->sees_patients);
        $this->assertSame(0, DoctorProfile::where('user_id', $second->id)->count());
    }

    public function test_a_branch_manager_can_see_patients_too(): void
    {
        $this->actingAs($this->owner())->post('/users', $this->newUser(['role' => 'branch_manager', 'email' => 'bm@clinic.test']))->assertSessionHasNoErrors();

        $this->assertTrue(User::where('email', 'bm@clinic.test')->firstOrFail()->isPracticing());
    }

    public function test_other_roles_cannot_be_marked_as_seeing_patients(): void
    {
        $this->actingAs($this->owner());

        foreach (['nurse', 'receptionist', 'cashier', 'accountant', 'pharmacist'] as $i => $role) {
            $this->post('/users', $this->newUser(['role' => $role, 'email' => "x{$i}@clinic.test"]))->assertSessionHasNoErrors();

            $u = User::where('email', "x{$i}@clinic.test")->firstOrFail();
            $this->assertFalse($u->sees_patients, "{$role} is never a practising doctor");
            $this->assertSame(0, DoctorProfile::where('user_id', $u->id)->count());
        }
    }

    public function test_turning_the_option_on_and_off_for_an_existing_person(): void
    {
        $manager = $this->makeUser(UserRole::BranchManager, $this->company);
        $this->actingAs($this->owner());

        $this->patch("/users/{$manager->id}", ['name' => $manager->name, 'role' => 'branch_manager', 'language' => 'en', 'sees_patients' => true, 'doctor' => $this->newUser()['doctor']])->assertSessionHasNoErrors();
        $this->assertTrue($manager->fresh()->sees_patients);
        $this->assertSame(1, DoctorProfile::where('user_id', $manager->id)->count());

        $this->patch("/users/{$manager->id}", ['name' => $manager->name, 'role' => 'branch_manager', 'language' => 'en', 'sees_patients' => false])->assertSessionHasNoErrors();
        $this->assertFalse($manager->fresh()->sees_patients);
        $this->assertSame(1, DoctorProfile::where('user_id', $manager->id)->count(), 'the schedule is kept in case they practise again');
    }

    public function test_changing_a_practising_manager_to_a_nurse_stops_the_option(): void
    {
        $manager = $this->makeUser(UserRole::BranchManager, $this->company, ['sees_patients' => true]);
        $this->actingAs($this->owner())->patch("/users/{$manager->id}", ['name' => $manager->name, 'role' => 'nurse', 'language' => 'en', 'sees_patients' => true])->assertSessionHasNoErrors();

        $this->assertFalse($manager->fresh()->sees_patients);
        $this->assertFalse($manager->fresh()->isPracticing());
    }

    public function test_the_list_and_the_edit_page_show_the_option(): void
    {
        $owner = $this->practisingOwner();
        $this->actingAs($owner);

        $this->get('/users')->assertInertia(fn (Assert $p) => $p->where('users.data.0.sees_patients', true));
        $this->get("/users/{$owner->id}/edit")->assertInertia(fn (Assert $p) => $p->where('user.sees_patients', true)->where('doctor.specialty', 'Cardiology')->where('doctor.slot_minutes', 30));
    }

    // ── everywhere a doctor is needed ──────────────────────────────────

    public function test_such_a_person_is_a_column_on_the_calendar_and_can_be_booked(): void
    {
        $owner = $this->practisingOwner();
        $p = Patient::factory()->create(['company_id' => $this->company->id]);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company));

        $this->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $page) => $page->has('doctors', 1)->where('doctors.0.id', $owner->id)->where('doctors.0.color', 'c4')->where('doctors.0.slot_minutes', 30));

        $this->post('/appointments', ['patient_id' => $p->id, 'doctor_id' => $owner->id, 'date' => '2026-11-02', 'time' => '10:00', 'duration_minutes' => 30])->assertSessionHasNoErrors();
        $this->assertSame($owner->id, Appointment::firstOrFail()->doctor_id);
    }

    public function test_the_booking_rules_apply_to_them_too(): void
    {
        $owner = $this->practisingOwner();
        DoctorLeave::create(['company_id' => $this->company->id, 'user_id' => $owner->id, 'starts_on' => '2026-11-03', 'ends_on' => '2026-11-03']);
        $p = Patient::factory()->create(['company_id' => $this->company->id]);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company));

        $this->post('/appointments', ['patient_id' => $p->id, 'doctor_id' => $owner->id, 'date' => '2026-11-03', 'time' => '10:00', 'duration_minutes' => 30])->assertSessionHasErrors('time');   // leave
        $this->post('/appointments', ['patient_id' => $p->id, 'doctor_id' => $owner->id, 'date' => '2026-11-06', 'time' => '10:00', 'duration_minutes' => 30])->assertSessionHasErrors('time');   // Friday
    }

    public function test_an_owner_who_does_not_see_patients_is_not_a_column(): void
    {
        $this->owner();   // a plain admin
        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company))->get('/appointments?date=2026-11-02')->assertInertia(fn (Assert $p) => $p->has('doctors', 0));
    }

    public function test_such_a_person_can_be_checked_in_to_and_given_leave(): void
    {
        $owner = $this->practisingOwner();
        $p = Patient::factory()->create(['company_id' => $this->company->id]);
        $desk = $this->makeUser(UserRole::Receptionist, $this->company);

        $this->actingAs($desk)->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $owner->id])->assertSessionHasNoErrors();
        $this->get('/queue')->assertInertia(fn (Assert $page) => $page->has('doctors', 1)->where('doctors.0.id', $owner->id));

        $this->actingAs($this->owner())->post("/users/{$owner->id}/leaves", ['starts_on' => '2026-12-20', 'ends_on' => '2026-12-27'])->assertSessionHasNoErrors();
        $this->assertSame(1, DoctorLeave::count());
    }

    public function test_the_calendar_and_queue_ignore_a_person_who_no_longer_sees_patients(): void
    {
        $owner = $this->practisingOwner();
        $owner->update(['sees_patients' => false]);
        $p = Patient::factory()->create(['company_id' => $this->company->id]);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company));

        $this->post('/appointments', ['patient_id' => $p->id, 'doctor_id' => $owner->id, 'date' => '2026-11-02', 'time' => '10:00', 'duration_minutes' => 30])->assertSessionHasErrors('doctor_id');
        $this->post('/queue/checkin', ['patient_id' => $p->id, 'doctor_id' => $owner->id])->assertSessionHasErrors('doctor_id');
    }

    public function test_doctors_still_work_exactly_as_before(): void
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);

        $this->assertTrue($doctor->isPracticing());
        $this->assertFalse((bool) $doctor->fresh()->sees_patients, 'a doctor needs no flag: the role says it');
        $this->assertSame([$doctor->id], User::practicing()->where('company_id', $this->company->id)->pluck('id')->all());
    }
}

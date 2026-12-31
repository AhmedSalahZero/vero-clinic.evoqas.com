<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UsersAndInvitationsTest extends TestCase
{
    use RefreshDatabase;

    private function invite(array $over = []): array
    {
        return array_merge([
            'name' => 'Nadia Samir', 'email' => 'nadia@clinic.test', 'role' => 'receptionist',
            'branch_id' => null, 'language' => 'en', 'phone' => '0100000000',
            'password' => 'Strong#Pass1', 'password_confirmation' => 'Strong#Pass1',
        ], $over);
    }

    public function test_only_the_clinic_owner_may_open_the_users_screen(): void
    {
        $company = $this->makeCompany();

        foreach ([UserRole::Receptionist, UserRole::Accountant, UserRole::BranchManager, UserRole::Auditor] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/users')->assertForbidden();
        }
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/users')->assertForbidden();

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/users')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Users/Index')->has('branch_list')->has('branches.list'));   // the page must not hide the shared branch switcher data
    }

    public function test_adding_and_editing_are_full_pages_with_the_screens_to_tick(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $nurse   = $this->makeUser(UserRole::Nurse, $company);

        $this->actingAs($owner)->get('/users/create')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Users/Form')->where('user', null)->has('groups')->has('role_defaults.receptionist')->where('needs_password', true));

        $this->get("/users/{$nurse->id}/edit")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Users/Form')->where('user.id', $nurse->id)->where('user.role', 'nurse')->has('user.permissions'));

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->get('/users/create')->assertForbidden();
    }

    public function test_the_list_shows_only_my_clinic(): void
    {
        $mine  = $this->makeCompany();
        $other = $this->makeCompany();
        $owner = $this->makeUser(UserRole::Owner, $mine);
        $this->makeUser(UserRole::Doctor, $mine, ['name' => 'Dr Mine']);
        $this->makeUser(UserRole::Doctor, $other, ['name' => 'Dr Elsewhere']);

        $this->actingAs($owner)->get('/users')->assertInertia(fn (Assert $p) => $p
            ->has('users.data', 2)
            ->where('users.data.0.name', fn ($n) => $n !== 'Dr Elsewhere')
        );
    }

    public function test_while_verification_is_off_the_creator_types_the_password_and_it_works_at_once(): void
    {
        Notification::fake();
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/users', $this->invite())->assertSessionHasNoErrors()->assertRedirect('/users');

        $user = User::where('email', 'nadia@clinic.test')->firstOrFail();
        $this->assertTrue(Hash::check('Strong#Pass1', $user->password));
        $this->assertNull($user->invited_at);
        $this->assertTrue($user->is_active);
        $this->assertNotNull($user->email_verified_at);
        Notification::assertNothingSent();
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'user_id' => $owner->id, 'event' => 'user.invited']);
    }

    public function test_a_password_is_required_and_must_be_strong_while_verification_is_off(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->post('/users', $this->invite(['password' => '', 'password_confirmation' => '']))->assertSessionHasErrors('password');
        $this->post('/users', $this->invite(['password' => 'weak', 'password_confirmation' => 'weak']))->assertSessionHasErrors('password');
        $this->post('/users', $this->invite(['password_confirmation' => 'Different#1']))->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['email' => 'nadia@clinic.test']);
    }

    public function test_with_verification_on_inviting_creates_the_person_emails_them_and_is_recorded(): void
    {
        config(['auth_verification.enabled' => true]);
        Notification::fake();
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/users', $this->invite())->assertSessionHasNoErrors()->assertSessionHas('success');

        $user = User::where('email', 'nadia@clinic.test')->firstOrFail();
        $this->assertSame($company->id, $user->company_id);
        $this->assertSame('receptionist', $user->role);
        $this->assertNotNull($user->invited_at);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->is_active);

        Notification::assertSentTo($user, InvitationNotification::class);
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'user_id' => $owner->id, 'event' => 'user.invited']);
    }

    public function test_with_verification_on_the_invited_person_never_gets_a_password_the_owner_knows(): void
    {
        config(['auth_verification.enabled' => true]);
        Notification::fake();
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->post('/users', $this->invite(['password' => 'Sneaky#123']));

        $user = User::where('email', 'nadia@clinic.test')->firstOrFail();
        $this->assertFalse(Hash::check('Sneaky#123', $user->password));
    }

    public function test_the_platform_owner_role_cannot_be_handed_out(): void
    {
        Notification::fake();
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->post('/users', $this->invite(['role' => 'super_admin']))->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'nadia@clinic.test']);
    }

    public function test_an_email_already_in_use_is_refused(): void
    {
        Notification::fake();
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->post('/users', $this->invite(['email' => $owner->email]))->assertSessionHasErrors('email');
    }

    public function test_a_branch_from_another_clinic_is_refused(): void
    {
        Notification::fake();
        $owner      = $this->makeUser(UserRole::Owner);
        $foreign    = $this->makeCompany()->branches()->first();

        $this->actingAs($owner)->post('/users', $this->invite(['branch_id' => $foreign->id]))->assertSessionHasErrors('branch_id');
    }

    public function test_the_number_of_users_the_organization_bought_is_enforced(): void
    {
        Notification::fake();

        $company = $this->makeCompany(['max_users' => 2]);
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $this->makeUser(UserRole::Doctor, $company);   // owner + doctor = 2 of 2

        $this->actingAs($owner)->post('/users', $this->invite())->assertSessionHas('error');
        $this->assertDatabaseMissing('users', ['email' => 'nadia@clinic.test']);
    }

    public function test_a_deactivated_user_frees_a_place_and_reactivating_needs_one(): void
    {
        $company = $this->makeCompany(['max_users' => 2]);
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $doctor  = $this->makeUser(UserRole::Doctor, $company);

        $this->actingAs($owner)->patch("/users/{$doctor->id}/toggle-active")->assertSessionHas('success');
        $this->post('/users', $this->invite())->assertSessionHasNoErrors();           // the freed place is used

        Cache::flush();
        $this->patch("/users/{$doctor->id}/toggle-active")->assertSessionHas('error'); // none left to bring the doctor back
        $this->assertFalse($doctor->fresh()->is_active);
    }

    public function test_a_new_person_gets_exactly_the_screens_ticked_for_them(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/users', $this->invite(['permissions' => ['patients', 'appointments']]))->assertSessionHasNoErrors();

        $user = User::where('email', 'nadia@clinic.test')->firstOrFail();
        $this->assertSame(['patients', 'appointments'], $user->permissions);
    }

    public function test_without_ticks_the_person_starts_with_their_roles_screens(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->post('/users', $this->invite(['role' => 'accountant']))->assertSessionHasNoErrors();

        $user = User::where('email', 'nadia@clinic.test')->firstOrFail();
        $this->assertContains('journal', $user->permissions);
        $this->assertNotContains('patients', $user->permissions);
    }

    public function test_administration_and_platform_screens_cannot_be_ticked_for_a_person(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        foreach (['users', 'settings', 'orgs', 'subs', 'home'] as $id) {
            $this->actingAs($owner)->post('/users', $this->invite(['permissions' => ['patients', $id]]))->assertSessionHasErrors('permissions.1');
        }
        $this->assertDatabaseMissing('users', ['email' => 'nadia@clinic.test']);
    }

    public function test_a_screen_of_a_module_the_organization_does_not_have_cannot_be_ticked(): void
    {
        $company = $this->makeCompany(['features' => ['lab' => false, 'inventory' => true]]);
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/users', $this->invite(['permissions' => ['lab']]))->assertSessionHasErrors('permissions.0');
        $this->post('/users', $this->invite(['permissions' => ['items']]))->assertSessionHasNoErrors();
    }

    public function test_an_organization_admin_stores_no_list_because_they_have_every_screen(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->post('/users', $this->invite(['role' => 'owner', 'permissions' => ['patients']]))->assertSessionHasNoErrors();

        $this->assertNull(User::where('email', 'nadia@clinic.test')->firstOrFail()->permissions);
    }

    public function test_editing_changes_the_screens_of_that_person_only(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $one     = $this->makeUser(UserRole::Receptionist, $company);
        $two     = $this->makeUser(UserRole::Receptionist, $company);

        $this->actingAs($owner)->patch("/users/{$one->id}", [
            'name' => $one->name, 'role' => 'receptionist', 'language' => 'en', 'permissions' => ['patients', 'journal'],
        ])->assertSessionHasNoErrors()->assertRedirect('/users');

        $this->assertSame(['patients', 'journal'], $one->fresh()->permissions);
        $this->assertNull($two->fresh()->permissions, 'the other receptionist is untouched');
        $this->assertDatabaseHas('audit_logs', ['event' => 'user.updated', 'subject_id' => $one->id]);
    }

    public function test_the_creator_can_set_a_new_password_while_verification_is_off(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $nurse   = $this->makeUser(UserRole::Nurse, $company);

        $this->actingAs($owner)->patch("/users/{$nurse->id}", [
            'name' => $nurse->name, 'role' => 'nurse', 'language' => 'en', 'password' => 'Brand#New9x', 'password_confirmation' => 'Brand#New9x',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('Brand#New9x', $nurse->fresh()->password));
    }

    public function test_changing_a_role_works_and_is_recorded(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $nurse   = $this->makeUser(UserRole::Nurse, $company);

        $this->actingAs($owner)->patch("/users/{$nurse->id}", [
            'name' => $nurse->name, 'role' => 'cashier', 'branch_id' => null, 'language' => 'ar', 'phone' => '',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('cashier', $nurse->fresh()->role);
        $this->assertSame('ar', $nurse->fresh()->language);
        $this->assertDatabaseHas('audit_logs', ['event' => 'user.updated', 'subject_id' => $nurse->id]);
    }

    public function test_you_cannot_change_your_own_role_or_deactivate_yourself(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $this->makeUser(UserRole::Owner, $company);   // a second owner, so "last owner" is not the reason

        $this->actingAs($owner)->patch("/users/{$owner->id}", [
            'name' => $owner->name, 'role' => 'cashier', 'branch_id' => null, 'language' => 'en', 'phone' => '',
        ])->assertSessionHas('error');
        $this->assertSame('owner', $owner->fresh()->role);

        $this->patch("/users/{$owner->id}/toggle-active")->assertSessionHas('error');
        $this->assertTrue($owner->fresh()->is_active);
    }

    public function test_one_owner_can_switch_off_another_but_never_the_last_one_standing(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $second  = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->patch("/users/{$second->id}/toggle-active")->assertSessionHas('success');
        $this->assertFalse($second->fresh()->is_active);

        // The remaining owner is now the only one; they cannot switch themselves off.
        $this->patch("/users/{$owner->id}/toggle-active")->assertSessionHas('error');
        $this->assertTrue($owner->fresh()->is_active);
    }

    public function test_deactivating_and_reactivating(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $doctor  = $this->makeUser(UserRole::Doctor, $company);

        $this->actingAs($owner)->patch("/users/{$doctor->id}/toggle-active")->assertSessionHas('success');
        $this->assertFalse($doctor->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['event' => 'user.deactivated', 'subject_id' => $doctor->id]);

        Cache::flush();   // the double-click guard would otherwise treat the second press as a repeat
        $this->patch("/users/{$doctor->id}/toggle-active")->assertSessionHas('success');
        $this->assertTrue($doctor->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['event' => 'user.reactivated', 'subject_id' => $doctor->id]);
    }

    public function test_a_deactivated_person_cannot_use_the_app(): void
    {
        $company = $this->makeCompany();
        $doctor  = $this->makeUser(UserRole::Doctor, $company, ['is_active' => false]);

        $this->actingAs($doctor)->get('/dashboard')->assertRedirect();
    }

    public function test_another_clinics_people_are_out_of_reach(): void
    {
        $owner   = $this->makeUser(UserRole::Owner);
        $foreign = $this->makeUser(UserRole::Doctor, $this->makeCompany());

        $this->actingAs($owner)->patch("/users/{$foreign->id}/toggle-active")->assertNotFound();
        $this->patch("/users/{$foreign->id}", ['name' => 'x', 'role' => 'cashier', 'language' => 'en'])->assertNotFound();
        $this->post("/users/{$foreign->id}/resend-invitation")->assertNotFound();
        $this->assertTrue($foreign->fresh()->is_active);
    }

    public function test_the_platform_owner_account_cannot_be_reached_from_a_clinic(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $super = $this->makeUser(UserRole::SuperAdmin);

        $this->actingAs($owner)->patch("/users/{$super->id}/toggle-active")->assertNotFound();
    }

    public function test_resending_an_invitation_only_for_people_who_have_not_signed_in(): void
    {
        Notification::fake();
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $waiting = $this->makeUser(UserRole::Nurse, $company, ['invited_at' => now()->subDay(), 'last_login_at' => null]);
        $active  = $this->makeUser(UserRole::Cashier, $company, ['invited_at' => now()->subDay(), 'last_login_at' => now()]);

        $this->actingAs($owner)->post("/users/{$waiting->id}/resend-invitation")->assertSessionHas('success');
        Notification::assertSentTo($waiting, InvitationNotification::class);

        $this->post("/users/{$active->id}/resend-invitation")->assertSessionHas('error');
        Notification::assertNotSentTo($active, InvitationNotification::class);
    }

    public function test_search_and_role_filters_narrow_the_list(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $this->makeUser(UserRole::Doctor, $company, ['name' => 'Hala Doctor']);
        $this->makeUser(UserRole::Nurse, $company, ['name' => 'Omar Nurse']);

        $this->actingAs($owner)->get('/users?q=Hala')->assertInertia(fn (Assert $p) => $p->has('users.data', 1)->where('users.data.0.name', 'Hala Doctor'));
        $this->get('/users?role=nurse')->assertInertia(fn (Assert $p) => $p->has('users.data', 1)->where('users.data.0.name', 'Omar Nurse'));
    }

    public function test_built_screens_are_reached_through_the_module_address_too(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->get('/m/users')->assertRedirect('/users');
        $this->get('/m/patients')->assertRedirect('/patients');
    }

    // ── people with booked patients, switched-off branches, language ────

    private function bookedWith(User $doctor, string $at): Appointment
    {
        return Appointment::factory()->at($at, 20)->create(['company_id' => $doctor->company_id, 'doctor_id' => $doctor->id, 'patient_id' => Patient::factory()->create(['company_id' => $doctor->company_id])->id]);
    }

    public function test_switching_a_doctor_off_says_how_many_patients_are_still_booked(): void
    {
        $this->travelTo('2026-11-02 09:00:00');
        $company = $this->makeCompany();
        [$busy, $free] = [$this->makeUser(UserRole::Doctor, $company), $this->makeUser(UserRole::Doctor, $company)];
        $this->bookedWith($busy, '2026-11-18 11:00');
        $this->bookedWith($busy, '2026-11-01 11:00');
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->patch("/users/{$busy->id}/toggle-active")->assertSessionHas('warning', __('ui.user_deactivated').' '.__('ui.user_still_booked', ['n' => 1]));
        $this->patch("/users/{$free->id}/toggle-active")->assertSessionHas('success', __('ui.user_deactivated'));
    }

    public function test_a_manager_who_stops_seeing_patients_is_warned_about_his_bookings(): void
    {
        $this->travelTo('2026-11-02 09:00:00');
        $company = $this->makeCompany();
        $manager = $this->makeUser(UserRole::BranchManager, $company, ['sees_patients' => true]);
        $this->bookedWith($manager, '2026-11-18 11:00');

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->patch("/users/{$manager->id}", ['name' => $manager->name, 'role' => 'branch_manager', 'language' => 'en', 'sees_patients' => false])
            ->assertSessionHas('warning', __('ui.user_saved').' '.__('ui.user_still_booked', ['n' => 1]));
        $this->assertFalse($manager->fresh()->isPracticing());
    }

    public function test_a_user_of_a_switched_off_branch_keeps_the_name_of_it(): void
    {
        $company = $this->makeCompany();
        $off = Branch::factory()->create(['company_id' => $company->id, 'is_active' => false]);
        $u   = $this->makeUser(UserRole::Receptionist, $company, ['branch_id' => $off->id]);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $branch = fn ($list) => collect($list)->firstWhere('id', $off->id);

        $this->get("/users/{$u->id}/edit")->assertInertia(fn (Assert $p) => $p->where('branch_list', fn ($l) => ($branch($l)['is_active'] ?? null) === false));
        $this->get('/users/create')->assertInertia(fn (Assert $p) => $p->where('branch_list', fn ($l) => $branch($l) === null));
        $this->get('/users')->assertInertia(fn (Assert $p) => $p->where('branch_list', fn ($l) => $branch($l) !== null));
    }

    public function test_a_new_user_starts_in_the_language_of_the_clinic(): void
    {
        foreach (['en', 'ar'] as $language) {
            $company = $this->makeCompany(['settings' => ['default_language' => $language]]);
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/users/create')->assertInertia(fn (Assert $p) => $p->where('default_language', $language));
        }
    }
}

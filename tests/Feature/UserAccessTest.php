<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsInAsRole;
use Tests\TestCase;

/** Screens are ticked per person, not per role. */
class UserAccessTest extends TestCase
{
    use RefreshDatabase;
    use SignsInAsRole;

    public function test_a_person_with_ticked_screens_sees_only_those_and_the_dashboard(): void
    {
        $user = $this->makeUser(UserRole::Receptionist, null, ['permissions' => ['patients']]);

        $this->assertEqualsCanonicalizing(['home', 'patients'], $this->menuIds($user));
    }

    public function test_two_people_with_the_same_role_can_have_different_screens(): void
    {
        $company = $this->makeCompany();
        $a = $this->makeUser(UserRole::Receptionist, $company, ['permissions' => ['patients', 'appointments']]);
        $b = $this->makeUser(UserRole::Receptionist, $company, ['permissions' => ['invoices', 'cashier']]);

        $this->assertNotContains('invoices', $this->menuIds($a));
        $this->assertNotContains('patients', $this->menuIds($b));
        $this->assertContains('cashier', $this->menuIds($b));
    }

    public function test_nothing_stored_means_the_role_decides_as_before(): void
    {
        $user = $this->makeUser(UserRole::Receptionist);

        $this->assertContains('patients', $this->menuIds($user));
        $this->assertNotContains('journal', $this->menuIds($user));
    }

    public function test_a_ticked_screen_can_really_be_opened_and_an_unticked_one_cannot(): void
    {
        $company = $this->makeCompany();
        $doctor  = $this->makeUser(UserRole::Doctor, $company, ['permissions' => ['patients', 'journal']]);

        $this->actingAs($doctor)->get('/auditor/journal')->assertOk();        // not a doctor's default, but ticked for this doctor
        $this->get('/patients')->assertOk();
        $this->get('/m/payroll')->assertForbidden();                    // not ticked
    }

    public function test_administration_and_platform_screens_can_never_be_handed_out(): void
    {
        $company = $this->makeCompany();
        $user    = $this->makeUser(UserRole::Receptionist, $company, ['permissions' => ['patients', 'users', 'settings', 'roles', 'orgs', 'subs', 'setup']]);

        $ids = $this->menuIds($user);
        foreach (['users', 'settings', 'roles', 'orgs', 'subs', 'setup'] as $id) {
            $this->assertNotContains($id, $ids);
        }
        $this->actingAs($user)->get('/users')->assertForbidden();
    }

    public function test_a_module_the_organization_does_not_have_stays_hidden_even_if_ticked(): void
    {
        $company = $this->makeCompany(['features' => ['lab' => false]]);
        $doctor  = $this->makeUser(UserRole::Doctor, $company, ['permissions' => ['patients', 'lab']]);

        $this->assertNotContains('lab', $this->menuIds($doctor));
        $this->actingAs($doctor)->get('/m/lab')->assertForbidden();
    }

    public function test_the_organization_admin_always_has_everything_whatever_is_stored(): void
    {
        $owner = $this->makeUser(UserRole::Owner, null, ['permissions' => ['patients']]);

        $ids = $this->menuIds($owner);
        $this->assertContains('users', $ids);
        $this->assertContains('journal', $ids);
        $this->assertContains('settings', $ids);
    }

    public function test_the_platform_owner_is_not_affected_by_stored_screens(): void
    {
        $super = $this->makeUser(UserRole::SuperAdmin, null, ['permissions' => ['patients']]);

        $this->assertContains('orgs', $this->menuIds($super));
        $this->assertNotContains('patients', $this->menuIds($super));
    }

    public function test_the_starting_set_of_a_role_and_the_tickable_list(): void
    {
        $receptionist = Navigation::defaultsFor('receptionist');
        $this->assertContains('patients', $receptionist);
        $this->assertNotContains('journal', $receptionist);
        $this->assertNotContains('home', $receptionist);
        $this->assertNotContains('users', Navigation::defaultsFor('owner'));

        $company = $this->makeCompany(['features' => ['lab' => false]]);
        $ids = collect(Navigation::assignableGroups($company))->flatMap(fn ($g) => $g['items'])->keyBy('id');

        foreach (['orgs', 'subs', 'users', 'settings', 'roles', 'setup', 'home'] as $never) {
            $this->assertFalse($ids->has($never), "{$never} must not be tickable");
        }
        $this->assertTrue($ids['lab']['off'], 'a module the organization does not have is shown, but cannot be ticked');
        $this->assertFalse($ids['patients']['off']);
        $this->assertNotContains('lab', Navigation::assignableIds($company));
    }

    public function test_effective_permissions_fall_back_to_the_role(): void
    {
        $with    = new User(['role' => 'cashier', 'permissions' => ['cashier']]);
        $without = new User(['role' => 'cashier']);

        $this->assertSame(['cashier'], Navigation::effectivePermissions($with));
        $this->assertSame(Navigation::defaultsFor('cashier'), Navigation::effectivePermissions($without));
    }
}

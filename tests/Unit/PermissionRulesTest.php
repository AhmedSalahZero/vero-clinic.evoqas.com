<?php

namespace Tests\Unit;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Services\UserInvitations;
use App\Support\Navigation;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * Who may do what, checked against hand-written sheets (tests/Fixtures/permissions_by_role.json and
 * never_assignable.json). No database. Run:  php artisan test --filter=PermissionRulesTest
 */
class PermissionRulesTest extends TestCase
{
    private function person(string $role, ?array $permissions = null): User
    {
        return new User(['role' => $role, 'permissions' => $permissions]);
    }

    public function test_the_sheet_covers_every_role(): void
    {
        $this->assertEqualsCanonicalizing(UserRole::values(), array_keys(Fixtures::load('permissions_by_role')));
    }

    public function test_every_role_starts_with_the_extra_permissions_on_the_sheet(): void
    {
        foreach (Fixtures::load('permissions_by_role') as $role => $expected) {
            $user = $this->person($role);

            foreach ($expected as $permission => $should) {
                $this->assertSame($should, Navigation::can($user, $permission), "{$role} · {$permission}");
            }
        }
    }

    public function test_a_stored_list_replaces_the_roles_starting_set_except_for_the_organization_admin(): void
    {
        $this->assertFalse(Navigation::can($this->person('doctor', ['patients']), 'clinical'));
        $this->assertTrue(Navigation::can($this->person('doctor', ['patients', 'clinical']), 'clinical'));
        $this->assertTrue(Navigation::can($this->person('receptionist', ['patients', 'clinical']), 'clinical'), 'it can be ticked for the front desk too');
        $this->assertTrue(Navigation::can($this->person('owner', []), 'clinical'), 'the organization admin always can');
        $this->assertTrue(Navigation::can($this->person('owner', ['patients']), 'payer'));
    }

    public function test_the_screens_that_can_never_be_handed_out_are_not_offered(): void
    {
        $offered = collect(Navigation::assignableGroups(null))->flatMap(fn ($g) => collect($g['items'])->pluck('id'))->all();

        foreach (Fixtures::load('never_assignable')['screens'] as $screen) {
            $this->assertNotContains($screen, $offered, "{$screen} must never be tickable");
            $this->assertNotContains($screen, Navigation::assignableIds(null));
        }

        foreach (['patients', 'appointments', 'invoices', 'journal', 'clinical', 'payer'] as $screen) {
            $this->assertContains($screen, $offered, "{$screen} must be tickable");
        }
    }

    public function test_even_if_one_is_stored_it_does_not_open_a_screen(): void
    {
        $sneaky = $this->person('receptionist', array_merge(['patients'], Fixtures::load('never_assignable')['screens']));
        $ids = collect(Navigation::for($sneaky))->flatMap(fn ($g) => collect($g['items'])->pluck('id'))->all();

        $this->assertEqualsCanonicalizing(['home', 'patients'], $ids);
    }

    public function test_the_menu_of_a_person_is_the_dashboard_plus_what_is_ticked(): void
    {
        $user = $this->person('receptionist', ['patients', 'invoices', 'journal']);
        $ids = collect(Navigation::for($user))->flatMap(fn ($g) => collect($g['items'])->pluck('id'))->all();

        $this->assertEqualsCanonicalizing(['home', 'patients', 'invoices', 'journal', 'auditor'], $ids);
    }

    public function test_a_module_the_organization_lacks_is_marked_off_and_cannot_be_ticked(): void
    {
        $company = new Company(['features' => ['lab' => false, 'inventory' => true]]);
        $items = collect(Navigation::assignableGroups($company))->flatMap(fn ($g) => $g['items'])->keyBy('id');

        $this->assertTrue($items['lab']['off']);
        $this->assertFalse($items['items']['off']);
        $this->assertNotContains('lab', Navigation::assignableIds($company));
        $this->assertContains('items', Navigation::assignableIds($company));
    }

    public function test_the_starting_set_of_a_role_never_includes_the_dashboard_or_a_locked_screen(): void
    {
        foreach (UserRole::clinicRoles() as $role) {
            $set = Navigation::defaultsFor($role);

            foreach (Fixtures::load('never_assignable')['screens'] as $locked) {
                $this->assertNotContains($locked, $set, "{$role} · {$locked}");
            }
        }
        $this->assertContains('patients', Navigation::defaultsFor('receptionist'));
        $this->assertNotContains('journal', Navigation::defaultsFor('receptionist'));
    }

    public function test_the_extra_permissions_in_the_settings_are_complete_and_bilingual(): void
    {
        $groups = collect(config('clinic.navigation'))->pluck('en')->all();

        foreach (config('clinic.permissions') as $perm) {
            $this->assertContains($perm['group'], $groups, "{$perm['id']}: its group must exist in the menu");
            $this->assertNotSame('', trim($perm['en'].$perm['ar']), "{$perm['id']}: needs words");
            $this->assertNotSame('', trim($perm['en']));
            $this->assertNotSame('', trim($perm['ar']));
            $this->assertNotEmpty($perm['icon']);
            foreach ($perm['roles'] as $role) {
                $this->assertContains($role, UserRole::values(), "{$perm['id']}: unknown role {$role}");
            }
        }
    }

    public function test_one_setting_decides_whether_the_creator_types_the_password(): void
    {
        config(['auth_verification.enabled' => false]);
        $this->assertTrue(UserInvitations::creatorTypesPassword());

        config(['auth_verification.enabled' => true]);
        $this->assertFalse(UserInvitations::creatorTypesPassword());
    }
}

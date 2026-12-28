<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RolesScreenTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_owner_may_open_it(): void
    {
        $company = $this->makeCompany();
        foreach ([UserRole::Accountant, UserRole::Auditor, UserRole::Receptionist] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/roles')->assertForbidden();
        }
        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/roles')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Roles/Index'));
    }

    public function test_the_matrix_lists_the_eleven_clinic_roles_and_never_the_platform_owner(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner))->get('/roles')->assertInertia(function (Assert $p) {
            $p->has('roles', 11);
            $p->where('roles', fn ($roles) => collect($roles)->pluck('value')->doesntContain('super_admin'));
            $p->where('groups', fn ($groups) => collect($groups)->flatMap(fn ($g) => $g['items'])->pluck('id')->doesntContain('orgs'));
        });
    }

    public function test_the_matrix_agrees_with_what_each_role_really_sees_in_the_menu(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $matrix = [];
        $this->actingAs($owner)->get('/roles')->assertInertia(function (Assert $p) use (&$matrix) {
            $p->where('groups', function ($groups) use (&$matrix) {
                foreach ($groups as $g) {
                    foreach ($g['items'] as $i) {
                        $matrix[$i['id']] = $i['roles'];
                    }
                }

                return true;
            });
        });

        foreach (UserRole::clinicRoles() as $role) {
            $user = $this->makeUser(UserRole::from($role), $company);
            $ids = collect(Navigation::for($user))->flatMap(fn ($g) => collect($g['items'])->pluck('id'));
            foreach ($ids as $id) {
                if (isset($matrix[$id])) {
                    $this->assertContains($role, $matrix[$id], "{$role} sees '{$id}' but the matrix says no");
                }
            }
        }
    }

    public function test_modules_the_clinic_has_switched_off_are_marked(): void
    {
        $company = $this->makeCompany(['features' => array_merge(array_fill_keys(array_keys(config('clinic.features')), true), ['lab' => false])]);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/roles')->assertInertia(fn (Assert $p) => $p
            ->where('groups', function ($groups) {
                $lab = collect($groups)->flatMap(fn ($g) => $g['items'])->firstWhere('id', 'lab');

                return $lab['off'] === true;
            }));
    }

    public function test_it_shows_how_many_active_people_hold_each_role(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $this->makeUser(UserRole::Doctor, $company);
        $this->makeUser(UserRole::Doctor, $company);
        $this->makeUser(UserRole::Doctor, $company, ['is_active' => false]);

        $this->actingAs($owner)->get('/roles')->assertInertia(fn (Assert $p) => $p->where('counts.doctor', 2)->where('counts.owner', 1));
    }
}

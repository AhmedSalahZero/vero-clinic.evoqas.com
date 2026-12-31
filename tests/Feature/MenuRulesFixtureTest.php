<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsInAsRole;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * The agreed menu rules (tests/Fixtures/menu_by_role.json, features_off.json) against the real menu.
 * The fixtures were written by hand from the business rules, so a wrong menu cannot hide
 * behind a wrong test. Run:  php artisan test --filter=MenuRulesFixtureTest
 */
class MenuRulesFixtureTest extends TestCase
{
    use RefreshDatabase;
    use SignsInAsRole;

    public function test_every_role_sees_what_it_must_and_never_what_it_must_not(): void
    {
        $rules = Fixtures::load('menu_by_role');
        $this->assertCount(count(UserRole::cases()), $rules, 'The fixture must cover every role.');

        foreach (UserRole::cases() as $role) {
            $ids = $this->menuIds($this->makeUser($role));

            foreach ($rules[$role->value]['must_see'] as $id) {
                $this->assertContains($id, $ids, "{$role->value} must see '{$id}'");
            }
            foreach ($rules[$role->value]['never_see'] as $id) {
                $this->assertNotContains($id, $ids, "{$role->value} must never see '{$id}'");
            }
        }
    }

    public function test_switching_a_module_off_hides_exactly_its_items_from_the_owner(): void
    {
        $on  = array_fill_keys(array_keys(config('clinic.features')), true);
        $all = $this->menuIds($this->makeUser(UserRole::Owner, $this->makeCompany(['features' => $on])));

        foreach (Fixtures::load('features_off') as $feature => $hidden) {
            $company = $this->makeCompany(['features' => array_merge($on, array_fill_keys(explode('+', $feature), false))]);
            $gone = array_diff($all, $this->menuIds($this->makeUser(UserRole::Owner, $company)));

            $this->assertEqualsCanonicalizing($hidden, array_values($gone), "what disappears when {$feature} is off");
        }
    }

    public function test_team_helper_creates_one_user_per_role(): void
    {
        $team = $this->makeTeam();

        $this->assertCount(count(UserRole::cases()), $team);
        $this->assertSame(UserRole::Owner->value, $team['owner']->role);
    }
}

<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\ImportService;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * "The address bar is as closed as the menu": for every role, every screen that has no record number in its address
 * is refused (403) whenever the menu hides it. Plus the screens that check the permission inside,
 * and attempts to promote oneself.
 */
#[Group('security')]
class AccessControlSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<UserRole> */
    private function clinicRoles(): array
    {
        return array_values(array_filter(UserRole::cases(), fn (UserRole $r) => $r !== UserRole::SuperAdmin));
    }

    public function test_typing_an_address_is_refused_exactly_where_the_menu_hides_the_screen(): void
    {
        $company = $this->makeCompany();

        $screens = [];   // module => list of /uri
        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || $route->parameterNames() !== []) {
                continue;
            }
            foreach ($route->gatherMiddleware() as $mw) {
                if (is_string($mw) && str_starts_with($mw, 'module:')) {
                    $screens[substr($mw, 7)][] = '/'.ltrim($route->uri(), '/');
                }
            }
        }

        $this->assertGreaterThan(20, count($screens), 'Too few screens were found - the test cannot do its job.');

        $wrong = [];
        $checked = 0;
        foreach ($this->clinicRoles() as $role) {
            $user = $this->makeUser($role, $company);

            foreach ($screens as $module => $uris) {
                $mayOpen = Navigation::allows($user, $module);
                if ($mayOpen) {
                    continue;   // see the note below: only the hidden screens can leak
                }

                foreach ($uris as $uri) {
                    Cache::flush();
                    $status = $this->actingAs($user)->get($uri)->getStatusCode();
                    $checked++;

                    if ($status !== 403) {
                        $wrong[] = "{$role->value} typed {$uri}: answer {$status}, expected 403 (the menu hides it)";
                    }
                    // A screen the menu shows but the controller refuses (create-forms limited to HR, the lab test list, adjustment entries)
                    // is the SAFE direction: stricter inside than the menu. Only "menu hides it but the address opens" is a leak.
                }
            }
        }

        $this->assertGreaterThan(100, $checked);
        $this->assertSame([], $wrong, "\n[SEC-ACCESS-MENU · HIGH] The address bar and the menu disagree:\n  ".implode("\n  ", array_slice($wrong, 0, 25))."\n");
    }

    public function test_screens_that_check_the_permission_inside_the_controller_refuse_the_wrong_roles(): void
    {
        $company = $this->makeCompany();
        $wrong = [];

        foreach ($this->clinicRoles() as $role) {
            $user = $this->makeUser($role, $company);
            $try = function (string $uri, bool $mayOpen) use ($user, $role, &$wrong) {
                Cache::flush();
                $status = $this->actingAs($user)->get($uri)->getStatusCode();
                if (! $mayOpen && $status !== 403) {
                    $wrong[] = "{$role->value} typed {$uri}: answer {$status}, expected 403";
                }
                if ($mayOpen && $status === 403) {
                    $wrong[] = "{$role->value} typed {$uri}: refused, but this role is allowed";
                }
            };

            $try('/data-export', $role === UserRole::Owner);
            $try('/diagnoses/search?q=a', Navigation::can($user, 'clinical'));
            $try('/drugs/search?q=a', Navigation::can($user, 'clinical'));
            $try('/imports/patients', Navigation::can($user, ImportService::SCREEN['patients']));
            $try('/imports/services', Navigation::can($user, ImportService::SCREEN['services']));
            $try('/billing/patients?q=a', Navigation::allows($user, 'invoices') || Navigation::allows($user, 'cashier') || Navigation::allows($user, 'packages') || Navigation::allows($user, 'opening'));
        }

        $this->assertSame([], $wrong, "\n[SEC-ACCESS-INSIDE · HIGH] A permission checked inside a controller is not holding:\n  ".implode("\n  ", $wrong)."\n");
    }

    public function test_platform_pages_are_closed_to_every_clinic_role(): void
    {
        $company = $this->makeCompany();

        foreach ($this->clinicRoles() as $role) {
            $user = $this->makeUser($role, $company);
            foreach (['/platform/organizations', '/platform/subscriptions', '/platform/activity', '/platform/organizations/create'] as $uri) {
                Cache::flush();
                $this->actingAs($user)->get($uri)->assertForbidden();
            }
        }
    }

    public function test_nobody_can_promote_themselves_to_another_role(): void
    {
        $company = $this->makeCompany();

        foreach ($this->clinicRoles() as $role) {
            if (Navigation::allows($this->makeUser($role, $company), 'users')) {
                continue;   // those roles manage users on purpose; the next test covers what they may hand out
            }
            $user = $this->makeUser($role, $company);
            Cache::flush();
            $this->actingAs($user)->patch("/users/{$user->id}", ['name' => 'Me', 'role' => 'owner', 'language' => 'en'])->assertForbidden();

            $this->assertSame($role->value, User::withoutGlobalScopes()->find($user->id)->role, "[SEC-PROMOTE · CRITICAL] {$role->value} changed their own role.");
        }
    }

    public function test_the_owner_can_never_create_a_platform_owner(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->post('/users', ['name' => 'Sneaky Admin', 'email' => 'sneaky@example.test', 'role' => 'super_admin', 'language' => 'en'])
            ->assertSessionHasErrors('role');

        $this->assertSame(0, User::withoutGlobalScopes()->where('role', 'super_admin')->count(), '[SEC-PROMOTE · CRITICAL] A clinic owner created a platform owner.');
    }

    public function test_the_preferences_form_cannot_change_the_role_or_the_clinic(): void
    {
        $other = $this->makeCompany();
        $user = $this->makeUser(UserRole::Receptionist);

        $this->actingAs($user)->post('/preferences', ['language' => 'ar', 'role' => 'owner', 'company_id' => $other->id, 'is_active' => false]);

        $fresh = User::withoutGlobalScopes()->find($user->id);
        $this->assertSame('receptionist', $fresh->role, '[SEC-MASS · CRITICAL] The preferences form changed the role.');
        $this->assertSame($user->company_id, $fresh->company_id, '[SEC-MASS · CRITICAL] The preferences form moved the user to another clinic.');
    }

    public function test_a_clinic_user_who_lost_the_clinic_is_shut_out_not_let_in_to_everything(): void
    {
        $user = $this->makeUser(UserRole::Owner);
        $this->makeUser(UserRole::Owner);   // another clinic exists, with its own data
        User::withoutGlobalScopes()->whereKey($user->id)->update(['company_id' => null]);

        Cache::flush();
        $status = $this->actingAs($user->fresh())->get('/patients')->getStatusCode();

        $this->assertContains($status, [302, 403], '[SEC-ORPHAN · CRITICAL] A user without a clinic was given a page instead of being refused.');
    }
}

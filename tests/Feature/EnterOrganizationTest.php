<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The "Enter" button: the Super Admin works inside any organization with the admin's full rights, then exits. */
class EnterOrganizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_entering_puts_the_super_admin_inside_as_the_organization_admin_with_the_bar(): void
    {
        $super   = $this->makeUser(UserRole::SuperAdmin);
        $company = $this->makeCompany();
        $admin   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($super)->post("/platform/organizations/{$company->id}/enter")->assertRedirect('/dashboard');

        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('auth.user.id', $admin->id)->where('auth.user.role', 'owner')
            ->where('impersonating.by', $super->name)->where('impersonating.company', $company->name));
    }

    public function test_inside_the_super_admin_has_the_full_rights_of_the_admin(): void
    {
        $super   = $this->makeUser(UserRole::SuperAdmin);
        $company = $this->makeCompany();
        $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($super)->post("/platform/organizations/{$company->id}/enter");

        $this->get('/users')->assertOk();
        $this->get('/settings')->assertOk();
        $this->get('/auditor/journal')->assertOk();
        $this->get('/platform/organizations')->assertForbidden();   // the platform screens wait outside
    }

    public function test_exiting_brings_the_super_admin_back_and_removes_the_bar(): void
    {
        $super   = $this->makeUser(UserRole::SuperAdmin);
        $company = $this->makeCompany();
        $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($super)->post("/platform/organizations/{$company->id}/enter");
        $this->post('/exit-organization')->assertRedirect('/platform/organizations');

        $this->get('/platform/organizations')->assertOk()->assertInertia(fn (Assert $p) => $p->where('impersonating', null)->where('auth.user.id', $super->id));
    }

    public function test_only_the_super_admin_can_enter(): void
    {
        $company = $this->makeCompany();
        $other   = $this->makeCompany();
        $this->makeUser(UserRole::Owner, $other);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->post("/platform/organizations/{$other->id}/enter")->assertForbidden();
        $this->actingAs($this->makeUser(UserRole::Accountant, $company))->post("/platform/organizations/{$other->id}/enter")->assertForbidden();
    }

    public function test_an_expired_or_suspended_organization_can_still_be_entered(): void
    {
        $super = $this->makeUser(UserRole::SuperAdmin);

        foreach ([['subscription_ends_at' => now()->subDays(10)->toDateString()], ['is_active' => false]] as $state) {
            $company = $this->makeCompany($state);
            $this->makeUser(UserRole::Owner, $company);

            $this->actingAs($super)->post("/platform/organizations/{$company->id}/enter")->assertRedirect('/dashboard');
            $this->get('/dashboard')->assertOk();
            $this->post('/exit-organization');
        }
    }

    public function test_an_organization_with_no_admin_cannot_be_entered(): void
    {
        $company = $this->makeCompany();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->post("/platform/organizations/{$company->id}/enter")->assertSessionHas('error');
        $this->get('/platform/organizations')->assertOk();   // still the Super Admin
    }

    public function test_entering_does_not_count_as_the_admins_own_sign_in(): void
    {
        $company = $this->makeCompany();
        $admin   = $this->makeUser(UserRole::Owner, $company, ['login_count' => 4, 'last_login_at' => null]);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->post("/platform/organizations/{$company->id}/enter");
        $this->get('/dashboard');

        $this->assertSame(4, $admin->fresh()->login_count);
        $this->assertNull($admin->fresh()->last_login_at);
    }

    public function test_the_entering_and_leaving_and_everything_done_inside_is_recorded_in_the_super_admins_name(): void
    {
        $super   = $this->makeUser(UserRole::SuperAdmin);
        $company = $this->makeCompany();
        $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($super)->post("/platform/organizations/{$company->id}/enter");
        $this->assertDatabaseHas('audit_logs', ['event' => 'org.entered', 'company_id' => $company->id, 'user_id' => $super->id]);

        $this->post('/users', [
            'name' => 'Added By Platform', 'email' => 'added@clinic.test', 'role' => 'nurse', 'language' => 'en',
            'password' => 'Strong#Pass1', 'password_confirmation' => 'Strong#Pass1',
        ])->assertSessionHasNoErrors();

        $line = AuditLog::where('event', 'user.invited')->firstOrFail();
        $this->assertSame($super->id, $line->user_id, 'written in the Super Admin\'s own name');
        $this->assertTrue($line->properties['by_platform_admin']);
        $this->assertSame($company->id, $line->company_id);

        $this->post('/exit-organization');
        $this->assertDatabaseHas('audit_logs', ['event' => 'org.exited', 'company_id' => $company->id, 'user_id' => $super->id]);
    }

    public function test_the_marker_means_nothing_unless_it_points_to_a_real_super_admin(): void
    {
        $company = $this->makeCompany(['subscription_ends_at' => now()->subDay()->toDateString()]);
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $doctor  = $this->makeUser(UserRole::Doctor, $company);

        // A forged marker pointing to an ordinary user must not unlock an expired organization.
        $this->withSession(['impersonator_id' => $doctor->id])->actingAs($owner)->get('/dashboard')->assertRedirect('/login');
    }

    public function test_the_admin_can_see_what_the_platform_did(): void
    {
        $super   = $this->makeUser(UserRole::SuperAdmin);
        $company = $this->makeCompany();
        $admin   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($super)->post("/platform/organizations/{$company->id}/enter");
        $this->post('/exit-organization');

        $this->actingAs($admin)->get('/audit-log')->assertOk()->assertInertia(fn (Assert $p) => $p->has('logs.data', 2));
    }
}

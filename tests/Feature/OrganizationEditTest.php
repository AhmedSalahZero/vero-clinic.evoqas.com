<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The Super Admin can fix anything he entered when creating an organization. */
class OrganizationEditTest extends TestCase
{
    use RefreshDatabase;

    private function org(array $over = [], string $adminEmail = 'dina@smile.test'): array
    {
        $company = $this->makeCompany(array_merge([
            'name' => 'Smile Dental', 'currency' => 'EGP', 'clinic_type' => 'dental',
            'features' => ['lab' => false, 'inventory' => true, 'insurance' => true],
            'max_users' => 5, 'price_per_user' => 100, 'subscription_ends_at' => now()->addMonths(2)->toDateString(),
        ], $over));
        $admin = $this->makeUser(UserRole::Owner, $company, ['name' => 'Dr. Dina', 'email' => $adminEmail]);

        return [$company, $admin];
    }

    private function payload(Company $company, array $over = []): array
    {
        return array_merge([
            'name' => 'Smile Dental', 'name_ar' => null, 'currency' => 'EGP', 'clinic_type' => 'dental',
            'features' => ['lab' => false, 'inventory' => true, 'insurance' => true],
            'max_users' => 5, 'price_per_user' => 100, 'subscription_ends_at' => $company->subscription_ends_at?->toDateString(),
            'owner_name' => 'Dr. Dina', 'owner_email' => 'dina@smile.test',
        ], $over);
    }

    public function test_only_the_super_admin_can_open_and_save_the_edit_page(): void
    {
        [$company, $admin] = $this->org();

        $this->actingAs($admin)->get("/platform/organizations/{$company->id}/edit")->assertForbidden();
        $this->patch("/platform/organizations/{$company->id}", $this->payload($company, ['name' => 'Hacked']))->assertForbidden();
        $this->assertSame('Smile Dental', $company->fresh()->name);

        // Not even the Super Admin while he is "inside" (there he acts as the organization's admin).
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->post("/platform/organizations/{$company->id}/enter");
        $this->get("/platform/organizations/{$company->id}/edit")->assertForbidden();
    }

    public function test_the_edit_page_is_filled_in_with_what_was_saved(): void
    {
        [$company] = $this->org();
        $this->makeUser(UserRole::Doctor, $company);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get("/platform/organizations/{$company->id}/edit")
            ->assertOk()->assertInertia(fn (Assert $p) => $p
                ->component('Platform/OrganizationEdit')
                ->where('company.name', 'Smile Dental')->where('company.max_users', 5)->where('company.price_per_user', 100)
                ->where('company.features.inventory', true)->where('company.features.lab', false)
                ->where('admin.email', 'dina@smile.test')->where('active_users', 2)->where('currency_locked', false)
                ->has('features', 13));
    }

    public function test_details_modules_and_terms_can_be_corrected(): void
    {
        [$company] = $this->org();
        $end = now()->addMonths(6)->toDateString();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload($company, [
            'name' => 'Smile Dental Studio', 'name_ar' => 'ستوديو سمايل', 'clinic_type' => 'general', 'currency' => 'SAR',
            'features' => ['lab' => true, 'inventory' => false, 'dispense' => false, 'insurance' => true],
            'max_users' => 8, 'price_per_user' => 120, 'subscription_ends_at' => $end,
        ]))->assertSessionHasNoErrors()->assertRedirect('/platform/organizations');

        $c = $company->fresh();
        $this->assertSame('Smile Dental Studio', $c->name);
        $this->assertSame('ستوديو سمايل', $c->name_ar);
        $this->assertSame('general', $c->clinic_type);
        $this->assertSame('SAR', $c->currency);
        $this->assertTrue($c->hasFeature('lab'));
        $this->assertFalse($c->hasFeature('inventory'));
        $this->assertSame(8, $c->max_users);
        $this->assertSame(960.0, $c->monthlyTotal());
        $this->assertSame($end, $c->subscription_ends_at->toDateString());
        $this->assertDatabaseHas('subscription_renewals', ['company_id' => $company->id, 'kind' => 'renewed', 'max_users' => 8]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'org.updated', 'company_id' => $company->id]);
    }

    public function test_dispensing_still_needs_stock_when_editing(): void
    {
        [$company] = $this->org();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload($company, [
            'features' => ['dispense' => true, 'inventory' => false],
        ]));

        $this->assertTrue($company->fresh()->hasFeature('inventory'));
    }

    public function test_changing_nothing_about_the_subscription_adds_no_history_line(): void
    {
        [$company] = $this->org();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload($company, ['name' => 'Only A New Name']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Only A New Name', $company->fresh()->name);
        $this->assertSame(0, DB::table('subscription_renewals')->where('company_id', $company->id)->count());
    }

    public function test_users_cannot_be_set_below_those_already_active(): void
    {
        [$company] = $this->org();
        $this->makeUser(UserRole::Doctor, $company);
        $this->makeUser(UserRole::Nurse, $company);   // admin + 2 = 3 active

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload($company, ['max_users' => 2]))
            ->assertSessionHasErrors('max_users');
        $this->assertSame(5, $company->fresh()->max_users);
    }

    public function test_a_different_end_date_cannot_be_in_the_past_but_an_expired_organization_can_still_be_edited(): void
    {
        [$company] = $this->org(['subscription_ends_at' => now()->subDays(10)->toDateString()]);
        $super = $this->makeUser(UserRole::SuperAdmin);

        // Keeping the same (already past) date while fixing something else is fine.
        $this->actingAs($super)->patch("/platform/organizations/{$company->id}", $this->payload($company, ['name' => 'Fixed Name']))->assertSessionHasNoErrors();
        $this->assertSame('Fixed Name', $company->fresh()->name);

        // Moving to another past date is refused.
        $this->patch("/platform/organizations/{$company->id}", $this->payload($company, ['subscription_ends_at' => now()->subDay()->toDateString()]))
            ->assertSessionHasErrors('subscription_ends_at');
    }

    public function test_the_currency_cannot_change_once_the_books_have_entries(): void
    {
        [$company] = $this->org();
        $branch = Branch::withoutGlobalScopes()->where('company_id', $company->id)->first();
        DB::table('journal_entries')->insert(['company_id' => $company->id, 'branch_id' => $branch->id, 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);

        $super = $this->makeUser(UserRole::SuperAdmin);
        $this->actingAs($super)->get("/platform/organizations/{$company->id}/edit")->assertInertia(fn (Assert $p) => $p->where('currency_locked', true));

        $this->patch("/platform/organizations/{$company->id}", $this->payload($company, ['currency' => 'USD']))->assertSessionHasNoErrors();
        $this->assertSame('EGP', $company->fresh()->currency);
    }

    public function test_the_admins_name_email_and_password_can_be_corrected(): void
    {
        [$company, $admin] = $this->org();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload($company, [
            'owner_name' => 'Dr. Dina Fixed', 'owner_email' => 'dina.fixed@smile.test',
            'owner_password' => 'Brand#New9x', 'owner_password_confirmation' => 'Brand#New9x',
        ]))->assertSessionHasNoErrors();

        $admin->refresh();
        $this->assertSame('Dr. Dina Fixed', $admin->name);
        $this->assertSame('dina.fixed@smile.test', $admin->email);
        $this->assertTrue(Hash::check('Brand#New9x', $admin->password));
    }

    public function test_leaving_the_password_empty_keeps_the_old_one(): void
    {
        [$company, $admin] = $this->org();
        $old = $admin->password;

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload($company))->assertSessionHasNoErrors();

        $this->assertSame($old, $admin->fresh()->password);
    }

    public function test_the_admins_email_must_be_unique_but_may_stay_the_same(): void
    {
        [$company] = $this->org();
        $other = $this->makeUser(UserRole::Cashier);
        $super = $this->makeUser(UserRole::SuperAdmin);

        $this->actingAs($super)->patch("/platform/organizations/{$company->id}", $this->payload($company, ['owner_email' => $other->email]))->assertSessionHasErrors('owner_email');
        $this->patch("/platform/organizations/{$company->id}", $this->payload($company))->assertSessionHasNoErrors();   // own address unchanged
    }

    public function test_a_weak_new_admin_password_is_refused(): void
    {
        [$company] = $this->org();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload($company, [
            'owner_password' => 'weak', 'owner_password_confirmation' => 'weak',
        ]))->assertSessionHasErrors('owner_password');
    }

    public function test_an_organization_with_no_admin_gets_one_here(): void
    {
        $company = $this->makeCompany(['max_users' => 5, 'price_per_user' => 100, 'subscription_ends_at' => now()->addMonth()->toDateString()]);
        $super   = $this->makeUser(UserRole::SuperAdmin);

        $this->actingAs($super)->get("/platform/organizations/{$company->id}/edit")->assertInertia(fn (Assert $p) => $p->where('admin', null));

        $this->patch("/platform/organizations/{$company->id}", $this->payload($company, [
            'owner_name' => 'New Admin', 'owner_email' => 'new.admin@clinic.test',
            'owner_password' => 'Strong#Pass1', 'owner_password_confirmation' => 'Strong#Pass1',
        ]))->assertSessionHasNoErrors();

        $admin = User::where('email', 'new.admin@clinic.test')->firstOrFail();
        $this->assertSame(UserRole::Owner->value, $admin->role);
        $this->assertSame($company->id, $admin->company_id);
        $this->assertTrue(Hash::check('Strong#Pass1', $admin->password));
    }

    public function test_with_verification_on_a_new_admin_email_receives_an_invitation(): void
    {
        config(['auth_verification.enabled' => true]);
        Notification::fake();
        [$company, $admin] = $this->org();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload($company, ['owner_email' => 'moved@smile.test']))
            ->assertSessionHasNoErrors();

        $this->assertSame('moved@smile.test', $admin->fresh()->email);
        Notification::assertSentTo($admin->fresh(), InvitationNotification::class);
    }

    public function test_other_organizations_are_not_touched(): void
    {
        [$company] = $this->org();
        [$other]   = $this->org(['name' => 'Other Clinic'], 'other@clinic.test');

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload($company, ['name' => 'Changed']));

        $this->assertSame('Other Clinic', $other->fresh()->name);
    }
}

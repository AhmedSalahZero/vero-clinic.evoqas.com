<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Services\ChartOfAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PlatformOrganizationsTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'Smile Dental Studio', 'name_ar' => 'ستوديو سمايل', 'currency' => 'EGP', 'clinic_type' => 'dental',
            'features' => ['inventory' => true, 'insurance' => true, 'packages' => true, 'lab' => false],
            'max_users' => 5, 'price_per_user' => 150, 'subscription_ends_at' => now()->addMonth()->toDateString(),
            'owner_name' => 'Dr. Dina', 'owner_email' => 'dina@smile.test',
            'owner_password' => 'Strong#Pass1', 'owner_password_confirmation' => 'Strong#Pass1',
        ], $over);
    }

    public function test_only_the_platform_owner_may_open_the_pages(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner))->get('/platform/organizations')->assertForbidden();
        $this->get('/platform/organizations/create')->assertForbidden();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/platform/organizations')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Platform/Organizations'));
        $this->get('/platform/organizations/create')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Platform/OrganizationCreate')->has('features', 13)->where('needs_password', true));
    }

    public function test_clinic_owner_cannot_create_organizations(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner))->post('/platform/organizations', $this->payload())->assertForbidden();
        $this->assertSame(1, Company::count());
    }

    public function test_creating_an_organization_sets_everything_up(): void
    {
        $super = $this->makeUser(UserRole::SuperAdmin);
        $end   = now()->addMonths(3)->toDateString();

        $this->actingAs($super)->post('/platform/organizations', $this->payload(['subscription_ends_at' => $end]))
            ->assertSessionHasNoErrors()->assertRedirect('/platform/organizations');

        $company = Company::where('name', 'Smile Dental Studio')->firstOrFail();

        $this->assertTrue($company->hasFeature('insurance'));
        $this->assertFalse($company->hasFeature('lab'));
        $this->assertFalse($company->hasFeature('radiology'), 'switches not sent default to off');
        $this->assertSame(1, Branch::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertSame(count(ChartOfAccounts::STANDARD), Account::withoutGlobalScopes()->where('company_id', $company->id)->count());

        // The commercial terms the Super Admin typed
        $this->assertSame(5, $company->max_users);
        $this->assertEquals(150, $company->price_per_user);
        $this->assertSame(750.0, $company->monthlyTotal());
        $this->assertSame($end, $company->subscription_ends_at->toDateString());

        // The first line of the subscription history
        $this->assertDatabaseHas('subscription_renewals', ['company_id' => $company->id, 'kind' => 'created', 'recorded_by' => $super->id, 'max_users' => 5]);

        $owner = User::where('email', 'dina@smile.test')->firstOrFail();
        $this->assertSame(UserRole::Owner->value, $owner->role);
        $this->assertSame($company->id, $owner->company_id);
        $this->assertNotNull($owner->email_verified_at);
        $this->assertNull($owner->permissions, 'the admin has every screen, so nothing is stored for them');
    }

    public function test_the_users_price_and_end_date_are_required(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));

        foreach (['max_users', 'price_per_user', 'subscription_ends_at'] as $field) {
            $payload = $this->payload();
            unset($payload[$field]);
            $this->post('/platform/organizations', $payload)->assertSessionHasErrors($field);
        }
        $this->assertSame(0, Company::where('name', 'Smile Dental Studio')->count());
    }

    public function test_zero_users_a_negative_price_and_a_past_end_date_are_refused(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));

        $this->post('/platform/organizations', $this->payload(['max_users' => 0]))->assertSessionHasErrors('max_users');
        $this->post('/platform/organizations', $this->payload(['price_per_user' => -5]))->assertSessionHasErrors('price_per_user');
        $this->post('/platform/organizations', $this->payload(['subscription_ends_at' => now()->subDay()->toDateString()]))->assertSessionHasErrors('subscription_ends_at');
    }

    public function test_dispensing_medicine_switches_inventory_on(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))
            ->post('/platform/organizations', $this->payload(['features' => ['dispense' => true, 'inventory' => false]]));

        $this->assertTrue(Company::where('name', 'Smile Dental Studio')->first()->hasFeature('inventory'));
    }

    public function test_owner_email_must_be_unique_and_password_strong(): void
    {
        $existing = $this->makeUser(UserRole::Cashier);
        $admin = $this->makeUser(UserRole::SuperAdmin);

        $this->actingAs($admin)->post('/platform/organizations', $this->payload(['owner_email' => $existing->email]))
            ->assertSessionHasErrors('owner_email');
        $this->post('/platform/organizations', $this->payload(['owner_password' => 'weak', 'owner_password_confirmation' => 'weak']))
            ->assertSessionHasErrors('owner_password');
    }

    public function test_with_verification_on_the_admin_is_invited_instead_of_given_a_password(): void
    {
        Notification::fake();
        config(['auth_verification.enabled' => true]);

        $payload = $this->payload();
        unset($payload['owner_password'], $payload['owner_password_confirmation']);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->post('/platform/organizations', $payload)->assertSessionHasNoErrors();

        $owner = User::where('email', 'dina@smile.test')->firstOrFail();
        $this->assertNotNull($owner->invited_at);
        Notification::assertSentTo($owner, InvitationNotification::class);
    }

    public function test_the_list_shows_users_price_and_monthly_total(): void
    {
        $this->makeCompany(['name' => 'Priced', 'max_users' => 10, 'price_per_user' => 100, 'subscription_ends_at' => now()->addDays(40)->toDateString()]);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/platform/organizations')
            ->assertInertia(fn (Assert $p) => $p
                ->where('companies.data.0.max_users', 10)
                ->where('companies.data.0.monthly_total', 1000)
                ->where('companies.data.0.lapsed', false));
    }

    public function test_suspending_an_organization_blocks_its_people(): void
    {
        $admin = $this->makeUser(UserRole::SuperAdmin);
        $company = $this->makeCompany();
        $owner = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($admin)->patch("/platform/organizations/{$company->id}/toggle-active")->assertRedirect();
        $this->assertFalse($company->fresh()->is_active);

        auth()->logout();
        $this->post('/login', ['email' => $owner->email, 'password' => 'password'])->assertSessionHasErrors('email');
    }

    public function test_the_owner_created_with_an_organization_is_already_verified(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->post('/platform/organizations', $this->payload());

        $this->assertNotNull(User::where('email', 'dina@smile.test')->firstOrFail()->email_verified_at);
        $this->assertSame(1, SubscriptionRenewal::count());
    }

    public function test_the_currency_of_a_new_organization_is_saved_in_capitals(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));

        foreach (['sar' => 'SAR', ' sar ' => 'SAR', '' => 'EGP'] as $typed => $saved) {
            $name = 'Clinic '.md5($typed);
            $this->post('/platform/organizations', $this->payload(['name' => $name, 'currency' => $typed, 'owner_email' => md5($typed).'@smile.test']))->assertSessionHasNoErrors();
            $this->assertSame($saved, Company::where('name', $name)->firstOrFail()->currency, "typed: '{$typed}'");
        }
    }

    public function test_a_currency_that_is_not_three_letters_is_refused_on_both_platform_forms(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        $company = $this->makeCompany(['currency' => 'EGP', 'max_users' => 5]);
        $edit    = fn (string $code) => $this->patch("/platform/organizations/{$company->id}", $this->payload(['currency' => $code, 'owner_email' => 'new@smile.test']));

        foreach (['EURO', 'E1R'] as $code) {
            $this->post('/platform/organizations', $this->payload(['currency' => $code]))->assertSessionHasErrors(['currency' => __('ui.currency_code_hint')]);
            $edit($code)->assertSessionHasErrors(['currency' => __('ui.currency_code_hint')]);
        }
        $this->assertSame(0, Company::where('name', 'Smile Dental Studio')->count());

        // Locked with an old wrong code: the rest of the form still saves.
        $company->forceFill(['currency' => 'EURO'])->save();
        \App\Models\JournalEntry::create(['company_id' => $company->id, 'date' => now()->toDateString(), 'memo' => 'First entry']);
        $edit('EURO')->assertSessionHasNoErrors();
        $this->assertSame('Smile Dental Studio', $company->fresh()->name);
    }

    public function test_the_second_page_of_the_list_holds_the_oldest_organization(): void
    {
        $first = $this->makeCompany(['name' => 'The very first']);
        Company::factory()->count(30)->create();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/platform/organizations')
            ->assertInertia(fn (Assert $p) => $p->has('companies.data', 30)->where('companies.next_page_url', fn ($u) => str_contains((string) $u, 'page=2')));
        $this->get('/platform/organizations?page=2')->assertInertia(fn (Assert $p) => $p->has('companies.data', 1)->where('companies.data.0.id', $first->id));
    }

    public function test_an_admin_made_on_the_edit_page_starts_in_the_language_of_the_organization(): void
    {
        $company = $this->makeCompany(['max_users' => 5, 'settings' => ['default_language' => 'ar']]);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->patch("/platform/organizations/{$company->id}", $this->payload())->assertSessionHasNoErrors();

        $this->assertSame('ar', User::where('email', 'dina@smile.test')->firstOrFail()->language);
    }
}

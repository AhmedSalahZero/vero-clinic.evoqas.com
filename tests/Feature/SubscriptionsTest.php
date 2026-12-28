<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SubscriptionsTest extends TestCase
{
    use RefreshDatabase;

    private function terms(array $over = []): array
    {
        return array_merge(['max_users' => 10, 'price_per_user' => 100, 'subscription_ends_at' => now()->addMonths(2)->toDateString()], $over);
    }

    public function test_only_the_platform_owner_may_open_subscriptions(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner))->get('/platform/subscriptions')->assertForbidden();
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/platform/subscriptions')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Platform/Subscriptions'));
    }

    public function test_the_tiles_count_and_add_up_only_what_is_really_paying(): void
    {
        Company::factory()->withUsers(10, 100)->endingIn(60)->create();               // paying: 1000
        Company::factory()->withUsers(5, 200)->endingIn(3)->create();                 // paying, ending soon: 1000
        Company::factory()->withUsers(4, 50)->ended(2)->create();                     // expired: not counted
        Company::factory()->withUsers(8, 10)->endingIn(90)->suspended()->create();   // switched off: not counted

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/platform/subscriptions')
            ->assertInertia(fn (Assert $p) => $p
                ->where('tiles.orgs', 4)->where('tiles.active', 2)->where('tiles.expiring', 1)
                ->where('tiles.lapsed', 1)->where('tiles.mrr', 2000));
    }

    public function test_renewing_moves_the_end_date_and_is_recorded(): void
    {
        $company = $this->makeCompany(['max_users' => 10, 'price_per_user' => 100, 'subscription_ends_at' => now()->addDays(3)->toDateString(), 'expiry_notified_at' => now()]);
        $super   = $this->makeUser(UserRole::SuperAdmin);
        $newEnd  = now()->addMonths(4)->toDateString();

        $this->actingAs($super)->patch("/platform/subscriptions/{$company->id}", $this->terms(['subscription_ends_at' => $newEnd]))
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $company->refresh();
        $this->assertSame($newEnd, $company->subscription_ends_at->toDateString());
        $this->assertNull($company->expiry_notified_at, 'the reminders start afresh');
        $this->assertDatabaseHas('subscription_renewals', ['company_id' => $company->id, 'kind' => 'renewed', 'recorded_by' => $super->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'subscription.renewed', 'company_id' => $company->id, 'user_id' => $super->id]);
    }

    public function test_changing_only_users_or_price_is_a_change_not_a_renewal(): void
    {
        $end     = now()->addMonths(2)->toDateString();
        $company = $this->makeCompany(['max_users' => 10, 'price_per_user' => 100, 'subscription_ends_at' => $end]);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))
            ->patch("/platform/subscriptions/{$company->id}", $this->terms(['max_users' => 20, 'subscription_ends_at' => $end]))
            ->assertSessionHasNoErrors();

        $this->assertSame(20, $company->fresh()->max_users);
        $this->assertDatabaseHas('subscription_renewals', ['company_id' => $company->id, 'kind' => 'changed', 'max_users' => 20]);
    }

    public function test_users_cannot_be_set_below_the_number_already_active(): void
    {
        $company = $this->makeCompany(['max_users' => 10]);
        $this->makeUser(UserRole::Owner, $company);
        $this->makeUser(UserRole::Doctor, $company);
        $this->makeUser(UserRole::Nurse, $company);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))
            ->patch("/platform/subscriptions/{$company->id}", $this->terms(['max_users' => 2]))
            ->assertSessionHasErrors('max_users');
        $this->assertSame(10, $company->fresh()->max_users);
    }

    public function test_a_past_date_or_missing_terms_are_refused(): void
    {
        $company = $this->makeCompany();
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));

        $this->patch("/platform/subscriptions/{$company->id}", $this->terms(['subscription_ends_at' => now()->subDay()->toDateString()]))->assertSessionHasErrors('subscription_ends_at');
        $this->patch("/platform/subscriptions/{$company->id}", [])->assertSessionHasErrors(['max_users', 'price_per_user', 'subscription_ends_at']);
    }

    public function test_a_clinic_owner_cannot_change_a_subscription(): void
    {
        $company = $this->makeCompany(['max_users' => 3]);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->patch("/platform/subscriptions/{$company->id}", $this->terms())->assertForbidden();
        $this->assertSame(3, $company->fresh()->max_users);
    }

    public function test_the_money_and_date_rules_of_a_company(): void
    {
        $this->assertSame(1500.0, (new Company(['max_users' => 10, 'price_per_user' => 150]))->monthlyTotal());
        $this->assertSame(0.0, (new Company(['max_users' => null, 'price_per_user' => 150]))->monthlyTotal());

        $today = Company::factory()->endingIn(0)->make();
        $this->assertFalse($today->hasLapsed(), 'the end date itself is still a working day');
        $this->assertSame(0, $today->daysUntilExpiry());

        $this->assertTrue(Company::factory()->ended(1)->make()->hasLapsed());
        $this->assertSame(0, Company::factory()->ended(5)->make()->daysUntilExpiry(), 'never negative');

        $open = new Company;
        $this->assertFalse($open->hasLapsed());
        $this->assertNull($open->daysUntilExpiry());
        $this->assertNull($open->userLimit());
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Notifications\TrialEndingNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** What happens as a subscription runs out: warning, then no sign-in. */
class SubscriptionEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_organization_admin_sees_the_warning_in_the_last_week_and_others_do_not(): void
    {
        $company = $this->makeCompany(['subscription_ends_at' => now()->addDays(3)->toDateString()]);
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $cashier = $this->makeUser(UserRole::Cashier, $company);

        $this->actingAs($owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('auth.user.company.sub_expiring', true)->where('auth.user.company.sub_days_left', 3));

        $this->actingAs($cashier)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('auth.user.company.sub_expiring', false));
    }

    public function test_no_warning_far_from_the_end_or_without_an_end_date(): void
    {
        $far  = $this->makeCompany(['subscription_ends_at' => now()->addDays(30)->toDateString()]);
        $open = $this->makeCompany();

        $this->actingAs($this->makeUser(UserRole::Owner, $far))->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('auth.user.company.sub_expiring', false));
        $this->actingAs($this->makeUser(UserRole::Owner, $open))->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('auth.user.company.sub_expiring', false));
    }

    public function test_the_last_day_still_works(): void
    {
        $company = $this->makeCompany(['subscription_ends_at' => now()->toDateString()]);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/dashboard')->assertOk();
    }

    public function test_after_the_end_date_nobody_can_sign_in(): void
    {
        $company = $this->makeCompany(['subscription_ends_at' => now()->subDay()->toDateString()]);
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->post('/login', ['email' => $owner->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_someone_already_signed_in_is_locked_out_on_their_next_page(): void
    {
        $company = $this->makeCompany(['subscription_ends_at' => now()->subDay()->toDateString()]);

        $this->actingAs($this->makeUser(UserRole::Doctor, $company))->get('/dashboard')->assertRedirect('/login');
    }

    public function test_renewing_lets_them_back_in(): void
    {
        $company = $this->makeCompany(['subscription_ends_at' => now()->subDays(5)->toDateString()]);
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $super   = $this->makeUser(UserRole::SuperAdmin);

        $this->actingAs($super)->patch("/platform/subscriptions/{$company->id}", [
            'max_users' => 5, 'price_per_user' => 100, 'subscription_ends_at' => now()->addMonth()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->actingAs($owner)->get('/dashboard')->assertOk();
    }

    public function test_the_reminder_email_goes_to_admins_in_the_last_week_once(): void
    {
        Notification::fake();

        $soon  = $this->makeCompany(['subscription_ends_at' => now()->addDays(3)->toDateString()]);
        $later = $this->makeCompany(['subscription_ends_at' => now()->addDays(40)->toDateString()]);
        $admin = $this->makeUser(UserRole::Owner, $soon);
        $other = $this->makeUser(UserRole::Owner, $later);

        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();

        Notification::assertSentTo($admin, TrialEndingNotification::class);
        Notification::assertNotSentTo($other, TrialEndingNotification::class);

        Notification::fake();
        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();
        Notification::assertNothingSent();   // not again the next morning
    }
}

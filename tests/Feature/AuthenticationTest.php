<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_sent_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_login_page_renders(): void
    {
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/Login'));
    }

    public function test_there_is_no_public_registration(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [])->assertStatus(404);
    }

    public function test_user_can_sign_in_and_reach_dashboard(): void
    {
        $user = $this->makeUser(UserRole::Owner);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Dashboard'));
    }

    public function test_wrong_password_is_refused(): void
    {
        $user = $this->makeUser(UserRole::Owner);

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'nope'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_deactivated_user_cannot_sign_in(): void
    {
        $user = $this->makeUser(UserRole::Cashier, null, ['is_active' => false]);

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_suspended_clinic_cannot_sign_in(): void
    {
        $company = $this->makeCompany(['is_active' => false]);
        $user = $this->makeUser(UserRole::Owner, $company);

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_clinic_suspended_mid_session_is_signed_out(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser(UserRole::Doctor, $company);

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $company->update(['is_active' => false]);

        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_user_can_sign_out(): void
    {
        $user = $this->makeUser(UserRole::Nurse);

        $this->actingAs($user)->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_one_sign_in_is_counted_once_and_a_refused_one_is_not(): void
    {
        $user = $this->makeUser(UserRole::Nurse);

        $this->post('/login', ['email' => $user->email, 'password' => 'not-the-password']);
        $this->assertSame(0, (int) $user->fresh()->login_count);

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, (int) $user->fresh()->login_count);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('user_login_activities')->where('user_id', $user->id)->where('type', 'login')->count());
    }
}

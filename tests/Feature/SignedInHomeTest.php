<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\SignsInAsRole;
use Tests\TestCase;

/** After signing in, every one of the 12 roles reaches the dashboard. Run:  php artisan test --filter=SignedInHomeTest */
class SignedInHomeTest extends TestCase
{
    use RefreshDatabase;
    use SignsInAsRole;

    public function test_every_role_can_open_the_dashboard(): void
    {
        foreach (UserRole::cases() as $role) {
            $this->signInAs($role);

            $this->get('/dashboard')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('Dashboard'));
        }
    }

    public function test_signing_in_lands_on_the_dashboard_for_the_platform_owner_and_a_clinic_user(): void
    {
        foreach ([UserRole::SuperAdmin, UserRole::Owner] as $role) {
            $user = $this->makeUser($role, null, ['password' => bcrypt('Only-For-Tests-1')]);

            $this->post('/login', ['email' => $user->email, 'password' => 'Only-For-Tests-1'])
                ->assertRedirect('/dashboard');

            $this->get('/dashboard')->assertOk();
            auth()->logout();
        }
    }
}

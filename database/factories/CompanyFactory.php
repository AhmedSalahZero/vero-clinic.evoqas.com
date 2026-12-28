<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    protected $model = Company::class;

    public function definition(): array
    {
        return [
            'name'      => fake()->company(),
            'name_ar'   => null,
            'currency'  => 'SAR',
            'is_active' => true,
            'clinic_type' => 'general',
            'features'  => array_fill_keys(array_keys(config('clinic.features')), true),
        ];
    }

    /** A single-room clinic: no pharmacy stock, lab, imaging or branches. */
    public function small(): static
    {
        return $this->state(fn () => ['features' => array_merge(
            array_fill_keys(array_keys(config('clinic.features')), false),
            ['insurance' => true, 'packages' => true]
        )]);
    }

    /** Bought `$users` users at `$price` each per month (the monthly total follows). */
    public function withUsers(int $users, float $price = 0): static
    {
        return $this->state(fn () => ['max_users' => $users, 'price_per_user' => $price]);
    }

    /** Subscription ends in `$days` days (0 = today, the last day it still works). */
    public function endingIn(int $days): static
    {
        return $this->state(fn () => ['subscription_ends_at' => now()->addDays($days)->toDateString()]);
    }

    /** Subscription ended `$days` days ago: nobody in it can sign in. */
    public function ended(int $days = 1): static
    {
        return $this->state(fn () => ['subscription_ends_at' => now()->subDays($days)->toDateString()]);
    }

    /**
     * A company a super admin has switched off, or whose subscription
     * has lapsed — nobody in it may sign in. See
     * User::accessDenialReason().
     */
    public function suspended(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}

<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Insurer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Insurer> */
class InsurerFactory extends Factory
{
    protected $model = Insurer::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => fake()->unique()->company(),
            'type' => 'insurance',
            'credit_terms_days' => 30,
            'is_active' => true,
        ];
    }

    public function corporate(): static
    {
        return $this->state(fn () => ['type' => 'corporate']);
    }
}

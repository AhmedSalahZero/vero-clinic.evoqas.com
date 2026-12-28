<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Service> */
class ServiceFactory extends Factory
{
    protected $model = Service::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'seq'        => fake()->unique()->numberBetween(1, 900000),
            'code'       => fn (array $a) => 'S'.str_pad((string) $a['seq'], 2, '0', STR_PAD_LEFT),
            'category'   => 'cons',
            'name'       => fake()->words(2, true),
            'price'      => 450,
            'cost'       => null,
            'duration_minutes' => 20,
        ];
    }
}

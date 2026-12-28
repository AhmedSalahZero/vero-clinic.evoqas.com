<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Patient> */
class PatientFactory extends Factory
{
    protected $model = Patient::class;

    public function definition(): array
    {
        $phone = '010'.fake()->unique()->numerify('########');

        return [
            'company_id'   => Company::factory(),
            'seq'          => fake()->unique()->numberBetween(1, 900000),
            'code'         => fn (array $a) => 'P-'.(10000 + $a['seq']),
            'name'         => fake()->name(),
            'gender'       => fake()->randomElement(['M', 'F']),
            'date_of_birth'=> fake()->dateTimeBetween('-70 years', '-2 years')->format('Y-m-d'),
            'phone'        => $phone,
            'phone_normal' => Patient::normalizePhone($phone),
            'payer_type'   => 'cash',
        ];
    }

    public function insured(string $insurer = 'MedNet'): static
    {
        return $this->state(fn () => ['payer_type' => 'insurance', 'insurer_name' => $insurer]);
    }
}

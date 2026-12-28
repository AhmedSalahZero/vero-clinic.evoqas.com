<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/** @extends Factory<Appointment> */
class AppointmentFactory extends Factory
{
    protected $model = Appointment::class;

    public function definition(): array
    {
        $start = Carbon::parse('2026-11-02 10:00');

        return [
            'company_id' => Company::factory(),
            'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(20), 'duration_minutes' => 20,
            'status' => 'booked', 'reminder' => true,
        ];
    }

    /** Starting at "2026-11-02 10:00" for `$minutes` minutes. */
    public function at(string $start, int $minutes = 20): static
    {
        return $this->state(fn () => [
            'starts_at' => Carbon::parse($start), 'ends_at' => Carbon::parse($start)->addMinutes($minutes), 'duration_minutes' => $minutes,
        ]);
    }

    public function status(string $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }
}

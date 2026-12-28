<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([SuperAdminSeeder::class]);

        // The demo clinic is for development only — never seeded on a live server.
        if (app()->environment('local', 'testing')) {
            $this->call([DemoClinicSeeder::class]);
        }
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 4, step 2: services and doctor schedules.
 *
 *   services         the starter list of what can be booked and charged (name, category, price, duration)
 *   doctor_profiles  one per doctor: specialty, calendar colour, slot length and the weekly working hours
 *   doctor_leaves    days a doctor is away (booking is refused on them)
 *
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 * Existing doctors get a default schedule (Saturday–Thursday, 09:00–17:00, 20-minute slots).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedInteger('seq');                       // 1, 2, 3 … inside the organization
            $table->string('code', 20);                           // S01, S02 …
            $table->string('category', 12);                       // cons | proc | dent | derm | lab | rad | vac
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->decimal('price', 12, 2)->default(0);          // the self-pay price (insurance prices come with Phase 5)
            $table->decimal('cost', 12, 2)->nullable();           // direct cost, for the margin
            $table->unsignedSmallInteger('duration_minutes')->default(20);
            $table->boolean('taxable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'seq']);
            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'category']);
        });

        Schema::create('doctor_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('specialty')->nullable();
            $table->string('specialty_ar')->nullable();
            $table->string('color', 4)->default('c1');            // c1 … c8: the palette on the calendar
            $table->unsignedSmallInteger('slot_minutes')->default(20);
            $table->json('schedule');                             // 7 days: day, on, from, to, break_from, break_to
            $table->timestamps();

            $table->unique('user_id');
            $table->index('company_id');
        });

        Schema::create('doctor_leaves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'starts_on', 'ends_on']);
            $table->index('company_id');
        });

        // Doctors that already exist start with the default week.
        $default = json_encode(array_map(fn ($d) => [
            'day' => $d, 'on' => $d !== 5, 'from' => '09:00', 'to' => '17:00', 'break_from' => null, 'break_to' => null,
        ], range(0, 6)));

        $palette = 0;
        foreach (DB::table('users')->where('role', 'doctor')->whereNotNull('company_id')->orderBy('id')->get(['id', 'company_id']) as $doctor) {
            DB::table('doctor_profiles')->insert([
                'company_id' => $doctor->company_id, 'user_id' => $doctor->id, 'color' => 'c'.(($palette++ % 8) + 1),
                'slot_minutes' => 20, 'schedule' => $default, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_leaves');
        Schema::dropIfExists('doctor_profiles');
        Schema::dropIfExists('services');
    }
};

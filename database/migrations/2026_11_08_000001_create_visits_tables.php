<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 4, step 5: the visit (consultation).
 *
 *   visits               one per arrival that reaches the doctor: notes, follow-up, sick leave
 *   visit_vitals         the measurements taken by the nurse (blood pressure, pulse, temperature …)
 *   diagnoses            the organization's OWN list, built by its doctors as they type (nothing is pre-loaded)
 *   visit_diagnoses      what a doctor diagnosed in a visit (the words as written, kept as written)
 *   visit_prescriptions  the drugs prescribed (free text, written by the doctor)
 *   visit_services       services performed (the lines that become the invoice in Phase 5)
 *   visit_orders         laboratory / imaging orders (turned into real requests in Phase 7)
 *
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('queue_entry_id')->nullable()->unique()->constrained('queue_entries')->nullOnDelete();
            $table->foreignId('appointment_id')->nullable()->constrained('appointments')->nullOnDelete();

            $table->date('visit_date');
            $table->string('status', 10)->default('open');            // open | finished
            $table->text('chief_complaint')->nullable();
            $table->text('examination')->nullable();
            $table->text('plan')->nullable();
            $table->unsignedSmallInteger('follow_up_days')->nullable();
            $table->unsignedSmallInteger('sick_leave_days')->default(0);

            $table->timestamp('finished_at')->nullable();
            $table->foreignId('finished_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['patient_id', 'visit_date']);
            $table->index(['company_id', 'visit_date']);
        });

        Schema::create('visit_vitals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('visit_id')->unique()->constrained('visits')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->unsignedSmallInteger('bp_systolic')->nullable();
            $table->unsignedSmallInteger('bp_diastolic')->nullable();
            $table->unsignedSmallInteger('pulse')->nullable();
            $table->decimal('temperature', 4, 1)->nullable();
            $table->unsignedSmallInteger('spo2')->nullable();
            $table->decimal('weight', 5, 1)->nullable();
            $table->unsignedSmallInteger('height')->nullable();      // cm
            $table->foreignId('taken_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('taken_at');
            $table->timestamps();

            $table->index(['patient_id', 'taken_at']);
        });

        Schema::create('diagnoses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name');
            $table->string('key');                                    // the name in lower case with single spaces: "Hypertension" and " hypertension " are one
            $table->string('code', 20)->nullable();                   // optional (ICD-10 …); insurance claims may ask for it
            $table->unsignedInteger('uses')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'key']);
        });

        Schema::create('visit_diagnoses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('visit_id')->constrained('visits')->cascadeOnDelete();
            $table->foreignId('diagnosis_id')->nullable()->constrained('diagnoses')->nullOnDelete();
            $table->string('name');
            $table->string('code', 20)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index('visit_id');
        });

        Schema::create('visit_prescriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('visit_id')->constrained('visits')->cascadeOnDelete();
            $table->string('drug');
            $table->string('dose')->nullable();
            $table->string('frequency')->nullable();
            $table->string('duration')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index('visit_id');
            $table->index(['company_id', 'drug']);
        });

        Schema::create('visit_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('visit_id')->constrained('visits')->cascadeOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('name');                                   // the service as it was named and priced on that day
            $table->string('name_ar')->nullable();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index('visit_id');
        });

        Schema::create('visit_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('visit_id')->constrained('visits')->cascadeOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('kind', 3);                                // lab | rad
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->timestamps();

            $table->unique(['visit_id', 'service_id']);
        });
    }

    public function down(): void
    {
        foreach (['visit_orders', 'visit_services', 'visit_prescriptions', 'visit_diagnoses', 'diagnoses', 'visit_vitals', 'visits'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

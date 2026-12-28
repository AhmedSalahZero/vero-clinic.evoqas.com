<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 4, step 3: appointments.
 *
 *   appointments      a patient booked with a doctor for a stretch of time
 *   waiting_entries   people who want an earlier or different slot ("the waiting list")
 *
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 *
 * Statuses of an appointment: booked → arrived (checked in, Step 4) → inconsult → done; or cancelled / noshow.
 * Booked, arrived, inconsult and done occupy the doctor's time; cancelled and noshow free it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();

            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('status', 12)->default('booked');          // booked | arrived | inconsult | done | noshow | cancelled
            $table->text('notes')->nullable();
            $table->boolean('reminder')->default(true);               // the choice is saved; sending arrives with the messaging provider

            $table->string('cancel_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('noshow_called_at')->nullable();        // the no-show follow-up call was made
            $table->foreignId('noshow_called_by')->nullable()->constrained('users')->nullOnDelete();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'doctor_id', 'starts_at']);
            $table->index(['company_id', 'starts_at']);
            $table->index(['patient_id', 'starts_at']);
        });

        Schema::create('waiting_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained('users')->nullOnDelete();   // null = any doctor
            $table->string('note')->nullable();
            $table->string('status', 8)->default('open');             // open | booked | removed
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waiting_entries');
        Schema::dropIfExists('appointments');
    }
};

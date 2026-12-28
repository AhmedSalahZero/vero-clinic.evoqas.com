<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 4, step 4: today's queue, and owners who also see patients.
 *
 *   queue_entries         one line per arrival on a day: from waiting, through vitals and the consultation, to billing and done
 *   users.sees_patients   an Organization Admin or Branch Manager who also treats patients: they get a doctor's
 *                         schedule and appear as a column on the calendar and in the queue, like a doctor
 *
 * queue_entries carries company_id with cascadeOnDelete, so deleting an organization removes it too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('sees_patients')->default(false)->after('permissions');
        });

        Schema::create('queue_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->foreignId('appointment_id')->nullable()->constrained('appointments')->nullOnDelete();   // null = a walk-in

            $table->date('queue_date');
            $table->string('status', 10)->default('waiting');       // waiting | vitals | inconsult | billing | done | left
            $table->dateTime('arrived_at');
            $table->dateTime('vitals_at')->nullable();
            $table->dateTime('consult_at')->nullable();
            $table->dateTime('billing_at')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->dateTime('left_at')->nullable();                 // went home without being seen / removed by mistake

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'queue_date', 'status']);
            $table->index(['patient_id', 'queue_date']);
            $table->index(['doctor_id', 'queue_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_entries');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('sees_patients'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 8, step 2: employees, attendance and leave.
 *
 *   employees           the staff file: job, department, branch, joining date, basic salary (private), annual leave days
 *   employee_documents  contracts, licences, IDs … with an optional expiry date (warned about before it passes)
 *   attendance_marks    the EXCEPTIONS only: a day marked absent, late minutes, overtime hours. Everyone is present unless marked.
 *   leave_requests      annual / casual / sick / unpaid leave: asked, then approved or declined
 *   doctor_leaves       one new column: the leave request that made it (so an approved leave also closes the doctor's calendar)
 *
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedInteger('seq');
            $table->string('code', 20);                                  // EMP-0001
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();   // the sign-in account, when the person has one
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('job_title');
            $table->string('job_title_ar')->nullable();
            $table->string('department', 12)->default('other');         // medical | front | pharmacy | lab | admin | other
            $table->string('phone', 40)->nullable();
            $table->string('national_id', 30)->nullable();
            $table->date('join_date');
            $table->date('end_date')->nullable();
            $table->string('end_reason')->nullable();
            $table->string('status', 8)->default('active');              // active | left
            $table->decimal('basic_salary', 12, 2)->default(0);          // seen only by the owner and the HR officer
            $table->unsignedSmallInteger('annual_leave_days')->nullable();   // null = the clinic's usual number
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'seq']);
            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('employee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('type', 12)->default('other');                // contract | license | id | certificate | other
            $table->string('name');
            $table->string('path');
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->date('expires_on')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'expires_on']);
        });

        Schema::create('attendance_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('work_date');
            $table->string('status', 8)->default('present');             // present | absent
            $table->unsignedSmallInteger('late_minutes')->default(0);
            $table->decimal('overtime_hours', 4, 1)->default(0);
            $table->string('note')->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'work_date']);
            $table->index(['company_id', 'work_date']);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('type', 8);                                   // annual | casual | sick | unpaid
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedSmallInteger('days');                        // working days: weekly days off and official holidays are not counted
            $table->string('reason')->nullable();
            $table->string('status', 10)->default('pending');            // pending | approved | declined | cancelled
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['employee_id', 'starts_on']);
        });

        Schema::table('doctor_leaves', function (Blueprint $table) {
            $table->unsignedBigInteger('leave_request_id')->nullable()->index()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('doctor_leaves', function (Blueprint $table) {
            $table->dropColumn('leave_request_id');
        });

        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('attendance_marks');
        Schema::dropIfExists('employee_documents');
        Schema::dropIfExists('employees');
    }
};

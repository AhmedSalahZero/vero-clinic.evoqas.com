<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 4, step 1: patients.
 *
 *   patients           one record per person, shared by all branches of the organization
 *   patient_documents  files attached to a patient (reports, scans, consent forms, insurance card)
 *
 * Every table carries company_id with cascadeOnDelete so deleting an organization removes
 * its patients too (the files on disk are removed by the delete action).
 *
 * Also: the new "Clinical record" permission is added to people who already have a stored
 * list of screens and are clinical staff (branch manager, doctor, nurse), so nobody loses access.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();   // where registered
            $table->unsignedInteger('seq');                       // 1, 2, 3 … inside the organization
            $table->string('code', 20);                           // P-10001 (shown to people)

            $table->string('name')->nullable();
            $table->string('name_ar')->nullable();
            $table->string('gender', 1);                          // M | F
            $table->date('date_of_birth')->nullable();
            $table->string('phone', 40);
            $table->string('phone_normal', 20)->nullable();       // last 10 digits, for duplicate detection
            $table->string('email')->nullable();
            $table->string('national_id', 40)->nullable();
            $table->string('source', 20)->nullable();             // walkin | referral | facebook | google | insurance_list
            $table->string('address')->nullable();

            $table->string('payer_type', 12)->default('cash');    // cash | insurance | corporate
            $table->string('insurer_name')->nullable();           // linked to the real insurers list in Phase 5
            $table->string('member_number', 60)->nullable();
            $table->date('card_expiry')->nullable();

            // Clinical basics (only clinical staff read or change these)
            $table->string('blood_group', 3)->nullable();
            $table->text('allergies')->nullable();
            $table->text('chronic_conditions')->nullable();
            $table->text('surgeries')->nullable();
            $table->text('family_history')->nullable();

            $table->string('emergency_contact')->nullable();
            $table->string('emergency_details')->nullable();      // relation and phone

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'seq']);
            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'phone_normal']);
            $table->index(['company_id', 'national_id']);
            $table->index(['company_id', 'branch_id']);
        });

        Schema::create('patient_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('name');                               // the file name as uploaded
            $table->string('path');                               // inside the private disk
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'patient_id']);
        });

        // People who already had a stored list keep their clinical access.
        $clinical = ['branch_manager', 'doctor', 'nurse'];
        foreach (DB::table('users')->whereNotNull('permissions')->whereIn('role', $clinical)->get(['id', 'permissions']) as $u) {
            $list = json_decode((string) $u->permissions, true);
            if (is_array($list) && ! in_array('clinical', $list, true)) {
                $list[] = 'clinical';
                DB::table('users')->where('id', $u->id)->update(['permissions' => json_encode($list)]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_documents');
        Schema::dropIfExists('patients');
    }
};

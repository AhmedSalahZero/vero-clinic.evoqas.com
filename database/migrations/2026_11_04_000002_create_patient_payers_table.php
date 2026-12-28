<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 4, step 1b: who pays, with history.
 *
 * A patient's payer is not a permanent label: self-pay today, insurance next year. Each period is a
 * line here with its dates; the line without an end date is the current one. Nothing is overwritten,
 * so later billing can always tell who was paying on the day of a visit.
 *
 * (patients.payer_type, insurer_name … stay as a copy of the CURRENT period, for fast lists and filters.)
 *
 * Existing patients get one line from their registration date. People with a stored list of screens
 * who are branch managers or receptionists receive the new "Change patient payer" permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_payers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('payer_type', 12);                      // cash | insurance | corporate
            $table->string('insurer_name')->nullable();
            $table->string('member_number', 60)->nullable();
            $table->date('card_expiry')->nullable();
            $table->date('starts_on');                             // first day this arrangement applies
            $table->date('ends_on')->nullable();                   // last day; null = current
            $table->string('note')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['patient_id', 'starts_on']);
            $table->index(['company_id', 'patient_id']);
        });

        foreach (DB::table('patients')->get(['id', 'company_id', 'payer_type', 'insurer_name', 'member_number', 'card_expiry', 'created_by', 'created_at']) as $p) {
            DB::table('patient_payers')->insert([
                'company_id' => $p->company_id, 'patient_id' => $p->id, 'payer_type' => $p->payer_type ?: 'cash',
                'insurer_name' => $p->insurer_name, 'member_number' => $p->member_number, 'card_expiry' => $p->card_expiry,
                'starts_on' => substr((string) ($p->created_at ?? now()), 0, 10), 'changed_by' => $p->created_by,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach (DB::table('users')->whereNotNull('permissions')->whereIn('role', ['branch_manager', 'receptionist'])->get(['id', 'permissions']) as $u) {
            $list = json_decode((string) $u->permissions, true);
            if (is_array($list) && ! in_array('payer', $list, true)) {
                $list[] = 'payer';
                DB::table('users')->where('id', $u->id)->update(['permissions' => json_encode($list)]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_payers');
    }
};

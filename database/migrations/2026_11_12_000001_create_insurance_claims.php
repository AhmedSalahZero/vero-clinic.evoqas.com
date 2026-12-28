<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 5, step 4: insurance claims.
 *
 *   claims, claim_invoices   a batch of invoices sent to one insurer, and what happened to each invoice in it
 *   claim_payments (+lines)  what the insurer paid, with the withholding tax it deducted (numbered IP-…)
 *   claim_writeoffs          what was given up on, with the reason
 *   invoices                 how much of the insurer's share was credited, paid and written off
 *   credit_notes             the split of a credit note between the patient and the insurer
 *
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->foreignId('insurer_id')->constrained('insurers')->cascadeOnDelete();
            $table->string('status', 10)->default('draft');      // draft | submitted | pending | approved | rejected | settled | cancelled
            $table->string('reference')->nullable();             // the insurer's own claim or batch number
            $table->text('notes')->nullable();
            $table->date('submitted_on')->nullable();
            $table->date('responded_on')->nullable();
            $table->decimal('claimed_amount', 14, 2)->default(0);
            $table->decimal('approved_amount', 14, 2)->default(0);
            $table->decimal('paid_amount', 14, 2)->default(0);        // what the payments cleared
            $table->decimal('withheld_amount', 14, 2)->default(0);    // the withholding tax deducted
            $table->decimal('written_off_amount', 14, 2)->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['company_id', 'status']);
            $table->index(['insurer_id', 'status']);
        });

        Schema::create('claim_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('claim_id')->constrained('claims')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->decimal('claimed', 14, 2);                         // the insurer's share still owing when it was put in the claim
            $table->decimal('approved', 14, 2)->nullable();            // null until the insurer answers
            $table->decimal('paid', 14, 2)->default(0);
            $table->decimal('withheld', 14, 2)->default(0);
            $table->decimal('written_off', 14, 2)->default(0);
            $table->string('state', 8)->default('open');                // open | returned (taken out after a rejection, to be fixed)
            $table->string('reason')->nullable();                       // why it was not (fully) approved
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['claim_id', 'invoice_id']);
            $table->index(['invoice_id', 'state']);
        });

        Schema::create('claim_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('claim_id')->constrained('claims')->cascadeOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->string('method', 8);                                 // transfer | cheque
            $table->string('reference')->nullable();
            $table->date('received_on');
            $table->decimal('gross', 14, 2);                             // the insurer's receivable it clears
            $table->decimal('withheld', 14, 2)->default(0);              // the withholding tax deducted
            $table->decimal('net', 14, 2);                               // what reached the bank
            $table->string('status', 6)->default('posted');              // posted | voided
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['claim_id', 'status']);
        });

        Schema::create('claim_payment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('claim_payment_id')->constrained('claim_payments')->cascadeOnDelete();
            $table->foreignId('claim_invoice_id')->constrained('claim_invoices')->cascadeOnDelete();
            $table->decimal('cleared', 14, 2);
            $table->decimal('withheld', 14, 2)->default(0);
            $table->timestamps();

            $table->index('claim_payment_id');
        });

        Schema::create('claim_writeoffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('claim_id')->constrained('claims')->cascadeOnDelete();
            $table->foreignId('claim_invoice_id')->constrained('claim_invoices')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('reason');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('claim_id');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('insurer_credited_amount', 14, 2)->default(0)->after('credited_amount');
            $table->decimal('insurer_paid_amount', 14, 2)->default(0)->after('insurer_credited_amount');
            $table->decimal('insurer_written_off_amount', 14, 2)->default(0)->after('insurer_paid_amount');
        });

        Schema::table('credit_notes', function (Blueprint $table) {
            $table->decimal('patient_total', 14, 2)->default(0)->after('total');
            $table->decimal('insurer_total', 14, 2)->default(0)->after('patient_total');
        });

        DB::table('credit_notes')->update(['patient_total' => DB::raw('total')]);   // until now a credit note was always the patient's alone
    }

    public function down(): void
    {
        Schema::table('credit_notes', fn (Blueprint $t) => $t->dropColumn(['patient_total', 'insurer_total']));
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['insurer_credited_amount', 'insurer_paid_amount', 'insurer_written_off_amount']));
        foreach (['claim_writeoffs', 'claim_payment_lines', 'claim_payments', 'claim_invoices', 'claims'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

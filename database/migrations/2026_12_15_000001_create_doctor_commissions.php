<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 8, step 1: doctors' commissions.
 *
 *   doctor_contracts       how a doctor is paid, from a start date (a new row when the terms change; the old one is kept)
 *   doctor_contract_fees   a fixed fee for one service (instead of the percentage) — part of a contract
 *   commission_statements  one run of "what each doctor earned since the last run": the amount, the entry in the books, never edited
 *   commission_lines       the invoices behind a statement: the base and the amount of THIS run for that invoice
 *   doctor_payments        money paid to a doctor against what the clinic owes him
 *
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('starts_on');
            $table->decimal('percent', 5, 2)->nullable();                // % of the collected fees of the chosen categories
            $table->json('categories');                                  // which service categories the percentage applies to
            $table->decimal('fixed_monthly', 12, 2)->nullable();         // a fixed monthly amount: paid with the salary (Payroll)
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'starts_on']);
            $table->index('company_id');
        });

        Schema::create('doctor_contract_fees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained('doctor_contracts')->cascadeOnDelete();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->decimal('fee', 12, 2);
            $table->timestamps();

            $table->unique(['contract_id', 'service_id']);
        });

        Schema::create('commission_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();       // the doctor
            $table->date('period_start')->nullable();                    // the day after the previous run (null: the first run)
            $table->date('period_end');                                  // the day this run was made
            $table->decimal('base_total', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);                 // what the clinic owes the doctor because of this run (a refund can make it negative)
            $table->string('status', 10)->default('accrued');            // accrued | cancelled
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('commission_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('statement_id')->constrained('commission_statements')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->date('invoice_date');
            $table->decimal('base', 14, 2)->default(0);                  // the collected part of the fees that count, as it stands after this run
            $table->decimal('cumulative', 14, 2)->default(0);            // everything earned on this invoice so far, as it stands after this run
            $table->decimal('commission', 14, 2)->default(0);            // what THIS run adds (negative after a refund or credit note)
            $table->timestamps();

            $table->index('statement_id');
            $table->index('invoice_id');
        });

        Schema::create('doctor_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();       // the doctor
            $table->decimal('amount', 14, 2);
            $table->string('paid_from', 4);                              // cash | bank
            $table->date('paid_on');
            $table->string('reference')->nullable();
            $table->string('status', 6)->default('posted');              // posted | voided
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_payments');
        Schema::dropIfExists('commission_lines');
        Schema::dropIfExists('commission_statements');
        Schema::dropIfExists('doctor_contract_fees');
        Schema::dropIfExists('doctor_contracts');
    }
};

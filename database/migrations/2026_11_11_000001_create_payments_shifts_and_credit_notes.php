<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 5, step 3: money in and out at the counter.
 *
 *   cashier_shifts   a cashier's shift: opening float, what should be in the drawer, what was counted, the difference
 *   payments         every movement of a patient's money: a payment, an advance, credit applied, a refund (numbered RC-…)
 *   credit_notes     an invoice reduced (some lines, some quantity), numbered CN-…
 *   alerts           what the manager must look at (a cash difference at the end of a shift)
 *   invoices         paid_amount and credited_amount: how much of the patient's share is settled
 *
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->foreignId('cashier_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 6)->default('open');                 // open | closed
            $table->decimal('opening_float', 14, 2)->default(0);
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('expected_cash', 14, 2)->nullable();
            $table->decimal('counted_cash', 14, 2)->nullable();
            $table->decimal('variance', 14, 2)->nullable();               // counted − expected: minus is a shortage
            $table->json('counts')->nullable();                            // how many notes / coins of each kind
            $table->string('notes')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();   // the over/short entry
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['company_id', 'cashier_id', 'status']);
        });

        Schema::create('credit_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->date('credit_date');
            $table->decimal('subtotal', 14, 2)->default(0);               // the credited services, before discount and without VAT
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('vat_amount', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);                  // what the patient no longer owes
            $table->string('reason');
            $table->string('settlement', 6)->default('none');             // none | cash | bank | credit — what happened to money already paid
            $table->decimal('refund_amount', 14, 2)->default(0);
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index('invoice_id');
        });

        Schema::create('credit_note_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('credit_note_id')->constrained('credit_notes')->cascadeOnDelete();
            $table->foreignId('invoice_line_id')->constrained('invoice_lines')->cascadeOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->decimal('amount', 14, 2);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('vat', 14, 2)->default(0);
            $table->timestamps();

            $table->index('credit_note_id');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->string('type', 14);                                    // payment | advance | credit_applied | refund
            $table->string('status', 6)->default('posted');                // posted | voided
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->foreignId('credit_note_id')->nullable()->constrained('credit_notes')->nullOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('cashier_shifts')->nullOnDelete();
            $table->string('method', 8)->nullable();                       // cash | card | wallet | transfer | credit
            $table->string('currency', 3);
            $table->decimal('exchange_rate', 16, 6)->default(1);
            $table->decimal('amount_foreign', 14, 2)->nullable();          // what was handed over, in its own currency
            $table->decimal('amount', 14, 2);                              // the main-currency value that moved
            $table->decimal('cleared', 14, 2)->default(0);                 // how much of the patient's balance it settled (a refund: how much it gave back)
            $table->decimal('fx_difference', 14, 2)->default(0);           // gain (+) or loss (−) from the rate
            $table->string('source', 8)->nullable();                       // a refund of: invoice | credit
            $table->string('reference')->nullable();
            $table->timestamp('paid_at');
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['invoice_id', 'status']);
            $table->index(['patient_id', 'status']);
            $table->index(['shift_id', 'method', 'status']);
        });

        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('kind', 20);                                    // cash_variance …
            $table->string('severity', 8)->default('warning');             // warning | danger
            $table->json('data')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'acknowledged_at']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('paid_amount', 14, 2)->default(0)->after('wht_amount');       // of the patient's share
            $table->decimal('credited_amount', 14, 2)->default(0)->after('paid_amount');  // taken off by credit notes
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['paid_amount', 'credited_amount']));
        foreach (['alerts', 'payments', 'credit_note_lines', 'credit_notes', 'cashier_shifts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

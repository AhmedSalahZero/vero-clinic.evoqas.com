<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 5, step 2: the posting engine and the invoice.
 *
 *   journal_entries   now numbered (JV-YYYY-MM-NNNNN) and able to say why it was reversed
 *   accounting_periods a month that is closed cannot be edited or deleted from (the screen to close one comes with
 *                      the accounting phase; the rule is enforced from now on)
 *   invoices          draft → issued → cancelled; the patient share and the insurer share; discount; VAT; withholding tax;
 *                      the currency and the exchange rate
 *   invoice_lines     the services billed, with the name, price and coverage as they were when billed
 *
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->string('number', 30)->nullable()->after('company_id');
            $table->unsignedInteger('number_ym')->nullable()->after('number');
            $table->unsignedInteger('number_seq')->nullable()->after('number_ym');
            $table->string('reversal_reason')->nullable()->after('reverses_id');

            $table->unique(['company_id', 'number']);
        });

        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('status', 6)->default('closed');            // open | closed
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'year', 'month']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30)->nullable();                   // given when first issued, never again changed
            $table->unsignedInteger('series_ym')->nullable();           // 202611
            $table->unsignedInteger('seq')->nullable();                 // 1, 2, 3 … inside that month
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained('visits')->nullOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('insurer_id')->nullable()->constrained('insurers')->nullOnDelete();
            $table->foreignId('contract_id')->nullable()->constrained('insurer_contracts')->nullOnDelete();

            $table->string('status', 10)->default('draft');             // draft | issued | cancelled
            $table->date('invoice_date');

            $table->string('currency', 3);
            $table->decimal('exchange_rate', 16, 6)->default(1);        // main currency per 1 unit of the invoice currency
            $table->decimal('subtotal', 14, 2)->default(0);             // before discount, without VAT
            $table->string('discount_type', 7)->default('percent');    // percent | amount
            $table->decimal('discount_value', 14, 2)->default(0);       // what the user typed
            $table->decimal('discount_amount', 14, 2)->default(0);      // what it comes to
            $table->string('discount_reason')->nullable();
            $table->foreignId('discount_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('vat_rate', 5, 2)->default(0);
            $table->decimal('vat_amount', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);                // in the main currency
            $table->decimal('total_foreign', 14, 2)->nullable();        // in the invoice currency, when it is not the main one
            $table->decimal('copay_percent', 5, 2)->nullable();         // the contract's co-pay at the time (null: self-pay)
            $table->decimal('patient_share', 14, 2)->default(0);
            $table->decimal('insurer_share', 14, 2)->default(0);
            $table->decimal('wht_rate', 5, 2)->default(0);              // withholding tax the insurer will deduct, % of its share before VAT
            $table->decimal('wht_amount', 14, 2)->default(0);

            $table->text('notes')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();   // the entry posted now
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['company_id', 'status', 'invoice_date']);
            $table->index(['patient_id', 'invoice_date']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('category', 12)->default('cons');            // decides the revenue account
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);           // the price used (the contract's, for an insured patient)
            $table->decimal('standard_price', 12, 2)->default(0);       // the clinic's own price, for reference
            $table->boolean('taxable')->default(false);
            $table->boolean('covered')->default(true);                  // does the contract pay for it?
            $table->boolean('needs_approval')->default(false);
            $table->string('approval_number', 60)->nullable();
            $table->decimal('amount', 14, 2)->default(0);               // quantity × price, without VAT and before discount
            $table->decimal('discount', 14, 2)->default(0);             // this line's share of the discount
            $table->decimal('vat', 14, 2)->default(0);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index('invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('accounting_periods');
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'number']);
            $table->dropColumn(['number', 'number_ym', 'number_seq', 'reversal_reason']);
        });
    }
};

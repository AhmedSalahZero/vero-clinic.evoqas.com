<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 6, step 3 — money out: expense categories, expenses paid at once, suppliers, their bills and the payments made against them. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('name_ar', 100)->nullable();
            $table->string('account_code', 20);                         // the expense account it is booked to
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'name']);
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('name_ar', 150)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('tax_number', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'name']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->date('expense_date');
            $table->foreignId('category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->string('description', 255);
            $table->decimal('net', 14, 2);                              // before VAT
            $table->decimal('vat', 14, 2)->default(0);
            $table->decimal('total', 14, 2);                            // what left the drawer or the bank
            $table->string('paid_from', 4);                             // cash | bank
            $table->string('status', 6)->default('posted');             // posted | voided
            $table->string('receipt_path')->nullable();
            $table->string('receipt_name')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
        });

        Schema::create('supplier_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('supplier_ref', 60)->nullable();             // the number printed on the supplier's own bill
            $table->date('bill_date');
            $table->date('due_date')->nullable();
            $table->decimal('net', 14, 2);
            $table->decimal('vat_rate', 5, 2)->default(0);
            $table->decimal('vat', 14, 2)->default(0);
            $table->decimal('wht_rate', 5, 2)->default(0);
            $table->decimal('wht', 14, 2)->default(0);
            $table->decimal('payable', 14, 2);                          // net + VAT − withheld: what the supplier is owed
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->string('status', 9)->default('posted');             // posted | cancelled
            $table->text('notes')->nullable();
            $table->string('receipt_path')->nullable();
            $table->string('receipt_name')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['company_id', 'supplier_id']);
        });

        Schema::create('supplier_bill_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('supplier_bill_id')->constrained('supplier_bills')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->string('description', 255);
            $table->decimal('amount', 14, 2);                           // before VAT
            $table->timestamps();
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->foreignId('supplier_bill_id')->constrained('supplier_bills')->cascadeOnDelete();
            $table->date('paid_on');
            $table->decimal('amount', 14, 2);
            $table->string('paid_from', 4);                             // cash | bank
            $table->string('reference', 100)->nullable();
            $table->string('status', 6)->default('posted');             // posted | voided
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
        });
    }

    public function down(): void
    {
        foreach (['supplier_payments', 'supplier_bill_lines', 'supplier_bills', 'expenses', 'suppliers', 'expense_categories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 6, step 5 — VAT months marked as filed (which locks VAT for that month) and payments to the tax office. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('tax_filings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('kind', 5)->default('vat');
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->json('figures');                                   // the return as it was when filed
            $table->foreignId('filed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('filed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'kind', 'year', 'month']);
        });

        Schema::create('tax_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->string('kind', 5);                                 // vat | wht
            $table->date('paid_on');
            $table->decimal('amount', 14, 2);
            $table->string('paid_from', 5);                            // cash | bank
            $table->string('reference', 100)->nullable();
            $table->string('status', 10)->default('posted');           // posted | voided
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'kind', 'paid_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_payments');
        Schema::dropIfExists('tax_filings');
    }
};

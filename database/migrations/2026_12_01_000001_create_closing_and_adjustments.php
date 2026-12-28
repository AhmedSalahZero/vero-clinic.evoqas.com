<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6, step 6 — month-end and year-end.
 *   accounting_periods   remembers who reopened a month and why
 *   year_closings        the year-end entry that moves the year's profit to retained earnings (and its undoing)
 *   adjustment_entries   an entry typed by the accountant or the auditor, approved by a second person, with its documents
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('accounting_periods', function (Blueprint $table) {
            $table->timestamp('reopened_at')->nullable()->after('closed_by');
            $table->foreignId('reopened_by')->nullable()->after('reopened_at')->constrained('users')->nullOnDelete();
            $table->string('reopen_reason')->nullable()->after('reopened_by');
        });

        Schema::create('year_closings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('status', 8)->default('closed');             // closed | reopened
            $table->decimal('profit', 14, 2)->default(0);               // the year's profit (minus = loss) moved to retained earnings
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('reversal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->string('reopen_reason')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'year']);
        });

        Schema::create('adjustment_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->date('entry_date');
            $table->string('memo', 255);
            $table->string('status', 9)->default('pending');            // pending | approved | rejected
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('adjustment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('adjustment_entry_id')->constrained('adjustment_entries')->cascadeOnDelete();
            $table->string('account_code', 10);
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
        });

        Schema::create('adjustment_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('adjustment_entry_id')->constrained('adjustment_entries')->cascadeOnDelete();
            $table->string('path');
            $table->string('name');
            $table->unsignedInteger('size')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adjustment_attachments');
        Schema::dropIfExists('adjustment_lines');
        Schema::dropIfExists('adjustment_entries');
        Schema::dropIfExists('year_closings');
        Schema::table('accounting_periods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reopened_by');
            $table->dropColumn(['reopened_at', 'reopen_reason']);
        });
    }
};

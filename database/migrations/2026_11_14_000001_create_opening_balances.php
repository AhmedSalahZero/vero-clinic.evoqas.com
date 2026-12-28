<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 6, step 1: opening balances.
 *
 *   opening_balances   what the clinic already had on the day it started using Vero Clinic (cash in each branch, the bank, stock,
 *                      equipment …), as typed, with the date and the total the owners are worth. The entries it posted point back
 *                      to it (journal_entries.source_type / source_id) and are flagged is_opening_balance.
 *                      One posted opening at a time; "clear and redo" reverses its entries and marks it cleared.
 *
 * Carries company_id with cascadeOnDelete, so deleting an organization removes it too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->date('as_of');
            $table->string('status', 7)->default('posted');             // posted | cleared
            $table->json('data');                                        // what was typed, so the page can show it again
            $table->decimal('assets', 14, 2)->default(0);               // what the clinic owned (equipment net of what is already depreciated)
            $table->decimal('liabilities', 14, 2)->default(0);          // what it owed
            $table->decimal('equity', 14, 2)->default(0);               // assets − liabilities: what the clinic is worth to its owners
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cleared_at')->nullable();
            $table->foreignId('cleared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('clear_reason')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_balances');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 6, step 4 — each issued pack of financial statements is kept exactly as it was issued. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('statement_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->date('period_from');
            $table->date('period_to');
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->boolean('compare')->default(true);
            $table->boolean('is_draft')->default(true);           // a period that is not closed yet is stamped Draft
            $table->string('locale', 5)->default('en');
            $table->string('currency', 8);
            $table->string('prepared_by', 150);
            $table->json('data');                                  // the figures as they were on the day of issue
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statement_issues');
    }
};

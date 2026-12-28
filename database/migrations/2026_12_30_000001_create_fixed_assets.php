<?php

use App\Models\Company;
use App\Services\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 8, step 4: fixed assets and depreciation.
 *
 *   fixed_assets         the register: each piece of equipment or furniture, what it cost, how long it lasts, what has been written off
 *   depreciation_runs    one "run depreciation" action: the entries in the books, never edited
 *   depreciation_lines   what each asset was written off in a run (or when it was sold or scrapped)
 *
 * Also adds three accounts for every organization: depreciation expense (5400), gain on disposal of assets (4110), loss on disposal (5940).
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixed_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedInteger('seq');
            $table->string('code', 20);                                  // FA-0001
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('category', 10)->default('medical');          // medical (account 1300) | furniture (furniture & IT, account 1310)
            $table->string('serial_no', 60)->nullable();
            $table->text('notes')->nullable();
            $table->date('purchase_date');
            $table->decimal('cost', 14, 2);
            $table->decimal('salvage_value', 14, 2)->default(0);        // what it is expected to be worth at the end of its life
            $table->decimal('opening_accumulated', 14, 2)->default(0);  // already written off before it was put in the register
            $table->unsignedSmallInteger('life_months');                 // months still to depreciate over
            $table->string('start_month', 7);                            // 2026-11: the first month charged
            $table->string('source', 10)->default('purchase');           // purchase (posted now) | opening (already in the opening balances)
            $table->string('paid_from', 6)->nullable();                  // cash | bank | owner
            $table->foreignId('purchase_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->decimal('accumulated', 14, 2)->default(0);           // depreciation posted since the asset was registered
            $table->string('last_month', 7)->nullable();                 // the last month charged
            $table->string('status', 10)->default('active');             // active | disposed | cancelled
            $table->date('disposed_on')->nullable();
            $table->string('disposal_method', 8)->nullable();            // sold | scrapped
            $table->decimal('disposal_proceeds', 14, 2)->nullable();
            $table->foreignId('disposal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->string('disposal_note')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'seq']);
            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('depreciation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->string('month', 7);                                  // depreciation is charged up to and including this month
            $table->string('status', 10)->default('posted');             // posted | cancelled
            $table->decimal('total', 14, 2)->default(0);
            $table->json('entry_ids')->nullable();                       // one entry per branch
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['company_id', 'month', 'status']);
        });

        Schema::create('depreciation_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('depreciation_runs')->cascadeOnDelete();   // null: charged when the asset was sold or scrapped
            $table->foreignId('asset_id')->constrained('fixed_assets')->cascadeOnDelete();
            $table->string('from_month', 7);
            $table->string('to_month', 7);
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->index(['asset_id', 'to_month']);
        });

        // the three new accounts, for organizations that already exist
        Company::query()->each(fn (Company $company) => app(ChartOfAccounts::class)->seed($company));
    }

    public function down(): void
    {
        Schema::dropIfExists('depreciation_lines');
        Schema::dropIfExists('depreciation_runs');
        Schema::dropIfExists('fixed_assets');
    }
};

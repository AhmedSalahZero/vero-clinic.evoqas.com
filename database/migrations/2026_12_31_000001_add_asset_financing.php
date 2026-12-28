<?php

use App\Models\Company;
use App\Services\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 8, step 4 (continued): buying an asset on credit, in installments, or through a bank loan.
 *
 *   supplier_bill_installments  the payment plan of a bill: rows of an amount and a due date (credit purchases)
 *   supplier_bills              one new column: the asset the bill bought (such a bill cannot be cancelled on its own)
 *   loans                       a bank loan: who lent, how much, and the repayment schedule
 *   loan_installments           one repayment: principal and interest, due date, and when it was paid
 *   fixed_assets                new columns: how it was paid for (paid | credit | loan), the part paid now, the supplier, the bill, the loan
 *
 * Also adds the account "Loan interest" (5370) for every organization.
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedInteger('seq');
            $table->string('code', 20);                                  // LN-0001
            $table->string('lender');
            $table->decimal('principal', 14, 2);
            $table->date('start_date');
            $table->string('status', 10)->default('active');             // active | closed | cancelled
            $table->unsignedBigInteger('asset_id')->nullable()->index(); // the asset it paid for
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'seq']);
            $table->unique(['company_id', 'code']);
        });

        Schema::create('loan_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('loan_id')->constrained('loans')->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->date('due_date');
            $table->decimal('principal', 14, 2);
            $table->decimal('interest', 14, 2)->default(0);
            $table->string('status', 6)->default('due');                // due | paid
            $table->date('paid_on')->nullable();
            $table->string('paid_from', 4)->nullable();                  // cash | bank
            $table->foreignId('payment_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['loan_id', 'sequence']);
            $table->index(['company_id', 'due_date']);
        });

        Schema::create('supplier_bill_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('supplier_bill_id')->constrained('supplier_bills')->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->date('due_date');
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->index(['supplier_bill_id', 'sequence']);
        });

        Schema::table('supplier_bills', function (Blueprint $table) {
            $table->unsignedBigInteger('fixed_asset_id')->nullable()->index()->after('is_opening');
        });

        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->string('funding', 6)->default('paid')->after('paid_from');                       // paid | credit | loan
            $table->decimal('down_payment', 14, 2)->default(0)->after('funding');                     // the part paid now
            $table->foreignId('supplier_id')->nullable()->after('down_payment')->constrained('suppliers')->nullOnDelete();
            $table->foreignId('supplier_bill_id')->nullable()->after('supplier_id')->constrained('supplier_bills')->nullOnDelete();
            $table->foreignId('loan_id')->nullable()->after('supplier_bill_id')->constrained('loans')->nullOnDelete();
        });

        // an asset bought before this change was paid for in full at the time
        \Illuminate\Support\Facades\DB::table('fixed_assets')->where('source', 'purchase')->update(['down_payment' => \Illuminate\Support\Facades\DB::raw('cost')]);

        // the new account, for organizations that already exist
        Company::query()->each(fn (Company $company) => app(ChartOfAccounts::class)->seed($company));
    }

    public function down(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('loan_id');
            $table->dropConstrainedForeignId('supplier_bill_id');
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropColumn(['down_payment', 'funding']);
        });
        Schema::table('supplier_bills', function (Blueprint $table) {
            $table->dropColumn('fixed_asset_id');
        });
        Schema::dropIfExists('supplier_bill_installments');
        Schema::dropIfExists('loan_installments');
        Schema::dropIfExists('loans');
    }
};

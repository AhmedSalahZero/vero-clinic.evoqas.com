<?php

use App\Models\Company;
use App\Services\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 8, step 3: payroll.
 *
 *   employees            three new columns: insured (social insurance applies), the salary insurance is worked out on, the income tax a month
 *   employee_pay_items   a person's usual monthly allowances and fixed deductions (housing, transport, a loan instalment …)
 *   payroll_runs         one month's payroll: draft → posted (the entries in the books) → cancelled. The rates used are kept on the run
 *   payroll_lines        one person in one run: every figure of the payslip, kept as it was on the day
 *   payroll_payments     salaries paid out (cash or bank), one per branch
 *   payroll_payment_lines  which person's salary a payment settled
 *
 * Also adds three accounts for every organization: social insurance owed, income tax on salaries owed, and other deductions held.
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->boolean('insured')->default(false)->after('basic_salary');
            $table->decimal('insurance_salary', 12, 2)->nullable()->after('insured');     // null = the basic salary
            $table->decimal('monthly_income_tax', 12, 2)->default(0)->after('insurance_salary');
        });

        Schema::create('employee_pay_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('kind', 10);                                  // allowance | deduction
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->decimal('amount', 12, 2);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['employee_id', 'kind']);
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->string('month', 7);                                  // 2026-11
            $table->string('status', 10)->default('draft');              // draft | posted | cancelled
            $table->json('rules');                                       // the rates and rules used for this run
            $table->decimal('gross', 14, 2)->default(0);
            $table->decimal('employee_insurance', 14, 2)->default(0);
            $table->decimal('employer_insurance', 14, 2)->default(0);
            $table->decimal('income_tax', 14, 2)->default(0);
            $table->decimal('other_deductions', 14, 2)->default(0);      // fixed deductions and one-off deductions
            $table->decimal('net', 14, 2)->default(0);
            $table->decimal('employer_cost', 14, 2)->default(0);         // gross + the employer's insurance
            $table->json('entry_ids')->nullable();                       // the entries in the books, one per branch
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['company_id', 'month', 'status']);
        });

        Schema::create('payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('department', 12)->default('other');
            $table->string('employee_name');
            $table->string('employee_name_ar')->nullable();
            $table->string('employee_code', 20);
            $table->string('job_title')->nullable();
            $table->string('job_title_ar')->nullable();
            $table->boolean('excluded')->default(false);                 // left out of this month's pay
            $table->unsignedSmallInteger('employed_days')->default(0);
            $table->unsignedSmallInteger('month_days')->default(30);
            $table->decimal('basic', 14, 2)->default(0);                 // the basic salary EARNED this month (prorated for a part month)
            $table->decimal('allowances', 14, 2)->default(0);
            $table->decimal('overtime_pay', 14, 2)->default(0);
            $table->decimal('bonus', 14, 2)->default(0);
            $table->decimal('absence_deduction', 14, 2)->default(0);
            $table->decimal('late_deduction', 14, 2)->default(0);
            $table->decimal('gross', 14, 2)->default(0);
            $table->decimal('employee_insurance', 14, 2)->default(0);
            $table->decimal('employer_insurance', 14, 2)->default(0);
            $table->decimal('income_tax', 14, 2)->default(0);
            $table->boolean('tax_edited')->default(false);               // typed for this month, not the usual amount
            $table->decimal('fixed_deductions', 14, 2)->default(0);
            $table->decimal('other_deduction', 14, 2)->default(0);       // a deduction for this month only
            $table->decimal('net', 14, 2)->default(0);
            $table->decimal('absent_days', 5, 1)->default(0);
            $table->decimal('unpaid_days', 5, 1)->default(0);
            $table->unsignedSmallInteger('late_minutes')->default(0);
            $table->decimal('overtime_hours', 5, 1)->default(0);
            $table->string('note')->nullable();
            $table->json('items')->nullable();                           // the allowances and fixed deductions by name, for the payslip
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->timestamps();

            $table->unique(['run_id', 'employee_id']);
            $table->index(['company_id', 'employee_id']);
        });

        Schema::create('payroll_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->foreignId('run_id')->constrained('payroll_runs')->cascadeOnDelete();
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
            $table->index(['run_id', 'status']);
        });

        Schema::create('payroll_payment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('payment_id')->constrained('payroll_payments')->cascadeOnDelete();
            $table->foreignId('line_id')->constrained('payroll_lines')->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->index('payment_id');
        });

        // the three new accounts, for organizations that already exist
        Company::query()->each(fn (Company $company) => app(ChartOfAccounts::class)->seed($company));
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payment_lines');
        Schema::dropIfExists('payroll_payments');
        Schema::dropIfExists('payroll_lines');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('employee_pay_items');

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['insured', 'insurance_salary', 'monthly_income_tax']);
        });
    }
};

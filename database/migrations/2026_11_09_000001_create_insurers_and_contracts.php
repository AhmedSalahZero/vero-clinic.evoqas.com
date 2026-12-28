<?php

use App\Models\Company;
use App\Services\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 5, step 1: insurers and contracts.
 *
 *   insurers            an insurance company or a corporate client (credit terms and limit, contact, tax number)
 *   insurer_contracts   a contract with dates and a co-payment %; the one valid on the day of a visit applies
 *   contract_services   the contract's price list: price, covered or not, needs approval
 *
 * Patients (and their payer periods) now point to a real insurer. The name written earlier is kept as the
 * name on that day. Insurers are created from the names already typed, WITHOUT contracts: nobody should find
 * financial terms invented for them, so an insurer with no contract cannot be invoiced until one is added.
 *
 * Also adds the four accounts agreed for billing (cash over/short, bad debts and claim rejections,
 * foreign exchange gains and losses) to every existing organization.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('type', 10)->default('insurance');          // insurance | corporate
            $table->unsignedSmallInteger('credit_terms_days')->default(30);
            $table->decimal('credit_limit', 14, 2)->nullable();        // null = no limit
            $table->string('tax_number', 40)->nullable();
            $table->string('contact_name')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'is_active']);
        });

        Schema::create('insurer_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('insurer_id')->constrained('insurers')->cascadeOnDelete();
            $table->string('name');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();                       // null = no end date
            $table->decimal('copay_percent', 5, 2)->default(0);        // the patient pays this % of what the contract covers
            $table->boolean('unlisted_covered')->default(true);        // a service not on the price list: covered at the standard price?
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['insurer_id', 'starts_on']);
        });

        Schema::create('contract_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained('insurer_contracts')->cascadeOnDelete();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->decimal('price', 12, 2)->nullable();               // null = the standard price
            $table->boolean('covered')->default(true);
            $table->boolean('needs_approval')->default(false);
            $table->timestamps();

            $table->unique(['contract_id', 'service_id']);
        });

        Schema::table('patients', fn (Blueprint $t) => $t->foreignId('insurer_id')->nullable()->after('payer_type')->constrained('insurers')->nullOnDelete());
        Schema::table('patient_payers', fn (Blueprint $t) => $t->foreignId('insurer_id')->nullable()->after('payer_type')->constrained('insurers')->nullOnDelete());

        // Insurers from the names already typed (no contracts, no invented terms).
        $pairs = DB::table('patient_payers')->whereIn('payer_type', ['insurance', 'corporate'])->whereNotNull('insurer_name')->where('insurer_name', '!=', '')
            ->select('company_id', 'payer_type', 'insurer_name')->get()
            ->unique(fn ($r) => $r->company_id.'|'.mb_strtolower(trim($r->insurer_name)));

        foreach ($pairs as $r) {
            $id = DB::table('insurers')->insertGetId([
                'company_id' => $r->company_id, 'name' => trim($r->insurer_name), 'type' => $r->payer_type, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('patient_payers')->where('company_id', $r->company_id)->whereRaw('lower(trim(insurer_name)) = ?', [mb_strtolower(trim($r->insurer_name))])->update(['insurer_id' => $id]);
            DB::table('patients')->where('company_id', $r->company_id)->whereRaw('lower(trim(insurer_name)) = ?', [mb_strtolower(trim($r->insurer_name))])->update(['insurer_id' => $id]);
        }

        // The new billing accounts for organizations that already exist.
        foreach (Company::query()->get() as $company) {
            app(ChartOfAccounts::class)->seed($company);
        }
    }

    public function down(): void
    {
        Schema::table('patient_payers', fn (Blueprint $t) => $t->dropConstrainedForeignId('insurer_id'));
        Schema::table('patients', fn (Blueprint $t) => $t->dropConstrainedForeignId('insurer_id'));
        Schema::dropIfExists('contract_services');
        Schema::dropIfExists('insurer_contracts');
        Schema::dropIfExists('insurers');
    }
};

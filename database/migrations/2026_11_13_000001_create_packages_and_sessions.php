<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 5, step 5: prepaid packages and their sessions.
 *
 *   packages          what the clinic sells: a name, the service each session is, how many sessions, the price, how long it lasts
 *   patient_packages  one bought by a patient (numbered PK-…): its sessions used, how much of its value is earned so far
 *   package_sessions  every session given: the revenue recognised that day
 *   invoice_lines     a line can be a package: it remembers what the package was when it was sold
 *
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();   // what each session is: decides the revenue account and the VAT
            $table->unsignedSmallInteger('sessions');
            $table->decimal('price', 12, 2);                                                // for all the sessions, without VAT
            $table->unsignedSmallInteger('validity_days')->nullable();                      // null: it does not expire
            $table->boolean('is_active')->default(true);
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'is_active']);
        });

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->foreignId('package_id')->nullable()->after('service_id')->constrained('packages')->nullOnDelete();
            $table->unsignedSmallInteger('package_sessions')->nullable()->after('package_id');
            $table->unsignedSmallInteger('package_validity_days')->nullable()->after('package_sessions');
            $table->string('package_category', 12)->nullable()->after('package_validity_days');    // the revenue category of its sessions
        });

        Schema::create('patient_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('package_id')->nullable()->constrained('packages')->nullOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('invoice_line_id')->nullable()->constrained('invoice_lines')->nullOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('category', 12)->default('cons');            // the revenue account of its sessions
            $table->unsignedSmallInteger('sessions_total');
            $table->unsignedSmallInteger('sessions_used')->default(0);
            $table->decimal('value', 14, 2);                            // what it was sold for, without VAT and before discount: held as unearned until the sessions are given
            $table->decimal('discount', 14, 2)->default(0);             // its share of the discount given when it was sold
            $table->decimal('vat', 14, 2)->default(0);                  // its share of the VAT charged when it was sold
            $table->decimal('recognized', 14, 2)->default(0);           // how much of its value has become revenue
            $table->decimal('released', 14, 2)->default(0);             // when cancelled: what went back to the patient as credit
            $table->string('status', 10)->default('active');            // active | completed | expired | cancelled
            $table->date('sold_on');
            $table->date('expires_on')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['company_id', 'status']);
            $table->index(['patient_id', 'status']);
            $table->index('invoice_id');
        });

        Schema::create('package_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('patient_package_id')->constrained('patient_packages')->cascadeOnDelete();
            $table->unsignedSmallInteger('number');                     // the 1st, 2nd … session of that package
            $table->date('performed_on');
            $table->foreignId('doctor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('value', 14, 2);                            // the revenue recognised
            $table->string('notes')->nullable();
            $table->string('status', 6)->default('given');             // given | voided
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();

            $table->index(['patient_package_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_sessions');
        Schema::dropIfExists('patient_packages');
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('package_id');
            $table->dropColumn(['package_sessions', 'package_validity_days', 'package_category']);
        });
        Schema::dropIfExists('packages');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6 close-out — opening balances for insurers and suppliers.
 *   invoices.patient_id  may be empty: what an insurance company owed on day one has no patient behind it (it is collected through a claim)
 *   supplier_bills.is_opening  marks what a supplier was already owed on day one (paid like any bill, never cancelled)
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('patient_id')->nullable()->change();
        });
        Schema::table('supplier_bills', function (Blueprint $table) {
            $table->boolean('is_opening')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_bills', function (Blueprint $table) {
            $table->dropColumn('is_opening');
        });
    }
};

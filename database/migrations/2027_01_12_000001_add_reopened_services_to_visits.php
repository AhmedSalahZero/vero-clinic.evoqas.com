<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A finished visit that is opened again: what it listed at that moment, so that finishing it knows what the doctor added or took off,
 * and the bill of what was added after the visit's own bill was issued. And an invoice of an earlier month corrected on a new one of today:
 * the day that says who pays, which stays the day of the first one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->json('reopened_services')->nullable()->after('finished_by');   // {"service id": quantity}, only while the visit is open again
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('later_visit_id')->nullable()->after('visit_id')->constrained('visits')->nullOnDelete();
            $table->date('payer_on')->nullable()->after('invoice_date');           // null: the invoice date
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('later_visit_id');
            $table->dropColumn('payer_on');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropColumn('reopened_services');
        });
    }
};

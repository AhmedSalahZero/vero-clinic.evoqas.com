<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 7, step 1 (correction): a test is charged when the sample is taken / the scan is done,
 * never when the doctor orders it. Two columns remember that it has been charged and on which bill.
 *
 * An earlier version of this phase put the charge on the bill at the moment of ordering. This migration undoes that for
 * anything not started yet, and marks what was already started as charged (its line stays on the bill).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('investigations', function (Blueprint $table) {
            $table->dateTime('charged_at')->nullable()->after('has_abnormal');
            $table->foreignId('invoice_id')->nullable()->after('charged_at')->constrained('invoices')->nullOnDelete();
        });

        // charges made at ordering time for requests nobody has started: take them off again
        $notStarted = DB::table('investigations')->where('status', 'requested')->whereNotNull('visit_order_id')->pluck('visit_order_id');
        if ($notStarted->isNotEmpty()) {
            DB::table('visit_services')->whereIn('visit_order_id', $notStarted)->delete();
        }

        // requests already started whose line is on the bill: they count as charged
        $started = DB::table('investigations')->where('status', '!=', 'requested')->whereNotNull('visit_order_id')->get(['id', 'visit_order_id', 'started_at', 'created_at']);
        foreach ($started as $inv) {
            if (DB::table('visit_services')->where('visit_order_id', $inv->visit_order_id)->exists()) {
                DB::table('investigations')->where('id', $inv->id)->update(['charged_at' => $inv->started_at ?? $inv->created_at ?? now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('investigations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invoice_id');
            $table->dropColumn('charged_at');
        });
    }
};

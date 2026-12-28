<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Vero Clinics — Phase 7, step 1: laboratory and radiology.
 *
 *   service_result_fields   what a lab test reports: each value with its unit and normal range (written by the clinic itself)
 *   investigations          one request for a lab test or a scan: who, what, status, outside lab, the report
 *   investigation_results   the values typed for a lab request (a copy of the fields, so later changes never alter an old result)
 *   investigation_files     images and documents attached to a request
 *   visit_services          one new column: the order that put this test on the bill (so removing the order removes the charge)
 *
 * The orders the doctors already saved (visit_orders) become requests here, so nothing ordered before is lost.
 * Every table carries company_id with cascadeOnDelete, so deleting an organization removes them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_result_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('unit', 30)->nullable();
            $table->decimal('ref_low', 14, 4)->nullable();
            $table->decimal('ref_high', 14, 4)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['service_id', 'sort']);
        });

        Schema::create('investigations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained('visits')->nullOnDelete();
            $table->unsignedBigInteger('visit_order_id')->nullable()->index();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('kind', 3);                                   // lab | rad
            $table->string('name');
            $table->string('name_ar')->nullable();

            $table->string('number', 20);                                // LAB-2026-11-00001 / RAD-2026-11-00001
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');

            $table->string('status', 12)->default('requested');          // lab: requested | sample | released   rad: requested | scanned | reported
            $table->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('requested_at');
            $table->dateTime('started_at')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();

            $table->text('findings')->nullable();                        // radiology report
            $table->text('impression')->nullable();
            $table->text('comment')->nullable();                         // lab comment / clinical note
            $table->boolean('has_abnormal')->default(false);

            $table->boolean('external')->default(false);                 // done at an outside lab / centre
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->decimal('external_cost', 12, 2)->nullable();
            $table->string('external_ref', 60)->nullable();
            $table->foreignId('supplier_bill_id')->nullable()->constrained('supplier_bills')->nullOnDelete();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'kind', 'status']);
            $table->index(['patient_id', 'requested_at']);
        });

        Schema::create('investigation_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('investigation_id')->constrained('investigations')->cascadeOnDelete();
            $table->unsignedBigInteger('field_id')->nullable();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('unit', 30)->nullable();
            $table->decimal('ref_low', 14, 4)->nullable();
            $table->decimal('ref_high', 14, 4)->nullable();
            $table->string('value', 160)->nullable();
            $table->string('flag', 6)->nullable();                       // low | high | normal | null (no judgement)
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['investigation_id', 'sort']);
        });

        Schema::create('investigation_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('investigation_id')->constrained('investigations')->cascadeOnDelete();
            $table->string('name');
            $table->string('path');
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('visit_services', function (Blueprint $table) {
            $table->unsignedBigInteger('visit_order_id')->nullable()->index()->after('service_id');
        });

        $this->bringInEarlierOrders();
    }

    /** Orders saved by the doctors before this phase become requests, numbered in the month they were ordered. */
    private function bringInEarlierOrders(): void
    {
        $orders = DB::table('visit_orders as o')->join('visits as v', 'v.id', '=', 'o.visit_id')
            ->orderBy('o.id')->get(['o.*', 'v.patient_id', 'v.branch_id', 'v.doctor_id']);
        $next = [];

        foreach ($orders as $o) {
            $at     = $o->created_at ? \Illuminate\Support\Carbon::parse($o->created_at) : now();
            $ym     = $at->year * 100 + $at->month;
            $prefix = $o->kind === 'rad' ? 'RAD' : 'LAB';
            $key    = "{$o->company_id}-{$o->kind}-{$ym}";
            $next[$key] ??= ((int) DB::table('investigations')->where('company_id', $o->company_id)->where('kind', $o->kind)->where('series_ym', $ym)->max('seq')) + 1;
            $seq = $next[$key]++;

            DB::table('investigations')->insert([
                'company_id' => $o->company_id, 'branch_id' => $o->branch_id, 'patient_id' => $o->patient_id, 'visit_id' => $o->visit_id, 'visit_order_id' => $o->id,
                'service_id' => $o->service_id, 'kind' => $o->kind, 'name' => $o->name, 'name_ar' => $o->name_ar,
                'number' => sprintf('%s-%04d-%02d-%05d', $prefix, $at->year, $at->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'status' => 'requested', 'ordered_by' => $o->doctor_id, 'requested_at' => $at, 'created_by' => $o->doctor_id,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('visit_services', function (Blueprint $table) {
            $table->dropColumn('visit_order_id');
        });

        Schema::dropIfExists('investigation_files');
        Schema::dropIfExists('investigation_results');
        Schema::dropIfExists('investigations');
        Schema::dropIfExists('service_result_fields');
    }
};

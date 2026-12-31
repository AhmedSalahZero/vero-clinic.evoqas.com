<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Payroll adds the fixed monthly amount to the doctor's salary. Off for the terms that exist: some clinics already pay it as an allowance. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('doctor_contracts', function (Blueprint $table) {
            $table->boolean('in_payroll')->default(false)->after('fixed_monthly');
        });
    }

    public function down(): void
    {
        Schema::table('doctor_contracts', function (Blueprint $table) {
            $table->dropColumn('in_payroll');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The price of the test on the day the doctor ordered it. Empty: ordered before this column, it takes the price of the day the lab starts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visit_orders', function (Blueprint $table) {
            $table->decimal('price', 12, 2)->nullable()->after('name_ar');
        });
    }

    public function down(): void
    {
        Schema::table('visit_orders', function (Blueprint $table) {
            $table->dropColumn('price');
        });
    }
};

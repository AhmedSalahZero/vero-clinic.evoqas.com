<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 6 step 1 (part B): an invoice or a patient advance that came from the opening balances is marked, so it can be protected. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('is_opening')->default(false)->after('notes');
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->boolean('is_opening')->default(false)->after('reference');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('is_opening'));
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('is_opening'));
    }
};

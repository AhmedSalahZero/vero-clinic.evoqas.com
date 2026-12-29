<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An opening balance that was cleared left a reversal that was not marked as opening, so the cash flow counted it as money that
 * moved. The reversal of an opening entry is an opening entry. Amounts, dates and numbers are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $openings = DB::table('journal_entries')->where('is_opening_balance', true)->pluck('id');

        foreach ($openings->chunk(500) as $ids) {
            DB::table('journal_entries')->whereIn('reverses_id', $ids->all())->update(['is_opening_balance' => true]);
        }
    }

    /** Nothing to put back: the flag on these entries was wrong before. */
    public function down(): void {}
};

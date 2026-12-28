<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Is a month of the books still open? A closed month cannot be posted into, edited or deleted from. */
class AccountingPeriods
{
    public static function isClosed(int $companyId, Carbon|string $date): bool
    {
        $day = Carbon::parse($date);

        return AccountingPeriod::withoutGlobalScopes()->where('company_id', $companyId)
            ->where('year', $day->year)->where('month', $day->month)->where('status', 'closed')->exists();
    }

    /** @throws ValidationException when the month is closed */
    public static function assertOpen(int $companyId, Carbon|string $date, string $field = 'date'): void
    {
        if (self::isClosed($companyId, $date)) {
            throw ValidationException::withMessages([$field => __('ui.bl_period_closed', ['period' => Carbon::parse($date)->format('Y-m')])]);
        }
    }
}

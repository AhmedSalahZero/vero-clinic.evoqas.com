<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/** Validation for the accounting & tax choices — shared by Settings and the setup wizard. */
class SettingsRules
{
    public static function accounting(): array
    {
        return [
            'vat_rate'          => ['required', 'numeric', 'min:0', 'max:100'],
            'wht_sales'         => ['required', 'numeric', 'min:0', 'max:100'],
            'wht_purchases'     => ['required', 'numeric', 'min:0', 'max:100'],
            'rounding'          => ['required', Rule::in(['two', 'whole'])],
            'fiscal_year_start' => ['required', 'integer', 'between:1,12'],
            'posting_mode'      => ['required', Rule::in(['auto', 'manual'])],
            'period_lock'       => ['required', Rule::in(['monthly', 'quarterly'])],
            'discount_limit_staff'   => ['nullable', 'numeric', 'between:0,100'],
            'discount_limit_manager' => ['nullable', 'numeric', 'between:0,100'],
            'refund_limit_staff'     => ['nullable', 'numeric', 'between:0,999999999'],
            'packages_need_payment'  => ['nullable', 'boolean'],
            'extra_currencies'       => ['nullable', 'array', 'max:10'],
            'extra_currencies.*'     => ['string', 'size:3', 'alpha'],
        ];
    }

    public static function accountingKeys(): array
    {
        return array_filter(array_keys(self::accounting()), fn ($k) => ! str_contains($k, '.'));
    }
}

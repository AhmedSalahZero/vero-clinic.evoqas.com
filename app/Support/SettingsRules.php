<?php

namespace App\Support;

/** Validation for the accounting & tax choices — shared by Settings and the setup wizard. */
class SettingsRules
{
    public static function accounting(): array
    {
        return [
            'vat_rate'          => ['required', 'numeric', 'min:0', 'max:100'],
            'wht_sales'         => ['required', 'numeric', 'min:0', 'max:100'],
            'wht_purchases'     => ['required', 'numeric', 'min:0', 'max:100'],
            'discount_limit_staff'   => ['nullable', 'numeric', 'between:0,100'],
            'discount_limit_manager' => ['nullable', 'numeric', 'between:0,100'],
            'refund_limit_staff'     => ['nullable', 'numeric', 'between:0,999999999'],
            'packages_need_payment'  => ['nullable', 'boolean'],
            'extra_currencies'       => ['nullable', 'array', 'max:10'],
            'extra_currencies.*'     => ['string', 'size:3', 'alpha:ascii'],
        ];
    }

    /** The main currency. Once it is locked its old code only travels with the form, so it must not stop the rest. */
    public static function currency(bool $locked = false): array
    {
        return $locked ? ['nullable', 'string', 'max:8'] : ['nullable', 'string', 'size:3', 'alpha:ascii'];
    }

    /** One sentence for a wrong currency code, whichever rule refused it. */
    public static function currencyMessages(): array
    {
        return array_fill_keys(['currency.size', 'currency.alpha', 'extra_currencies.*.size', 'extra_currencies.*.alpha'], __('ui.currency_code_hint'));
    }

    public static function accountingKeys(): array
    {
        return array_filter(array_keys(self::accounting()), fn ($k) => ! str_contains($k, '.'));
    }
}

<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A day of a calendar as the date boxes send it: 2026-10-30. A date box also takes a year of two or five digits ("26" becomes 0026),
 * and PHP reads 20261-10-30 as a day in 2001: both used to be saved, and invoices went to the books of the year 26.
 */
class Day implements ValidationRule
{
    /** The first day a clinic may use for money. */
    public const MONEY = '2000-01-01';

    public function __construct(private readonly string $first = '1900-01-01') {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $day = is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ]\d{2}:\d{2}[\d:.]*(?:Z|[+-]\d{2}:?\d{2})?)?$/D', $value, $x) && checkdate((int) $x[2], (int) $x[3], (int) $x[1]) ? substr($value, 0, 10) : null;

        if (! $day || $day < $this->first || $day > '2100-12-31') {
            $fail('ui.bad_day')->translate();
        }
    }
}

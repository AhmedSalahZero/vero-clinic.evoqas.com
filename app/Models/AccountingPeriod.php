<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A month of the books. A closed month cannot be edited, and nothing can be deleted from it. */
class AccountingPeriod extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'year', 'month', 'status', 'closed_at', 'closed_by', 'reopened_at', 'reopened_by', 'reopen_reason'];

    protected $casts = ['year' => 'integer', 'month' => 'integer', 'closed_at' => 'datetime', 'reopened_at' => 'datetime'];
}

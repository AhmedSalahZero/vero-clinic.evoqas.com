<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One issued pack of financial statements, kept as it was issued. Never edited. */
class StatementIssue extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'number', 'series_ym', 'seq', 'period_from', 'period_to', 'branch_id', 'compare', 'is_draft', 'locale', 'currency', 'prepared_by', 'data', 'issued_by'];

    protected $casts = ['period_from' => 'date', 'period_to' => 'date', 'compare' => 'boolean', 'is_draft' => 'boolean', 'data' => 'array'];
}

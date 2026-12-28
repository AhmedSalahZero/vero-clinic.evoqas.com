<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Money paid to the tax office (VAT, or the tax we withheld from suppliers). Never edited: it is voided, which reverses its entry. */
class TaxPayment extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'kind', 'paid_on', 'amount', 'paid_from', 'reference', 'status', 'journal_entry_id', 'created_by',
        'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = ['paid_on' => 'date', 'amount' => 'decimal:2', 'voided_at' => 'datetime'];
}

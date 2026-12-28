<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Salaries paid out of one branch's cash (or the bank) for some people of a run. */
class PayrollPayment extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'run_id', 'amount', 'paid_from', 'paid_on', 'reference', 'status', 'journal_entry_id', 'voided_at', 'voided_by', 'void_reason', 'created_by',
    ];

    protected $casts = ['amount' => 'float', 'paid_on' => 'date', 'voided_at' => 'datetime'];

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollPaymentLine::class, 'payment_id');
    }
}

<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Money paid to a supplier against one bill. Never edited: it is voided (while its month is open), which reverses its entry. */
class SupplierPayment extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'supplier_bill_id', 'paid_on', 'amount', 'paid_from', 'reference', 'status', 'journal_entry_id', 'created_by',
        'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = ['paid_on' => 'date', 'amount' => 'decimal:2', 'voided_at' => 'datetime'];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class, 'supplier_bill_id');
    }

    /** As its bill. The branch on the payment is the till it came from, which can be another one when the accountant pays. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->whereHas('bill', fn (Builder $q) => $q->inMyBranch());
    }
}

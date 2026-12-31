<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Money spent and paid at once, from the drawer or the bank. Never edited: it is voided, which reverses its entry. */
class Expense extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'expense_date', 'category_id', 'description', 'net', 'vat', 'total', 'paid_from', 'shift_id', 'status',
        'receipt_path', 'receipt_name', 'journal_entry_id', 'created_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = ['expense_date' => 'date', 'net' => 'decimal:2', 'vat' => 'decimal:2', 'total' => 'decimal:2', 'voided_at' => 'datetime'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    /** The cashier shift whose drawer paid it. */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'shift_id');
    }

    /** One without a branch is a cost of the whole clinic, as a supplier bill: not for a pinned person. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->where($this->qualifyColumn('branch_id'), $branch);
    }
}

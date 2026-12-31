<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cash and bank money that is not an expense: moved between the two, put in or taken by the owner, or paid over from what payroll held back. Never edited: it is voided, which reverses its entry. */
class MoneyMovement extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'kind', 'moved_on', 'amount', 'place', 'shift_id', 'reference', 'note', 'status',
        'journal_entry_id', 'created_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = ['moved_on' => 'date', 'amount' => 'decimal:2', 'voided_at' => 'datetime'];

    /** The cashier shift whose drawer the cash was taken from. */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'shift_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

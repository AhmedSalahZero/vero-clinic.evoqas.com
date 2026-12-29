<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A cashier's shift: payments are taken inside one, and at its end the drawer is counted against what should be in it. */
class CashierShift extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'cashier_id', 'status', 'opening_float', 'opened_at', 'closed_at', 'closed_by',
        'expected_cash', 'counted_cash', 'variance', 'counts', 'notes', 'journal_entry_id',
    ];

    protected $casts = [
        'opening_float' => 'decimal:2', 'expected_cash' => 'decimal:2', 'counted_cash' => 'decimal:2', 'variance' => 'decimal:2',
        'opened_at' => 'datetime', 'closed_at' => 'datetime', 'counts' => 'array',
    ];

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'shift_id')->orderBy('id');
    }

    /** A cashier who moved keeps the shift they have open: without it they could neither close it nor open another. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->where($this->qualifyColumn('branch_id'), $branch)->orWhereNull($this->qualifyColumn('branch_id'))
            ->orWhere($this->qualifyColumn('cashier_id'), auth()->id());
    }
}

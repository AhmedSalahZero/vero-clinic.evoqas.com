<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One repayment of a loan: the principal and the interest, when it is due and when it was paid. */
class LoanInstallment extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = ['company_id', 'loan_id', 'sequence', 'due_date', 'principal', 'interest', 'status', 'paid_on', 'paid_from', 'payment_entry_id', 'paid_by'];

    protected $casts = ['due_date' => 'date', 'paid_on' => 'date', 'principal' => 'float', 'interest' => 'float', 'sequence' => 'integer'];

    public function total(): float
    {
        return round($this->principal + $this->interest, 2);
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    /** As its loan: the money leaves the till of the loan's branch, wherever the asset is now. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->whereHas('loan', fn (Builder $q) => $q->inMyBranch());
    }
}

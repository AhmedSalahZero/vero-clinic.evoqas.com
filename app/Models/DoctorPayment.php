<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money paid to a doctor against what the clinic owes him. */
class DoctorPayment extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'user_id', 'amount', 'paid_from', 'paid_on', 'reference', 'status',
        'journal_entry_id', 'voided_at', 'voided_by', 'void_reason', 'created_by',
    ];

    protected $casts = ['amount' => 'float', 'paid_on' => 'date', 'voided_at' => 'datetime'];

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** As the commission it pays: by the branch of the doctor. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->whereHas('doctor', fn (Builder $q) => $q->where('branch_id', $branch));
    }
}

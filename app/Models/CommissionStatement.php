<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One run of "what the doctor earned since the last run". Never edited: a mistake is cancelled (the entry is reversed) and run again. */
class CommissionStatement extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'user_id', 'period_start', 'period_end', 'base_total', 'total', 'status',
        'journal_entry_id', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'created_by',
    ];

    protected $casts = ['period_start' => 'date', 'period_end' => 'date', 'base_total' => 'float', 'total' => 'float', 'cancelled_at' => 'datetime'];

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CommissionLine::class, 'statement_id')->orderBy('invoice_date')->orderBy('id');
    }

    /** Commission is worked out once for all the branches, so it goes with the branch of the doctor. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->whereHas('doctor', fn (Builder $q) => $q->where('branch_id', $branch));
    }
}

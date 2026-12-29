<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What an insurer paid on a claim (numbered IP-YYYY-MM-NNNNN): the gross receivable it clears, the withholding tax it deducted, and what reached the bank. */
class ClaimPayment extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = [
        'company_id', 'claim_id', 'number', 'series_ym', 'seq', 'method', 'reference', 'received_on', 'gross', 'withheld', 'net', 'status', 'journal_entry_id',
        'received_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = ['received_on' => 'date', 'gross' => 'decimal:2', 'withheld' => 'decimal:2', 'net' => 'decimal:2', 'voided_at' => 'datetime'];

    public function claim(): BelongsTo
    {
        return $this->belongsTo(Claim::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ClaimPaymentLine::class);
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** As its claim. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->whereHas('claim', fn (Builder $q) => $q->inMyBranch());
    }
}

<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A batch of invoices sent to one insurer (numbered CL-YYYY-MM-NNNNN): draft while it is put together, then submitted, pending
 * (under review), approved (awaiting payment), rejected, settled, or cancelled when every invoice was taken out.
 */
class Claim extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    public const STATUSES = ['draft', 'submitted', 'pending', 'approved', 'rejected', 'settled', 'cancelled'];

    protected $fillable = [
        'company_id', 'number', 'series_ym', 'seq', 'insurer_id', 'status', 'reference', 'notes', 'submitted_on', 'responded_on', 'claimed_amount', 'approved_amount',
        'paid_amount', 'withheld_amount', 'written_off_amount', 'closed_at', 'created_by', 'submitted_by',
    ];

    protected $casts = [
        'submitted_on' => 'date', 'responded_on' => 'date', 'closed_at' => 'datetime', 'claimed_amount' => 'decimal:2', 'approved_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2', 'withheld_amount' => 'decimal:2', 'written_off_amount' => 'decimal:2',
    ];

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ClaimInvoice::class)->orderBy('sort')->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ClaimPayment::class)->orderBy('id');
    }

    public function writeoffs(): HasMany
    {
        return $this->hasMany(ClaimWriteoff::class)->orderBy('id');
    }

    /** Every accounting entry this claim made (payments, reversals, write-offs), oldest first. */
    public function entries()
    {
        $payments  = $this->payments()->withoutGlobalScopes()->pluck('id');
        $writeoffs = $this->writeoffs()->withoutGlobalScopes()->pluck('id');

        return JournalEntry::query()->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('source_type', ClaimPayment::class)->whereIn('source_id', $payments))
            ->orWhere(fn ($w) => $w->where('source_type', ClaimWriteoff::class)->whereIn('source_id', $writeoffs)))->orderBy('id');
    }

    /** A claim has no branch of its own: it is seen when every invoice in it is (an empty draft is seen by every branch, so whoever emptied it can delete it). */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->whereDoesntHave('lines', fn (Builder $line) => $line->whereDoesntHave('invoice', fn (Builder $invoice) => $invoice->inMyBranch()));
    }
}

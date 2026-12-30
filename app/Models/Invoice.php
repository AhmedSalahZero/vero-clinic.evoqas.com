<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A bill. A draft can be changed freely and has no accounting entry. Issuing gives it its number and posts its
 * entry; to change an issued invoice it is first set back to draft (which reverses the entry), then issued again.
 * An issued invoice is never erased: it is cancelled with a reason, and the entry is reversed.
 */
class Invoice extends Model
{
    use HasFactory, BelongsToCompany, BelongsToBranch, BindsToBranch;

    public const STATUSES = ['draft', 'issued', 'cancelled'];

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'patient_id', 'visit_id', 'doctor_id', 'insurer_id', 'contract_id', 'status', 'invoice_date',
        'currency', 'exchange_rate', 'subtotal', 'discount_type', 'discount_value', 'discount_amount', 'discount_reason', 'discount_approved_by', 'vat_rate', 'vat_amount',
        'total', 'total_foreign', 'is_opening', 'copay_percent', 'patient_share', 'insurer_share', 'wht_rate', 'wht_amount', 'paid_amount', 'credited_amount', 'insurer_credited_amount', 'insurer_paid_amount', 'insurer_written_off_amount', 'notes', 'journal_entry_id',
        'issued_at', 'issued_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'created_by',
    ];

    protected $casts = [
        'invoice_date' => 'date', 'payer_on' => 'date', 'exchange_rate' => 'decimal:6', 'subtotal' => 'decimal:2', 'discount_value' => 'decimal:2', 'discount_amount' => 'decimal:2',
        'vat_rate' => 'decimal:2', 'vat_amount' => 'decimal:2', 'total' => 'decimal:2', 'total_foreign' => 'decimal:2', 'copay_percent' => 'decimal:2',
        'patient_share' => 'decimal:2', 'insurer_share' => 'decimal:2', 'wht_rate' => 'decimal:2', 'wht_amount' => 'decimal:2', 'paid_amount' => 'decimal:2', 'credited_amount' => 'decimal:2', 'insurer_credited_amount' => 'decimal:2', 'insurer_paid_amount' => 'decimal:2', 'insurer_written_off_amount' => 'decimal:2',
        'is_opening' => 'boolean', 'issued_at' => 'datetime', 'cancelled_at' => 'datetime', 'seq' => 'integer', 'series_ym' => 'integer',
    ];

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isIssued(): bool
    {
        return $this->status === 'issued';
    }

    /** Has money been received against it, or a credit note issued? Then it can no longer be set back to draft or cancelled. */
    public function hasPayments(): bool
    {
        if ($this->is_opening) {
            return true;                    // an opening balance is never edited, cancelled or credited: it is collected
        }

        return Payment::query()->where('invoice_id', $this->id)->where('status', 'posted')->whereIn('type', ['payment', 'credit_applied'])->exists()
            || CreditNote::query()->where('invoice_id', $this->id)->exists();
    }

    /** Has a session of a package sold on this invoice been given (or the package closed)? Then the invoice cannot be undone. */
    public function hasUsedPackages(): bool
    {
        return PatientPackage::query()->where('invoice_id', $this->id)->where(fn ($q) => $q->where('sessions_used', '>', 0)->orWhere('recognized', '>', 0)->orWhereIn('status', ['cancelled', 'expired']))->exists();
    }

    /** What the patient still owes of his share. */
    public function due(): float
    {
        return \App\Support\InvoiceBalance::due((float) $this->patient_share, (float) $this->paid_amount, (float) $this->credited_amount);
    }

    /** unpaid | partial | paid | insurer | free */
    public function payStatus(): string
    {
        return \App\Support\InvoiceBalance::status((float) $this->total, (float) $this->patient_share, (float) $this->insurer_share, (float) $this->paid_amount, (float) $this->credited_amount);
    }

    /** Is it in an insurance claim? Then it cannot be edited, cancelled or corrected until it is taken out (after a rejection). */
    public function inClaim(): bool
    {
        return ClaimInvoice::query()->where('invoice_id', $this->id)->where('state', 'open')->exists();
    }

    /** The claim line this invoice is in right now, if any. */
    public function claimLine(): ?ClaimInvoice
    {
        return ClaimInvoice::query()->with('claim')->where('invoice_id', $this->id)->where('state', 'open')->latest('id')->first();
    }

    /** What the insurer still owes of its share: less what credit notes took off, what it paid and what was written off. */
    public function insurerDue(): float
    {
        return round(max(0, (float) $this->insurer_share - (float) $this->insurer_credited_amount - (float) $this->insurer_paid_amount - (float) $this->insurer_written_off_amount), 2);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('sort')->orderBy('id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(InsurerContract::class, 'contract_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Every accounting entry this invoice ever made, including the reversals, oldest first. */
    public function entries()
    {
        return JournalEntry::query()->where('source_type', self::class)->where('source_id', $this->id)->orderBy('id');
    }

    /** An opening bill on an insurer has no patient and no branch: it is for people who are not pinned. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->where($this->qualifyColumn('branch_id'), $branch)
            ->orWhere(fn (Builder $q) => $q->whereNull($this->qualifyColumn('branch_id'))->whereNotNull($this->qualifyColumn('patient_id')));
    }
}

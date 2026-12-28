<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What a supplier bills the clinic. Never edited: it is cancelled (while nothing is paid on it), which reverses its entry. */
class SupplierBill extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'supplier_id', 'supplier_ref', 'bill_date', 'due_date', 'net', 'vat_rate', 'vat', 'wht_rate', 'wht', 'payable',
        'paid_amount', 'status', 'is_opening', 'fixed_asset_id', 'notes', 'receipt_path', 'receipt_name', 'journal_entry_id', 'created_by', 'cancelled_at', 'cancelled_by', 'cancel_reason',
    ];

    protected $casts = [
        'bill_date' => 'date', 'due_date' => 'date', 'net' => 'decimal:2', 'vat_rate' => 'decimal:2', 'vat' => 'decimal:2', 'wht_rate' => 'decimal:2', 'wht' => 'decimal:2',
        'payable' => 'decimal:2', 'paid_amount' => 'decimal:2', 'cancelled_at' => 'datetime', 'is_opening' => 'boolean',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SupplierBillLine::class)->orderBy('id');
    }

    public function installments(): HasMany
    {
        return $this->hasMany(SupplierBillInstallment::class)->orderBy('sequence');
    }

    /** The payment plan with what has been paid shared between the rows, oldest first. @return array<int, array{id: int, due_date: string, amount: float, paid: float, remaining: float}> */
    public function plan(): array
    {
        $rows = $this->installments()->get();
        $alloc = \App\Support\FundingMath::allocate($rows->pluck('amount')->all(), (float) $this->paid_amount);

        return $rows->map(fn ($r, $i) => ['id' => $r->id, 'due_date' => $r->due_date->toDateString()] + $alloc[$i])->values()->all();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class)->orderBy('id');
    }

    public function balance(): float
    {
        return $this->status === 'posted' ? \App\Support\PayablesMath::balance((float) $this->payable, (float) $this->paid_amount) : 0.0;
    }

    /** unpaid | part | paid | cancelled */
    public function payStatus(): string
    {
        return $this->status === 'cancelled' ? 'cancelled' : \App\Support\PayablesMath::status((float) $this->payable, (float) $this->paid_amount);
    }
}

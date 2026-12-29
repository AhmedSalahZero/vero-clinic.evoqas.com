<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An invoice reduced: some of its lines, some of their quantity. Numbered CN-YYYY-MM-NNNNN. */
class CreditNote extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'invoice_id', 'patient_id', 'credit_date', 'subtotal', 'discount_amount', 'vat_amount',
        'total', 'patient_total', 'insurer_total', 'reason', 'settlement', 'refund_amount', 'journal_entry_id', 'created_by',
    ];

    protected $casts = [
        'credit_date' => 'date', 'subtotal' => 'decimal:2', 'discount_amount' => 'decimal:2', 'vat_amount' => 'decimal:2', 'total' => 'decimal:2', 'patient_total' => 'decimal:2', 'insurer_total' => 'decimal:2', 'refund_amount' => 'decimal:2',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(CreditNoteLine::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}

<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money moving between a patient and the clinic, with its receipt number (RC-YYYY-MM-NNNNN):
 *  payment         against an invoice
 *  advance         paid ahead; it becomes the patient's credit
 *  credit_applied  the patient's credit used on an invoice (no money moves)
 *  refund          money given back
 */
class Payment extends Model
{
    use BelongsToCompany;

    public const TYPES = ['payment', 'advance', 'credit_applied', 'refund'];
    public const METHODS = ['cash', 'card', 'wallet', 'transfer'];

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'type', 'status', 'patient_id', 'invoice_id', 'credit_note_id', 'shift_id', 'method',
        'currency', 'exchange_rate', 'amount_foreign', 'amount', 'cleared', 'fx_difference', 'source', 'reference', 'paid_at', 'received_by',
        'journal_entry_id', 'is_opening', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = [
        'exchange_rate' => 'decimal:6', 'amount_foreign' => 'decimal:2', 'amount' => 'decimal:2', 'cleared' => 'decimal:2', 'fx_difference' => 'decimal:2',
        'is_opening' => 'boolean', 'paid_at' => 'datetime', 'voided_at' => 'datetime',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'shift_id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}

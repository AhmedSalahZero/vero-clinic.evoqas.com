<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditNoteLine extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'credit_note_id', 'invoice_line_id', 'quantity', 'amount', 'discount', 'vat'];

    protected $casts = ['quantity' => 'integer', 'amount' => 'decimal:2', 'discount' => 'decimal:2', 'vat' => 'decimal:2'];

    public function invoiceLine(): BelongsTo
    {
        return $this->belongsTo(InvoiceLine::class);
    }
}

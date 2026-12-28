<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One service on an invoice, with its name, price and coverage as they were when it was billed. */
class InvoiceLine extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'invoice_id', 'service_id', 'package_id', 'package_sessions', 'package_validity_days', 'package_category', 'name', 'name_ar', 'category', 'quantity', 'unit_price', 'standard_price', 'taxable', 'covered',
        'needs_approval', 'approval_number', 'amount', 'discount', 'vat', 'sort',
    ];

    protected $casts = [
        'quantity' => 'integer', 'package_sessions' => 'integer', 'package_validity_days' => 'integer', 'unit_price' => 'decimal:2', 'standard_price' => 'decimal:2', 'taxable' => 'boolean', 'covered' => 'boolean',
        'needs_approval' => 'boolean', 'amount' => 'decimal:2', 'discount' => 'decimal:2', 'vat' => 'decimal:2',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}

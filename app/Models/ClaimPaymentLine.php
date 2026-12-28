<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClaimPaymentLine extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'claim_payment_id', 'claim_invoice_id', 'cleared', 'withheld'];

    protected $casts = ['cleared' => 'decimal:2', 'withheld' => 'decimal:2'];

    public function claimInvoice(): BelongsTo
    {
        return $this->belongsTo(ClaimInvoice::class);
    }
}

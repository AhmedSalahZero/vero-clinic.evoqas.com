<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An amount the clinic gave up on collecting from an insurer, with the reason. */
class ClaimWriteoff extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'claim_id', 'claim_invoice_id', 'invoice_id', 'amount', 'reason', 'journal_entry_id', 'created_by'];

    protected $casts = ['amount' => 'decimal:2'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

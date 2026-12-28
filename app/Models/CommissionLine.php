<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One invoice inside a commission statement. */
class CommissionLine extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'statement_id', 'invoice_id', 'patient_id', 'invoice_date', 'base', 'cumulative', 'commission'];

    protected $casts = ['invoice_date' => 'date', 'base' => 'float', 'cumulative' => 'float', 'commission' => 'float'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}

<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the clinic already had and owed on the day it started using Vero Clinic. See OpeningBalanceService. */
class OpeningBalance extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'as_of', 'status', 'data', 'assets', 'liabilities', 'equity', 'created_by', 'cleared_at', 'cleared_by', 'clear_reason',
    ];

    protected $casts = [
        'as_of' => 'date', 'data' => 'array', 'assets' => 'decimal:2', 'liabilities' => 'decimal:2', 'equity' => 'decimal:2', 'cleared_at' => 'datetime',
    ];

    public function isPosted(): bool
    {
        return $this->status === 'posted';
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One "run depreciation" action: charged up to a month, one entry per branch. Never edited; a mistake is cancelled. */
class DepreciationRun extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'number', 'series_ym', 'seq', 'month', 'status', 'total', 'entry_ids', 'posted_by', 'cancelled_at', 'cancelled_by', 'cancel_reason'];

    protected $casts = ['total' => 'float', 'entry_ids' => 'array', 'cancelled_at' => 'datetime'];

    public function lines(): HasMany
    {
        return $this->hasMany(DepreciationLine::class, 'run_id')->orderBy('id');
    }
}

<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one asset was written off in one run (or when it was sold or scrapped, when there is no run). */
class DepreciationLine extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'run_id', 'asset_id', 'from_month', 'to_month', 'amount'];

    protected $casts = ['amount' => 'float'];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'asset_id');
    }
}

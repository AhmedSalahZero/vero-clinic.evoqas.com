<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One imported file: what it was, and what became of its rows. */
class ImportBatch extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'type', 'filename', 'rows_total', 'rows_added', 'rows_duplicate', 'rows_error', 'created_by'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** The year-end closing of one year: its profit moved to retained earnings by one entry. Both that entry and its undoing point here. */
class YearClosing extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'year', 'status', 'profit', 'journal_entry_id', 'reversal_entry_id', 'closed_by', 'closed_at', 'reopened_by', 'reopened_at', 'reopen_reason',
    ];

    protected $casts = ['year' => 'integer', 'profit' => 'decimal:2', 'closed_at' => 'datetime', 'reopened_at' => 'datetime'];

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }
}

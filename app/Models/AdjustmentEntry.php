<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An entry typed by hand (an accrual, a correction). Needs a document and a second person's approval before it reaches the books. */
class AdjustmentEntry extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'entry_date', 'memo', 'status', 'created_by', 'decided_by', 'decided_at', 'decision_note', 'journal_entry_id',
    ];

    protected $casts = ['entry_date' => 'date', 'decided_at' => 'datetime'];

    public function lines(): HasMany
    {
        return $this->hasMany(AdjustmentLine::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(AdjustmentAttachment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

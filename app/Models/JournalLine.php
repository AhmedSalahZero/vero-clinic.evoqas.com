<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalLine extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = ['company_id', 'journal_entry_id', 'account_id', 'debit', 'credit'];

    protected $casts = [
        'debit'  => 'decimal:2',
        'credit' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('The lines of a posted journal entry are never edited. Reverse the entry instead.'));
        static::deleting(fn () => throw new \LogicException('The lines of a posted journal entry are never deleted. Reverse the entry instead.'));
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}

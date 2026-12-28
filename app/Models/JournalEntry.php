<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use App\Support\FinancialRules;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class JournalEntry extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = [
        'company_id', 'number', 'number_ym', 'number_seq', 'branch_id', 'date', 'memo', 'is_opening_balance', 'source_type', 'source_id', 'reverses_id', 'reversal_reason', 'created_by',
    ];

    protected $casts = [
        'date' => 'date',
    ];

    /**
     * A posted entry is never edited or deleted: it is reversed by an opposite entry (JournalService::reverse).
     * (Deleting a whole organization removes its entries in the database itself, which does not come through here.)
     */
    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('A posted journal entry is never edited. Reverse it instead.'));
        static::deleting(fn () => throw new \LogicException('A posted journal entry is never deleted. Reverse it instead.'));
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    public function reversedBy(): HasMany
    {
        return $this->hasMany(self::class, 'reverses_id');
    }

    public function isReversed(): bool
    {
        return $this->reversedBy()->exists();
    }

    public function totalDebits(): float
    {
        return (float) $this->lines()->sum('debit');
    }

    public function totalCredits(): float
    {
        return (float) $this->lines()->sum('credit');
    }

    // Uses the same tolerance JournalService::post() enforces when
    // an entry is created, via FinancialRules::AMOUNT_TOLERANCE —
    // see that constant's doc comment. An entry that was accepted
    // as balanced on the way in can no longer read as "unbalanced"
    // here, because both checks now share one definition of "equal".
    public function isBalanced(): bool
    {
        return FinancialRules::amountsEqual($this->totalDebits(), $this->totalCredits());
    }
}

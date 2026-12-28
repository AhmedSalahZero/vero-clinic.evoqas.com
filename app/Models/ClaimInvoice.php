<?php

namespace App\Models;

use App\Support\ClaimMath;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One invoice in a claim, and what the insurer did with it. */
class ClaimInvoice extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'claim_id', 'invoice_id', 'claimed', 'approved', 'paid', 'withheld', 'written_off', 'state', 'reason', 'sort'];

    protected $casts = ['claimed' => 'decimal:2', 'approved' => 'decimal:2', 'paid' => 'decimal:2', 'withheld' => 'decimal:2', 'written_off' => 'decimal:2'];

    public function claim(): BelongsTo
    {
        return $this->belongsTo(Claim::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return array{payable: float, rejected_left: float, outstanding: float} */
    public function balance(): array
    {
        return ClaimMath::line((float) $this->claimed, $this->approved === null ? null : (float) $this->approved, (float) $this->paid, (float) $this->written_off);
    }

    public function isOpen(): bool
    {
        return $this->state === 'open';
    }

    /** The shape ClaimMath::status() reads. */
    public function forStatus(): array
    {
        return ['state' => $this->state, 'claimed' => (float) $this->claimed, 'approved' => $this->approved === null ? null : (float) $this->approved, 'paid' => (float) $this->paid, 'written_off' => (float) $this->written_off];
    }
}

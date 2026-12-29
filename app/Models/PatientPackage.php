<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\PackageMath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A package a patient bought (numbered PK-YYYY-MM-NNNNN), created when its invoice is issued. Its value waits as unearned
 * until the sessions are given. Active, completed (all sessions given), expired (the rest recognised as revenue) or cancelled
 * (what was not used went back to the patient as credit).
 */
class PatientPackage extends Model
{
    use BelongsToCompany, BelongsToBranch;

    public const STATUSES = ['active', 'completed', 'expired', 'cancelled'];

    protected $fillable = [
        'company_id', 'branch_id', 'number', 'series_ym', 'seq', 'patient_id', 'package_id', 'invoice_id', 'invoice_line_id', 'service_id', 'name', 'name_ar', 'category',
        'sessions_total', 'sessions_used', 'value', 'discount', 'vat', 'recognized', 'released', 'status', 'sold_on', 'expires_on', 'closed_at', 'cancel_reason', 'closed_by',
    ];

    protected $casts = [
        'sessions_total' => 'integer', 'sessions_used' => 'integer', 'value' => 'decimal:2', 'discount' => 'decimal:2', 'vat' => 'decimal:2', 'recognized' => 'decimal:2',
        'released' => 'decimal:2', 'sold_on' => 'date', 'expires_on' => 'date', 'closed_at' => 'datetime',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(PackageSession::class)->orderBy('number')->orderBy('id');
    }

    public function sessionsLeft(): int
    {
        return max(0, $this->sessions_total - $this->sessions_used);
    }

    /** Still held as unearned: what has not become revenue yet (nothing once it is closed). */
    public function unearned(): float
    {
        return $this->status === 'active' ? max(0.0, round((float) $this->value - (float) $this->recognized, 2)) : 0.0;
    }

    public function isExpired(): bool
    {
        return $this->expires_on !== null && $this->expires_on->lt(today());
    }

    /** What the patient pays for the whole package: the value, less the discount, plus the VAT. */
    public function price(): float
    {
        return round((float) $this->value - (float) $this->discount + (float) $this->vat, 2);
    }

    /** How many sessions may be given now, given what has been paid on its invoice (when sessions must follow payments). */
    public function sessionsAllowed(bool $needPayment): int
    {
        $invoice = $this->invoice;

        return PackageMath::sessionsAllowed($this->sessions_total, PackageMath::paidFraction((float) $invoice->patient_share, (float) $invoice->paid_amount, (float) $invoice->credited_amount), $needPayment);
    }
}

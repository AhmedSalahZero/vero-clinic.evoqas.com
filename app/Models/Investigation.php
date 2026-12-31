<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\InvestigationFlow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One request for a laboratory test or a scan. It starts when the doctor orders it in the visit (or when the lab
 * adds it for a patient who walked in), and ends when the result is released / the report is signed.
 */
class Investigation extends Model
{
    use BelongsToCompany, BelongsToBranch;

    protected $fillable = [
        'company_id', 'branch_id', 'patient_id', 'visit_id', 'visit_order_id', 'service_id', 'kind', 'name', 'name_ar',
        'number', 'series_ym', 'seq', 'status', 'ordered_by', 'requested_at', 'started_at', 'started_by', 'released_at', 'released_by',
        'findings', 'impression', 'comment', 'has_abnormal', 'charged_at', 'invoice_id',
        'external', 'supplier_id', 'external_cost', 'external_ref', 'supplier_bill_id', 'created_by',
    ];

    protected $casts = [
        'requested_at' => 'datetime', 'started_at' => 'datetime', 'released_at' => 'datetime', 'charged_at' => 'datetime',
        'has_abnormal' => 'boolean', 'external' => 'boolean', 'external_cost' => 'decimal:2',
    ];

    public function isFinished(): bool
    {
        return InvestigationFlow::isFinished($this->kind, $this->status);
    }

    public function isOpen(): bool
    {
        return InvestigationFlow::isOpen($this->kind, $this->status);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class, 'supplier_bill_id');
    }

    /** The supplier bill that stands for this request. A cancelled one does not count. */
    public function liveBill(): ?SupplierBill
    {
        return $this->supplier_bill_id ? SupplierBill::withoutGlobalScopes()->whereKey($this->supplier_bill_id)->where('status', '!=', 'cancelled')->first() : null;
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(InvestigationResult::class)->orderBy('sort')->orderBy('id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(InvestigationFile::class)->orderBy('id');
    }
}

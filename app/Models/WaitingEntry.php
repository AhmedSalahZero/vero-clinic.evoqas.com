<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone who would like an earlier or different slot. Open until a slot is booked for them or they are removed. */
class WaitingEntry extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = ['company_id', 'patient_id', 'doctor_id', 'note', 'status', 'created_by'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** As its doctor. With any doctor, or one who works in all branches: as the person who added the patient. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->whereHas('doctor', fn (Builder $q) => $q->where('branch_id', $branch))
            ->orWhere(fn (Builder $q) => $q
                ->whereDoesntHave('doctor', fn (Builder $d) => $d->whereNotNull('branch_id'))
                ->whereDoesntHave('createdBy', fn (Builder $by) => $by->whereNotNull('branch_id')->where('branch_id', '!=', $branch)));
    }
}

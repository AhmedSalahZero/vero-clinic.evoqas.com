<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One arrival on one day, from waiting to done. */
class QueueEntry extends Model
{
    use HasFactory, BelongsToCompany, BelongsToBranch, BindsToBranch;

    /** Someone who is still in the clinic. */
    public const ACTIVE = ['waiting', 'vitals', 'inconsult', 'billing'];

    protected $fillable = [
        'company_id', 'branch_id', 'patient_id', 'doctor_id', 'service_id', 'appointment_id', 'queue_date', 'status',
        'arrived_at', 'vitals_at', 'consult_at', 'billing_at', 'done_at', 'left_at', 'created_by',
    ];

    protected $casts = [
        'queue_date' => 'date', 'arrived_at' => 'datetime', 'vitals_at' => 'datetime', 'consult_at' => 'datetime',
        'billing_at' => 'datetime', 'done_at' => 'datetime', 'left_at' => 'datetime',
    ];

    public function scopeToday(Builder $q): Builder
    {
        return $q->whereDate('queue_date', today());
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereIn('status', self::ACTIVE);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /** A doctor keeps their own patients of the day, also in another branch. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->where($this->qualifyColumn('branch_id'), $branch)->orWhereNull($this->qualifyColumn('branch_id'))
            ->orWhere($this->qualifyColumn('doctor_id'), auth()->id());
    }
}

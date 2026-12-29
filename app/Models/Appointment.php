<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** A patient booked with a doctor for a stretch of time. */
class Appointment extends Model
{
    use HasFactory, BelongsToCompany, BelongsToBranch, BindsToBranch;

    public const STATUSES  = ['booked', 'arrived', 'inconsult', 'done', 'noshow', 'cancelled'];

    /** These keep the doctor's time taken; cancelled and no-show free it. */
    public const OCCUPYING = ['booked', 'arrived', 'inconsult', 'done'];

    protected $fillable = [
        'company_id', 'branch_id', 'patient_id', 'doctor_id', 'service_id', 'starts_at', 'ends_at', 'duration_minutes',
        'status', 'notes', 'reminder', 'cancel_reason', 'cancelled_at', 'noshow_called_at', 'noshow_called_by', 'created_by',
    ];

    protected $casts = [
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'duration_minutes' => 'integer', 'reminder' => 'boolean',
        'cancelled_at' => 'datetime', 'noshow_called_at' => 'datetime',
    ];

    public function scopeOccupying(Builder $q): Builder
    {
        return $q->whereIn('status', self::OCCUPYING);
    }

    /** Starting on a given calendar day. */
    public function scopeOnDate(Builder $q, Carbon|string $date): Builder
    {
        $day = Carbon::parse($date);

        return $q->where('starts_at', '>=', $day->copy()->startOfDay())->where('starts_at', '<=', $day->copy()->endOfDay());
    }

    /** Overlaps the stretch [start, end) — touching at the edges is not an overlap. */
    public function scopeOverlapping(Builder $q, Carbon $start, Carbon $end): Builder
    {
        return $q->where('starts_at', '<', $end)->where('ends_at', '>', $start);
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

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** A doctor keeps the appointments made with them, also in another branch. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->where($this->qualifyColumn('branch_id'), $branch)->orWhereNull($this->qualifyColumn('branch_id'))
            ->orWhere($this->qualifyColumn('doctor_id'), auth()->id());
    }
}

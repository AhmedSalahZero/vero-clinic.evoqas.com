<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One consultation: from the moment the patient reaches the doctor until the doctor finishes. */
class Visit extends Model
{
    use HasFactory, BelongsToCompany, BelongsToBranch;

    protected $fillable = [
        'company_id', 'branch_id', 'patient_id', 'doctor_id', 'queue_entry_id', 'appointment_id', 'visit_date', 'status',
        'chief_complaint', 'examination', 'plan', 'follow_up_days', 'sick_leave_days', 'finished_at', 'finished_by', 'created_by', 'reopened_services',
    ];

    protected $casts = ['visit_date' => 'date', 'finished_at' => 'datetime', 'follow_up_days' => 'integer', 'sick_leave_days' => 'integer', 'reopened_services' => 'array'];

    public function isFinished(): bool
    {
        return $this->status === 'finished';
    }

    /** @return array<int, int> service id => how many the visit lists now */
    public function billableServices(): array
    {
        return $this->services()->whereNotNull('service_id')->get(['service_id', 'quantity'])->groupBy('service_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->all();
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    public function queueEntry(): BelongsTo
    {
        return $this->belongsTo(QueueEntry::class);
    }

    public function vitals(): HasOne
    {
        return $this->hasOne(VisitVital::class);
    }

    public function diagnoses(): HasMany
    {
        return $this->hasMany(VisitDiagnosis::class)->orderBy('sort')->orderBy('id');
    }

    public function prescriptions(): HasMany
    {
        return $this->hasMany(VisitPrescription::class)->orderBy('sort')->orderBy('id');
    }

    public function services(): HasMany
    {
        return $this->hasMany(VisitService::class)->orderBy('sort')->orderBy('id');
    }

    public function investigations(): HasMany
    {
        return $this->hasMany(Investigation::class)->orderBy('id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(VisitOrder::class)->orderBy('id');
    }
}

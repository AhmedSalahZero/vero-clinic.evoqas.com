<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use App\Support\Vitals;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The measurements taken before the doctor sees the patient. */
class VisitVital extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'visit_id', 'patient_id', 'bp_systolic', 'bp_diastolic', 'pulse', 'temperature', 'spo2', 'weight', 'height', 'taken_by', 'taken_at',
    ];

    protected $casts = [
        'bp_systolic' => 'integer', 'bp_diastolic' => 'integer', 'pulse' => 'integer', 'temperature' => 'decimal:1', 'spo2' => 'integer',
        'weight' => 'decimal:1', 'height' => 'integer', 'taken_at' => 'datetime',
    ];

    public function bmi(): ?float
    {
        return Vitals::bmi($this->weight === null ? null : (float) $this->weight, $this->height);
    }

    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by');
    }
}

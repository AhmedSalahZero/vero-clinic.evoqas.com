<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone who would like an earlier or different slot. Open until a slot is booked for them or they are removed. */
class WaitingEntry extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'patient_id', 'doctor_id', 'note', 'status', 'created_by'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }
}

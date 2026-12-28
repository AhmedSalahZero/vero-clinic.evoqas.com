<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One session of a package given to the patient: the day the unearned value of that session became revenue. */
class PackageSession extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'patient_package_id', 'number', 'performed_on', 'doctor_id', 'value', 'notes', 'status', 'journal_entry_id', 'created_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = ['number' => 'integer', 'performed_on' => 'date', 'value' => 'decimal:2', 'voided_at' => 'datetime'];

    public function patientPackage(): BelongsTo
    {
        return $this->belongsTo(PatientPackage::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

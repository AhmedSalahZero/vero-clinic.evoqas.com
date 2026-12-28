<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file attached to a patient. The file itself lives on the private disk, never in a public folder. */
class PatientDocument extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'patient_id', 'name', 'path', 'mime', 'size', 'uploaded_by'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}

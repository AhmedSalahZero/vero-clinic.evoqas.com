<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One period of "who pays" for a patient. Periods are never deleted or overwritten (except a stated correction). */
class PatientPayer extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'patient_id', 'payer_type', 'insurer_id', 'insurer_name', 'member_number', 'card_expiry',
        'starts_on', 'ends_on', 'note', 'changed_by',
    ];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date', 'card_expiry' => 'date'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}

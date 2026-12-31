<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** How a doctor is paid, from a start date: a percentage of the collected fees of some categories, fixed fees for some services, and/or a fixed monthly amount (paid with the salary). */
class DoctorContract extends Model
{
    use BelongsToCompany;

    /** The categories that count when nothing else is chosen: what the doctor does himself (not lab, imaging, vaccines or packages). */
    public const DEFAULT_CATEGORIES = ['cons', 'proc', 'dent', 'derm'];

    protected $fillable = ['company_id', 'user_id', 'starts_on', 'percent', 'categories', 'fixed_monthly', 'in_payroll', 'notes', 'created_by'];

    protected $casts = ['starts_on' => 'date', 'percent' => 'float', 'categories' => 'array', 'fixed_monthly' => 'float', 'in_payroll' => 'boolean'];

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function fees(): HasMany
    {
        return $this->hasMany(DoctorContractFee::class, 'contract_id');
    }

    /** The shape the calculation wants: ['percent' => ?float, 'categories' => [...], 'fees' => [service_id => fee]]. */
    public function terms(): array
    {
        return ['percent' => $this->percent, 'categories' => (array) $this->categories, 'fees' => $this->fees->pluck('fee', 'service_id')->map(fn ($f) => (float) $f)->all()];
    }
}

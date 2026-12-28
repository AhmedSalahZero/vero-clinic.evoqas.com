<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One month's payroll: a draft to review, then posted to the books (never edited again), or cancelled. */
class PayrollRun extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'number', 'series_ym', 'seq', 'month', 'status', 'rules', 'gross', 'employee_insurance', 'employer_insurance', 'income_tax', 'other_deductions', 'net', 'employer_cost',
        'entry_ids', 'posted_at', 'posted_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'created_by',
    ];

    protected $casts = [
        'rules' => 'array', 'entry_ids' => 'array', 'posted_at' => 'datetime', 'cancelled_at' => 'datetime',
        'gross' => 'float', 'employee_insurance' => 'float', 'employer_insurance' => 'float', 'income_tax' => 'float', 'other_deductions' => 'float', 'net' => 'float', 'employer_cost' => 'float',
    ];

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollLine::class, 'run_id')->orderBy('employee_name');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PayrollPayment::class, 'run_id')->orderByDesc('id');
    }
}

<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person in one payroll run: every figure of the payslip, kept as it was. */
class PayrollLine extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'run_id', 'employee_id', 'branch_id', 'department', 'employee_name', 'employee_name_ar', 'employee_code', 'job_title', 'job_title_ar', 'excluded', 'employed_days', 'month_days',
        'basic', 'allowances', 'overtime_pay', 'bonus', 'absence_deduction', 'late_deduction', 'gross', 'employee_insurance', 'employer_insurance', 'income_tax', 'tax_edited',
        'fixed_deductions', 'other_deduction', 'net', 'absent_days', 'unpaid_days', 'late_minutes', 'overtime_hours', 'note', 'items', 'paid_amount',
    ];

    protected $casts = [
        'excluded' => 'boolean', 'tax_edited' => 'boolean', 'items' => 'array',
        'basic' => 'float', 'allowances' => 'float', 'overtime_pay' => 'float', 'bonus' => 'float', 'absence_deduction' => 'float', 'late_deduction' => 'float', 'gross' => 'float',
        'employee_insurance' => 'float', 'employer_insurance' => 'float', 'income_tax' => 'float', 'fixed_deductions' => 'float', 'other_deduction' => 'float', 'net' => 'float',
        'absent_days' => 'float', 'unpaid_days' => 'float', 'overtime_hours' => 'float', 'paid_amount' => 'float',
    ];

    /** What is still to be paid to this person. */
    public function remaining(): float
    {
        return $this->excluded ? 0.0 : round(max(0, $this->net - $this->paid_amount), 2);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'run_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}

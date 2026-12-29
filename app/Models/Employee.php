<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** A member of staff. The salary is private: only the roles in SALARY_ROLES ever receive it. */
class Employee extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    public const DEPARTMENTS = ['medical', 'front', 'pharmacy', 'lab', 'admin', 'other'];

    /** Who sees and changes the file: the owner and the HR officer. The branch manager only looks (no salary). */
    public const EDITORS = ['owner', 'hr_officer'];
    public const VIEWERS = ['owner', 'hr_officer', 'branch_manager'];
    public const SALARY_ROLES = ['owner', 'hr_officer'];

    protected $fillable = [
        'company_id', 'branch_id', 'seq', 'code', 'user_id', 'name', 'name_ar', 'job_title', 'job_title_ar', 'department', 'phone', 'national_id',
        'join_date', 'end_date', 'end_reason', 'status', 'basic_salary', 'insured', 'insurance_salary', 'monthly_income_tax', 'annual_leave_days', 'notes', 'created_by',
    ];

    protected $casts = ['join_date' => 'date', 'end_date' => 'date', 'basic_salary' => 'float', 'insured' => 'boolean', 'insurance_salary' => 'float', 'monthly_income_tax' => 'float', 'annual_leave_days' => 'integer'];

    /** Next running number for the organization: EMP-0001 … Call inside a transaction. */
    public static function nextNumber(int $companyId): array
    {
        Company::query()->whereKey($companyId)->lockForUpdate()->first();

        $seq = ((int) DB::table('employees')->where('company_id', $companyId)->max('seq')) + 1;

        return [$seq, 'EMP-'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT)];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function scopeActive($q)
    {
        return $q->where('status', 'active');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class)->orderByDesc('id');
    }

    public function leaves(): HasMany
    {
        return $this->hasMany(LeaveRequest::class)->orderByDesc('starts_on');
    }

    public function payItems(): HasMany
    {
        return $this->hasMany(EmployeePayItem::class)->orderBy('sort')->orderBy('id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(AttendanceMark::class);
    }
}

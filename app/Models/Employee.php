<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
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
        'join_date', 'end_date', 'end_reason', 'away', 'status', 'basic_salary', 'insured', 'insurance_salary', 'monthly_income_tax', 'annual_leave_days', 'notes', 'created_by',
    ];

    protected $casts = ['join_date' => 'date', 'end_date' => 'date', 'away' => 'array', 'basic_salary' => 'float', 'insured' => 'boolean', 'insurance_salary' => 'float', 'monthly_income_tax' => 'float', 'annual_leave_days' => 'integer'];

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

    /** His last day before he came back the last time. Typed again as his last day, it takes that return back. */
    public function leftBefore(): ?string
    {
        $last = collect($this->away)->sortBy('from')->last();

        return $last ? Carbon::parse($last['from'])->subDay()->toDateString() : null;
    }

    /**
     * The days this person was with the clinic between two dates. More than one stretch when he left and came back.
     *
     * @return array<int, array{from: string, to: string}>
     */
    public function stretches(string $first, string $last): array
    {
        $from = max($first, $this->join_date->toDateString());
        $to   = $this->end_date ? min($last, $this->end_date->toDateString()) : $last;
        $out  = [];

        foreach (collect($this->away)->sortBy('from') as $gap) {
            $out[] = ['from' => $from, 'to' => min($to, Carbon::parse($gap['from'])->subDay()->toDateString())];
            $from  = max($from, Carbon::parse($gap['to'])->addDay()->toDateString());
        }
        $out[] = ['from' => $from, 'to' => $to];

        return array_values(array_filter($out, fn ($s) => $s['from'] <= $s['to']));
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

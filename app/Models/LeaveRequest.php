<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Leave asked for, then approved or declined. Days are WORKING days (weekly days off and official holidays are not counted). */
class LeaveRequest extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    public const TYPES = ['annual', 'casual', 'sick', 'unpaid'];

    protected $fillable = [
        'company_id', 'employee_id', 'type', 'starts_on', 'ends_on', 'days', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note',
    ];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date', 'days' => 'integer', 'decided_at' => 'datetime'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** As its employee. */
    protected function branchRule(Builder $query, int $branch): void
    {
        $query->whereHas('employee', fn (Builder $q) => $q->inMyBranch());
    }
}

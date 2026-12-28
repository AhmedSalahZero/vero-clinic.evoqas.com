<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** An exception on one day for one person: absent, late, or overtime. Nothing is stored for an ordinary day. */
class AttendanceMark extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'employee_id', 'work_date', 'status', 'late_minutes', 'overtime_hours', 'note', 'marked_by'];

    protected $casts = ['work_date' => 'date', 'late_minutes' => 'integer', 'overtime_hours' => 'float'];
}

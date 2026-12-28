<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A stretch of days a doctor is away; booking is refused on them. */
class DoctorLeave extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'user_id', 'starts_on', 'ends_on', 'reason', 'leave_request_id', 'created_by'];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date'];
}

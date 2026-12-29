<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use Illuminate\Database\Eloquent\Model;

/** Something a manager must look at — today, a cash difference at the end of a shift. Stays until someone acknowledges it. */
class Alert extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    protected $fillable = ['company_id', 'branch_id', 'kind', 'severity', 'data', 'acknowledged_by', 'acknowledged_at'];

    protected $casts = ['data' => 'array', 'acknowledged_at' => 'datetime'];
}

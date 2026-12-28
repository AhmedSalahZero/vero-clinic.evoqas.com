<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A contract, licence, ID … in an employee's file, kept privately with an optional expiry date. */
class EmployeeDocument extends Model
{
    use BelongsToCompany;

    public const TYPES = ['contract', 'license', 'id', 'certificate', 'other'];

    protected $fillable = ['company_id', 'employee_id', 'type', 'name', 'path', 'mime', 'size', 'expires_on', 'uploaded_by'];

    protected $casts = ['expires_on' => 'date', 'size' => 'integer'];
}

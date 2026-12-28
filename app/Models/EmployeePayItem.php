<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A person's usual monthly allowance (added to his pay) or fixed deduction (taken from it). */
class EmployeePayItem extends Model
{
    use BelongsToCompany;

    public const KINDS = ['allowance', 'deduction'];

    protected $fillable = ['company_id', 'employee_id', 'kind', 'name', 'name_ar', 'amount', 'sort'];

    protected $casts = ['amount' => 'float', 'sort' => 'integer'];
}

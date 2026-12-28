<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One row of a bill's payment plan: an amount and the day it is due. */
class SupplierBillInstallment extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'supplier_bill_id', 'sequence', 'due_date', 'amount'];

    protected $casts = ['due_date' => 'date', 'amount' => 'float', 'sequence' => 'integer'];
}

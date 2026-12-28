<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** How much of one person's salary a payment settled. */
class PayrollPaymentLine extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'payment_id', 'line_id', 'amount'];

    protected $casts = ['amount' => 'float'];
}

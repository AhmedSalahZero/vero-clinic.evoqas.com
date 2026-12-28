<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A fixed fee the doctor earns each time a service is done (instead of the percentage for that service). */
class DoctorContractFee extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'contract_id', 'service_id', 'fee'];

    protected $casts = ['fee' => 'float'];
}

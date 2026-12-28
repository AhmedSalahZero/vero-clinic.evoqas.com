<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A month whose VAT return was marked as filed. While it exists, nothing can be posted to the VAT accounts on a day of that month. */
class TaxFiling extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'kind', 'year', 'month', 'figures', 'filed_by', 'filed_at'];

    protected $casts = ['figures' => 'array', 'filed_at' => 'datetime'];
}

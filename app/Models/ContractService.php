<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a contract's price list. */
class ContractService extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'contract_id', 'service_id', 'price', 'covered', 'needs_approval'];

    protected $casts = ['price' => 'decimal:2', 'covered' => 'boolean', 'needs_approval' => 'boolean'];

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}

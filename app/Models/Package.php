<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the clinic sells as a prepaid bundle: a number of sessions of one service for one price (without VAT). */
class Package extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'name', 'name_ar', 'service_id', 'sessions', 'price', 'validity_days', 'is_active', 'notes'];

    protected $casts = ['sessions' => 'integer', 'price' => 'decimal:2', 'validity_days' => 'integer', 'is_active' => 'boolean'];

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}

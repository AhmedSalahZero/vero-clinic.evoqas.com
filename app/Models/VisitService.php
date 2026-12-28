<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A service performed in the visit, with its name and price as they were that day (the invoice in Phase 5 is made from these). */
class VisitService extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'visit_id', 'service_id', 'visit_order_id', 'name', 'name_ar', 'quantity', 'unit_price', 'sort'];

    protected $casts = ['quantity' => 'integer', 'unit_price' => 'decimal:2'];

    public function lineTotal(): float
    {
        return round($this->quantity * (float) $this->unit_price, 2);
    }
}

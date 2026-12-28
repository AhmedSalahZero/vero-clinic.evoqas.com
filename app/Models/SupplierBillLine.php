<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierBillLine extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'supplier_bill_id', 'category_id', 'description', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }
}

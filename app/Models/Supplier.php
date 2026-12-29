<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Someone the clinic buys from and owes money to. */
class Supplier extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'name', 'name_ar', 'phone', 'tax_number', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function bills(): HasMany
    {
        return $this->hasMany(SupplierBill::class);
    }

    /** What the clinic still owes this supplier over all its bills (for a pinned person: the bills of their branch). */
    public function owed(): float
    {
        return round((float) $this->bills()->inMyBranch()->where('status', 'posted')->selectRaw('coalesce(sum(payable - paid_amount), 0) as o')->value('o'), 2);
    }
}

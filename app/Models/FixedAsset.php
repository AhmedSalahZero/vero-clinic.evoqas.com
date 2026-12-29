<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\BindsToBranch;
use App\Support\DepreciationMath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** A piece of equipment or furniture in the register: what it cost, how long it lasts, and what has been written off. */
class FixedAsset extends Model
{
    use BelongsToCompany, BelongsToBranch, BindsToBranch;

    public const CATEGORIES = ['medical', 'furniture'];
    public const MANAGERS = ['owner', 'accountant'];

    protected $fillable = [
        'company_id', 'branch_id', 'seq', 'code', 'name', 'name_ar', 'category', 'serial_no', 'notes', 'purchase_date', 'cost', 'salvage_value', 'opening_accumulated', 'life_months', 'start_month',
        'source', 'paid_from', 'funding', 'down_payment', 'supplier_id', 'supplier_bill_id', 'loan_id', 'purchase_entry_id', 'accumulated', 'last_month', 'status', 'disposed_on', 'disposal_method', 'disposal_proceeds', 'disposal_entry_id', 'disposal_note', 'cancel_reason', 'created_by',
    ];

    protected $casts = [
        'purchase_date' => 'date', 'disposed_on' => 'date', 'cost' => 'float', 'salvage_value' => 'float', 'opening_accumulated' => 'float', 'accumulated' => 'float', 'disposal_proceeds' => 'float', 'down_payment' => 'float',
        'life_months' => 'integer', 'seq' => 'integer',
    ];

    /** Next running number for the organization: FA-0001 … Call inside a transaction. */
    public static function nextNumber(int $companyId): array
    {
        Company::query()->whereKey($companyId)->lockForUpdate()->first();

        $seq = ((int) DB::table('fixed_assets')->where('company_id', $companyId)->max('seq')) + 1;

        return [$seq, 'FA-'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT)];
    }

    /** What is still to be written off over the life: cost − salvage − what was written off before registering. */
    public function depreciable(): float
    {
        return DepreciationMath::depreciable($this->cost, $this->salvage_value, $this->opening_accumulated);
    }

    public function monthly(): float
    {
        return DepreciationMath::monthly($this->depreciable(), $this->life_months);
    }

    /** Everything written off so far, before and after registering. */
    public function totalAccumulated(): float
    {
        return round($this->opening_accumulated + $this->accumulated, 2);
    }

    public function bookValue(): float
    {
        return DepreciationMath::bookValue($this->cost, $this->opening_accumulated, $this->accumulated);
    }

    /** What would be charged to bring it up to a month. */
    public function dueUpTo(string $month): float
    {
        return $this->status === 'active' ? DepreciationMath::due($this->depreciable(), $this->life_months, $this->start_month, $month, $this->accumulated) : 0.0;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DepreciationLine::class, 'asset_id')->orderBy('id');
    }
}

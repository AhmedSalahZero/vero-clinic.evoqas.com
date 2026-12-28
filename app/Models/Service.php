<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Something the clinic does and charges for: a consultation, a procedure, a test. The starter list
 * behind appointments and the queue; Phase 5 adds insurance prices, packages and commissions to it.
 * Services are never deleted (old appointments and invoices point to them): they are switched off.
 */
class Service extends Model
{
    use HasFactory, BelongsToCompany;

    /** The categories of the prototype. */
    public const CATEGORIES = ['cons', 'proc', 'dent', 'derm', 'lab', 'rad', 'vac'];

    protected $fillable = [
        'company_id', 'seq', 'code', 'category', 'name', 'name_ar', 'price', 'cost',
        'duration_minutes', 'taxable', 'is_active', 'created_by',
    ];

    protected $casts = [
        'price'            => 'decimal:2',
        'cost'             => 'decimal:2',
        'duration_minutes' => 'integer',
        'taxable'          => 'boolean',
        'is_active'        => 'boolean',
        'seq'              => 'integer',
    ];

    /** Next running number for the organization: S01, S02 … S100. Call inside a transaction. */
    public static function nextNumber(int $companyId): array
    {
        Company::query()->whereKey($companyId)->lockForUpdate()->first();

        $seq = ((int) DB::table('services')->where('company_id', $companyId)->max('seq')) + 1;

        return [$seq, 'S'.str_pad((string) $seq, 2, '0', STR_PAD_LEFT)];
    }

    /** Profit as a share of the price, in percent; null when the cost or the price is not known. */
    public function marginPercent(): ?float
    {
        $price = (float) $this->price;

        if ($this->cost === null || $price <= 0) {
            return null;
        }

        return round(($price - (float) $this->cost) / $price * 100, 1);
    }

    /** What a lab test reports: the values with their units and normal ranges (empty for everything else). */
    public function resultFields(): HasMany
    {
        return $this->hasMany(ServiceResultField::class)->orderBy('sort')->orderBy('id');
    }
}

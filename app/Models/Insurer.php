<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An insurance company or a corporate client the clinic bills. Never deleted (old invoices and claims point
 * to it): it is switched off. What is agreed with it lives in its contracts.
 */
class Insurer extends Model
{
    use HasFactory, BelongsToCompany;

    public const TYPES = ['insurance', 'corporate'];

    protected $fillable = [
        'company_id', 'name', 'name_ar', 'type', 'credit_terms_days', 'credit_limit', 'tax_number', 'contact_name', 'phone', 'email',
        'notes', 'is_active', 'created_by',
    ];

    protected $casts = ['credit_terms_days' => 'integer', 'credit_limit' => 'decimal:2', 'is_active' => 'boolean'];

    public function contracts(): HasMany
    {
        return $this->hasMany(InsurerContract::class)->orderByDesc('starts_on')->orderByDesc('id');
    }

    /** The contract that applies on a given day: active, started, not ended. Null when there is none. */
    public function contractOn(Carbon|string $date): ?InsurerContract
    {
        $day = Carbon::parse($date)->toDateString();

        return $this->contracts()->where('is_active', true)->where('starts_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $day))->first();
    }

    public function patients(): HasMany
    {
        return $this->hasMany(Patient::class);
    }
}

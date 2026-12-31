<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use App\Support\Coverage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A contract with an insurer: its dates, the co-payment and the price list. */
class InsurerContract extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'insurer_id', 'name', 'starts_on', 'ends_on', 'copay_percent', 'unlisted_covered', 'notes', 'is_active', 'created_by',
    ];

    protected $casts = [
        'starts_on' => 'date', 'ends_on' => 'date', 'copay_percent' => 'decimal:2', 'unlisted_covered' => 'boolean', 'is_active' => 'boolean',
    ];

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ContractService::class, 'contract_id');
    }

    /** Where the contract stands today: switched_off | upcoming | active | expired. */
    public function state(?\DateTimeInterface $today = null): string
    {
        $today = ($today ? \Illuminate\Support\Carbon::instance($today) : today())->startOfDay();

        if (! $this->is_active) {
            return 'switched_off';
        }
        if ($this->starts_on->gt($today)) {
            return 'upcoming';
        }
        if ($this->ends_on !== null && $this->ends_on->lt($today)) {
            return 'expired';
        }

        return 'active';
    }

    /**
     * What this contract says about one service: the price to charge, whether it is covered, and whether it needs
     * the insurer's approval first. Falls back to the standard price (the service's own, unless another is given) and the contract's rule for unlisted services.
     *
     * @return array{price: float, covered: bool, needs_approval: bool, listed: bool}
     */
    public function termsFor(Service $service, ?ContractService $line = null, ?float $standard = null): array
    {
        $line ??= $this->lines()->where('service_id', $service->id)->first();

        return Coverage::terms($standard ?? (float) $service->price, $line ? [
            'price' => $line->price === null ? null : (float) $line->price, 'covered' => (bool) $line->covered, 'needs_approval' => (bool) $line->needs_approval,
        ] : null, (bool) $this->unlisted_covered);
    }
}

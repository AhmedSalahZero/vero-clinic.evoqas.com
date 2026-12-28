<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an organization's subscription history: when the Super Admin
 * created it, renewed it or changed the users / price. Written once, never
 * edited — it is the payment history of the organization.
 */
class SubscriptionRenewal extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'company_id', 'kind', 'previous_ends_at', 'ends_at',
        'max_users', 'price_per_user', 'recorded_by', 'created_at',
    ];

    protected $casts = [
        'previous_ends_at' => 'date',
        'ends_at'          => 'date',
        'max_users'        => 'integer',
        'price_per_user'   => 'decimal:2',
        'created_at'       => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

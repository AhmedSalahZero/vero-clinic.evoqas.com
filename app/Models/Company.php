<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    use HasFactory;

    // ── Fillable ───────────────────────────────────────────────
    protected $fillable = [
        'name',
        'name_ar',
        'currency',
        'created_by',
        'is_active',
        'max_users',
        'price_per_user',
        'subscription_ends_at',
        'expiry_notified_at',
        'clinic_type',
        'features',
        'commercial_register',
        'tax_number',
        'phone',
        'email',
        'country',
        'settings',
        'setup_completed_at',
    ];

    // ── Casts ─────────────────────────────────────────────────
    protected $casts = [
        'is_active'               => 'boolean',
        'max_users'               => 'integer',
        'price_per_user'          => 'decimal:2',
        'subscription_ends_at'    => 'date',
        'expiry_notified_at'      => 'datetime',
        'features'                => 'array',
        'settings'                => 'array',
        'setup_completed_at'      => 'datetime',
    ];

    /** Accounting & tax choices a clinic can change, with their starting values. */
    public const DEFAULT_SETTINGS = [
        'vat_rate'          => 14,        // %
        'wht_sales'         => 1,         // % withheld by customers
        'wht_purchases'     => 1,         // % we withhold from suppliers
        'rounding'          => 'two',     // two | whole
        'fiscal_year_start' => 1,         // month number, 1 = January
        'posting_mode'      => 'auto',    // auto | manual
        'period_lock'       => 'monthly', // monthly | quarterly
        'discount_limit_staff'   => 10,   // % of an invoice that reception, cashiers and accountants may discount without approval
        'discount_limit_manager' => 30,   // % a branch manager may; the Organization Admin may give any
        'packages_need_payment'  => true,  // a package paid for in part gives only the sessions the payments cover
        'refund_limit_staff'     => 500,  // the most the front desk may give back at once; the admin, managers and accountants have no limit
        'extra_currencies'  => [],        // codes of the additional currencies the organization uses (the main one is `currency`)
        'currency_rates'    => [],        // the last exchange rate used for each of them: ["USD" => 50.0]
        'default_language'  => 'en',
    ];

    /** The name for a page, a file or an email in this language. */
    public function nameIn(string $locale): string
    {
        return $locale === 'ar' && $this->name_ar ? $this->name_ar : $this->name;
    }

    /** One setting, falling back to the starting value. */
    public function setting(string $key, mixed $default = null): mixed
    {
        return ($this->settings ?? [])[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /** All settings with the starting values filled in. */
    public function allSettings(): array
    {
        return array_replace(self::DEFAULT_SETTINGS, $this->settings ?? []);
    }

    // ── Subscription ─────────────────────────────────────────────
    //
    //  No plans. The Super Admin sets, per organization: how many users it
    //  has bought (max_users), the price of one user per month
    //  (price_per_user) and the date the subscription ends
    //  (subscription_ends_at). The modules it gets are the feature
    //  switches. Everything below reads only those values.
    //
    //  An organization can be switched off two different ways and the
    //  app keeps them apart, because what the customer has to do differs:
    //  is_active = false is an administrative suspension (contact
    //  support), a passed subscription_ends_at is a billing matter
    //  (renew). Both are enforced in User::accessDenialReason().
    //
    //  subscription_ends_at = null means "never ends".

    /** How many active users the organization may have (null = no limit). */
    public function userLimit(): ?int
    {
        return $this->max_users;
    }

    /** What the organization pays each month: users bought × price per user. */
    public function monthlyTotal(): float
    {
        return round(((int) ($this->max_users ?? 0)) * (float) $this->price_per_user, 2);
    }

    /**
     * The subscription has ended — nobody in the organization can sign in.
     * The end date itself is still a working day: access stops after it.
     */
    public function hasLapsed(): bool
    {
        return $this->subscription_ends_at !== null
            && $this->subscription_ends_at->copy()->endOfDay()->isPast();
    }

    /**
     * Whole days left until the end date (0 on the last day), or null when
     * the subscription never ends. Never negative.
     */
    public function daysUntilExpiry(): ?int
    {
        if ($this->subscription_ends_at === null) {
            return null;
        }

        return max(0, (int) now()->startOfDay()->diffInDays($this->subscription_ends_at->copy()->startOfDay(), false));
    }

    /**
     * Inside the warning window — drives both the in-app banner and
     * the reminder email.
     */
    public function isExpiringSoon(): bool
    {
        $days = $this->daysUntilExpiry();

        return $days !== null
            && ! $this->hasLapsed()
            && $days <= (int) config('subscription.notify_days_before', 7);
    }

    // ── Relationships ─────────────────────────────────────────

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /** The history of this organization's subscription (created, renewed, changed). */
    public function renewals(): HasMany
    {
        return $this->hasMany(SubscriptionRenewal::class)->orderByDesc('id');
    }

    /** Is a clinic module (inventory, lab, insurance …) switched on? */
    public function hasFeature(string $key): bool
    {
        return (bool) (($this->features ?? [])[$key] ?? false);
    }
}

<?php

namespace App\Support;

/** How big a discount a person may give by role (the limits are in Settings); anything above needs someone with a higher limit. */
final class DiscountLimits
{
    public const DEFAULT_STAFF   = 10.0;
    public const DEFAULT_MANAGER = 30.0;

    /** The most, in percent of the invoice, this role may give without approval. */
    public static function allowedPercent(string $role, ?float $staff = null, ?float $manager = null): float
    {
        return match ($role) {
            'owner', 'super_admin' => 100.0,
            'branch_manager'       => $manager ?? self::DEFAULT_MANAGER,
            default                => $staff ?? self::DEFAULT_STAFF,
        };
    }

    /** May this role give (or approve) this much? */
    public static function permits(string $role, float $percent, ?float $staff = null, ?float $manager = null): bool
    {
        return $percent <= self::allowedPercent($role, $staff, $manager) + 0.0001;
    }
}

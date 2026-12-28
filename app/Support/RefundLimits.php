<?php

namespace App\Support;

/** Who may give money back, and how much: the Organization Admin, Branch Manager and Accountant any amount; the front desk up to a limit (Settings). */
final class RefundLimits
{
    public const DEFAULT_STAFF = 500.0;

    public static function permits(string $role, float $amount, ?float $staffLimit = null): bool
    {
        if (in_array($role, ['owner', 'super_admin', 'branch_manager', 'accountant'], true)) {
            return true;
        }

        return $amount <= ($staffLimit ?? self::DEFAULT_STAFF) + 0.0001;
    }
}

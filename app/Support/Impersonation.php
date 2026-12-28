<?php

namespace App\Support;

use App\Models\User;

/**
 * "Enter organization": the Super Admin works inside a clinic as that
 * clinic's Organization Admin, with full rights, and can exit again.
 *
 * While inside, the signed-in person is the organization's admin account and
 * the session remembers who is really behind it (the Super Admin). Everything
 * that needs to know — the banner, the audit trail, the subscription check —
 * asks this one class.
 */
class Impersonation
{
    public const SESSION_KEY = 'impersonator_id';

    /** The Super Admin behind the current session, or null when nobody is being impersonated. */
    public static function impersonator(): ?User
    {
        $id = session(self::SESSION_KEY);

        if (! $id) {
            return null;
        }

        $user = auth()->user();

        // The marker only means something while a clinic account is signed in.
        if (! $user || $user->isSuperAdmin()) {
            return null;
        }

        return User::query()
            ->whereKey($id)
            ->where('role', \App\Enums\UserRole::SuperAdmin->value)
            ->where('is_active', true)
            ->first();
    }

    public static function active(): bool
    {
        return self::impersonator() !== null;
    }
}

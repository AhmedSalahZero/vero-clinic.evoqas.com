<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Support\Facades\Password;
use Throwable;

/**
 * How a new person gets their first password.
 *
 *  · While e-mail verification is OFF (testing): the person who creates the
 *    account types the password and the account works at once.
 *  · When e-mail verification is ON (production): nobody types a password;
 *    the person receives an invitation e-mail and chooses their own.
 *
 * One switch decides it — AUTH_EMAIL_VERIFICATION_ENABLED in the .env file.
 */
class UserInvitations
{
    /** True when the creator types the password (verification off). */
    public static function creatorTypesPassword(): bool
    {
        return ! config('auth_verification.enabled');
    }

    /** Email the "choose your password" link. A mail failure never loses the account. */
    public static function send(User $user): bool
    {
        try {
            $company = $user->company;
            $user->notify(new InvitationNotification(
                Password::broker()->createToken($user),
                $user->language === 'ar' && $company->name_ar ? $company->name_ar : $company->name,
                config('clinic.roles.'.$user->role.'.'.($user->language === 'ar' ? 'ar' : 'en')),
            ));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}

<?php

namespace App\Services;

use App\Models\Company;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The one place that changes an organization's subscription terms (users bought, price per user,
 * end date): used by the Subscriptions screen and by "Edit organization", so both behave the same —
 * same history line, same activity record, same reminder reset.
 */
class SubscriptionService
{
    /**
     * @return string|null  'renewed' (end date moved later), 'changed' (users, price or an earlier
     *                      end date), or null when nothing changed
     */
    public static function apply(Company $company, int $users, float|int|string $price, string $endsAt, ?User $by): ?string
    {
        $previous = $company->subscription_ends_at;
        $newEnd   = Carbon::parse($endsAt)->startOfDay();

        $endChanged   = $previous === null || ! $newEnd->equalTo($previous);
        $termsChanged = (int) $company->max_users !== $users || (float) $company->price_per_user !== (float) $price;

        if (! $endChanged && ! $termsChanged) {
            return null;
        }

        $company->forceFill([
            'max_users'            => $users,
            'price_per_user'       => $price,
            'subscription_ends_at' => $newEnd->toDateString(),
        ]);
        // A new end date starts the countdown reminders afresh.
        if ($endChanged) {
            $company->expiry_notified_at = null;
        }
        $company->save();

        $kind = ($previous === null || $newEnd->gt($previous)) ? 'renewed' : 'changed';

        SubscriptionRenewal::create([
            'company_id'       => $company->id,
            'kind'             => $kind,
            'previous_ends_at' => $previous,
            'ends_at'          => $newEnd->toDateString(),
            'max_users'        => $company->max_users,
            'price_per_user'   => $company->price_per_user,
            'recorded_by'      => $by?->id,
            'created_at'       => now(),
        ]);

        Audit::record(
            "subscription.{$kind}",
            ucfirst($kind)." subscription of {$company->name}: {$company->max_users} users × {$company->price_per_user}, until {$newEnd->toDateString()}",
            $company,
            ['users' => $company->max_users, 'price_per_user' => (float) $company->price_per_user, 'ends_at' => $newEnd->toDateString(), 'previous_ends_at' => $previous?->toDateString()],
            $company->id
        );

        return $kind;
    }
}

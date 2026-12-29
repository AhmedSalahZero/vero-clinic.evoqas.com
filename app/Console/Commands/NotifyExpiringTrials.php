<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Notifications\TrialEndingNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

// ══════════════════════════════════════════════════════════════════
//  Vero Clinics — NotifyExpiringTrials
//
//  `php artisan subscriptions:notify-expiring` — scheduled daily in
//  routes/console.php, never run by hand.
//
//  Emails every Organization Admin whose subscription ends within the
//  warning window, so nobody first learns their access has stopped by
//  being locked out. Two guards keep it from becoming spam:
//
//    • expiry_notified_at, so a company in its final week is not
//      emailed every single morning.
//    • only Organization Admins are written to — an employee can't renew
//      anything, so telling them would just be noise.
//
//  Runs unauthenticated from the scheduler, which means the
//  BelongsToCompany global scope is inert and every company is
//  visible. That is exactly what this command needs.
// ══════════════════════════════════════════════════════════════════
class NotifyExpiringTrials extends Command
{
    protected $signature = 'subscriptions:notify-expiring';

    protected $description = 'Email Organization Admins whose subscription is about to end';

    public function handle(): int
    {
        $windowDays  = (int) config('subscription.notify_days_before', 7);
        $repeatAfter = (int) config('subscription.notify_again_after_days', 3);

        $companies = Company::query()
            ->where('is_active', true)
            ->whereNotNull('subscription_ends_at')
            ->whereDate('subscription_ends_at', '>=', today())
            ->whereDate('subscription_ends_at', '<=', today()->addDays($windowDays))
            ->where(function ($query) use ($repeatAfter) {
                $query->whereNull('expiry_notified_at')
                    ->orWhere('expiry_notified_at', '<=', now()->subDays($repeatAfter));
            })
            ->get();

        $emailed = 0;

        foreach ($companies as $company) {
            $admins = User::query()
                ->where('company_id', $company->id)
                ->where('role', UserRole::Owner->value)
                ->where('is_active', true)
                ->whereNotNull('email_verified_at')
                ->get();

            if ($admins->isEmpty()) {
                $this->warn("Company #{$company->id} has no verified admin to notify.");

                continue;
            }

            $daysLeft = $company->daysUntilExpiry();
            $sent     = false;

            foreach ($admins as $admin) {
                try {
                    $admin->notifyNow(new TrialEndingNotification($company, $daysLeft));
                    $emailed++;
                    $sent = true;
                } catch (\Throwable $e) {
                    // One bad address must not stop the whole run.
                    Log::error('Subscription reminder failed', [
                        'company_id' => $company->id,
                        'user_id'    => $admin->id,
                        'error'      => $e->getMessage(),
                    ]);
                }
            }

            // nobody could be written to: try again tomorrow
            if ($sent) {
                $company->forceFill(['expiry_notified_at' => now()])->save();
            }
        }

        $this->info("Subscription reminders: emailed {$emailed} admin(s) across {$companies->count()} company(ies).");

        return self::SUCCESS;
    }
}

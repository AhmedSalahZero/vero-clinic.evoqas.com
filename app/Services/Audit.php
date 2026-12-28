<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Support\Impersonation;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Writes the activity record. A failure to write the record must never
 * stop the real work (inviting a user, saving settings), so errors are
 * reported to the log and swallowed.
 */
class Audit
{
    /**
     * @param  string      $event       e.g. "user.invited" (see lang ev_* keys)
     * @param  string      $description plain-English fallback line
     * @param  Model|null  $subject     what the action was about
     * @param  array       $props       small facts worth keeping (old/new values, names)
     * @param  int|null    $companyId   defaults to the signed-in user's clinic
     */
    public static function record(string $event, string $description, ?Model $subject = null, array $props = [], ?int $companyId = null): void
    {
        try {
            $user = auth()->user();

            // Inside "Enter organization" the line is written in the name of the
            // Super Admin who really did it, and marked, so the organization's own
            // admin can see exactly what the platform did in their books.
            $platform = Impersonation::impersonator();
            if ($platform) {
                $props['by_platform_admin'] = true;
                $description .= ' (platform admin)';
            }

            AuditLog::create([
                'company_id'   => $companyId ?? $user?->company_id,
                'user_id'      => $platform?->id ?? $user?->id,
                'event'        => $event,
                'description'  => mb_substr($description, 0, 500),
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id'   => $subject?->getKey(),
                'properties'   => $props ?: null,
                'ip'           => request()?->ip(),
                'created_at'   => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}

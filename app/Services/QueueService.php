<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\QueueEntry;
use App\Support\QueueFlow;

/** Moves a patient one step on in today's queue, keeping the linked appointment in step. Used by the queue and by "finish visit". */
class QueueService
{
    /** @return string the stage the patient is now in */
    public static function advance(QueueEntry $entry): string
    {
        $next  = QueueFlow::next($entry->status);
        $stamp = ['vitals' => 'vitals_at', 'inconsult' => 'consult_at', 'billing' => 'billing_at', 'done' => 'done_at'][$next];

        $entry->update(['status' => $next, $stamp => now()]);

        if ($entry->appointment_id) {
            Appointment::query()->whereKey($entry->appointment_id)->whereIn('status', ['arrived', 'inconsult'])->update(['status' => QueueFlow::appointmentStatus($next)]);
        }

        return $next;
    }
}

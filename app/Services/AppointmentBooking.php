<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Models\User;
use App\Support\Booking;
use App\Support\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Can this doctor see this patient at this time? One place answers it for the booking window (live),
 * for saving, and for rescheduling.
 *
 * Reasons a time is refused (each has a message in both languages, ap_problem_*):
 *   past          the time has already gone
 *   on_leave      the doctor is away that day
 *   day_off       the doctor does not work that weekday
 *   outside_hours the visit would start before or end after the working hours (or run into the break)
 *   doctor_busy   the doctor already has someone then
 *   patient_busy  the patient already has an appointment then (with any doctor)
 */
class AppointmentBooking
{
    /** The doctor's saved calendar settings, or the default week for an old doctor without any. */
    public static function profileFor(User $doctor): DoctorProfile
    {
        return $doctor->doctorProfile ?? new DoctorProfile([
            'company_id' => $doctor->company_id, 'user_id' => $doctor->id, 'color' => 'c1', 'slot_minutes' => 20, 'schedule' => Schedule::defaults(),
        ]);
    }

    /** The working stretches of the doctor on a date: none on a day off or on leave. */
    public static function windowsFor(User $doctor, Carbon $date): array
    {
        $profile = self::profileFor($doctor);

        return $profile->isOnLeave($date) ? [] : Schedule::windows($profile->dayFor($date));
    }

    /** @return string[] codes, empty when the time can be booked */
    public static function problems(User $doctor, Carbon $start, int $duration, ?Patient $patient = null, ?int $exceptId = null): array
    {
        $end      = $start->copy()->addMinutes($duration);
        $problems = [];

        if ($start->lt(now()->startOfMinute())) {
            $problems[] = 'past';
        }

        $profile = self::profileFor($doctor);

        if ($profile->isOnLeave($start)) {
            $problems[] = 'on_leave';
        } else {
            $windows = Schedule::windows($profile->dayFor($start));

            if ($windows === []) {
                $problems[] = 'day_off';
            } else {
                $from = $start->hour * 60 + $start->minute;

                if (! Booking::fits($windows, $from, $from + $duration)) {
                    $problems[] = 'outside_hours';
                }
            }
        }

        $others = fn () => Appointment::query()->occupying()->overlapping($start, $end)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId));

        if ($others()->where('doctor_id', $doctor->id)->exists()) {
            $problems[] = 'doctor_busy';
        }

        if ($patient && $others()->where('patient_id', $patient->id)->exists()) {
            $problems[] = 'patient_busy';
        }

        return $problems;
    }

    /** How many appointments are still booked with a doctor from now on, or on these days: whoever closes the days has to call the patients. */
    public static function stillBooked(int $doctorId, ?string $from = null, ?string $to = null): int
    {
        return self::upcoming()->where('doctor_id', $doctorId)
            ->when($from, fn ($q) => $q->where('starts_at', '>=', $from.' 00:00:00'))->when($to, fn ($q) => $q->where('starts_at', '<=', $to.' 23:59:59'))->count();
    }

    /** How many appointments are still booked in a branch from now on. */
    public static function stillBookedIn(int $branchId): int
    {
        return self::upcoming()->where('branch_id', $branchId)->count();
    }

    /** How many appointments a doctor still has that do not fit the working week as it is now saved. */
    public static function outsideWeek(User $doctor): int
    {
        $profile = self::profileFor($doctor);

        return self::upcoming()->where('doctor_id', $doctor->id)->get(['starts_at', 'duration_minutes'])
            ->reject(function (Appointment $a) use ($profile) {
                $from = $a->starts_at->hour * 60 + $a->starts_at->minute;

                return Booking::fits(Schedule::windows($profile->dayFor($a->starts_at)), $from, $from + $a->duration_minutes);
            })->count();
    }

    private static function upcoming(): Builder
    {
        return Appointment::query()->where('status', 'booked')->where('starts_at', '>=', now());
    }

    /** Start times (HH:MM) that are still free on a date for a visit of `$duration` minutes. */
    public static function freeSlots(User $doctor, Carbon $date, int $duration, ?Patient $patient = null, ?int $exceptId = null): array
    {
        $windows = self::windowsFor($doctor, $date);

        if ($windows === [] || $date->copy()->startOfDay()->lt(today())) {
            return [];
        }

        $minutes = fn (Carbon $c) => $c->hour * 60 + $c->minute;
        $busy    = [];

        $taken = Appointment::query()->occupying()->onDate($date)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->where(fn ($q) => $q->where('doctor_id', $doctor->id)->when($patient, fn ($w) => $w->orWhere('patient_id', $patient->id)))
            ->get(['starts_at', 'ends_at']);

        foreach ($taken as $a) {
            $busy[] = [$minutes($a->starts_at), $minutes($a->ends_at)];
        }

        $notBefore = $date->isToday() ? $minutes(now()) + (now()->second > 0 ? 1 : 0) : 0;

        return Booking::freeStarts($windows, (int) self::profileFor($doctor)->slot_minutes, $duration, $busy, $notBefore);
    }
}

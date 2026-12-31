<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\DoctorLeave;
use App\Models\User;
use App\Rules\Day;
use App\Services\AppointmentBooking;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The days a doctor is away. Booking is refused on them. Organization Admin only (it lives on the user page). */
class DoctorLeaveController extends Controller
{
    public function store(Request $request, User $user): RedirectResponse
    {
        $this->doctor($user);

        $data = $request->validate([
            'starts_on' => ['required', 'date', new Day],
            'ends_on'   => ['required', 'date', new Day, 'after_or_equal:starts_on'],
            'reason'    => ['nullable', 'string', 'max:150'],
        ]);

        DoctorLeave::create($data + ['company_id' => $user->company_id, 'user_id' => $user->id, 'created_by' => auth()->id()]);

        Audit::record('doctor.leave_added', "Leave for {$user->name}: {$data['starts_on']} → {$data['ends_on']}", $user, $data);

        $booked = AppointmentBooking::stillBooked($user->id, $data['starts_on'], $data['ends_on']);

        return $booked ? back()->with('warning', __('ui.ds_leave_booked', ['n' => $booked])) : back()->with('success', __('ui.ds_leave_added'));
    }

    public function destroy(User $user, DoctorLeave $leave): RedirectResponse
    {
        $this->doctor($user);
        abort_unless($leave->user_id === $user->id, 404);

        abort_unless(DoctorLeave::query()->whereKey($leave->id)->delete(), 404);         // two presses at once: only one removes it

        Audit::record('doctor.leave_removed', "Leave removed for {$user->name}", $user, ['starts_on' => $leave->starts_on->toDateString(), 'ends_on' => $leave->ends_on->toDateString()]);

        return back()->with('success', __('ui.ds_leave_removed'));
    }

    /** Only a doctor of the signed-in admin's own organization. */
    private function doctor(User $user): void
    {
        abort_unless($user->company_id === auth()->user()->company_id && $user->isPracticing(), 404);
    }
}

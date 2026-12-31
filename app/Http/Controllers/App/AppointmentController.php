<?php

namespace App\Http\Controllers\App;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use App\Models\WaitingEntry;
use App\Services\Audit;
use App\Services\AppointmentBooking;
use App\Support\Branches;
use App\Support\OneAtATime;
use App\Support\Schedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Appointments: the day calendar (a column per doctor), the week summary, booking with live checks of
 * the doctor's hours, leave and other bookings, rescheduling, cancelling, no-shows and the waiting list.
 */
class AppointmentController extends Controller
{
    public function index(Request $request): Response
    {
        $user   = auth()->user();
        $branch = Branches::current();
        $date   = $this->dateFrom($request->query('date'));
        $view   = $request->query('view') === 'week' ? 'week' : 'day';

        $dayAppointments = Appointment::query()
            ->with(['patient:id,code,name,name_ar,phone,payer_type,insurer_name', 'service:id,name,name_ar,is_active', 'branch:id,name,name_ar,is_active'])
            ->onDate($date)->where('status', '!=', 'cancelled')
            ->inCurrentBranch()
            ->orderBy('starts_at')->get();

        $doctors = $this->doctors($branch, $dayAppointments->pluck('doctor_id')->unique()->all());

        // The hours shown: the working hours of the doctors on this date and any appointment outside them.
        $from = 9;
        $to   = 17;
        $starts = [];
        $ends   = [];
        foreach ($doctors as $d) {
            foreach ($d['windows'] as [$a, $b]) {
                $starts[] = Schedule::minutes($a);
                $ends[]   = Schedule::minutes($b);
            }
        }
        foreach ($dayAppointments as $a) {
            $starts[] = $a->starts_at->hour * 60 + $a->starts_at->minute;
            $ends[]   = $a->ends_at->hour * 60 + $a->ends_at->minute ?: 24 * 60;
        }
        if ($starts) {
            $from = (int) floor(min($starts) / 60);
            $to   = (int) ceil(max($ends) / 60);
        }
        $to = max($to, $from + 1);

        $weekStart = $date->copy()->startOfWeek(Carbon::SATURDAY);
        $week      = $view === 'week' ? $this->weekCounts($doctors, $weekStart) : null;

        $noshows = Appointment::query()->with(['patient:id,code,name,name_ar,phone,payer_type,insurer_name', 'doctor:id,name'])
            ->onDate($date)->where('status', 'noshow')
            ->inCurrentBranch()->orderBy('starts_at')->get();

        $waiting = WaitingEntry::query()->inMyBranch()->with(['patient:id,code,name,name_ar,phone,payer_type,insurer_name', 'doctor:id,name,branch_id,is_active'])
            ->where('status', 'open')->orderBy('id')->limit(30)->get();

        $prefill = null;
        if ($request->filled('patient') && ($p = Patient::query()->find((int) $request->query('patient')))) {
            $prefill = $this->patientRow($p);
        }

        return Inertia::render('Appointments/Index', [
            'date'      => $date->toDateString(),
            'today'     => today()->toDateString(),
            'view'      => $view,
            'week_days' => collect(range(0, 6))->map(fn ($i) => ['date' => $weekStart->copy()->addDays($i)->toDateString(), 'dow' => $weekStart->copy()->addDays($i)->dayOfWeek])->all(),
            'doctors'   => $doctors,
            'hours'     => ['from' => $from, 'to' => $to],
            'appointments' => $dayAppointments->map(fn (Appointment $a) => $this->row($a))->values(),
            'week'      => $week,
            'noshows'   => $noshows->map(fn (Appointment $a) => [
                'id' => $a->id, 'time' => $a->starts_at->format('H:i'), 'called' => $a->noshow_called_at !== null, 'elsewhere' => Branches::elsewhere($a->branch_id),
                'patient' => $this->patientRow($a->patient), 'doctor_id' => $a->doctor_id,
                'doctor' => ['name' => $a->doctor?->name, 'name_ar' => $a->doctor?->name_ar],
            ])->values(),
            'waiting'   => $waiting->map(fn (WaitingEntry $w) => [
                'id' => $w->id, 'note' => $w->note, 'doctor_id' => $w->doctor_id,
                'patient' => $this->patientRow($w->patient),
                'doctor' => $w->doctor ? ['id' => $w->doctor->id, 'name' => $w->doctor->name, 'name_ar' => $w->doctor->name_ar, 'branch_id' => $w->doctor->branch_id, 'bookable' => $w->doctor->is_active] : null,
            ])->values(),
            'services'  => Service::query()->where('is_active', true)->orderBy('seq')->get(['id', 'code', 'name', 'name_ar', 'duration_minutes'])->values(),
            'branch_list' => Branches::choices(),
            'branch_locked' => Branches::pinned() !== null,
            'current_branch' => $branch ?: null,
            'insurance_on' => (bool) $user->company->hasFeature('insurance'),
            'can_checkin' => \App\Support\Navigation::allows($user, 'queue'),
            'prefill'   => $prefill,
        ]);
    }

    // ── booking ─────────────────────────────────────────────────────────

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $appointment = OneAtATime::run(auth()->user()->company_id, function () use ($data) {   // two people booking the same minute, or the same patient, cannot both succeed
            $doctor  = User::query()->whereKey($data['doctor_id'])->lockForUpdate()->firstOrFail();
            $patient = Patient::query()->findOrFail($data['patient_id']);
            $start   = $data['start'];

            $this->refuseIfNotFree($doctor, $start, $data['duration_minutes'], $patient, null);

            return Appointment::create([
                'company_id' => $doctor->company_id, 'branch_id' => $this->openBranch($this->branchFor($data, $doctor)),
                'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'service_id' => $data['service_id'] ?? null,
                'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($data['duration_minutes']),
                'duration_minutes' => $data['duration_minutes'], 'status' => 'booked',
                'notes' => $data['notes'] ?? null, 'reminder' => (bool) ($data['reminder'] ?? true), 'created_by' => auth()->id(),
            ]);
        });

        // A person from the waiting list who gets a slot leaves the list.
        if (! empty($data['waiting_id'])) {
            WaitingEntry::query()->inMyBranch()->whereKey($data['waiting_id'])->where('patient_id', $appointment->patient_id)->where('status', 'open')->update(['status' => 'booked']);
        }

        Audit::record('appointment.booked', "Booked {$appointment->patient->code} on {$appointment->starts_at->format('Y-m-d H:i')}", $appointment, [
            'doctor_id' => $appointment->doctor_id, 'at' => $appointment->starts_at->toDateTimeString(), 'minutes' => $appointment->duration_minutes,
        ]);

        return redirect()->route('appointments.index', ['date' => $appointment->starts_at->toDateString()])->with('success', __('ui.ap_booked'));
    }

    public function update(Request $request, Appointment $appointment): RedirectResponse
    {
        abort_unless($appointment->status === 'booked', 422, __('ui.ap_only_booked'));

        $data = $this->validated($request, $appointment);
        $from = $appointment->starts_at->toDateTimeString();
        $was  = $appointment->branch;

        OneAtATime::run($appointment->company_id, function () use ($data, $appointment) {
            $appointment->refresh();
            abort_unless($appointment->status === 'booked', 422, __('ui.ap_only_booked'));
            $doctor  = User::query()->whereKey($data['doctor_id'])->lockForUpdate()->firstOrFail();
            $patient = $appointment->patient;
            $start   = $data['start'];

            // the hour is asked about only when it changes: a note can be written also after the hour has started
            if ($doctor->id !== $appointment->doctor_id || ! $start->equalTo($appointment->starts_at) || (int) $data['duration_minutes'] !== $appointment->duration_minutes) {
                $this->refuseIfNotFree($doctor, $start, $data['duration_minutes'], $patient, $appointment->id);
            }

            $appointment->update([
                // a pinned person moves the time and the booking stays in its branch, unless it goes to another doctor of one branch
                'branch_id' => Branches::pinned() !== null && $appointment->branch_id !== null && ($doctor->id === $appointment->doctor_id || $doctor->branch_id === null) ? $appointment->branch_id : $this->openBranch($this->branchFor($data, $doctor), $appointment->branch_id),
                'doctor_id' => $doctor->id, 'service_id' => $data['service_id'] ?? null,
                'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($data['duration_minutes']), 'duration_minutes' => $data['duration_minutes'],
                'notes' => $data['notes'] ?? null, 'reminder' => (bool) ($data['reminder'] ?? true),
            ]);
        });

        $branch = $appointment->branch_id === $was?->id ? '' : ", {$was?->name} → {$appointment->branch()->first()?->name}";
        Audit::record('appointment.rescheduled', "Changed appointment of {$appointment->patient->code}: {$from} → {$appointment->starts_at->format('Y-m-d H:i')}{$branch}", $appointment, [
            'from' => $from, 'to' => $appointment->starts_at->toDateTimeString(), 'doctor_id' => $appointment->doctor_id,
        ]);

        return redirect()->route('appointments.index', ['date' => $appointment->starts_at->toDateString()])->with('success', __('ui.ap_saved'));
    }

    public function cancel(Request $request, Appointment $appointment): RedirectResponse
    {
        $reason = trim((string) ($request->validate(['reason' => ['nullable', 'string', 'max:200']])['reason'] ?? ''));

        OneAtATime::run($appointment->company_id, function () use ($appointment, $reason) {
            $appointment->refresh();
            abort_if($appointment->status === 'arrived', 422, __('ui.ap_cancel_arrived'));   // the queue holds the patient now
            abort_unless($appointment->status === 'booked', 422, __('ui.ap_cannot_cancel'));

            $appointment->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason === '' ? null : $reason]);
        });

        Audit::record('appointment.cancelled', "Cancelled appointment of {$appointment->patient->code} ({$appointment->starts_at->format('Y-m-d H:i')})", $appointment, ['reason' => $reason ?: null]);

        return back()->with('success', __('ui.ap_cancelled'));
    }

    public function noshow(Appointment $appointment): RedirectResponse
    {
        OneAtATime::run($appointment->company_id, function () use ($appointment) {
            $appointment->refresh();
            abort_unless($appointment->status === 'booked', 422, __('ui.ap_only_booked'));
            abort_unless($appointment->starts_at->lte(now()), 422, __('ui.ap_noshow_too_early'));

            $appointment->update(['status' => 'noshow']);
        });

        Audit::record('appointment.noshow', "No-show: {$appointment->patient->code} ({$appointment->starts_at->format('Y-m-d H:i')})", $appointment);

        return back()->with('success', __('ui.ap_noshow_marked'));
    }

    /** The follow-up call to someone who did not come was made. */
    public function called(Appointment $appointment): RedirectResponse
    {
        abort_unless($appointment->status === 'noshow', 422, __('ui.ap_only_noshow'));

        $appointment->update(['noshow_called_at' => now(), 'noshow_called_by' => auth()->id()]);

        Audit::record('appointment.called', "Called {$appointment->patient->code} after a no-show", $appointment);

        return back()->with('success', __('ui.ap_called'));
    }

    // ── waiting list ────────────────────────────────────────────────────

    public function addWaiting(Request $request): RedirectResponse
    {
        $company = auth()->user()->company;

        $data = $request->validate([
            'patient_id' => ['required', 'integer', Rule::exists('patients', 'id')->where('company_id', $company->id)],
            'doctor_id'  => ['nullable', 'integer', Rule::exists('users', 'id')->where(fn ($q) => $q->where('company_id', $company->id)->where('is_active', true)->where(fn ($w) => $w->where('role', UserRole::Doctor->value)->orWhere('sees_patients', true))->where(fn ($w) => Branches::limitPeople($w)))],
            'note'       => ['nullable', 'string', 'max:255'],
        ]);

        $entry = OneAtATime::run($company->id, function () use ($data, $company) {
            if (WaitingEntry::query()->inMyBranch()->where('status', 'open')->where('patient_id', $data['patient_id'])->where('doctor_id', $data['doctor_id'] ?? null)->exists()) {
                throw ValidationException::withMessages(['patient_id' => __('ui.ap_waiting_already')]);
            }

            return WaitingEntry::create($data + ['company_id' => $company->id, 'status' => 'open', 'created_by' => auth()->id()]);
        });

        Audit::record('waiting.added', "Added {$entry->patient->code} to the waiting list", $entry, ['doctor_id' => $entry->doctor_id]);

        return back()->with('success', __('ui.ap_waiting_added'));
    }

    public function removeWaiting(WaitingEntry $waiting): RedirectResponse
    {
        abort_unless($waiting->status === 'open', 404);

        $waiting->update(['status' => 'removed']);

        Audit::record('waiting.removed', "Removed {$waiting->patient->code} from the waiting list", $waiting);

        return back()->with('success', __('ui.ap_waiting_removed'));
    }

    // ── answers for the booking window ──────────────────────────────────

    /** Can this time be booked, and which start times are free that day? */
    public function availability(Request $request): JsonResponse
    {
        $company = auth()->user()->company;
        // the appointment being moved: its own doctor may be asked about even when nobody of this branch may book them
        $moving = is_numeric($request->input('except')) ? Appointment::query()->inMyBranch()->find((int) $request->input('except')) : null;

        $q = $request->validate([
            'doctor_id' => ['required', 'integer', Rule::exists('users', 'id')->where(fn ($q) => $q->where('company_id', $company->id)->where(fn ($w) => $w->where('role', UserRole::Doctor->value)->orWhere('sees_patients', true))->where(fn ($w) => Branches::limitPeople($w)->when($moving && Branches::pinned(), fn ($m) => $m->orWhere('users.id', $moving->doctor_id))))],
            'date'      => ['required', 'date_format:Y-m-d'],
            'time'      => ['nullable', 'date_format:H:i'],
            'duration'  => ['required', 'integer', 'min:5', 'max:480'],
            'patient_id' => ['nullable', 'integer'],
            'except'    => ['nullable', 'integer'],
        ]);

        $doctor  = User::query()->findOrFail($q['doctor_id']);
        $patient = ! empty($q['patient_id']) ? Patient::query()->find($q['patient_id']) : null;
        $date    = Carbon::createFromFormat('Y-m-d', $q['date'])->startOfDay();
        $except  = $moving?->id;

        $problems = [];
        if (! empty($q['time'])) {
            $problems = AppointmentBooking::problems($doctor, Carbon::parse("{$q['date']} {$q['time']}"), (int) $q['duration'], $patient, $except);
        }

        return response()->json([
            'ok'       => $problems === [],
            'problems' => array_map(fn ($code) => ['code' => $code, 'message' => __('ui.ap_problem_'.$code)], $problems),
            'slots'    => AppointmentBooking::freeSlots($doctor, $date, (int) $q['duration'], $patient, $except),
        ]);
    }

    /** Find a patient to book: by name, phone or number. Demographics only. */
    public function patients(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return response()->json(['patients' => []]);
        }

        // Phones are compared by their last 10 digits, so "+20 100…" and "0100…" find the same person.
        $digits = Patient::phoneInSearch($q);

        $found = Patient::query()
            ->where(function ($w) use ($q, $digits) {
                $w->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%");
                if ($digits) {
                    $w->orWhere('phone_normal', 'like', "%{$digits}%");
                }
            })
            ->orderByDesc('id')->limit(8)->get();

        return response()->json(['patients' => $found->map(fn (Patient $p) => $this->patientRow($p))->values()]);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function dateFrom(mixed $value): Carbon
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            try {
                $parsed = Carbon::createFromFormat('Y-m-d', $value)->startOfDay();

                // "2026-13-45" is not a date: PHP would roll it over to a later month.
                if ($parsed->format('Y-m-d') === $value) {
                    return $parsed;
                }
            } catch (\Throwable) {
                // fall through to today
            }
        }

        return today();
    }

    /** The doctors shown as columns: active doctors of the branch, plus anyone with an appointment that day. */
    private function doctors(int $branch, array $extraIds): array
    {
        $query = User::query()->where('company_id', auth()->user()->company_id)->with('doctorProfile')
            ->where(fn ($q) => $q->where(fn ($w) => $w->practicing()->where('is_active', true))->orWhereIn('id', $extraIds))
            ->when($branch, fn ($q) => $q->where(fn ($w) => $w->whereNull('branch_id')->orWhere('branch_id', $branch)->orWhereIn('id', $extraIds)))
            ->orderBy('name');

        $date = $this->dateFrom(request()->query('date'));
        $i = 0;

        return $query->get()->map(function (User $d) use ($date, &$i) {
            $profile = AppointmentBooking::profileFor($d);
            $leave   = $profile->isOnLeave($date);
            $windows = $leave ? [] : Schedule::windows($profile->dayFor($date));

            return [
                'id' => $d->id, 'name' => $d->name, 'name_ar' => $d->name_ar ?? null, 'branch_id' => $d->branch_id, 'is_active' => $d->is_active, 'bookable' => $d->is_active && $d->isPracticing() && Branches::allows($d->branch_id),
                'specialty' => $profile->specialty, 'specialty_ar' => $profile->specialty_ar,
                'color' => $profile->exists ? $profile->color : 'c'.((($i++) % 8) + 1), 'slot_minutes' => (int) $profile->slot_minutes,
                'windows' => $windows, 'on_leave' => $leave, 'works' => $windows !== [],
            ];
        })->values()->all();
    }

    /** Number of appointments per doctor per day for the week that starts at `$weekStart`. */
    private function weekCounts(array $doctors, Carbon $weekStart): array
    {
        $rows = Appointment::query()
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '>=', $weekStart->copy()->startOfDay())->where('starts_at', '<=', $weekStart->copy()->addDays(6)->endOfDay())
            ->inCurrentBranch()
            ->whereIn('doctor_id', array_column($doctors, 'id'))
            ->selectRaw('doctor_id, DATE(starts_at) as d, count(*) as n')->groupBy('doctor_id', 'd')->get();

        $counts = [];
        foreach ($rows as $r) {
            $counts[(int) $r->doctor_id][substr((string) $r->d, 0, 10)] = (int) $r->n;
        }

        return $counts;
    }

    private function row(Appointment $a): array
    {
        return [
            'id' => $a->id, 'doctor_id' => $a->doctor_id, 'date' => $a->starts_at->toDateString(), 'time' => $a->starts_at->format('H:i'),
            'duration' => $a->duration_minutes, 'status' => $a->status, 'notes' => $a->notes, 'reminder' => $a->reminder,
            'branch_id' => $a->branch_id, 'elsewhere' => Branches::elsewhere($a->branch_id), 'service_id' => $a->service_id,
            'branch' => $a->branch && ! $a->branch->is_active ? ['name' => $a->branch->name, 'name_ar' => $a->branch->name_ar] : null,   // no longer in the list of the window
            'service' => $a->service ? ['name' => $a->service->name, 'name_ar' => $a->service->name_ar] : null,
            'patient' => $this->patientRow($a->patient),
        ];
    }

    private function patientRow(?Patient $p): ?array
    {
        return $p ? [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'name_ar' => $p->name_ar, 'phone' => $p->phone,
            'payer_type' => $p->payer_type, 'insurer_name' => $p->insurer_name,
        ] : null;
    }

    private function validated(Request $request, ?Appointment $appointment = null): array
    {
        $company = auth()->user()->company;

        $data = $request->validate([
            'patient_id' => ['nullable', 'integer', Rule::exists('patients', 'id')->where('company_id', $company->id), Rule::requiredIf(fn () => $request->isMethod('post'))],
            'doctor_id'  => ['required', 'integer', Rule::exists('users', 'id')->where(fn ($q) => $q->where('company_id', $company->id)->where('is_active', true)->where(fn ($w) => $w->where('role', UserRole::Doctor->value)->orWhere('sees_patients', true))->where(fn ($w) => Branches::limitPeople($w)->when($appointment && Branches::pinned(), fn ($m) => $m->orWhere('users.id', $appointment->doctor_id))))],
            'service_id' => ['nullable', 'integer', Rule::exists('services', 'id')->where('company_id', $company->id)->where(fn ($q) => $q->where('is_active', true)->when($appointment?->service_id, fn ($w, $id) => $w->orWhere('id', $id)))],
            'branch_id'  => ['nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $company->id)],
            'date'       => ['required', 'date_format:Y-m-d'],
            'time'       => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:5', 'max:480'],
            'notes'      => ['nullable', 'string', 'max:1000'],
            'reminder'   => ['nullable', 'boolean'],
            'waiting_id' => ['nullable', 'integer'],
        ]);

        $data['start'] = Carbon::createFromFormat('Y-m-d H:i', $data['date'].' '.$data['time'])->startOfMinute();

        return $data;
    }

    /** The appointment's branch: the one a pinned person works in, else the one chosen, else the doctor's own, else the one being looked at, else the first. */
    private function branchFor(array $data, User $doctor): ?int
    {
        return Branches::pinned() ?? $data['branch_id'] ?? $doctor->branch_id ?? (Branches::current() ?: Branch::query()->where('is_active', true)->orderBy('id')->value('id'));
    }

    /** A branch that is switched off takes no booking; an appointment that is already there keeps it. */
    private function openBranch(?int $branchId, ?int $was = null): ?int
    {
        if ($branchId !== null && $branchId !== $was && ! Branch::query()->whereKey($branchId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['branch_id' => __('ui.ap_branch_off')]);
        }

        return $branchId;
    }

    private function refuseIfNotFree(User $doctor, Carbon $start, int $duration, ?Patient $patient, ?int $exceptId): void
    {
        $problems = AppointmentBooking::problems($doctor, $start, $duration, $patient, $exceptId);

        if ($problems) {
            throw ValidationException::withMessages([
                'time' => implode(' ', array_map(fn ($c) => __('ui.ap_problem_'.$c), $problems)),
            ]);
        }
    }
}

<?php

namespace App\Http\Controllers\App;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Visit;
use App\Models\Patient;
use App\Models\QueueEntry;
use App\Models\Service;
use App\Models\User;
use App\Services\AppointmentBooking;
use App\Services\Audit;
use App\Services\QueueService;
use App\Support\Branches;
use App\Support\OneAtATime;
use App\Support\QueueFlow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Today's queue: who has arrived and where they are — waiting, vitals, in consultation, billing, done.
 * Someone arrives by checking in an appointment or as a walk-in; one button on the card moves them on.
 */
class QueueController extends Controller
{
    public function index(Request $request): Response
    {
        $entries = QueueEntry::query()
            ->with(['patient:id,code,name,name_ar,phone', 'doctor:id,name', 'service:id,name,name_ar'])
            ->today()->where('status', '!=', 'left')
            ->inCurrentBranch()
            ->orderBy('arrived_at')->get();

        $waiting = $entries->where('status', 'waiting');
        $now     = now();

        // the bill of each person who has seen the doctor: entry id => invoice id
        $visitByEntry = Visit::query()->whereIn('queue_entry_id', $entries->pluck('id'))->pluck('id', 'queue_entry_id');
        $invoiceByVisit = Invoice::query()->inMyBranch()->whereIn('visit_id', $visitByEntry->values())->where('status', '!=', 'cancelled')->orderBy('id')->pluck('id', 'visit_id');

        $expected = Appointment::query()
            ->with(['patient:id,code,name,name_ar,phone', 'doctor:id,name', 'service:id,name,name_ar'])
            ->onDate(today())->where('status', 'booked')
            ->inCurrentBranch()
            ->orderBy('starts_at')->get();

        $prefill = null;
        if ($request->filled('checkin') && ($p = Patient::query()->find((int) $request->query('checkin')))) {
            $prefill = $this->patientRow($p);
        }

        return Inertia::render('Queue/Index', [
            'entries' => $entries->map(fn (QueueEntry $e) => [
                'id' => $e->id, 'status' => $e->status, 'arrived_at' => $e->arrived_at->toIso8601String(), 'arrived' => $e->arrived_at->format('H:i'),
                'elsewhere' => Branches::elsewhere($e->branch_id), 'walkin' => $e->appointment_id === null, 'appointment_id' => $e->appointment_id,
                'invoice_id' => ($v = $visitByEntry[$e->id] ?? null) ? ($invoiceByVisit[$v] ?? null) : null,
                'patient' => $this->patientRow($e->patient), 'doctor' => ['id' => $e->doctor_id, 'name' => $e->doctor?->name, 'name_ar' => null],
                'service' => $e->service ? ['name' => $e->service->name, 'name_ar' => $e->service->name_ar] : null,
            ])->values(),
            'tiles' => [
                'waiting'   => $waiting->count(),
                'longest'   => $waiting->map(fn ($e) => QueueFlow::waitMinutes($e->arrived_at, $now))->max() ?? 0,
                'inconsult' => $entries->where('status', 'inconsult')->count(),
                'billing'   => $entries->where('status', 'billing')->count(),
                'done'      => $entries->where('status', 'done')->count(),
            ],
            'expected' => $expected->map(fn (Appointment $a) => [
                'id' => $a->id, 'time' => $a->starts_at->format('H:i'), 'late' => $a->starts_at->lt($now->copy()->subMinutes(5)), 'elsewhere' => Branches::elsewhere($a->branch_id),
                'patient' => $this->patientRow($a->patient), 'doctor' => ['id' => $a->doctor_id, 'name' => $a->doctor?->name, 'name_ar' => null],
                'service' => $a->service ? ['name' => $a->service->name, 'name_ar' => $a->service->name_ar] : null,
            ])->values(),
            'doctors' => $this->doctors(Branches::current()),
            'services' => Service::query()->where('is_active', true)->orderBy('seq')->get(['id', 'code', 'name', 'name_ar'])->values(),
            'now' => $now->getTimestampMs(),
            'can_clinical' => \App\Support\Navigation::can(auth()->user(), 'clinical'),
            'can_invoices' => \App\Support\Navigation::allows(auth()->user(), 'invoices'),
            'prefill' => $prefill,
        ]);
    }

    /** An arrival: an appointment checked in, or a walk-in. */
    public function checkIn(Request $request): RedirectResponse
    {
        $company = auth()->user()->company;

        $data = $request->validate([
            'appointment_id' => ['nullable', 'integer', Rule::exists('appointments', 'id')->where('company_id', $company->id)],
            'patient_id'     => ['nullable', 'required_without:appointment_id', 'integer', Rule::exists('patients', 'id')->where('company_id', $company->id)],
            'doctor_id'      => ['nullable', 'required_without:appointment_id', 'integer', Rule::exists('users', 'id')->where(fn ($q) => $q->where('company_id', $company->id)->where('is_active', true)->where(fn ($w) => $w->where('role', UserRole::Doctor->value)->orWhere('sees_patients', true))->where(fn ($w) => Branches::limitPeople($w)))],
            'service_id'     => ['nullable', 'integer', Rule::exists('services', 'id')->where('company_id', $company->id)->where('is_active', true)],
        ]);

        $entry = OneAtATime::run($company->id, function () use ($data, $company) {   // so the same person cannot be put in the queue twice
            $appointment = null;
            if (! empty($data['appointment_id'])) {
                $appointment = Appointment::query()->findOrFail($data['appointment_id']);
                abort_unless(Branches::allows($appointment->branch_id), 404);
                abort_unless($appointment->status === 'booked' && $appointment->starts_at->isToday(), 422, __('ui.qu_cannot_checkin'));
            }

            $patientId = $appointment?->patient_id ?? (int) $data['patient_id'];
            $doctorId  = $appointment?->doctor_id ?? (int) $data['doctor_id'];

            if ($there = QueueEntry::query()->today()->active()->where('patient_id', $patientId)->first()) {
                // an entry of another branch is not on this person's screen, so the message says where it is
                $elsewhere = Branches::current() && $there->branch_id !== Branches::current() ? Branch::query()->find($there->branch_id) : null;
                $name = $elsewhere && app()->getLocale() === 'ar' ? ($elsewhere->name_ar ?: $elsewhere->name) : $elsewhere?->name;

                $message = $elsewhere ? __('ui.qu_already_in_branch', ['branch' => $name]) : __('ui.qu_already_in');

                // the button of a booking has no field to show the message under, so it is shown as a notice
                if ($appointment) {
                    session()->flash('error', $message);
                }

                throw ValidationException::withMessages(['patient_id' => $message]);
            }

            $doctor = User::query()->findOrFail($doctorId);

            // who is booked in a branch that was switched off since is still received; nobody new starts there
            if (! $appointment && $doctor->branch_id && ! Branch::query()->whereKey($doctor->branch_id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['doctor_id' => __('ui.qu_branch_off')]);
            }

            $entry = QueueEntry::create([
                'company_id' => $company->id,
                'branch_id' => Branches::pinned() ?? $appointment?->branch_id ?? $doctor->branch_id ?? (Branches::current() ?: Branch::query()->where('is_active', true)->orderBy('id')->value('id')),
                'patient_id' => $patientId, 'doctor_id' => $doctorId, 'service_id' => $appointment?->service_id ?? ($data['service_id'] ?? null),
                'appointment_id' => $appointment?->id, 'queue_date' => today(), 'status' => 'waiting', 'arrived_at' => now(), 'created_by' => auth()->id(),
            ]);

            $appointment?->update(['status' => QueueFlow::appointmentStatus('waiting')]);

            return $entry;
        });

        Audit::record('queue.checked_in', "Checked in {$entry->patient->code}".($entry->appointment_id ? ' (appointment)' : ' (walk-in)'), $entry, [
            'doctor_id' => $entry->doctor_id, 'walkin' => $entry->appointment_id === null,
        ]);

        // the doctor may still come, so the patient waits; the desk is told
        return AppointmentBooking::profileFor($entry->doctor)->isOnLeave(today())
            ? back()->with('warning', __('ui.qu_checked_in_leave'))
            : back()->with('success', __('ui.qu_checked_in'));
    }

    /** One step forward: waiting → vitals → in consultation → billing → done. */
    public function move(Request $request, QueueEntry $entry): RedirectResponse
    {
        // the step the person was looking at: a screen that is behind must not push the patient a second step
        $from = $request->validate(['from' => ['nullable', 'string', 'max:20']])['from'] ?? null;

        $next = OneAtATime::run($entry->company_id, function () use ($entry, $from) {
            $entry->refresh();
            abort_unless(in_array($entry->status, QueueEntry::ACTIVE, true), 422, __('ui.qu_cannot_move'));
            abort_if($from !== null && $from !== $entry->status, 422, __('ui.qu_already_moved'));

            return QueueService::advance($entry);
        });

        Audit::record('queue.moved', "{$entry->patient->code} → {$next}", $entry, ['to' => $next]);

        return back()->with('success', __('ui.qu_moved'));
    }

    /** Taken off the queue (went home, or a mistaken check-in). Only before the consultation starts. */
    public function leave(QueueEntry $entry): RedirectResponse
    {
        OneAtATime::run($entry->company_id, function () use ($entry) {
            $entry->refresh();
            abort_unless(in_array($entry->status, ['waiting', 'vitals'], true), 422, __('ui.qu_cannot_leave'));

            $entry->update(['status' => 'left', 'left_at' => now()]);

            // A mistaken check-in puts the appointment back as booked.
            if ($entry->appointment_id) {
                Appointment::query()->whereKey($entry->appointment_id)->where('status', 'arrived')->update(['status' => 'booked']);
            }
        });

        Audit::record('queue.left', "{$entry->patient->code} removed from the queue", $entry);

        return back()->with('success', __('ui.qu_left'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function doctors(int $branch): array
    {
        return User::query()->where('company_id', auth()->user()->company_id)->with('doctorProfile.leaves')->practicing()->where('is_active', true)
            ->when($branch, fn ($q) => $q->where(fn ($w) => $w->whereNull('branch_id')->orWhere('branch_id', $branch)))
            ->orderBy('name')->get()
            ->map(fn (User $d) => [
                'id' => $d->id, 'name' => $d->name, 'name_ar' => null, 'branch_id' => $d->branch_id,
                'specialty' => AppointmentBooking::profileFor($d)->specialty, 'specialty_ar' => AppointmentBooking::profileFor($d)->specialty_ar,
                'on_leave' => AppointmentBooking::profileFor($d)->isOnLeave(today()),
            ])->values()->all();
    }

    private function patientRow(?Patient $p): ?array
    {
        return $p ? [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'name_ar' => $p->name_ar, 'phone' => $p->phone,
            'payer_type' => $p->payer_type, 'insurer_name' => $p->insurer_name,
        ] : null;
    }
}

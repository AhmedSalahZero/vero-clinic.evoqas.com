<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Rules\Day;
use App\Services\AppointmentBooking;
use App\Services\AttendanceService;
use App\Services\Audit;
use App\Services\LeaveService;
use App\Services\PayrollService;
use App\Support\Branches;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Attendance and leave: a month grid where everyone is present unless marked, leave requests with approval, and the clinic's rules
 * (weekly days off, official holidays, leave allowances).
 */
class AttendanceController extends Controller
{
    public function index(Request $request): Response
    {
        $user    = auth()->user();
        $company = $user->company;
        $month   = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('month')) ? (string) $request->query('month') : today()->format('Y-m');
        $first   = Carbon::parse($month.'-01');
        $last    = $first->copy()->endOfMonth();
        $branch  = Branches::current();
        $policy  = LeaveService::policy($company);
        $off     = $policy['weekly_off'];
        $holidays = LeaveService::holidayDates($policy);

        $people = Employee::query()->whereDate('join_date', '<=', $last->toDateString())
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $first->toDateString()))
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))->orderBy('name')->get()
            ->filter(fn (Employee $e) => $e->stretches($first->toDateString(), $last->toDateString()) !== [])->values();

        $grid = AttendanceService::month($company, $people, $month);
        $marks = \App\Models\AttendanceMark::query()->whereIn('employee_id', $people->pluck('id'))->whereBetween('work_date', [$first->toDateString(), $last->toDateString()])->get()
            ->groupBy('employee_id');

        $days = [];
        for ($d = $first->copy(); $d->lessThanOrEqualTo($last); $d = $d->copy()->addDay()) {
            $days[] = ['date' => $d->toDateString(), 'day' => $d->day, 'dow' => $d->dayOfWeek, 'off' => \App\Support\LeaveMath::isOff($d->toDateString(), $off, $holidays)];
        }

        $active = Employee::query()->active()->when($branch, fn ($q) => $q->where('branch_id', $branch))->orderBy('name')->get();

        $approved = LeaveService::approvedOf((int) today()->year);

        return Inertia::render('Attendance/Index', [
            'month' => $month, 'prev' => $first->copy()->subMonth()->format('Y-m'), 'next' => $first->copy()->addMonth()->format('Y-m'),
            'days'  => $days,
            'rows'  => collect($grid)->map(fn (array $r) => [
                'id' => $r['employee']->id, 'code' => $r['employee']->code, 'name' => $r['employee']->name, 'name_ar' => $r['employee']->name_ar, 'job_title' => $r['employee']->job_title, 'job_title_ar' => $r['employee']->job_title_ar,
                'cells' => collect($r['days'])->map(fn ($c) => ['s' => $c['status'], 'l' => $c['late'], 'o' => $c['overtime']])->values()->all(),
                'marks' => $marks->get($r['employee']->id, collect())->mapWithKeys(fn ($m) => [$m->work_date->toDateString() => ['status' => $m->status, 'late' => $m->late_minutes, 'overtime' => $m->overtime_hours, 'note' => $m->note]])->all(),
                'totals' => $r['totals'],
            ])->values(),
            'leaves' => LeaveRequest::query()->inMyBranch()->with('employee:id,code,name,name_ar')
                ->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderByDesc('starts_on')->limit(40)->get()->map(fn (LeaveRequest $l) => [
                    'id' => $l->id, 'type' => $l->type, 'starts_on' => $l->starts_on->toDateString(), 'ends_on' => $l->ends_on->toDateString(), 'days' => $l->days, 'status' => $l->status,
                    'reason' => $l->reason, 'decision_note' => $l->decision_note, 'employee' => ['id' => $l->employee_id, 'code' => $l->employee?->code, 'name' => $l->employee?->name, 'name_ar' => $l->employee?->name_ar],
                ])->values(),
            'people' => $active->map(fn (Employee $e) => ['id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'name_ar' => $e->name_ar, 'balances' => LeaveService::balances($e, (int) today()->year, $company, $approved)])->values(),
            'leave_types' => LeaveRequest::TYPES,
            'rules'  => ['weekly_off' => $policy['weekly_off'], 'holidays' => $policy['holidays'], 'annual_days' => $policy['annual_days'], 'casual_days' => $policy['casual_days']],
            'today'  => today()->toDateString(),
            'tab'    => in_array($request->query('tab'), ['grid', 'leave', 'rules'], true) ? $request->query('tab') : 'grid',
            'can_mark' => in_array($user->role, AttendanceService::MARKERS, true),
            'can_decide' => in_array($user->role, LeaveService::DECIDERS, true),
            'can_rules' => in_array($user->role, AttendanceService::RULE_EDITORS, true),
        ]);
    }

    /** Mark one day: absent, late, overtime — or clear it. */
    public function mark(Request $request): RedirectResponse
    {
        $this->may(AttendanceService::MARKERS);
        $data = $request->validate([
            'employee_id'    => ['required', 'integer', Rule::exists('employees', 'id')->where('company_id', auth()->user()->company_id)],
            'date'           => ['required', 'date', new Day],
            'status'         => ['required', Rule::in(['present', 'absent'])],
            'late_minutes'   => ['nullable', 'integer', 'between:0,480'],
            'overtime_hours' => ['nullable', 'numeric', 'between:0,16'],
            'note'           => ['nullable', 'string', 'max:120'],
        ]);

        $employee = Employee::query()->inMyBranch()->findOrFail($data['employee_id']);
        $mark     = AttendanceService::mark(auth()->user(), $employee, $data['date'], $data);

        Audit::record('attendance.marked', "Attendance of {$employee->code} on {$data['date']}", $employee, ['date' => $data['date'], 'status' => $mark?->status ?? 'present', 'late' => $mark?->late_minutes ?? 0, 'overtime' => $mark?->overtime_hours ?? 0]);

        return $this->saved(__('ui.at_marked'), PayrollService::alreadyMade($employee, $data['date'], $data['date']));
    }

    /** The clinic's weekly days off, holidays and leave allowances. */
    public function rules(Request $request): RedirectResponse
    {
        $this->may(AttendanceService::RULE_EDITORS);
        $data = $request->validate([
            'weekly_off'      => ['present', 'array', 'max:6'],
            'weekly_off.*'    => ['integer', 'between:0,6', 'distinct'],
            'holidays'        => ['present', 'array', 'max:60'],
            'holidays.*.date' => ['required', 'date', new Day, 'distinct'],
            'holidays.*.name' => ['required', 'string', 'max:80'],
            'annual_days'     => ['required', 'integer', 'between:0,60'],
            'casual_days'     => ['required', 'integer', 'between:0,30'],
        ]);

        AttendanceService::saveRules(auth()->user()->company, $data);
        Audit::record('attendance.rules', 'Changed the days off, holidays and leave allowances', null, ['weekly_off' => $data['weekly_off'], 'holidays' => count($data['holidays']), 'annual' => $data['annual_days'], 'casual' => $data['casual_days']]);

        return back()->with('success', __('ui.at_rules_saved'));
    }

    // ── leave ───────────────────────────────────────────────────────────

    public function leaveStore(Request $request): RedirectResponse
    {
        $this->may(LeaveService::DECIDERS);
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('company_id', auth()->user()->company_id)],
            'type'        => ['required', Rule::in(LeaveRequest::TYPES)],
            'starts_on'   => ['required', 'date', new Day],
            'ends_on'     => ['required', 'date', new Day],
            'reason'      => ['nullable', 'string', 'max:255'],
            'approve_now' => ['nullable', 'boolean'],
        ]);

        $leave = LeaveService::request(auth()->user(), Employee::query()->inMyBranch()->findOrFail($data['employee_id']), $data, (bool) ($data['approve_now'] ?? false));
        Audit::record('leave.requested', "Leave {$leave->starts_on->toDateString()} – {$leave->ends_on->toDateString()} ({$leave->days} days)", $leave, ['type' => $leave->type, 'status' => $leave->status]);

        return $leave->status === 'approved' ? $this->saved(__('ui.lv_approved'), $this->afterLeave($leave, true)) : back()->with('success', __('ui.lv_asked'));
    }

    public function leaveApprove(Request $request, LeaveRequest $leave): RedirectResponse
    {
        $this->may(LeaveService::DECIDERS);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        LeaveService::approve($leave, auth()->user(), $data['note'] ?? null);
        Audit::record('leave.approved', "Approved leave {$leave->starts_on->toDateString()} – {$leave->ends_on->toDateString()}", $leave, ['days' => $leave->days]);

        return $this->saved(__('ui.lv_approved'), $this->afterLeave($leave, true));
    }

    public function leaveDecline(Request $request, LeaveRequest $leave): RedirectResponse
    {
        $this->may(LeaveService::DECIDERS);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        LeaveService::decline($leave, auth()->user(), $data['note'] ?? null);
        Audit::record('leave.declined', "Declined leave {$leave->starts_on->toDateString()} – {$leave->ends_on->toDateString()}", $leave, ['note' => $data['note'] ?? null]);

        return back()->with('success', __('ui.lv_declined'));
    }

    public function leaveCancel(LeaveRequest $leave): RedirectResponse
    {
        $this->may(LeaveService::DECIDERS);

        $taken = $leave->status === 'approved';
        LeaveService::cancel($leave, auth()->user());
        Audit::record('leave.cancelled', "Cancelled leave {$leave->starts_on->toDateString()} – {$leave->ends_on->toDateString()}", $leave);

        return $this->saved(__('ui.lv_cancelled'), $taken ? $this->afterLeave($leave, false) : []);
    }

    /** Saved, and what somebody still has to do about it. Only one message is shown at a time, so all of it goes in one. */
    private function saved(string $message, array $todo): RedirectResponse
    {
        return back()->with($todo ? 'warning' : 'success', $todo ? $message.'. '.implode(' ', $todo) : $message);
    }

    /** After approved leave was added or taken back: the payroll that was already made, and the patients booked with a doctor who will be away. */
    private function afterLeave(LeaveRequest $leave, bool $added): array
    {
        [$from, $to] = [$leave->starts_on->toDateString(), $leave->ends_on->toDateString()];
        $employee = Employee::query()->findOrFail($leave->employee_id);
        $booked   = $added && $employee->user_id ? AppointmentBooking::stillBooked($employee->user_id, $from, $to) : 0;

        return [...PayrollService::alreadyMade($employee, $from, $to), ...($booked ? [__('ui.lv_still_booked', ['n' => $booked])] : [])];
    }

    private function may(array $roles): void
    {
        abort_unless(in_array(auth()->user()->role, $roles, true), 403, __('errors.forbidden'));
    }
}

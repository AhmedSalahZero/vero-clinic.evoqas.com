<?php

namespace App\Services;

use App\Models\Company;
use App\Models\DoctorLeave;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Support\LeaveMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Leave: asked for, then approved or declined.
 *
 *  · Days are WORKING days: the clinic's weekly days off and official holidays are not counted (the days are fixed when the leave is asked).
 *  · Annual and casual leave come out of a yearly allowance; sick and unpaid leave have no limit. A leave across New Year is split between the years.
 *  · A person cannot have two leaves on the same day.
 *  · An approved leave of a doctor also closes his calendar (no new appointments on those days); appointments already booked are not moved.
 */
class LeaveService
{
    /** Who may ask for leave for a person and decide on it. */
    public const DECIDERS = ['owner', 'branch_manager', 'hr_officer'];

    // ── the clinic's rules (saved in the clinic's settings) ─────────────

    /** @return array{weekly_off: array<int, int>, holidays: array<int, array{date: string, name: string}>, annual_days: int, casual_days: int} */
    public static function policy(Company $company): array
    {
        return [
            'weekly_off'  => array_values(array_map('intval', (array) $company->setting('weekly_off', [5]))),
            'holidays'    => array_values((array) $company->setting('holidays', [])),
            'annual_days' => (int) $company->setting('annual_leave_days', 21),
            'casual_days' => (int) $company->setting('casual_leave_days', 6),
        ];
    }

    public static function holidayDates(array $policy): array
    {
        return array_values(array_map(fn ($h) => $h['date'], $policy['holidays']));
    }

    public static function workingDays(Company $company, string $from, string $to): int
    {
        $p = self::policy($company);

        return LeaveMath::workingDays($from, $to, $p['weekly_off'], self::holidayDates($p));
    }

    // ── balances ────────────────────────────────────────────────────────

    /** The yearly allowance of this kind of leave for this person, or null when there is no limit. */
    public static function entitlement(Employee $employee, string $type, Company $company): ?int
    {
        $p = self::policy($company);

        return match ($type) {
            'annual' => $employee->annual_leave_days ?? $p['annual_days'],
            'casual' => $p['casual_days'],
            default  => null,
        };
    }

    /** Approved working days of this kind inside a calendar year. */
    public static function used(Employee $employee, string $type, int $year, Company $company, ?int $exceptId = null): int
    {
        $rows = LeaveRequest::query()->where('employee_id', $employee->id)->where('type', $type)->where('status', 'approved')
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->whereDate('starts_on', '<=', "{$year}-12-31")->whereDate('ends_on', '>=', "{$year}-01-01")->get();

        return self::days($rows, $year, $company);
    }

    /** Working days of these requests inside a calendar year. */
    private static function days(Collection $rows, int $year, Company $company): int
    {
        $p = self::policy($company);

        return (int) $rows->sum(fn (LeaveRequest $l) => LeaveMath::daysInYear($l->starts_on->toDateString(), $l->ends_on->toDateString(), $year, $p['weekly_off'], self::holidayDates($p)));
    }

    /** Every approved leave of a year, by employee: for a list of people, so that balances() does not ask for each of them. */
    public static function approvedOf(int $year): Collection
    {
        return LeaveRequest::query()->whereIn('type', ['annual', 'casual'])->where('status', 'approved')
            ->whereDate('starts_on', '<=', "{$year}-12-31")->whereDate('ends_on', '>=', "{$year}-01-01")->get()->groupBy('employee_id');
    }

    /** @return array<string, array{entitled: int, used: int, left: int}> annual and casual, for a year */
    public static function balances(Employee $employee, int $year, Company $company, ?Collection $approved = null): array
    {
        $out = [];

        foreach (['annual', 'casual'] as $type) {
            $entitled = (int) self::entitlement($employee, $type, $company);
            $used     = $approved ? self::days($approved->get($employee->id, collect())->where('type', $type), $year, $company) : self::used($employee, $type, $year, $company);
            $out[$type] = ['entitled' => $entitled, 'used' => $used, 'left' => LeaveMath::remaining($entitled, $used)];
        }

        return $out;
    }

    // ── asking and deciding ─────────────────────────────────────────────

    /**
     * @param  array{type: string, starts_on: string, ends_on: string, reason?: ?string}  $d
     * @throws ValidationException
     */
    public static function request(User $by, Employee $employee, array $d, bool $approveNow = false): LeaveRequest
    {
        $company = Company::query()->findOrFail($employee->company_id);
        $from    = Carbon::parse($d['starts_on'])->startOfDay();
        $to      = Carbon::parse($d['ends_on'])->startOfDay();

        if (! $employee->isActive()) {
            throw ValidationException::withMessages(['employee_id' => __('ui.lv_employee_left')]);
        }
        if ($to->lessThan($from)) {
            throw ValidationException::withMessages(['ends_on' => __('ui.lv_dates_backwards')]);
        }
        if ($from->lessThan($employee->join_date)) {
            throw ValidationException::withMessages(['starts_on' => __('ui.lv_before_join', ['date' => $employee->join_date->toDateString()])]);
        }

        if ($gap = self::awayOn($employee, $from->toDateString(), $to->toDateString())) {
            throw ValidationException::withMessages(['starts_on' => __('ui.lv_was_away', $gap)]);
        }

        $days = self::workingDays($company, $from->toDateString(), $to->toDateString());
        if ($days < 1) {
            throw ValidationException::withMessages(['starts_on' => __('ui.lv_no_working_days')]);
        }

        $clash = LeaveRequest::query()->where('employee_id', $employee->id)->whereIn('status', ['pending', 'approved'])
            ->whereDate('starts_on', '<=', $to->toDateString())->whereDate('ends_on', '>=', $from->toDateString())->exists();
        if ($clash) {
            throw ValidationException::withMessages(['starts_on' => __('ui.lv_overlap')]);
        }

        return DB::transaction(function () use ($by, $employee, $d, $from, $to, $days, $approveNow) {
            $leave = LeaveRequest::create([
                'company_id' => $employee->company_id, 'employee_id' => $employee->id, 'type' => $d['type'], 'starts_on' => $from->toDateString(), 'ends_on' => $to->toDateString(),
                'days' => $days, 'reason' => $d['reason'] ?? null, 'status' => 'pending', 'requested_by' => $by->id,
            ]);

            return $approveNow ? self::approve($leave, $by, null) : $leave;
        });
    }

    public static function approve(LeaveRequest $leave, User $by, ?string $note): LeaveRequest
    {
        return DB::transaction(function () use ($leave, $by, $note) {
            $leave = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();

            if ($leave->status !== 'pending') {
                throw ValidationException::withMessages(['status' => __('ui.lv_not_pending')]);
            }

            $employee = Employee::query()->findOrFail($leave->employee_id);
            $company  = Company::query()->findOrFail($leave->company_id);

            $clash = LeaveRequest::query()->where('employee_id', $leave->employee_id)->where('status', 'approved')->whereKeyNot($leave->id)
                ->whereDate('starts_on', '<=', $leave->ends_on->toDateString())->whereDate('ends_on', '>=', $leave->starts_on->toDateString())->exists();
            if ($clash) {
                throw ValidationException::withMessages(['status' => __('ui.lv_overlap')]);
            }

            if ($gap = self::awayOn($employee, $leave->starts_on->toDateString(), $leave->ends_on->toDateString())) {
                throw ValidationException::withMessages(['status' => __('ui.lv_was_away', $gap)]);
            }

            self::assertAllowance($leave, $employee, $company);

            $leave->update(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
            self::closeDoctorCalendar($leave, $employee, $by);

            return $leave->refresh();
        });
    }

    public static function decline(LeaveRequest $leave, User $by, ?string $note): LeaveRequest
    {
        return DB::transaction(function () use ($leave, $by, $note) {
            $leave = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();

            if ($leave->status !== 'pending') {
                throw ValidationException::withMessages(['status' => __('ui.lv_not_pending')]);
            }

            $leave->update(['status' => 'declined', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);

            return $leave->refresh();
        });
    }

    /** Take a leave back: a waiting one, or an approved one that has not ended. The doctor's calendar opens again. */
    public static function cancel(LeaveRequest $leave, User $by): LeaveRequest
    {
        return DB::transaction(function () use ($leave, $by) {
            $leave = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();

            if (! in_array($leave->status, ['pending', 'approved'], true) || ($leave->status === 'approved' && $leave->ends_on->lessThan(today()))) {
                throw ValidationException::withMessages(['status' => __('ui.lv_cannot_cancel')]);
            }

            DoctorLeave::query()->where('leave_request_id', $leave->id)->delete();
            $leave->update(['status' => 'cancelled', 'decided_by' => $by->id, 'decided_at' => now()]);

            return $leave->refresh();
        });
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The time between leaving the clinic and coming back that these days fall in, if any. @return ?array{from: string, to: string} */
    private static function awayOn(Employee $employee, string $from, string $to): ?array
    {
        return collect($employee->away)->first(fn (array $gap) => $gap['from'] <= $to && $gap['to'] >= $from);
    }

    /** Annual and casual leave must fit in what is left of the year, year by year. */
    private static function assertAllowance(LeaveRequest $leave, Employee $employee, Company $company): void
    {
        $limit = self::entitlement($employee, $leave->type, $company);
        if ($limit === null) {
            return;
        }

        $p = self::policy($company);

        for ($year = $leave->starts_on->year; $year <= $leave->ends_on->year; $year++) {
            $asked = LeaveMath::daysInYear($leave->starts_on->toDateString(), $leave->ends_on->toDateString(), $year, $p['weekly_off'], self::holidayDates($p));
            $left  = LeaveMath::remaining($limit, self::used($employee, $leave->type, $year, $company, $leave->id));

            if ($asked > $left) {
                throw ValidationException::withMessages(['status' => __('ui.lv_not_enough', ['left' => $left, 'asked' => $asked, 'year' => $year])]);
            }
        }
    }

    private static function closeDoctorCalendar(LeaveRequest $leave, Employee $employee, User $by): void
    {
        $user = $employee->user_id ? User::query()->find($employee->user_id) : null;

        if ($user && $user->isPracticing()) {
            DoctorLeave::create([
                'company_id' => $leave->company_id, 'user_id' => $user->id, 'starts_on' => $leave->starts_on->toDateString(), 'ends_on' => $leave->ends_on->toDateString(),
                'reason' => __('ui.lv_t_'.$leave->type), 'leave_request_id' => $leave->id, 'created_by' => $by->id,
            ]);
        }
    }
}

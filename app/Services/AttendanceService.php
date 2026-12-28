<?php

namespace App\Services;

use App\Models\AttendanceMark;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Support\AttendanceMath;
use App\Support\LeaveMath;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Attendance, by exception: every working day is "present" unless someone marks it absent, late or with overtime.
 * Approved leave, weekly days off and official holidays need no marking at all.
 */
class AttendanceService
{
    /** Who may mark days. */
    public const MARKERS = ['owner', 'branch_manager', 'hr_officer'];

    /** Who may change the clinic's days off, holidays and leave allowances. */
    public const RULE_EDITORS = ['owner', 'hr_officer'];

    /**
     * One month for the people with the clinic during it: each day's status and the totals.
     *
     * @param  iterable<Employee>  $employees
     * @return array<int, array{employee: Employee, days: array, totals: array}>
     */
    public static function month(Company $company, iterable $employees, string $month, ?string $today = null): array
    {
        $p     = LeaveService::policy($company);
        $today = $today ?? today()->toDateString();
        $ids   = collect($employees)->pluck('id')->all();
        $first = $month.'-01';
        $last  = Carbon::parse($first)->endOfMonth()->toDateString();

        $marks = AttendanceMark::query()->whereIn('employee_id', $ids)->whereBetween('work_date', [$first, $last])->get()->groupBy('employee_id');
        $leave = LeaveRequest::query()->whereIn('employee_id', $ids)->where('status', 'approved')->whereDate('starts_on', '<=', $last)->whereDate('ends_on', '>=', $first)->get()->groupBy('employee_id');

        $rows = [];
        foreach ($employees as $e) {
            $result = AttendanceMath::month(
                $month,
                ['join' => $e->join_date->toDateString(), 'end' => $e->end_date?->toDateString()],
                $p['weekly_off'], LeaveService::holidayDates($p),
                $leave->get($e->id, collect())->map(fn (LeaveRequest $l) => ['from' => $l->starts_on->toDateString(), 'to' => $l->ends_on->toDateString()])->all(),
                $marks->get($e->id, collect())->mapWithKeys(fn (AttendanceMark $m) => [$m->work_date->toDateString() => ['status' => $m->status, 'late' => $m->late_minutes, 'overtime' => $m->overtime_hours]])->all(),
                $today,
            );

            $rows[] = ['employee' => $e, 'days' => $result['days'], 'totals' => $result['totals']];
        }

        return $rows;
    }

    /**
     * Mark one day of one person. A present day with nothing to note clears the mark.
     *
     * @param  array{status: string, late_minutes?: int, overtime_hours?: float, note?: ?string}  $d
     * @throws ValidationException
     */
    public static function mark(User $by, Employee $employee, string $date, array $d): ?AttendanceMark
    {
        $company = Company::query()->findOrFail($employee->company_id);
        $day     = Carbon::parse($date)->startOfDay();

        if ($day->greaterThan(today())) {
            throw ValidationException::withMessages(['date' => __('ui.at_future')]);
        }
        if ($day->lessThan($employee->join_date) || ($employee->end_date && $day->greaterThan($employee->end_date))) {
            throw ValidationException::withMessages(['date' => __('ui.at_not_employed')]);
        }

        $p     = LeaveService::policy($company);
        $off   = LeaveMath::isOff($day->toDateString(), $p['weekly_off'], LeaveService::holidayDates($p));
        $leave = LeaveRequest::query()->where('employee_id', $employee->id)->where('status', 'approved')->whereDate('starts_on', '<=', $day->toDateString())->whereDate('ends_on', '>=', $day->toDateString())->exists();

        $status   = $d['status'];
        $late     = (int) ($d['late_minutes'] ?? 0);
        $overtime = round((float) ($d['overtime_hours'] ?? 0), 1);

        if ($status === 'absent') {
            if ($off) {
                throw ValidationException::withMessages(['status' => __('ui.at_off_day')]);
            }
            if ($leave) {
                throw ValidationException::withMessages(['status' => __('ui.at_on_leave')]);
            }
            $late = 0;
            $overtime = 0.0;
        } elseif ($late > 0 && ($off || $leave)) {
            throw ValidationException::withMessages(['late_minutes' => __('ui.at_late_working_day')]);
        }

        $existing = AttendanceMark::query()->where('employee_id', $employee->id)->whereDate('work_date', $day->toDateString())->first();
        $note     = isset($d['note']) && trim((string) $d['note']) !== '' ? trim((string) $d['note']) : null;

        if ($status === 'present' && $late === 0 && $overtime <= 0 && $note === null) {
            $existing?->delete();

            return null;
        }

        $values = ['status' => $status, 'late_minutes' => $late, 'overtime_hours' => $overtime, 'note' => $note, 'marked_by' => $by->id];

        if ($existing) {
            $existing->update($values);

            return $existing->refresh();
        }

        return AttendanceMark::create($values + ['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'work_date' => $day->toDateString()]);
    }

    /**
     * The clinic's weekly days off, official holidays and leave allowances.
     *
     * @param  array{weekly_off: array<int, int>, holidays: array<int, array{date: string, name: string}>, annual_days: int, casual_days: int}  $d
     */
    public static function saveRules(Company $company, array $d): void
    {
        $holidays = collect($d['holidays'])->unique('date')->sortBy('date')->map(fn ($h) => ['date' => $h['date'], 'name' => trim($h['name'])])->values()->all();

        $company->update(['settings' => array_replace($company->settings ?? [], [
            'weekly_off' => array_values(array_unique(array_map('intval', $d['weekly_off']))), 'holidays' => $holidays,
            'annual_leave_days' => (int) $d['annual_days'], 'casual_leave_days' => (int) $d['casual_days'],
        ])]);
    }
}

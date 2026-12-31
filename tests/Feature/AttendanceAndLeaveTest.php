<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AttendanceMark;
use App\Models\DoctorLeave;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Services\AppointmentBooking;
use App\Services\LeaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesStaff;
use Tests\TestCase;

/**
 * Phase 8, step 2 — attendance by exception, leave with approval, and the clinic's days off. "Now" is Monday 2 Nov 2026,
 * so: Sunday 1 Nov is past, Friday 6 Nov is the weekly day off, and everything after today is still to come.
 */
class AttendanceAndLeaveTest extends TestCase
{
    use RefreshDatabase, BillsPatients, MakesStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function mark(int $employee, string $date, array $over = [])
    {
        $this->again();

        return $this->put('/attendance/mark', array_merge(['employee_id' => $employee, 'date' => $date, 'status' => 'present'], $over));
    }

    private function ask(int $employee, string $from, string $to, array $over = [])
    {
        $this->again();

        return $this->post('/leave', array_merge(['employee_id' => $employee, 'type' => 'annual', 'starts_on' => $from, 'ends_on' => $to], $over));
    }

    private function month(string $month = '2026-11')
    {
        return $this->get("/attendance?month={$month}");
    }

    // ── the month ───────────────────────────────────────────────────────

    public function test_everyone_is_present_on_a_working_day_unless_marked(): void
    {
        $this->employee(['name' => 'Sara', 'join_date' => '2026-10-01']);
        $this->signIn(UserRole::HrOfficer);

        $this->month()->assertInertia(fn (Assert $p) => $p->component('Attendance/Index')->where('month', '2026-11')->where('prev', '2026-10')->where('next', '2026-12')->has('days', 30)
            ->where('days.5.off', true)->where('days.4.off', false)->where('days.0.dow', 0)
            ->where('rows.0.cells.0.s', 'present')->where('rows.0.cells.1.s', 'present')->where('rows.0.cells.2.s', 'future')->where('rows.0.cells.5.s', 'off')
            ->where('rows.0.totals.present', 2)->where('rows.0.totals.off', 4)->where('rows.0.totals.future', 24));
    }

    public function test_only_people_who_were_with_the_clinic_that_month_are_listed(): void
    {
        $this->employee(['name' => 'Here all month', 'join_date' => '2026-01-01']);
        $this->employee(['name' => 'Joined later', 'join_date' => '2026-12-05']);
        $this->employee(['name' => 'Left in October', 'join_date' => '2026-01-01', 'status' => 'left', 'end_date' => '2026-10-20']);
        $this->employee(['name' => 'Left mid November', 'join_date' => '2026-01-01', 'status' => 'left', 'end_date' => '2026-11-01']);
        $this->signIn(UserRole::Owner);

        $this->month()->assertInertia(fn (Assert $p) => $p->has('rows', 2)->where('rows.0.name', 'Here all month')->where('rows.1.name', 'Left mid November')
            ->where('rows.1.cells.1.s', 'none'));
    }

    public function test_the_month_screen_is_for_the_owner_branch_manager_and_hr_officer_only(): void
    {
        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::HrOfficer] as $role) {
            $this->signIn($role);
            $this->month()->assertOk();
        }
        foreach ([UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist, UserRole::Cashier, UserRole::Accountant, UserRole::LabTech, UserRole::Pharmacist, UserRole::Auditor] as $role) {
            $this->signIn($role);
            $this->month()->assertForbidden();
            $this->put('/attendance/mark', ['employee_id' => 1, 'date' => '2026-11-01', 'status' => 'absent'])->assertForbidden();
            $this->post('/leave', ['employee_id' => 1, 'type' => 'annual', 'starts_on' => '2026-11-08', 'ends_on' => '2026-11-08'])->assertForbidden();
        }
    }

    public function test_a_wrong_month_in_the_address_falls_back_to_this_month(): void
    {
        $this->signIn(UserRole::Owner);

        $this->get('/attendance?month=banana')->assertInertia(fn (Assert $p) => $p->where('month', '2026-11'));
        $this->get('/attendance?month=2026-13')->assertInertia(fn (Assert $p) => $p->where('month', '2026-11'));
        $this->get('/attendance?month=2026-02')->assertInertia(fn (Assert $p) => $p->where('month', '2026-02')->has('days', 28));
    }

    // ── marking ─────────────────────────────────────────────────────────

    public function test_a_day_is_marked_absent_and_the_mark_can_be_cleared(): void
    {
        $e = $this->employee();
        $hr = $this->signIn(UserRole::HrOfficer);

        $this->mark($e->id, '2026-11-01', ['status' => 'absent', 'note' => 'No call'])->assertSessionHasNoErrors();

        $m = AttendanceMark::query()->firstOrFail();
        $this->assertSame('absent', $m->status);
        $this->assertSame('No call', $m->note);
        $this->assertSame($hr->id, $m->marked_by);
        $this->month()->assertInertia(fn (Assert $p) => $p->where('rows.0.cells.0.s', 'absent')->where('rows.0.totals.absent', 1)->where('rows.0.marks.2026-11-01.note', 'No call'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'attendance.marked']);

        $this->mark($e->id, '2026-11-01')->assertSessionHasNoErrors();          // back to normal
        $this->assertSame(0, AttendanceMark::query()->count());
        $this->month()->assertInertia(fn (Assert $p) => $p->where('rows.0.cells.0.s', 'present')->where('rows.0.totals.absent', 0));
    }

    public function test_late_minutes_and_overtime_are_counted_on_a_present_day_and_changing_a_mark_does_not_make_a_second(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::BranchManager);

        $this->mark($e->id, '2026-11-02', ['late_minutes' => 20, 'overtime_hours' => 1.5])->assertSessionHasNoErrors();
        $this->mark($e->id, '2026-11-02', ['late_minutes' => 35, 'overtime_hours' => 2])->assertSessionHasNoErrors();

        $this->assertSame(1, AttendanceMark::query()->count());
        $this->month()->assertInertia(fn (Assert $p) => $p->where('rows.0.totals.late_minutes', 35)->where('rows.0.totals.overtime_hours', fn ($v) => abs($v - 2) < 0.01));
    }

    public function test_overtime_on_the_weekly_day_off_is_allowed_but_absence_and_lateness_are_not(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::Owner);

        $this->mark($e->id, '2026-10-30', ['overtime_hours' => 3])->assertSessionHasNoErrors();           // Friday 30 Oct
        $this->mark($e->id, '2026-10-30', ['status' => 'absent'])->assertSessionHasErrors('status');
        $this->mark($e->id, '2026-10-30', ['late_minutes' => 10])->assertSessionHasErrors('late_minutes');

        $this->assertEquals(3, AttendanceMark::query()->firstOrFail()->overtime_hours);
    }

    public function test_a_day_that_has_not_come_or_that_was_not_the_persons_cannot_be_marked(): void
    {
        $e = $this->employee(['join_date' => '2026-10-10']);
        $gone = $this->employee(['name' => 'Gone', 'join_date' => '2026-01-01', 'status' => 'left', 'end_date' => '2026-10-20']);
        $this->signIn(UserRole::Owner);

        $this->mark($e->id, '2026-11-03', ['status' => 'absent'])->assertSessionHasErrors('date');             // tomorrow
        $this->mark($e->id, '2026-10-09', ['status' => 'absent'])->assertSessionHasErrors('date');             // before joining
        $this->mark($gone->id, '2026-10-21', ['status' => 'absent'])->assertSessionHasErrors('date');          // after leaving
        $this->assertSame(0, AttendanceMark::query()->count());
    }

    public function test_a_day_on_approved_leave_cannot_be_marked_absent(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::Owner);
        $this->leaveFor($e, '2026-10-27', '2026-10-29', ['status' => 'approved', 'days' => 3]);

        $this->mark($e->id, '2026-10-28', ['status' => 'absent'])->assertSessionHasErrors('status');
        $this->mark($e->id, '2026-10-28', ['late_minutes' => 5])->assertSessionHasErrors('late_minutes');
        $this->mark($e->id, '2026-10-26', ['status' => 'absent'])->assertSessionHasNoErrors();                  // the day before is a working day
    }

    public function test_marks_are_checked_and_belong_to_this_clinics_people(): void
    {
        $e = $this->employee();
        $other = $this->employee(['company_id' => $this->makeCompany()->id, 'name' => 'Theirs']);
        $this->signIn(UserRole::Owner);

        $this->mark($e->id, '2026-11-01', ['status' => 'sick'])->assertSessionHasErrors('status');
        $this->mark($e->id, '2026-11-01', ['late_minutes' => 481])->assertSessionHasErrors('late_minutes');
        $this->mark($e->id, '2026-11-01', ['overtime_hours' => 17])->assertSessionHasErrors('overtime_hours');
        $this->mark($e->id, 'not a date')->assertSessionHasErrors('date');
        $this->mark($other->id, '2026-11-01', ['status' => 'absent'])->assertSessionHasErrors('employee_id');
        $this->assertSame(0, AttendanceMark::withoutGlobalScopes()->count());
    }

    // ── the clinic's rules ──────────────────────────────────────────────

    public function test_the_clinic_starts_with_friday_off_and_the_usual_leave_allowances(): void
    {
        $this->signIn(UserRole::Owner);

        $this->month()->assertInertia(fn (Assert $p) => $p->where('rules.weekly_off', [5])->where('rules.holidays', [])->where('rules.annual_days', 21)->where('rules.casual_days', 6)->where('can_rules', true));
    }

    public function test_the_owner_and_the_hr_officer_change_the_days_off_holidays_and_allowances(): void
    {
        $e = $this->employee(['join_date' => '2026-01-01']);
        $this->signIn(UserRole::HrOfficer);

        $this->again();
        $this->put('/attendance/rules', ['weekly_off' => [5, 6], 'holidays' => [['date' => '2026-11-10', 'name' => 'Holiday'], ['date' => '2026-10-06', 'name' => 'Armed Forces Day']], 'annual_days' => 24, 'casual_days' => 5])->assertSessionHasNoErrors();

        $this->month()->assertInertia(fn (Assert $p) => $p->where('rules.weekly_off', [5, 6])->where('rules.annual_days', 24)->where('rules.casual_days', 5)
            ->where('rules.holidays.0.date', '2026-10-06')->where('rules.holidays.1.name', 'Holiday')        // kept in date order
            ->where('days.6.off', true)->where('days.9.off', true)                                         // Saturday 7 and the holiday on the 10th
            ->where('rows.0.cells.6.s', 'off'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'attendance.rules']);
    }

    public function test_the_rules_are_checked_and_the_branch_manager_cannot_change_them(): void
    {
        $this->signIn(UserRole::Owner);
        $ok = ['weekly_off' => [5], 'holidays' => [], 'annual_days' => 21, 'casual_days' => 6];

        $cases = [
            'weekly_off' => ['weekly_off' => [0, 1, 2, 3, 4, 5, 6]], 'weekly_off.0' => ['weekly_off' => [7]], 'weekly_off.1' => ['weekly_off' => [5, 5]],
            'holidays.0.name' => ['holidays' => [['date' => '2026-11-10', 'name' => '']]], 'holidays.0.date' => ['holidays' => [['date' => 'soon', 'name' => 'x']]],
            'annual_days' => ['annual_days' => 61], 'casual_days' => ['casual_days' => -1],
        ];
        foreach ($cases as $field => $over) {
            $this->again();
            $this->put('/attendance/rules', array_merge($ok, $over))->assertSessionHasErrors($field);
        }
        $this->again();
        $this->put('/attendance/rules', array_merge($ok, ['holidays' => [['date' => '2026-11-10', 'name' => 'a'], ['date' => '2026-11-10', 'name' => 'b']]]))->assertSessionHasErrors('holidays.0.date');

        $this->signIn(UserRole::BranchManager);
        $this->again();
        $this->put('/attendance/rules', $ok)->assertForbidden();
        $this->month()->assertInertia(fn (Assert $p) => $p->where('can_rules', false)->where('can_mark', true)->where('can_decide', true));
    }

    // ── asking for leave ────────────────────────────────────────────────

    public function test_leave_counts_working_days_only(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::HrOfficer);

        $this->ask($e->id, '2026-11-05', '2026-11-09', ['reason' => 'Family'])->assertSessionHasNoErrors();            // Thu 5, (Fri 6 off), Sat 7, Sun 8, Mon 9

        $l = LeaveRequest::query()->firstOrFail();
        $this->assertSame(4, $l->days);
        $this->assertSame('pending', $l->status);
        $this->assertSame('annual', $l->type);
        $this->assertDatabaseHas('audit_logs', ['event' => 'leave.requested']);
    }

    public function test_an_official_holiday_is_not_a_leave_day(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::Owner);
        $this->put('/attendance/rules', ['weekly_off' => [5], 'holidays' => [['date' => '2026-11-10', 'name' => 'Holiday']], 'annual_days' => 21, 'casual_days' => 6]);

        $this->ask($e->id, '2026-11-08', '2026-11-12')->assertSessionHasNoErrors();          // Sun 8, Mon 9, (Tue 10 holiday), Wed 11, Thu 12

        $this->assertSame(4, LeaveRequest::query()->firstOrFail()->days);
    }

    public function test_leave_over_days_off_only_is_refused_and_so_are_backwards_dates_and_days_before_joining(): void
    {
        $e = $this->employee(['join_date' => '2026-06-01']);
        $this->signIn(UserRole::Owner);

        $this->ask($e->id, '2026-11-06', '2026-11-06')->assertSessionHasErrors('starts_on');                 // a Friday
        $this->ask($e->id, '2026-11-12', '2026-11-08')->assertSessionHasErrors('ends_on');
        $this->ask($e->id, '2026-05-30', '2026-06-03')->assertSessionHasErrors('starts_on');
        $this->ask($e->id, '2026-11-08', '2026-11-09', ['type' => 'holiday'])->assertSessionHasErrors('type');
        $this->ask($e->id, 'x', '2026-11-09')->assertSessionHasErrors('starts_on');
        $this->assertSame(0, LeaveRequest::query()->count());
    }

    public function test_two_leaves_cannot_share_a_day_but_a_declined_or_cancelled_one_does_not_count(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::Owner);
        $this->leaveFor($e, '2026-11-08', '2026-11-10');

        $this->ask($e->id, '2026-11-10', '2026-11-12')->assertSessionHasErrors('starts_on');
        $this->ask($e->id, '2026-11-11', '2026-11-12')->assertSessionHasNoErrors();

        LeaveRequest::query()->where('starts_on', '2026-11-08')->update(['status' => 'declined']);
        $this->ask($e->id, '2026-11-08', '2026-11-09')->assertSessionHasNoErrors();
    }

    public function test_a_person_who_left_cannot_ask_for_leave_and_another_clinics_person_does_not_exist(): void
    {
        $gone  = $this->employee(['status' => 'left', 'end_date' => '2026-10-01']);
        $other = $this->employee(['company_id' => $this->makeCompany()->id, 'name' => 'Theirs']);
        $this->signIn(UserRole::Owner);

        $this->ask($gone->id, '2026-11-08', '2026-11-09')->assertSessionHasErrors('employee_id');
        $this->ask($other->id, '2026-11-08', '2026-11-09')->assertSessionHasErrors('employee_id');
        $this->assertSame(0, LeaveRequest::withoutGlobalScopes()->count());
    }

    // ── deciding ────────────────────────────────────────────────────────

    public function test_leave_is_approved_or_declined_once(): void
    {
        $e = $this->employee();
        $boss = $this->signIn(UserRole::BranchManager);
        $a = $this->leaveFor($e, '2026-11-08', '2026-11-09', ['days' => 2]);
        $b = $this->leaveFor($e, '2026-11-15', '2026-11-16', ['days' => 2]);

        $this->again();
        $this->post("/leave/{$a->id}/approve", ['note' => 'Enjoy'])->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame('approved', $a->status);
        $this->assertSame($boss->id, $a->decided_by);
        $this->assertSame('Enjoy', $a->decision_note);
        $this->assertNotNull($a->decided_at);

        $this->again();
        $this->post("/leave/{$b->id}/decline", ['note' => 'Busy week'])->assertSessionHasNoErrors();
        $this->assertSame('declined', $b->refresh()->status);

        $this->again();
        $this->post("/leave/{$a->id}/decline")->assertSessionHasErrors('status');          // already decided
        $this->post("/leave/{$b->id}/approve")->assertSessionHasErrors('status');
    }

    public function test_approving_straight_away_when_asking(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::HrOfficer);

        $this->ask($e->id, '2026-11-08', '2026-11-09', ['approve_now' => true])->assertSessionHasNoErrors();

        $this->assertSame('approved', LeaveRequest::query()->firstOrFail()->status);
        $this->month()->assertInertia(fn (Assert $p) => $p->where('rows.0.cells.7.s', 'leave')->where('rows.0.cells.8.s', 'leave')->where('rows.0.totals.leave', 2));
    }

    public function test_annual_and_casual_leave_come_out_of_a_yearly_allowance_and_sick_and_unpaid_do_not(): void
    {
        $e = $this->employee(['annual_leave_days' => 5]);
        $this->signIn(UserRole::Owner);

        $this->ask($e->id, '2026-11-08', '2026-11-12', ['approve_now' => true])->assertSessionHasNoErrors();               // 5 days: the whole year
        $this->ask($e->id, '2026-11-15', '2026-11-15', ['approve_now' => true])->assertSessionHasErrors('status');         // none left
        $this->assertSame(1, LeaveRequest::query()->count(), 'a refused request leaves nothing half-made');

        $this->ask($e->id, '2026-11-22', '2026-11-26', ['type' => 'sick', 'approve_now' => true])->assertSessionHasNoErrors();
        $this->ask($e->id, '2026-12-06', '2026-12-10', ['type' => 'unpaid', 'approve_now' => true])->assertSessionHasNoErrors();

        $balances = LeaveService::balances($e->refresh(), 2026, $this->company);
        $this->assertSame(['entitled' => 5, 'used' => 5, 'left' => 0], $balances['annual']);
        $this->assertSame(['entitled' => 6, 'used' => 0, 'left' => 6], $balances['casual']);
    }

    public function test_casual_leave_has_its_own_allowance(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::Owner);

        $this->ask($e->id, '2026-11-08', '2026-11-15', ['type' => 'casual', 'approve_now' => true])->assertSessionHasErrors('status');         // 7 working days > 6
        $this->ask($e->id, '2026-11-08', '2026-11-14', ['type' => 'casual', 'approve_now' => true])->assertSessionHasNoErrors();               // 6 working days
        $this->assertSame(0, LeaveService::balances($e, 2026, $this->company)['casual']['left']);
        $this->assertSame(21, LeaveService::balances($e, 2026, $this->company)['annual']['left']);
    }

    public function test_a_leave_across_new_year_uses_each_years_allowance(): void
    {
        $e = $this->employee(['annual_leave_days' => 5]);
        $this->signIn(UserRole::Owner);

        $this->ask($e->id, '2026-12-28', '2027-01-06', ['approve_now' => true])->assertSessionHasNoErrors();        // 4 days in 2026, 5 in 2027

        $this->assertSame(4, LeaveService::used($e, 'annual', 2026, $this->company));
        $this->assertSame(5, LeaveService::used($e, 'annual', 2027, $this->company));
        $this->ask($e->id, '2027-01-10', '2027-01-10', ['approve_now' => true])->assertSessionHasErrors('status');      // 2027 is used up
        $this->ask($e->id, '2026-12-20', '2026-12-20', ['approve_now' => true])->assertSessionHasNoErrors();            // 2026 still has 1
    }

    public function test_the_people_list_carries_what_each_person_has_left(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::Owner);
        $this->ask($e->id, '2026-11-08', '2026-11-09', ['approve_now' => true]);

        $this->month()->assertInertia(fn (Assert $p) => $p->where('people.0.balances.annual.left', 19)->where('people.0.balances.annual.entitled', 21)->where('people.0.balances.casual.left', 6));
    }

    // ── cancelling ──────────────────────────────────────────────────────

    public function test_waiting_and_coming_leave_can_be_cancelled_but_leave_already_over_cannot(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::Owner);
        $waiting = $this->leaveFor($e, '2026-11-15', '2026-11-16');
        $coming  = $this->leaveFor($e, '2026-11-22', '2026-11-23', ['status' => 'approved']);
        $over    = $this->leaveFor($e, '2026-10-05', '2026-10-06', ['status' => 'approved']);
        $declined = $this->leaveFor($e, '2026-11-29', '2026-11-30', ['status' => 'declined']);

        $this->again();
        $this->post("/leave/{$waiting->id}/cancel")->assertSessionHasNoErrors();
        $this->post("/leave/{$coming->id}/cancel")->assertSessionHasNoErrors();
        $this->post("/leave/{$over->id}/cancel")->assertSessionHasErrors('status');
        $this->post("/leave/{$declined->id}/cancel")->assertSessionHasErrors('status');

        $this->assertSame(['cancelled', 'cancelled', 'approved', 'declined'], [$waiting->refresh()->status, $coming->refresh()->status, $over->refresh()->status, $declined->refresh()->status]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'leave.cancelled']);
    }

    // ── a doctor's calendar ─────────────────────────────────────────────

    public function test_an_approved_leave_of_a_doctor_closes_his_calendar_and_cancelling_opens_it_again(): void
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $e = $this->employee(['name' => 'Dr. Layla', 'user_id' => $doctor->id, 'job_title' => 'Doctor']);
        $this->signIn(UserRole::Owner);

        $this->ask($e->id, '2026-11-09', '2026-11-11', ['type' => 'sick'])->assertSessionHasNoErrors();
        $this->assertSame(0, DoctorLeave::query()->count(), 'nothing closes while the request is only waiting');

        $leave = LeaveRequest::query()->firstOrFail();
        $this->again();
        $this->post("/leave/{$leave->id}/approve")->assertSessionHasNoErrors();

        $closed = DoctorLeave::query()->firstOrFail();
        $this->assertSame($doctor->id, $closed->user_id);
        $this->assertSame('2026-11-09', $closed->starts_on->toDateString());
        $this->assertSame('2026-11-11', $closed->ends_on->toDateString());
        $this->assertSame($leave->id, $closed->leave_request_id);
        $this->assertTrue(AppointmentBooking::profileFor($doctor)->isOnLeave('2026-11-10'));

        $this->again();
        $this->post("/leave/{$leave->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame(0, DoctorLeave::query()->count());
        $this->assertFalse(AppointmentBooking::profileFor($doctor)->isOnLeave('2026-11-10'));
    }

    public function test_the_leave_of_someone_who_is_not_a_doctor_touches_no_calendar(): void
    {
        $nurse = $this->makeUser(UserRole::Nurse, $this->company);
        $e = $this->employee(['user_id' => $nurse->id]);
        $this->signIn(UserRole::Owner);

        $this->ask($e->id, '2026-11-09', '2026-11-11', ['approve_now' => true])->assertSessionHasNoErrors();

        $this->assertSame(0, DoctorLeave::query()->count());
    }

    // ── the screen's data, and other clinics ────────────────────────────

    public function test_waiting_requests_are_listed_first(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::Owner);
        $this->leaveFor($e, '2026-12-20', '2026-12-21', ['status' => 'approved']);
        $this->leaveFor($e, '2026-11-15', '2026-11-16');

        $this->month()->assertInertia(fn (Assert $p) => $p->has('leaves', 2)->where('leaves.0.status', 'pending')->where('leaves.1.status', 'approved')->where('leaves.0.employee.code', 'EMP-0001'));
    }

    public function test_another_clinics_leave_does_not_exist_for_us(): void
    {
        $other  = $this->makeCompany();
        $theirs = $this->employee(['company_id' => $other->id, 'name' => 'Theirs']);
        $leave  = $this->leaveFor($theirs, '2026-11-08', '2026-11-09');
        $this->signIn(UserRole::Owner);

        $this->post("/leave/{$leave->id}/approve")->assertNotFound();
        $this->post("/leave/{$leave->id}/decline")->assertNotFound();
        $this->post("/leave/{$leave->id}/cancel")->assertNotFound();
        $this->month()->assertInertia(fn (Assert $p) => $p->has('rows', 0)->has('leaves', 0)->has('people', 0));
    }

    public function test_the_employee_page_shows_the_balances_and_the_months_attendance(): void
    {
        $e = $this->employee();
        $this->signIn(UserRole::Owner);
        $this->mark($e->id, '2026-11-01', ['status' => 'absent']);
        $this->mark($e->id, '2026-11-02', ['late_minutes' => 15, 'overtime_hours' => 1]);
        $this->ask($e->id, '2026-11-08', '2026-11-09', ['approve_now' => true]);

        $this->get("/employees/{$e->id}")->assertInertia(fn (Assert $p) => $p->component('Employees/Show')->where('balances.annual.left', 19)->where('attendance.absent', 1)->where('attendance.late_minutes', 15)
            ->where('attendance.leave', 2)->has('leaves', 1)->where('leaves.0.status', 'approved'));
    }

    // ── left and came back ──────────────────────────────────────────────

    public function test_the_days_a_person_was_away_are_not_his_and_cannot_be_marked(): void
    {
        $e = $this->employee(['name' => 'Reda', 'away' => [['from' => '2026-10-11', 'to' => '2026-10-13']]]);
        $long = $this->employee(['name' => 'Long away', 'away' => [['from' => '2026-09-20', 'to' => '2026-11-01']]]);
        $this->signIn(UserRole::HrOfficer);

        $this->month('2026-10')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.id', $e->id)
            ->where('rows.0.cells.9.s', 'present')->where('rows.0.cells.10.s', 'none')->where('rows.0.cells.12.s', 'none')->where('rows.0.cells.13.s', 'present'));
        $this->month('2026-11')->assertInertia(fn (Assert $p) => $p->has('rows', 2)->where('rows.0.id', $long->id)->where('rows.0.cells.0.s', 'none')->where('rows.0.cells.1.s', 'present'));

        $this->mark($e->id, '2026-10-12', ['status' => 'absent'])->assertSessionHasErrors('date');
        $this->mark($e->id, '2026-10-14', ['status' => 'absent'])->assertSessionHasNoErrors();
    }

    // ── a month that already has a payroll ──────────────────────────────

    private function payrollOf(string $month, string $status, Employee $e, array $line = []): PayrollRun
    {
        $seq = PayrollRun::withoutGlobalScopes()->count() + 1;
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $e->company_id, 'number' => "PR-{$seq}", 'series_ym' => 202600, 'seq' => $seq, 'month' => $month, 'status' => $status, 'rules' => []]);
        PayrollLine::withoutGlobalScopes()->create($line + ['company_id' => $e->company_id, 'run_id' => $run->id, 'employee_id' => $e->id, 'employee_name' => $e->name, 'employee_code' => $e->code, 'job_title' => 'Nurse', 'department' => 'medical', 'employed_days' => 31, 'month_days' => 31]);

        return $run;
    }

    public function test_a_mark_in_a_month_that_has_a_payroll_is_saved_and_says_so(): void
    {
        $e = $this->employee();
        $run = $this->payrollOf('2026-10', 'posted', $e);
        $this->signIn(UserRole::BranchManager);

        $this->mark($e->id, '2026-10-12', ['status' => 'absent'])->assertSessionHasNoErrors()->assertSessionHas('warning', 'Saved. '.__('ui.pr_month_in_books', ['month' => '2026-10']));
        $this->assertSame(1, AttendanceMark::query()->count());

        $run->update(['status' => 'draft']);
        $this->mark($e->id, '2026-10-13', ['status' => 'absent'])->assertSessionHas('warning', 'Saved. '.__('ui.pr_month_in_draft', ['month' => '2026-10']));

        $run->update(['status' => 'cancelled']);
        $this->mark($e->id, '2026-10-14', ['status' => 'absent'])->assertSessionHas('success', __('ui.at_marked'))->assertSessionMissing('warning');
    }

    public function test_a_person_left_out_or_another_months_payroll_gives_no_warning(): void
    {
        $e = $this->employee();
        $this->payrollOf('2026-10', 'posted', $e, ['excluded' => true]);
        $this->payrollOf('2026-09', 'posted', $e);
        $this->payrollOf('2026-10', 'posted', $this->employee(['name' => 'Omar']));
        $this->signIn(UserRole::Owner);

        $this->mark($e->id, '2026-10-12', ['status' => 'absent'])->assertSessionHas('success')->assertSessionMissing('warning');
    }

    public function test_a_leave_over_two_months_names_the_ones_that_have_a_payroll(): void
    {
        $e = $this->employee();
        $this->payrollOf('2026-10', 'posted', $e);
        $this->payrollOf('2026-11', 'draft', $e);
        $this->signIn(UserRole::HrOfficer);
        $both = __('ui.pr_month_in_books', ['month' => '2026-10']).' '.__('ui.pr_month_in_draft', ['month' => '2026-11']);

        $this->ask($e->id, '2026-10-28', '2026-11-04')->assertSessionHas('success')->assertSessionMissing('warning');                       // only asked
        $leave = LeaveRequest::query()->firstOrFail();
        $this->again();
        $this->post("/leave/{$leave->id}/approve")->assertSessionHas('warning', __('ui.lv_approved').'. '.$both);
        $this->again();
        $this->post("/leave/{$leave->id}/cancel")->assertSessionHas('warning', __('ui.lv_cancelled').'. '.$both);
        $this->ask($e->id, '2026-10-28', '2026-10-29', ['approve_now' => true])->assertSessionHas('warning', __('ui.lv_approved').'. '.__('ui.pr_month_in_books', ['month' => '2026-10']));

        $this->ask($e->id, '2026-11-03', '2026-11-03');
        $waiting = LeaveRequest::query()->orderByDesc('id')->firstOrFail();
        $this->again();
        $this->post("/leave/{$waiting->id}/cancel")->assertSessionHas('success')->assertSessionMissing('warning');                          // it was never taken
        $this->ask($e->id, '2026-11-03', '2026-11-03');
        $this->again();
        $this->post('/leave/'.LeaveRequest::query()->max('id').'/decline', ['note' => 'Busy'])->assertSessionHas('success')->assertSessionMissing('warning');
    }

    public function test_a_doctors_leave_says_how_many_patients_are_booked_together_with_the_payroll(): void
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $e = $this->employee(['name' => 'Dr. Layla', 'user_id' => $doctor->id]);
        $this->signIn(UserRole::Owner);
        foreach ([['2026-11-10 10:00', 'booked'], ['2026-11-11 23:30', 'booked'], ['2026-11-10 11:00', 'cancelled'], ['2026-11-12 10:00', 'booked']] as [$at, $status]) {
            \App\Models\Appointment::factory()->at($at, 20)->status($status)->create(['company_id' => $this->company->id, 'branch_id' => \App\Models\Branch::query()->value('id'), 'patient_id' => $this->patient()->id, 'doctor_id' => $doctor->id]);
        }
        $booked = __('ui.lv_still_booked', ['n' => 2]);

        $this->ask($e->id, '2026-11-09', '2026-11-11', ['approve_now' => true])->assertSessionHas('warning', __('ui.lv_approved').'. '.$booked);
        $leave = LeaveRequest::query()->firstOrFail();
        $this->again();
        $this->post("/leave/{$leave->id}/cancel")->assertSessionHas('success')->assertSessionMissing('warning');

        $this->payrollOf('2026-11', 'draft', $e);
        $this->ask($e->id, '2026-11-09', '2026-11-11');
        $this->again();
        $this->post('/leave/'.LeaveRequest::query()->max('id').'/approve')->assertSessionHas('warning', __('ui.lv_approved').'. '.__('ui.pr_month_in_draft', ['month' => '2026-11']).' '.$booked);
    }

    public function test_leave_is_not_given_for_days_the_person_was_away(): void
    {
        $e = $this->employee(['away' => [['from' => '2026-10-11', 'to' => '2026-10-13']]]);
        $this->signIn(UserRole::HrOfficer);
        $ask = fn (string $from, string $to) => $this->post('/leave', ['employee_id' => $e->id, 'type' => 'annual', 'starts_on' => $from, 'ends_on' => $to]);

        $ask('2026-10-13', '2026-10-15')->assertSessionHasErrors(['starts_on' => __('ui.lv_was_away', ['from' => '2026-10-11', 'to' => '2026-10-13'])]);
        $ask('2026-10-10', '2026-10-11')->assertSessionHasErrors('starts_on');
        $this->assertSame(0, LeaveRequest::query()->count());
        $ask('2026-10-14', '2026-10-15')->assertSessionHasNoErrors();
        $this->assertSame(1, LeaveRequest::query()->count());

        // asked for before he left, and still waiting after he came back
        $leave = LeaveRequest::query()->first();
        $e->update(['away' => [['from' => '2026-10-11', 'to' => '2026-10-14']]]);
        $this->post("/leave/{$leave->id}/approve")->assertSessionHasErrors('status');
        $this->assertSame('pending', $leave->refresh()->status);
    }

    public function test_an_emptied_box_of_leave_days_and_a_holiday_without_a_name_are_refused(): void
    {
        $this->signIn(UserRole::HrOfficer);
        $ok = ['weekly_off' => [5], 'holidays' => [], 'annual_days' => 24, 'casual_days' => 5];
        $save = function (array $over) use ($ok) {
            $this->again();

            return $this->put('/attendance/rules', $over + $ok);
        };
        $save([])->assertSessionHasNoErrors();

        $save(['annual_days' => null])->assertSessionHasErrors('annual_days');
        $save(['casual_days' => null])->assertSessionHasErrors('casual_days');
        $save(['annual_days' => 10, 'holidays' => [['date' => '2026-11-10', 'name' => null]]])->assertSessionHasErrors('holidays.0.name');
        $p = LeaveService::policy($this->company->refresh());
        $this->assertSame([24, 5, []], [$p['annual_days'], $p['casual_days'], $p['holidays']]);

        $save(['casual_days' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0, LeaveService::policy($this->company->refresh())['casual_days']);
    }
}

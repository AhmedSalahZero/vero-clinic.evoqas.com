<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\AttendanceMark;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeePayItem;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Services\JournalService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesStaff;
use Tests\TestCase;

/**
 * Phase 8, step 3 — payroll. "Now" is Monday 2 Nov 2026, so October 2026 (31 days, Fridays off) is a complete month. Rules used unless a test says
 * otherwise: employee insurance 11%, clinic insurance 18.75%, a day = basic ÷ 30, 8 hours a day, overtime × 1.5, late time not deducted.
 */
class PayrollTest extends TestCase
{
    use RefreshDatabase, BillsPatients, MakesStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->company->update(['settings' => array_replace($this->company->settings ?? [], [
            'payroll_insurance_employee' => 11, 'payroll_insurance_employer' => 18.75, 'payroll_day_divisor' => 30, 'payroll_hours_per_day' => 8, 'payroll_overtime_multiplier' => 1.5, 'payroll_deduct_late' => false,
        ])]);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function branchId(): int
    {
        return (int) Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
    }

    private function fund(string $to, float $amount, ?int $branch = null): void
    {
        JournalService::post($this->company->id, '2026-10-01', 'Test funds', [
            ['account' => $to === 'cash' ? '1000' : '1010', 'debit' => $amount, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => $amount],
        ], null, $branch ?? $this->branchId());
    }

    /** A person on 6000 with a 600 allowance, a 100 fixed deduction, 250 income tax, and social insurance: gross 6600, net 5590. */
    private function sara(array $over = []): Employee
    {
        $e = $this->employee(array_merge(['name' => 'Sara Adel', 'basic_salary' => 6000, 'insured' => true, 'monthly_income_tax' => 250, 'join_date' => '2026-01-01', 'branch_id' => $this->branchId()], $over));
        EmployeePayItem::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'kind' => 'allowance', 'name' => 'Transport', 'amount' => 600, 'sort' => 0]);
        EmployeePayItem::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'kind' => 'deduction', 'name' => 'Loan', 'amount' => 100, 'sort' => 0]);

        return $e;
    }

    private function prepare(string $month = '2026-10')
    {
        $this->again();

        return $this->post('/payroll', ['month' => $month]);
    }

    private function theRun(): PayrollRun
    {
        return PayrollRun::query()->orderByDesc('id')->firstOrFail();
    }

    private function line(PayrollRun $run, Employee $e): PayrollLine
    {
        return PayrollLine::query()->where('run_id', $run->id)->where('employee_id', $e->id)->firstOrFail();
    }

    private function postRun(PayrollRun $run)
    {
        $this->again();

        return $this->post("/payroll/{$run->id}/post");
    }

    // ── the rules ───────────────────────────────────────────────────────

    public function test_the_owner_and_accountant_set_the_pay_rules_and_nobody_else(): void
    {
        $rules = ['employee_percent' => 11, 'employer_percent' => 18.75, 'divisor' => 26, 'hours_per_day' => 7.5, 'overtime_multiplier' => 1.35, 'deduct_late' => true];

        foreach ([UserRole::Owner, UserRole::Accountant] as $role) {
            $this->again();
            $this->signIn($role);
            $this->put('/payroll/rules', $rules)->assertSessionHasNoErrors();
        }

        $this->assertSame(['employee_percent' => 11.0, 'employer_percent' => 18.75, 'divisor' => 26.0, 'hours_per_day' => 7.5, 'overtime_multiplier' => 1.35, 'deduct_late' => true], PayrollService::rules($this->company->refresh()));
        $this->assertDatabaseHas('audit_logs', ['event' => 'payroll.rules']);

        foreach ([UserRole::HrOfficer, UserRole::BranchManager, UserRole::Doctor] as $role) {
            $this->again();
            $this->signIn($role);
            $this->put('/payroll/rules', $rules)->assertForbidden();
        }
    }

    public function test_the_pay_rules_are_checked(): void
    {
        $this->signIn(UserRole::Owner);
        $ok = ['employee_percent' => 11, 'employer_percent' => 18.75, 'divisor' => 30, 'hours_per_day' => 8, 'overtime_multiplier' => 1.5];

        foreach (['employee_percent' => 51, 'employer_percent' => -1, 'divisor' => 19, 'hours_per_day' => 0, 'overtime_multiplier' => 0.5] as $field => $bad) {
            $this->again();
            $this->put('/payroll/rules', array_merge($ok, [$field => $bad]))->assertSessionHasErrors($field);
        }
        $this->again();
        $this->put('/payroll/rules', array_diff_key($ok, ['divisor' => 1]))->assertSessionHasErrors('divisor');
    }

    // ── preparing ───────────────────────────────────────────────────────

    public function test_the_hr_officer_prepares_a_month_and_everyones_pay_is_worked_out(): void
    {
        $sara = $this->sara();
        $this->signIn(UserRole::HrOfficer);

        $this->prepare()->assertSessionHasNoErrors();

        $run = $this->theRun();
        $this->assertSame('PR-2026-10-00001', $run->number);
        $this->assertSame('2026-10', $run->month);
        $this->assertSame('draft', $run->status);
        $this->assertEquals(11, $run->rules['employee_percent']);

        $l = $this->line($run, $sara);
        $this->assertEquals(6000, $l->basic);
        $this->assertEquals(600, $l->allowances);
        $this->assertEquals(6600, $l->gross);
        $this->assertEquals(660, $l->employee_insurance);
        $this->assertEquals(1125, $l->employer_insurance);
        $this->assertEquals(250, $l->income_tax);
        $this->assertEquals(100, $l->fixed_deductions);
        $this->assertEquals(5590, $l->net);
        $this->assertSame('Transport', $l->items['allowances'][0]['name']);
        $this->assertEquals(6600, $run->gross);
        $this->assertEquals(5590, $run->net);
        $this->assertEquals(7725, $run->employer_cost);
        $this->assertDatabaseHas('audit_logs', ['event' => 'payroll.prepared']);
    }

    public function test_absence_unpaid_leave_and_overtime_come_from_the_attendance(): void
    {
        $e = $this->employee(['basic_salary' => 6000, 'join_date' => '2026-01-01']);
        foreach (['2026-10-12', '2026-10-13'] as $day) {
            AttendanceMark::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'work_date' => $day, 'status' => 'absent']);
        }
        AttendanceMark::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'work_date' => '2026-10-14', 'status' => 'present', 'overtime_hours' => 5]);
        $this->leaveFor($e, '2026-10-19', '2026-10-20', ['type' => 'unpaid', 'status' => 'approved', 'days' => 2]);
        $this->leaveFor($e, '2026-10-26', '2026-10-27', ['type' => 'annual', 'status' => 'approved', 'days' => 2]);      // paid leave: no deduction
        $this->signIn(UserRole::Owner);

        $this->prepare()->assertSessionHasNoErrors();

        $l = $this->line($this->theRun(), $e);
        $this->assertEquals(2, $l->absent_days);
        $this->assertEquals(2, $l->unpaid_days);
        $this->assertEquals(5, $l->overtime_hours);
        $this->assertEquals(800, $l->absence_deduction, '4 days at 6000 ÷ 30');
        $this->assertEquals(187.5, $l->overtime_pay, '5 hours at 25 × 1.5');
        $this->assertEquals(5387.5, $l->gross);
    }

    public function test_late_time_is_deducted_only_when_the_clinic_says_so(): void
    {
        $e = $this->employee(['basic_salary' => 6000, 'join_date' => '2026-01-01']);
        AttendanceMark::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'work_date' => '2026-10-12', 'status' => 'present', 'late_minutes' => 90]);
        $this->signIn(UserRole::Owner);

        $this->prepare()->assertSessionHasNoErrors();
        $this->assertEquals(0, $this->line($this->theRun(), $e)->late_deduction);
        $this->assertEquals(6000, $this->theRun()->gross);

        $this->company->update(['settings' => array_replace($this->company->settings, ['payroll_deduct_late' => true])]);
        $this->again();
        $this->post("/payroll/{$this->theRun()->id}/recalculate")->assertSessionHasNoErrors();
        $this->assertEquals(37.5, $this->line($this->theRun(), $e)->late_deduction, '1.5 hours at 25');
        $this->assertEquals(5962.5, $this->theRun()->gross);
    }

    public function test_someone_who_joined_in_the_month_is_paid_for_the_days_employed_and_someone_who_left_too(): void
    {
        $joined = $this->employee(['name' => 'Joined 16 Oct', 'basic_salary' => 6200, 'join_date' => '2026-10-16']);
        $left   = $this->employee(['name' => 'Left 15 Oct', 'basic_salary' => 6200, 'join_date' => '2026-01-01', 'status' => 'left', 'end_date' => '2026-10-15']);
        $late   = $this->employee(['name' => 'Joins in November', 'join_date' => '2026-11-01']);
        $gone   = $this->employee(['name' => 'Left in September', 'join_date' => '2026-01-01', 'status' => 'left', 'end_date' => '2026-09-30']);
        $this->signIn(UserRole::Owner);

        $this->prepare()->assertSessionHasNoErrors();

        $run = $this->theRun();
        $this->assertSame(2, PayrollLine::query()->where('run_id', $run->id)->count());
        $a = $this->line($run, $joined);
        $this->assertSame([16, 31], [$a->employed_days, $a->month_days]);
        $this->assertEquals(3200, $a->basic, '6200 × 16 ÷ 31');
        $b = $this->line($run, $left);
        $this->assertSame(15, $b->employed_days);
        $this->assertEquals(3000, $b->basic, '6200 × 15 ÷ 31');
    }

    public function test_insurance_applies_only_to_insured_people_and_to_their_insurance_salary(): void
    {
        $in   = $this->employee(['name' => 'Insured', 'basic_salary' => 6000, 'insured' => true, 'insurance_salary' => 4000, 'join_date' => '2026-01-01']);
        $out  = $this->employee(['name' => 'Not insured', 'basic_salary' => 6000, 'insured' => false, 'join_date' => '2026-01-01']);
        $this->signIn(UserRole::Owner);

        $this->prepare();

        $run = $this->theRun();
        $this->assertEquals(440, $this->line($run, $in)->employee_insurance);
        $this->assertEquals(750, $this->line($run, $in)->employer_insurance);
        $this->assertEquals(0, $this->line($run, $out)->employee_insurance);
        $this->assertEquals(0, $this->line($run, $out)->employer_insurance);
    }

    public function test_one_month_has_one_payroll_and_the_future_and_an_empty_clinic_are_refused(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);

        $this->prepare('2026-12')->assertSessionHasErrors('month');                       // not started
        $this->prepare('2026-13')->assertSessionHasErrors('month');
        $this->prepare('October')->assertSessionHasErrors('month');
        $this->prepare('2025-01')->assertSessionHasErrors('month');                       // nobody was with the clinic yet (Sara joined 2026-01-01)
        $this->prepare('2026-10')->assertSessionHasNoErrors();
        $this->prepare('2026-10')->assertSessionHasErrors('month');                       // already made
        $this->assertSame(1, PayrollRun::query()->count());
    }

    public function test_only_the_owner_hr_officer_and_accountant_can_open_payroll(): void
    {
        $this->sara();

        foreach ([UserRole::Owner, UserRole::HrOfficer, UserRole::Accountant] as $role) {
            $this->signIn($role);
            $this->get('/payroll')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Payroll/Index')->where('can_prepare', true));
        }
        foreach ([UserRole::BranchManager, UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist, UserRole::Cashier, UserRole::LabTech, UserRole::Pharmacist, UserRole::Auditor] as $role) {
            $this->signIn($role);
            $this->get('/payroll')->assertForbidden();
            $this->post('/payroll', ['month' => '2026-10'])->assertForbidden();
        }
    }

    // ── reviewing and adjusting ─────────────────────────────────────────

    public function test_a_bonus_a_deduction_and_the_tax_for_the_month_change_the_pay(): void
    {
        $sara = $this->sara();
        $this->signIn(UserRole::HrOfficer);
        $this->prepare();
        $run = $this->theRun(); $l = $this->line($run, $sara);

        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$l->id}", ['bonus' => 300, 'other_deduction' => 50, 'income_tax' => 400, 'note' => 'Extra shift'])->assertSessionHasNoErrors();

        $l->refresh();
        $this->assertEquals(6900, $l->gross);
        $this->assertEquals(400, $l->income_tax);
        $this->assertTrue($l->tax_edited);
        $this->assertEquals(50, $l->other_deduction);
        $this->assertSame('Extra shift', $l->note);
        $this->assertEquals(5690, $l->net, '6900 − 660 − 400 − 100 − 50');
        $this->assertEquals(5690, $run->refresh()->net);

        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$l->id}", ['income_tax' => null])->assertSessionHasNoErrors();             // back to the usual tax
        $l->refresh();
        $this->assertEquals(250, $l->income_tax);
        $this->assertFalse($l->tax_edited);
        $this->assertEquals(300, $l->bonus, 'the bonus is kept');
    }

    public function test_a_person_can_be_left_out_of_the_month_and_the_totals_follow(): void
    {
        $sara = $this->sara(); $omar = $this->employee(['name' => 'Omar', 'basic_salary' => 4000, 'join_date' => '2026-01-01']);
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();
        $this->assertEquals(9590, $run->net);

        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$this->line($run, $omar)->id}", ['excluded' => true])->assertSessionHasNoErrors();

        $this->assertEquals(5590, $run->refresh()->net);
        $this->assertEquals(0, $this->line($run, $omar)->net);
        $this->get("/payroll/{$run->id}")->assertInertia(fn (Assert $p) => $p->has('lines', 2)->where('run.people', 1));
    }

    public function test_adjustments_are_checked_and_belong_to_the_month_they_are_made_in(): void
    {
        $sara = $this->sara();
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun(); $l = $this->line($run, $sara);
        $other = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'number' => 'PR-2026-09-00001', 'series_ym' => 202609, 'seq' => 1, 'month' => '2026-09', 'status' => 'draft', 'rules' => []]);

        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$l->id}", ['bonus' => -5])->assertSessionHasErrors('bonus');
        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$l->id}", ['income_tax' => 'lots'])->assertSessionHasErrors('income_tax');
        $this->again();
        $this->put("/payroll/{$other->id}/lines/{$l->id}", ['bonus' => 5])->assertNotFound();                          // that person is not in that month
    }

    public function test_recalculating_picks_up_new_attendance_and_new_people_and_keeps_what_was_typed(): void
    {
        $sara = $this->sara();
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun(); $l = $this->line($run, $sara);
        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$l->id}", ['bonus' => 300, 'income_tax' => 400, 'note' => 'kept'])->assertSessionHasNoErrors();

        AttendanceMark::create(['company_id' => $this->company->id, 'employee_id' => $sara->id, 'work_date' => '2026-10-12', 'status' => 'absent']);
        $newcomer = $this->employee(['name' => 'Added later', 'basic_salary' => 3000, 'join_date' => '2026-01-01']);
        $this->again();
        $this->post("/payroll/{$run->id}/recalculate")->assertSessionHasNoErrors();

        $l->refresh();
        $this->assertEquals(1, $l->absent_days);
        $this->assertEquals(200, $l->absence_deduction);
        $this->assertEquals(300, $l->bonus);
        $this->assertEquals(400, $l->income_tax);
        $this->assertSame('kept', $l->note);
        $this->assertSame(2, PayrollLine::query()->where('run_id', $run->id)->count());
        $this->assertEquals(3000, $this->line($run, $newcomer)->net);
    }

    public function test_the_rules_of_a_month_are_kept_until_it_is_worked_out_again(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();
        $this->assertEquals(11, $run->rules['employee_percent']);

        $this->company->update(['settings' => array_replace($this->company->settings, ['payroll_insurance_employee' => 14])]);
        $this->assertEquals(11, $run->refresh()->rules['employee_percent'], 'changing the clinic rules does not touch a month already prepared');

        $this->again();
        $this->post("/payroll/{$run->id}/recalculate");
        $this->assertEquals(14, $run->refresh()->rules['employee_percent']);
        $this->assertEquals(840, PayrollLine::query()->where('run_id', $run->id)->firstOrFail()->employee_insurance);
    }

    // ── the books ───────────────────────────────────────────────────────

    public function test_posting_puts_the_month_in_the_books_dated_the_last_day_of_the_month(): void
    {
        $this->sara();
        $owner = $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();

        $this->postRun($run)->assertSessionHasNoErrors();

        $run->refresh();
        $this->assertSame('posted', $run->status);
        $this->assertSame($owner->id, $run->posted_by);
        $this->assertCount(1, $run->entry_ids);
        $this->assertSame([['2200', 0.0, 5590.0], ['2210', 0.0, 1785.0], ['2220', 0.0, 250.0], ['2230', 0.0, 100.0], ['5200', 6600.0, 0.0], ['5210', 1125.0, 0.0]], $this->linesOf($run->entry_ids[0]));
        $this->assertSame('2026-10-31', DB::table('journal_entries')->where('id', $run->entry_ids[0])->value('date'), 'the month it belongs to');
        $this->assertEqualsWithDelta(7725, $this->ledger('5200') + $this->ledger('5210'), 0.001);
        $this->assertEqualsWithDelta(-5590, $this->ledger('2200'), 0.001);
        $this->assertDatabaseHas('audit_logs', ['event' => 'payroll.posted']);
    }

    public function test_each_branch_gets_its_own_entry_and_each_entry_balances(): void
    {
        $heli = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $this->sara();
        $this->employee(['name' => 'Heliopolis nurse', 'basic_salary' => 4000, 'join_date' => '2026-01-01', 'branch_id' => $heli->id]);
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();

        $this->postRun($run)->assertSessionHasNoErrors();

        $run->refresh();
        $this->assertCount(2, $run->entry_ids);
        $byBranch = DB::table('journal_entries')->whereIn('id', $run->entry_ids)->pluck('id', 'branch_id');
        $this->assertEqualsCanonicalizing([$this->branchId(), $heli->id], $byBranch->keys()->all());
        $this->assertSame([['2200', 0.0, 4000.0], ['5200', 4000.0, 0.0]], $this->linesOf($byBranch[$heli->id]));
        foreach ($run->entry_ids as $id) {
            $lines = DB::table('journal_lines')->where('journal_entry_id', $id);
            $this->assertEqualsWithDelta((float) $lines->sum('debit'), (float) DB::table('journal_lines')->where('journal_entry_id', $id)->sum('credit'), 0.001);
        }
    }

    public function test_a_month_cannot_be_posted_twice_or_changed_after_posting(): void
    {
        $sara = $this->sara();
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun(); $l = $this->line($run, $sara);
        $this->postRun($run)->assertSessionHasNoErrors();

        $this->postRun($run)->assertSessionHasErrors('status');
        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$l->id}", ['bonus' => 99])->assertSessionHasErrors('status');
        $this->again();
        $this->post("/payroll/{$run->id}/recalculate")->assertSessionHasErrors('status');
        $this->assertEquals(0, $l->refresh()->bonus);
        $this->assertSame(1, DB::table('journal_entries')->where('company_id', $this->company->id)->where('memo', 'like', 'Payroll%')->count());
    }

    public function test_nobody_can_be_paid_less_than_nothing_and_an_empty_month_cannot_be_posted(): void
    {
        $e = $this->employee(['basic_salary' => 600, 'monthly_income_tax' => 700, 'join_date' => '2026-01-01']);
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();
        $this->assertTrue($this->line($run, $e)->net < 0);

        $this->postRun($run)->assertSessionHasErrors('lines');
        $this->assertSame('draft', $run->refresh()->status);

        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$this->line($run, $e)->id}", ['income_tax' => 100])->assertSessionHasNoErrors();
        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$this->line($run, $e)->id}", ['excluded' => true])->assertSessionHasNoErrors();
        $this->postRun($run)->assertSessionHasErrors('lines');                                // everyone is left out
    }

    public function test_a_closed_month_cannot_be_posted_into_and_nothing_is_half_made(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->postRun($run)->assertSessionHasErrors();

        $this->assertSame('draft', $run->refresh()->status);
        $this->assertSame(0, DB::table('journal_entries')->where('company_id', $this->company->id)->where('memo', 'like', 'Payroll%')->count());
    }

    public function test_only_the_owner_and_accountant_post_pay_and_cancel(): void
    {
        $this->sara();
        $this->signIn(UserRole::HrOfficer);
        $this->prepare();
        $run = $this->theRun();

        $this->postRun($run)->assertForbidden();
        $this->again();
        $this->post("/payroll/{$run->id}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertForbidden();
        $this->assertSame('draft', $run->refresh()->status);

        $this->signIn(UserRole::Accountant);
        $this->postRun($run)->assertSessionHasNoErrors();
        $this->assertSame('posted', $run->refresh()->status);
    }

    // ── cancelling ──────────────────────────────────────────────────────

    public function test_a_posted_month_can_be_cancelled_before_anyone_is_paid_and_then_made_again(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);

        $this->again();
        $this->post("/payroll/{$run->id}/cancel", [])->assertSessionHasErrors('reason');
        $this->again();
        $this->post("/payroll/{$run->id}/cancel", ['reason' => 'Wrong rates'])->assertSessionHasNoErrors();

        $run->refresh();
        $this->assertSame('cancelled', $run->status);
        $this->assertSame('Wrong rates', $run->cancel_reason);
        $this->assertEqualsWithDelta(0, $this->ledger('5200'), 0.001);
        $this->assertEqualsWithDelta(0, $this->ledger('2200'), 0.001);
        $this->assertDatabaseHas('audit_logs', ['event' => 'payroll.cancelled']);

        $this->prepare()->assertSessionHasNoErrors();                                      // the month can be prepared again
        $this->assertSame(2, PayrollRun::query()->count());
        $this->assertSame('PR-2026-10-00002', $this->theRun()->number);
    }

    public function test_a_month_with_salaries_paid_cannot_be_cancelled_until_the_payments_are(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 10000);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $this->again();
        $this->post("/payroll/{$run->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->assertSame('posted', $run->refresh()->status);

        $payment = PayrollPayment::query()->firstOrFail();
        $this->again();
        $this->post("/payroll-payments/{$payment->id}/void", ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->again();
        $this->post("/payroll/{$run->id}/cancel", ['reason' => 'Now it can go'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $run->refresh()->status);
    }

    // ── paying ──────────────────────────────────────────────────────────

    public function test_paying_everyone_posts_the_payment_and_marks_the_lines_paid(): void
    {
        $sara = $this->sara(); $omar = $this->employee(['name' => 'Omar', 'basic_salary' => 4000, 'join_date' => '2026-01-01', 'branch_id' => $this->branchId()]);
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 20000);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);

        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02', 'reference' => 'Voucher 12'])->assertSessionHasNoErrors();

        $p = PayrollPayment::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^SP-2026-11-\d{5}$/', $p->number);
        $this->assertEquals(9590, $p->amount);
        $this->assertSame('Voucher 12', $p->reference);
        $this->assertSame([['1000', 0.0, 9590.0], ['2200', 9590.0, 0.0]], $this->linesOf($p->journal_entry_id));
        $this->assertEquals(5590, $this->line($run, $sara)->paid_amount);
        $this->assertEquals(4000, $this->line($run, $omar)->paid_amount);
        $this->assertEqualsWithDelta(0, $this->ledger('2200'), 0.001, 'nothing is owed to the staff any more');
        $this->assertDatabaseHas('audit_logs', ['event' => 'payroll.paid']);

        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('lines');      // nobody is owed
    }

    public function test_one_person_can_be_paid_on_his_own(): void
    {
        $sara = $this->sara(); $omar = $this->employee(['name' => 'Omar', 'basic_salary' => 4000, 'join_date' => '2026-01-01', 'branch_id' => $this->branchId()]);
        $this->signIn(UserRole::Accountant);
        $this->fund('bank', 20000);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);

        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02', 'line_ids' => [$this->line($run, $omar)->id]])->assertSessionHasNoErrors();

        $this->assertEquals(4000, $this->line($run, $omar)->paid_amount);
        $this->assertEquals(0, $this->line($run, $sara)->paid_amount);
        $this->assertSame([['1010', 0.0, 4000.0], ['2200', 4000.0, 0.0]], $this->linesOf(PayrollPayment::query()->firstOrFail()->journal_entry_id));

        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();          // the rest
        $this->assertEquals(5590, $this->line($run, $sara)->paid_amount);
        $this->assertSame(2, PayrollPayment::query()->count());
    }

    public function test_salaries_are_paid_per_branch_out_of_that_branchs_cash(): void
    {
        $heli = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $sara = $this->sara();
        $nurse = $this->employee(['name' => 'Heliopolis nurse', 'basic_salary' => 4000, 'join_date' => '2026-01-01', 'branch_id' => $heli->id]);
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 10000);                                    // only the first branch has cash
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);

        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('amount');
        $this->assertSame(0, PayrollPayment::query()->count(), 'all or nothing');
        $this->assertEquals(0, $this->line($run, $sara)->paid_amount);

        $this->fund('cash', 5000, $heli->id);
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->assertSame(2, PayrollPayment::query()->count());
        $this->assertEqualsCanonicalizing([$this->branchId(), $heli->id], PayrollPayment::query()->pluck('branch_id')->all());
    }

    public function test_payments_cannot_exceed_the_cash_or_bank_in_hand_or_be_dated_in_the_future(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 1000);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);

        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('amount');
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('amount');
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-09'])->assertSessionHasErrors('paid_on');
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cheque', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('paid_from');
        $this->assertSame(0, PayrollPayment::query()->count());
    }

    public function test_nothing_can_be_paid_before_the_month_is_in_the_books_or_for_someone_left_out(): void
    {
        $sara = $this->sara(); $omar = $this->employee(['name' => 'Omar', 'basic_salary' => 4000, 'join_date' => '2026-01-01', 'branch_id' => $this->branchId()]);
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 20000);
        $this->prepare();
        $run = $this->theRun();

        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('lines');             // still a draft

        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$this->line($run, $omar)->id}", ['excluded' => true]);
        $this->postRun($run);
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->assertEquals(0, $this->line($run, $omar)->paid_amount);
        $this->assertEquals(5590, PayrollPayment::query()->sum('amount'));
    }

    public function test_a_payment_can_be_cancelled_and_the_person_is_owed_again(): void
    {
        $sara = $this->sara();
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 20000);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02']);
        $p = PayrollPayment::query()->firstOrFail();

        $this->again();
        $this->post("/payroll-payments/{$p->id}/void", [])->assertSessionHasErrors('reason');
        $this->again();
        $this->post("/payroll-payments/{$p->id}/void", ['reason' => 'Wrong drawer'])->assertSessionHasNoErrors();

        $this->assertSame('voided', $p->refresh()->status);
        $this->assertEquals(0, $this->line($run, $sara)->paid_amount);
        $this->assertEqualsWithDelta(-5590, $this->ledger('2200'), 0.001, 'owed to the staff again');
        $this->again();
        $this->post("/payroll-payments/{$p->id}/void", ['reason' => 'again'])->assertSessionHasErrors('reason');
        $this->assertDatabaseHas('audit_logs', ['event' => 'payroll.payment_voided']);
    }

    // ── the screens ─────────────────────────────────────────────────────

    public function test_the_month_page_carries_the_lines_the_departments_and_what_each_person_may_do(): void
    {
        $this->sara(); $this->employee(['name' => 'Omar', 'basic_salary' => 4000, 'department' => 'front', 'join_date' => '2026-01-01']);
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();

        $this->get("/payroll/{$run->id}")->assertInertia(fn (Assert $p) => $p->component('Payroll/Show')->where('run.status', 'draft')->where('run.month', '2026-10')->has('lines', 2)
            ->where('lines.0.name', 'Omar')->where('lines.1.name', 'Sara Adel')->where('lines.1.net', fn ($v) => abs($v - 5590) < 0.01)
            ->has('departments', 2)->where('can_post', true)->where('can_prepare', true));

        $this->signIn(UserRole::HrOfficer);
        $this->get("/payroll/{$run->id}")->assertInertia(fn (Assert $p) => $p->where('can_post', false)->where('can_prepare', true));
    }

    public function test_the_months_list_suggests_last_month_early_in_the_month(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);

        $this->get('/payroll')->assertInertia(fn (Assert $p) => $p->where('suggest', '2026-10')->where('this_month', '2026-11')->where('rules.employee_percent', fn ($v) => abs($v - 11) < 0.001)->where('can_rules', true));
    }

    public function test_payslips_open_only_for_a_month_in_the_books_and_only_for_people_who_were_paid_for(): void
    {
        $sara = $this->sara(); $omar = $this->employee(['name' => 'Omar', 'basic_salary' => 4000, 'join_date' => '2026-01-01']);
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();

        $this->get("/payroll/{$run->id}/slips")->assertNotFound();                         // still a draft

        $this->again();
        $this->put("/payroll/{$run->id}/lines/{$this->line($run, $omar)->id}", ['excluded' => true]);
        $this->postRun($run);

        $this->get("/payroll/{$run->id}/slips")->assertInertia(fn (Assert $p) => $p->component('Payroll/Slips')->has('slips', 1)->where('slips.0.name', 'Sara Adel')->where('slips.0.items.allowances.0.name', 'Transport')->has('clinic.name'));
        $this->get("/payroll/{$run->id}/slips?line={$this->line($run, $sara)->id}")->assertOk();
        $this->get("/payroll/{$run->id}/slips?line={$this->line($run, $omar)->id}")->assertNotFound();
    }

    public function test_a_cancelled_month_has_no_payslips(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);
        $this->again();
        $this->post("/payroll/{$run->id}/cancel", ['reason' => 'x']);

        $this->get("/payroll/{$run->id}/slips")->assertNotFound();
    }

    // ── the pay details in the employee file ────────────────────────────

    public function test_the_employee_file_keeps_insurance_tax_allowances_and_fixed_deductions(): void
    {
        $this->signIn(UserRole::HrOfficer);

        $this->post('/employees', [
            'name' => 'Nour Hassan', 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-10-01', 'basic_salary' => 8000, 'insured' => true, 'insurance_salary' => 6000, 'monthly_income_tax' => 120.5,
            'allowances' => [['name' => 'Housing', 'amount' => 800], ['name' => 'Transport', 'name_ar' => 'مواصلات', 'amount' => 300]], 'deductions' => [['name' => 'Loan', 'amount' => 200]],
        ])->assertSessionHasNoErrors();

        $e = Employee::query()->firstOrFail();
        $this->assertTrue($e->insured);
        $this->assertEquals(6000, $e->insurance_salary);
        $this->assertEquals(120.5, $e->monthly_income_tax);
        $this->assertSame(['Housing', 'Transport'], $e->payItems()->where('kind', 'allowance')->pluck('name')->all());
        $this->assertSame(['Loan'], $e->payItems()->where('kind', 'deduction')->pluck('name')->all());

        $this->again();
        $this->patch("/employees/{$e->id}", ['name' => 'Nour Hassan', 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-10-01', 'basic_salary' => 8000, 'monthly_income_tax' => 0, 'allowances' => [['name' => 'Housing', 'amount' => 900]], 'deductions' => []])->assertSessionHasNoErrors();
        $e->refresh();
        $this->assertFalse($e->insured, 'an unticked box switches it off');
        $this->assertSame([900.0], $e->payItems()->where('kind', 'allowance')->pluck('amount')->all());
        $this->assertSame(0, $e->payItems()->where('kind', 'deduction')->count());
        $log = \App\Models\AuditLog::query()->where('event', 'employee.updated')->firstOrFail();
        $this->assertEquals(120.5, $log->properties['tax_from']);
    }

    public function test_the_pay_details_are_checked_and_seen_only_by_the_owner_and_hr(): void
    {
        $this->signIn(UserRole::Owner);
        $body = ['name' => 'Nour', 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-10-01', 'basic_salary' => 8000];

        $this->post('/employees', array_merge($body, ['monthly_income_tax' => -1]))->assertSessionHasErrors('monthly_income_tax');
        $this->again();
        $this->post('/employees', array_merge($body, ['allowances' => [['name' => '', 'amount' => 5]]]))->assertSessionHasErrors('allowances.0.name');
        $this->again();
        $this->post('/employees', array_merge($body, ['deductions' => [['name' => 'Loan', 'amount' => 'much']]]))->assertSessionHasErrors('deductions.0.amount');
        $this->again();
        $this->post('/employees', array_merge($body, ['insurance_salary' => -5]))->assertSessionHasErrors('insurance_salary');
        $this->assertSame(0, Employee::query()->count());

        $e = $this->sara();
        $this->get("/employees/{$e->id}")->assertInertia(fn (Assert $p) => $p->where('e.insured', true)->where('e.allowances.0.name', 'Transport')->where('e.deductions.0.name', 'Loan'));
        $this->signIn(UserRole::BranchManager);
        $this->get("/employees/{$e->id}")->assertInertia(fn (Assert $p) => $p->missing('e.insured')->missing('e.allowances')->missing('e.monthly_income_tax'));
    }

    // ── other clinics, and the database ─────────────────────────────────

    public function test_another_clinics_payroll_does_not_exist_for_us(): void
    {
        $other = $this->makeCompany();
        $run   = PayrollRun::withoutGlobalScopes()->create(['company_id' => $other->id, 'number' => 'PR-2026-10-00001', 'series_ym' => 202610, 'seq' => 1, 'month' => '2026-10', 'status' => 'posted', 'rules' => []]);
        $pay   = PayrollPayment::withoutGlobalScopes()->create(['company_id' => $other->id, 'run_id' => $run->id, 'number' => 'SP-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'amount' => 5, 'paid_from' => 'cash', 'paid_on' => '2026-11-02']);
        $this->signIn(UserRole::Owner);

        $this->get("/payroll/{$run->id}")->assertNotFound();
        $this->post("/payroll/{$run->id}/post")->assertNotFound();
        $this->post("/payroll/{$run->id}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertNotFound();
        $this->get("/payroll/{$run->id}/slips")->assertNotFound();
        $this->post("/payroll-payments/{$pay->id}/void", ['reason' => 'x'])->assertNotFound();
        $this->get('/payroll')->assertInertia(fn (Assert $p) => $p->has('runs', 0));
    }

    public function test_the_new_tables_and_accounts_exist(): void
    {
        foreach (['employee_pay_items', 'payroll_runs', 'payroll_lines', 'payroll_payments', 'payroll_payment_lines'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertTrue(Schema::hasColumn($table, 'company_id'), "{$table} must carry company_id so deleting an organization removes it");
        }
        foreach (['insured', 'insurance_salary', 'monthly_income_tax'] as $column) {
            $this->assertTrue(Schema::hasColumn('employees', $column), $column);
        }
        foreach (['2210', '2220', '2230'] as $code) {
            $this->assertTrue(\App\Models\Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', $code)->exists(), "account {$code}");
        }
    }

    public function test_the_books_still_balance_after_a_month_of_payroll_and_payments(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 20000);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02']);

        $this->assertEqualsWithDelta(0, (float) DB::table('journal_lines')->where('company_id', $this->company->id)->selectRaw('sum(debit) - sum(credit) as d')->value('d'), 0.001);
        $this->assertEqualsWithDelta(1785, -$this->ledger('2210'), 0.001, 'owed to the insurance authority: both shares');
        $this->assertEqualsWithDelta(250, -$this->ledger('2220'), 0.001, 'owed to the tax office');
    }

    // ── the days a person was here ──────────────────────────────────────

    /** Moves "now" to another day; sign in again afterwards. */
    private function on(string $day): void
    {
        \Illuminate\Support\Carbon::setTestNow("{$day} 10:00:00");
        $this->again();
    }

    public function test_unpaid_leave_after_the_last_day_is_not_taken_off_the_days_he_worked(): void
    {
        $this->on('2026-12-02');
        $gone   = $this->employee(['name' => 'Mostafa Rizk', 'basic_salary' => 4600, 'status' => 'left', 'end_date' => '2026-11-12']);
        $across = $this->employee(['name' => 'Across', 'basic_salary' => 4600, 'status' => 'left', 'end_date' => '2026-11-12']);
        $inside = $this->employee(['name' => 'Inside', 'basic_salary' => 4600, 'status' => 'left', 'end_date' => '2026-11-12']);
        $this->leaveFor($gone, '2026-11-14', '2026-11-15', ['type' => 'unpaid', 'status' => 'approved', 'days' => 2]);
        $this->leaveFor($across, '2026-11-11', '2026-11-15', ['type' => 'unpaid', 'status' => 'approved', 'days' => 4]);
        $this->leaveFor($inside, '2026-11-03', '2026-11-04', ['type' => 'unpaid', 'status' => 'approved', 'days' => 2]);
        $this->signIn(UserRole::Owner);

        $this->prepare('2026-11')->assertSessionHasNoErrors();

        $run = $this->theRun();
        $this->assertEquals([0, 1840], [$this->line($run, $gone)->unpaid_days, $this->line($run, $gone)->net], '4600 × 12 ÷ 30');
        $this->assertEquals([2, 1533.33], [$this->line($run, $across)->unpaid_days, $this->line($run, $across)->net], 'the 11th and the 12th: 1840 − 306.67');
        $this->assertEquals([2, 1533.33], [$this->line($run, $inside)->unpaid_days, $this->line($run, $inside)->net], 'leave on days he worked is still taken off');
    }

    public function test_the_time_away_before_coming_back_is_not_paid(): void
    {
        $this->on('2026-12-31');
        $reda = $this->employee(['name' => 'Reda Zaki', 'basic_salary' => 4500, 'status' => 'left', 'end_date' => '2026-11-10']);
        $same = $this->employee(['name' => 'Same month', 'basic_salary' => 4500, 'status' => 'left', 'end_date' => '2026-12-05']);
        $this->leaveFor($reda, '2026-12-07', '2026-12-15', ['type' => 'unpaid', 'status' => 'approved', 'days' => 8]);
        $this->signIn(UserRole::Owner);
        foreach ([$reda, $same] as $e) {
            $this->again();
            $this->post("/employees/{$e->id}/reactivate", ['back_on' => '2026-12-14'])->assertSessionHasNoErrors();
        }

        $this->prepare('2026-12')->assertSessionHasNoErrors();
        $run = $this->theRun();
        $r = $this->line($run, $reda);
        $this->assertSame([18, 31], [$r->employed_days, $r->month_days]);
        $this->assertEquals([2612.9, 2], [$r->basic, $r->unpaid_days], '4500 × 18 ÷ 31, and only the 14th and 15th of the leave');
        $this->assertEquals([23, 3338.71], [$this->line($run, $same)->employed_days, $this->line($run, $same)->net], '5 days and 18 days: 4500 × 23 ÷ 31');

        $this->prepare('2026-11')->assertSessionHasNoErrors();
        $this->assertEquals([10, 1500], [$this->line($this->theRun(), $reda)->employed_days, $this->line($this->theRun(), $reda)->net], 'the days before he left are still paid');
    }

    public function test_a_person_away_the_whole_month_is_not_in_it(): void
    {
        $this->on('2027-01-10');
        $reda  = $this->employee(['name' => 'Reda Zaki', 'status' => 'left', 'end_date' => '2026-11-10']);
        $other = $this->employee(['name' => 'Here all along']);
        $this->signIn(UserRole::Owner);
        $this->post("/employees/{$reda->id}/reactivate", ['back_on' => '2027-01-05'])->assertSessionHasNoErrors();

        $this->prepare('2026-12')->assertSessionHasNoErrors();

        $this->assertSame([$other->id], PayrollLine::query()->where('run_id', $this->theRun()->id)->pluck('employee_id')->all());
    }

    // ── a doctor's fixed monthly amount ─────────────────────────────────

    /** Dr. Hossam: 6,000 a month in his staff file, linked to his login, and these terms on the Doctors page. */
    private function hossam(array $terms, array $over = []): Employee
    {
        $user = $this->makeUser(UserRole::Doctor, $this->company, ['name' => 'Dr. Hossam Refaat']);
        foreach ($terms as $t) {
            \App\Models\DoctorContract::create($t + ['company_id' => $this->company->id, 'user_id' => $user->id, 'percent' => null, 'categories' => [], 'in_payroll' => true]);
        }

        return $this->employee($over + ['name' => 'Dr. Hossam Refaat', 'basic_salary' => 6000, 'user_id' => $user->id, 'branch_id' => $this->branchId()]);
    }

    public function test_a_doctors_monthly_amount_that_is_ticked_is_in_his_pay_the_books_and_the_payslip(): void
    {
        $e = $this->hossam([['starts_on' => '2026-10-01', 'fixed_monthly' => 4800]], ['monthly_income_tax' => 150]);
        AttendanceMark::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'work_date' => '2026-10-12', 'status' => 'absent']);
        $this->signIn(UserRole::Owner);
        $this->prepare()->assertSessionHasNoErrors();
        $run = $this->theRun();
        AttendanceMark::query()->delete();
        $this->assertEquals([4800, 200, 10600], [$this->line($run, $e)->allowances, $this->line($run, $e)->absence_deduction, $this->line($run, $e)->gross], 'a day absent takes a day of the basic salary only');

        $this->again();
        $this->post("/payroll/{$run->id}/recalculate")->assertSessionHasNoErrors();
        $this->postRun($run)->assertSessionHasNoErrors();

        $l = $this->line($run, $e);
        $this->assertEquals([6000, 4800, 10800, 10650], [$l->basic, $l->allowances, $l->gross, $l->net]);
        $this->assertSame([['2200', 0.0, 10650.0], ['2220', 0.0, 150.0], ['5200', 10800.0, 0.0]], $this->linesOf($run->refresh()->entry_ids[0]));
        $this->assertEqualsWithDelta(0, $this->ledger('5100') + $this->ledger('2010'), 0.001, 'nothing in the commissions');
        $this->assertEqualsWithDelta(0, \App\Services\CommissionService::balance($e->user_id), 0.001);
        $this->get("/payroll/{$run->id}/slips")->assertInertia(fn (Assert $p) => $p->has('slips.0.items.allowances', 1)->where('slips.0.items.allowances.0.earned', true)
            ->where('slips.0.items.allowances.0.amount', fn ($v) => abs($v - 4800) < 0.005)->where('slips.0.items.allowances.0.name', trans('ui.pr_monthly_amount', [], 'en'))->where('slips.0.items.allowances.0.name_ar', trans('ui.pr_monthly_amount', [], 'ar')));
    }

    public function test_a_monthly_amount_that_is_not_ticked_changes_nothing(): void
    {
        $e = $this->hossam([['starts_on' => '2026-10-01', 'fixed_monthly' => 4000, 'in_payroll' => false]]);
        $this->signIn(UserRole::Owner);

        $this->prepare()->assertSessionHasNoErrors();

        $this->assertEquals([0, 6000], [$this->line($this->theRun(), $e)->allowances, $this->line($this->theRun(), $e)->net]);
        $this->assertSame([], $this->line($this->theRun(), $e)->items['allowances']);
    }

    public function test_the_monthly_amount_follows_the_terms_of_each_day_and_only_the_days_he_was_here(): void
    {
        $this->on('2026-12-02');
        $two    = $this->hossam([['starts_on' => '2026-10-01', 'fixed_monthly' => 4000], ['starts_on' => '2026-11-16', 'fixed_monthly' => 4800]]);
        $one    = $this->hossam([['starts_on' => '2026-10-01', 'fixed_monthly' => 4000, 'in_payroll' => false], ['starts_on' => '2026-11-16', 'fixed_monthly' => 4800]]);
        $joined = $this->hossam([['starts_on' => '2026-01-01', 'fixed_monthly' => 4000]], ['join_date' => '2026-10-18']);
        $other  = $this->employee(['name' => 'No login', 'basic_salary' => 6000]);
        $this->signIn(UserRole::Owner);

        $this->prepare('2026-11')->assertSessionHasNoErrors();
        $run = $this->theRun();
        $this->assertEquals(4400, $this->line($run, $two)->allowances, '4000 × 15 ÷ 30 + 4800 × 15 ÷ 30');
        $this->assertEquals(2400, $this->line($run, $one)->allowances, 'only the days of the ticked terms');
        $this->assertEquals(0, $this->line($run, $other)->allowances);

        $this->prepare('2026-10')->assertSessionHasNoErrors();
        $l = $this->line($this->theRun(), $joined);
        $this->assertEquals([2709.68, 1806.45, 4516.13], [$l->basic, $l->allowances, $l->net], '14 of 31 days of 6000 and of 4000');
    }

    public function test_a_month_in_the_books_does_not_take_a_monthly_amount_added_later(): void
    {
        $e = $this->hossam([['starts_on' => '2026-10-01', 'fixed_monthly' => 4000, 'in_payroll' => false]]);
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run)->assertSessionHasNoErrors();

        \App\Models\DoctorContract::query()->update(['in_payroll' => true]);

        $this->assertEquals(6000, $this->line($run, $e)->net);
        $this->assertEqualsWithDelta(6000, $this->ledger('5200'), 0.001);
        $this->again();
        $this->post("/payroll/{$run->id}/recalculate")->assertSessionHasErrors('status');
    }

    // ── a person of no branch ───────────────────────────────────────────

    public function test_a_person_without_a_branch_is_a_cost_of_the_whole_clinic_and_of_no_branch(): void
    {
        $heli = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $this->employee(['name' => 'Dr. Tamer Fouad', 'basic_salary' => 7000]);
        $this->employee(['name' => 'Nurse', 'basic_salary' => 4000, 'branch_id' => $heli->id]);
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run)->assertSessionHasNoErrors();

        $byBranch = DB::table('journal_entries')->whereIn('id', $run->refresh()->entry_ids)->get()->keyBy(fn ($e) => $e->branch_id ?? 'none');
        $this->assertEqualsCanonicalizing(['none', $heli->id], $byBranch->keys()->all());
        $this->assertSame([['2200', 0.0, 7000.0], ['5200', 7000.0, 0.0]], $this->linesOf($byBranch['none']->id));
        $cost = fn (?int $branch) => \App\Services\StatementService::income($this->company->id, '2026-10-01', '2026-10-31', $branch)['net_profit'];
        $this->assertEqualsWithDelta(-11000, $cost(null), 0.001, 'all branches');
        $this->assertEqualsWithDelta(-4000, $cost($heli->id), 0.001);
        $this->assertEqualsWithDelta(0, $cost($this->branchId()), 0.001, 'not the branch of the person who pressed');

        $this->fund('bank', 20000);
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$this->branchId(), $heli->id], PayrollPayment::query()->pluck('branch_id')->all(), 'the money still leaves a branch');
        $this->assertEqualsWithDelta(0, $this->ledger('2200'), 0.001);
    }

    public function test_the_staff_report_of_one_branch_says_that_a_person_without_a_branch_is_left_out(): void
    {
        $heli = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $this->employee(['name' => 'Dr. Tamer Fouad', 'basic_salary' => 7000]);
        $this->employee(['name' => 'Nurse', 'basic_salary' => 4000, 'branch_id' => $heli->id]);
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $this->postRun($this->theRun())->assertSessionHasNoErrors();

        $url = '/reports/people?from=2026-10-01&to=2026-10-31&branch=';
        foreach ([[$heli->id, 4000, true], ['all', 11000, false]] as [$branch, $cost, $said]) {
            $this->again();
            $report = $this->get($url.$branch)->assertOk()->viewData('page')['props']['report'];
            $this->assertEquals($cost, collect($report['blocks'][0]['items'])->firstWhere('key', 'payroll_cost')['value']);
            $this->assertSame($said, $report['one_branch'] ?? false, (string) $branch);

            $file = tempnam(sys_get_temp_dir(), 'rp');
            file_put_contents($file, $this->get($url.$branch.'&export=xlsx')->assertOk()->getContent());
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($file) === true);
            $text = implode('', array_map(fn ($i) => $zip->getFromIndex($i), range(0, $zip->numFiles - 1)));
            unlink($file);
            $this->assertSame($said, str_contains($text, __('ui.an_people_note')), (string) $branch);
        }
    }

    // ── taking a month back ─────────────────────────────────────────────

    private function cancelRun(PayrollRun $run, string $reason = 'Wrong rates')
    {
        $this->again();

        return $this->post("/payroll/{$run->id}/cancel", ['reason' => $reason]);
    }

    /** Debits minus credits on an account between two days. */
    private function moved(string $code, string $from, string $to): float
    {
        return (float) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.company_id', $this->company->id)->where('a.code', $code)->whereBetween('e.date', [$from, $to])->selectRaw('coalesce(sum(l.debit) - sum(l.credit), 0) as b')->value('b');
    }

    public function test_a_month_cancelled_next_month_and_made_again_counts_once_in_its_own_month(): void
    {
        $heli = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $this->sara();
        $this->employee(['name' => 'Nurse', 'basic_salary' => 4000, 'branch_id' => $heli->id]);
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $first = $this->theRun();
        $this->postRun($first)->assertSessionHasNoErrors();

        $this->cancelRun($first)->assertSessionHasNoErrors();
        $this->prepare()->assertSessionHasNoErrors();
        $this->postRun($this->theRun())->assertSessionHasNoErrors();

        // one month of it: 6600 + 4000 earned, 1125 insurance of the clinic, 5590 + 4000 net, 660 + 1125 insurance, 250 tax, 100 loan
        foreach (['5200' => 10600, '5210' => 1125, '2200' => -9590, '2210' => -1785, '2220' => -250, '2230' => -100] as $code => $once) {
            $this->assertEqualsWithDelta($once, $this->moved((string) $code, '2026-10-01', '2026-10-31'), 0.001, "October on {$code}");
            $this->assertEqualsWithDelta(0, $this->moved((string) $code, '2026-11-01', '2026-11-30'), 0.001, "November on {$code}");
        }
        $back = \App\Models\JournalEntry::query()->whereIn('reverses_id', $first->refresh()->entry_ids)->get();
        $this->assertCount(2, $back);
        $this->assertSame(['2026-10-31'], $back->map(fn ($e) => $e->date->toDateString())->unique()->all());
        $this->assertEqualsCanonicalizing([$this->branchId(), $heli->id], $back->pluck('branch_id')->all(), 'each branch gets its own back');
    }

    public function test_a_month_that_is_closed_cannot_be_taken_back(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run)->assertSessionHasNoErrors();
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->cancelRun($run)->assertSessionHasErrors('reason');

        $this->assertSame('posted', $run->refresh()->status);
        $this->assertEqualsWithDelta(6600, $this->ledger('5200'), 0.001);
    }

    public function test_a_cancelled_salary_payment_is_still_dated_the_day_it_is_cancelled(): void
    {
        $this->sara();
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 20000);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run);
        $this->again();
        $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-01'])->assertSessionHasNoErrors();
        $p = PayrollPayment::query()->firstOrFail();
        $this->again();
        $this->post("/payroll-payments/{$p->id}/void", ['reason' => 'Wrong drawer'])->assertSessionHasNoErrors();

        $this->assertSame('2026-11-02', \App\Models\JournalEntry::query()->where('reverses_id', $p->journal_entry_id)->firstOrFail()->date->toDateString());
    }

    public function test_a_month_whose_insurance_was_paid_over_cannot_be_taken_back_until_that_payment_is_cancelled(): void
    {
        $this->sara();
        $owner = $this->signIn(UserRole::Owner);
        $this->fund('bank', 5000);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run)->assertSessionHasNoErrors();
        $paid = \App\Services\MoneyService::record($owner, ['kind' => 'insurance', 'amount' => 1785, 'moved_on' => '2026-11-02', 'place' => 'bank', 'branch_id' => $this->branchId()]);

        $this->cancelRun($run)->assertSessionHasErrors(['reason' => __('ui.mv_already_paid_over')]);
        $this->assertSame('posted', $run->refresh()->status);
        $this->assertSame(0, \App\Models\JournalEntry::query()->whereNotNull('reverses_id')->count(), 'nothing is half taken back');

        \App\Services\MoneyService::void($paid, $owner, 'Paid by mistake');
        $this->cancelRun($run)->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $run->refresh()->status);
    }

    public function test_a_month_being_prepared_can_be_dropped_without_touching_the_books(): void
    {
        $this->sara();
        $this->signIn(UserRole::HrOfficer);
        $this->prepare()->assertSessionHasNoErrors();
        $run = $this->theRun();
        $this->prepare()->assertSessionHasErrors(['month' => __('ui.pr_month_draft', ['month' => '2026-10'])]);
        $this->cancelRun($run)->assertForbidden();

        $this->signIn(UserRole::Accountant);
        $this->cancelRun($run, '')->assertSessionHasErrors('reason');
        $this->cancelRun($run, 'Wrong month')->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 'Wrong month'], [$run->refresh()->status, $run->cancel_reason]);
        $this->assertSame(0, DB::table('journal_entries')->where('company_id', $this->company->id)->count());
        $this->cancelRun($run)->assertSessionHasErrors('reason');                          // twice

        $this->prepare()->assertSessionHasNoErrors();
        $this->postRun($this->theRun())->assertSessionHasNoErrors();
        $this->prepare()->assertSessionHasErrors(['month' => __('ui.pr_month_exists', ['month' => '2026-10'])]);
    }

    public function test_salaries_cannot_be_paid_on_a_day_before_the_payroll(): void
    {
        $this->on('2026-10-28');
        $sara = $this->sara();
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 20000);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run)->assertSessionHasNoErrors();
        $pay = function (string $day) use ($run) {
            $this->again();

            return $this->post("/payroll/{$run->id}/pay", ['paid_from' => 'bank', 'paid_on' => $day]);
        };

        $pay('2026-10-03')->assertSessionHasErrors(['paid_on' => __('ui.pr_paid_before', ['date' => '2026-10-28'])]);
        $pay('2026-10-27')->assertSessionHasErrors('paid_on');
        $this->assertSame(0, PayrollPayment::query()->count());
        $this->get("/payroll/{$run->id}")->assertInertia(fn (Assert $p) => $p->where('run.entry_date', '2026-10-28'));

        $pay('2026-10-28')->assertSessionHasNoErrors();
        $this->assertEquals(5590, $this->line($run, $sara)->paid_amount);
    }

    public function test_an_emptied_pay_rule_is_refused_and_the_rules_stay(): void
    {
        $this->signIn(UserRole::Accountant);
        $before = PayrollService::rules($this->company->refresh());

        foreach (['employee_percent', 'employer_percent', 'divisor', 'hours_per_day', 'overtime_multiplier'] as $box) {
            $this->again();
            $this->put('/payroll/rules', array_replace($before, [$box => null]))->assertSessionHasErrors($box);
        }
        $this->assertSame($before, PayrollService::rules($this->company->refresh()));

        $this->again();
        $this->put('/payroll/rules', array_replace($before, ['employee_percent' => 0]))->assertSessionHasNoErrors();
        $this->assertEquals(0, PayrollService::rules($this->company->refresh())['employee_percent'], 'a typed 0 is a choice');
    }

    public function test_who_has_no_branch_is_paid_from_the_cash_of_the_branch_that_was_chosen(): void
    {
        $heli = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $this->employee(['name' => 'Dr. Tamer Fouad', 'basic_salary' => 7000]);
        $this->employee(['name' => 'Nurse', 'basic_salary' => 4000, 'branch_id' => $this->branchId()]);
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 20000);
        $this->fund('cash', 9000, $heli->id);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run)->assertSessionHasNoErrors();
        $asked = function () use ($run) {
            $this->again();

            return array_column(json_decode(json_encode($this->get("/payroll/{$run->id}")->viewData('page')['props']['cash_branches']), true), 'id');
        };
        $pay = function (array $over = []) use ($run) {
            $this->again();

            return $this->post("/payroll/{$run->id}/pay", $over + ['paid_from' => 'cash', 'paid_on' => '2026-11-02']);
        };

        $this->assertEqualsCanonicalizing([$this->branchId(), $heli->id], $asked());
        $pay(['cash_branch_id' => 999999])->assertSessionHasErrors('cash_branch_id');
        $pay(['cash_branch_id' => $heli->id])->assertSessionHasNoErrors();

        $this->assertEquals([$this->branchId() => 4000, $heli->id => 7000], PayrollPayment::query()->pluck('amount', 'branch_id')->all(), 'the nurse is still paid by her own branch');
        $cash = fn (int $b) => \App\Services\CashBalance::ledger($this->company->id, $b);
        $this->assertSame([16000.0, 2000.0], [$cash($this->branchId()), $cash($heli->id)]);
        $this->assertSame([], $asked(), 'nobody without a branch is waiting any more');
    }

    /** 3,100 a month, last day 10 October, back on the 14th, typed the 20th: paid 2,200, and 600 is missing. October is in the books already. */
    public function test_a_wrong_return_that_is_put_right_after_the_payroll_says_so_and_keeps_the_leave(): void
    {
        $e = $this->employee(['basic_salary' => 3100, 'status' => 'left', 'end_date' => '2026-10-10', 'branch_id' => $this->branchId()]);
        $this->signIn(UserRole::Owner);
        $do = function (string $what, array $body) use ($e) {
            $this->again();

            return $this->post("/employees/{$e->id}/{$what}", $body)->assertSessionHasNoErrors();
        };
        $do('reactivate', ['back_on' => '2026-10-20'])->assertSessionHas('success', __('ui.em_rejoined'));
        $leave = $this->leaveFor($e, '2026-11-15', '2026-11-19', ['status' => 'approved', 'days' => 5]);
        $this->prepare();
        $run   = $this->theRun();
        $made  = __('ui.pr_month_in_draft', ['month' => '2026-10']);
        $books = __('ui.pr_month_in_books', ['month' => '2026-10']);
        $do('end', ['end_date' => '2026-10-10'])->assertSessionHas('warning', __('ui.em_return_undone').' '.$made);
        $do('reactivate', ['back_on' => '2026-10-20'])->assertSessionHas('warning', __('ui.em_rejoined').'. '.$made);
        $this->postRun($run)->assertSessionHasNoErrors();

        $do('end', ['end_date' => '2026-10-10', 'end_reason' => 'x'])->assertSessionHas('warning', __('ui.em_return_undone').' '.$books);
        $this->assertDatabaseHas('audit_logs', ['event' => 'employee.left', 'description' => "{$e->code} {$e->name} left on 2026-10-10, the return on 2026-10-20 was taken back"]);
        $do('reactivate', ['back_on' => '2026-10-14'])->assertSessionHas('warning', __('ui.em_rejoined').'. '.$books);
        $this->assertSame('approved', $leave->fresh()->status);

        // he really leaves: the leave goes, and October has nothing to do with it
        $do('end', ['end_date' => '2026-11-02'])->assertSessionHas('success', __('ui.em_left_saved'));
        $this->assertSame('cancelled', $leave->fresh()->status);
    }

    public function test_a_branch_that_is_switched_off_is_not_the_one_that_pays(): void
    {
        $heli = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        Branch::query()->whereKey($this->branchId())->update(['is_active' => false]);
        $this->employee(['name' => 'Dr. Tamer Fouad', 'basic_salary' => 7000]);
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 9000, $heli->id);
        $this->prepare();
        $run = $this->theRun();
        $this->postRun($run)->assertSessionHasNoErrors();
        $this->again();
        $page = json_decode(json_encode($this->get("/payroll/{$run->id}")->viewData('page')['props']), true);

        $this->assertSame([[$heli->id], $heli->id], [array_column($page['cash_branches'], 'id'), $page['cash_branch']]);
    }

    public static function lateReturns(): array
    {
        return ['written down late, draft' => [null, false], 'written down late, in the books' => [null, true], 'typed in a later month, draft' => ['2026-11-01', false], 'typed in a later month, in the books' => ['2026-11-01', true]];
    }

    /** He left on 10 September and came back on 14 October, and the payroll of October was made without him: 18 days are not paid. */
    #[\PHPUnit\Framework\Attributes\DataProvider('lateReturns')]
    public function test_a_return_that_a_payroll_left_out_says_which_one(?string $wrong, bool $posted): void
    {
        $this->employee(['name' => 'Other', 'basic_salary' => 1000, 'branch_id' => $this->branchId()]);
        $e = $this->employee(['basic_salary' => 3100, 'status' => 'left', 'end_date' => '2026-09-10', 'branch_id' => $this->branchId()]);
        $this->signIn(UserRole::Owner);
        $do = function (string $what, array $body) use ($e) {
            $this->again();

            return $this->post("/employees/{$e->id}/{$what}", $body)->assertSessionHasNoErrors();
        };
        $wrong ? $do('reactivate', ['back_on' => $wrong]) : null;
        $this->prepare();
        $run = $this->theRun();
        $posted ? $this->postRun($run)->assertSessionHasNoErrors() : null;
        $this->assertSame(0, PayrollLine::query()->where('run_id', $run->id)->where('employee_id', $e->id)->count());
        $wrong ? $do('end', ['end_date' => '2026-09-10'])->assertSessionHas('success', __('ui.em_return_undone')) : null;

        $do('reactivate', ['back_on' => '2026-10-14'])->assertSessionHas('warning', __('ui.em_rejoined').'. '.__($posted ? 'ui.pr_month_in_books' : 'ui.pr_month_in_draft', ['month' => '2026-10']));
    }
}

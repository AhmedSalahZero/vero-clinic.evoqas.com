<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesStaff;
use Tests\TestCase;

/** Phase 8, step 2 — the staff file. "Now" is Monday 2 Nov 2026. */
class EmployeesTest extends TestCase
{
    use RefreshDatabase, BillsPatients, MakesStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function body(array $over = []): array
    {
        return array_merge(['name' => 'Nour Hassan', 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-10-01', 'basic_salary' => 8500], $over);
    }

    // ── adding and changing ─────────────────────────────────────────────

    public function test_the_owner_and_the_hr_officer_add_an_employee_and_get_the_next_number(): void
    {
        foreach ([[UserRole::Owner, 'EMP-0001'], [UserRole::HrOfficer, 'EMP-0002']] as [$role, $code]) {
            $this->again();
            $this->signIn($role);
            $this->post('/employees', $this->body(['name' => 'Person '.$code]))->assertSessionHasNoErrors();

            $e = Employee::query()->orderByDesc('id')->firstOrFail();
            $this->assertSame($code, $e->code);
            $this->assertSame('active', $e->status);
            $this->assertEquals(8500, $e->basic_salary);
            $this->assertSame(Branch::query()->orderBy('id')->value('id'), $e->branch_id, 'the first branch when none is chosen');
        }

        $this->assertDatabaseHas('audit_logs', ['event' => 'employee.created']);
    }

    public function test_each_clinic_numbers_its_own_staff(): void
    {
        $other = $this->makeCompany();
        $this->employee(['company_id' => $other->id, 'name' => 'Theirs']);
        $this->employee(['company_id' => $other->id, 'name' => 'Theirs too']);
        $this->signIn(UserRole::Owner);

        $this->post('/employees', $this->body())->assertSessionHasNoErrors();

        $this->assertSame('EMP-0001', Employee::query()->firstOrFail()->code);
    }

    public function test_only_the_owner_and_the_hr_officer_keep_the_file(): void
    {
        $e = $this->employee();

        foreach ([UserRole::BranchManager, UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist, UserRole::Cashier, UserRole::Accountant, UserRole::Pharmacist, UserRole::LabTech, UserRole::Auditor] as $role) {
            $this->again();
            $this->signIn($role);
            $this->post('/employees', $this->body())->assertForbidden();
            $this->patch("/employees/{$e->id}", $this->body())->assertForbidden();
            $this->post("/employees/{$e->id}/end", ['end_date' => '2026-11-01'])->assertForbidden();
        }

        $this->assertSame(1, Employee::query()->count());
        $this->assertEquals(9000, $e->refresh()->basic_salary);
    }

    public function test_the_form_is_checked(): void
    {
        $this->signIn(UserRole::Owner);
        $stranger = $this->makeUser(UserRole::Nurse, $this->makeCompany());
        $foreignBranch = Branch::withoutGlobalScopes()->where('company_id', '!=', $this->company->id)->value('id');
        $cases = [
            'name' => ['name' => ''], 'job_title' => ['job_title' => ''], 'department' => ['department' => 'kitchen'], 'join_date' => ['join_date' => 'soon'],
            'basic_salary' => ['basic_salary' => -1], 'annual_leave_days' => ['annual_leave_days' => 61], 'branch_id' => ['branch_id' => $foreignBranch], 'user_id' => ['user_id' => $stranger->id],
        ];

        foreach ($cases as $field => $over) {
            $this->again();
            $this->post('/employees', $this->body($over))->assertSessionHasErrors($field);
        }

        $this->again();
        $this->post('/employees', array_diff_key($this->body(), ['basic_salary' => 1]))->assertSessionHasErrors('basic_salary');
        $this->assertSame(0, Employee::query()->count());
    }

    public function test_an_account_can_be_linked_to_only_one_person(): void
    {
        $this->signIn(UserRole::Owner);
        $nurse = $this->makeUser(UserRole::Nurse, $this->company);

        $this->post('/employees', $this->body(['user_id' => $nurse->id]))->assertSessionHasNoErrors();
        $this->again();
        $this->post('/employees', $this->body(['name' => 'Someone else', 'user_id' => $nurse->id]))->assertSessionHasErrors('user_id');

        $this->assertSame(1, Employee::query()->count());
        $this->get('/employees/create')->assertInertia(fn (Assert $p) => $p->component('Employees/Form')->where('logins', fn ($l) => collect($l)->pluck('id')->doesntContain($nurse->id)));
    }

    public function test_a_change_is_saved_and_a_salary_change_is_recorded_with_both_figures(): void
    {
        $this->signIn(UserRole::HrOfficer);
        $e = $this->employee();

        $this->patch("/employees/{$e->id}", $this->body(['name' => 'Sara A.', 'basic_salary' => 9500, 'job_title' => 'Senior nurse']))->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('Senior nurse', $e->job_title);
        $this->assertEquals(9500, $e->basic_salary);
        $this->assertSame('EMP-0001', $e->code, 'the number never changes');
        $log = \App\Models\AuditLog::query()->where('event', 'employee.updated')->firstOrFail();
        $this->assertEquals(9000, $log->properties['salary_from']);
        $this->assertEquals(9500, $log->properties['salary_to']);
    }

    // ── who sees the salary ─────────────────────────────────────────────

    public function test_the_salary_goes_only_to_the_owner_and_the_hr_officer(): void
    {
        $e = $this->employee();

        foreach ([UserRole::Owner, UserRole::HrOfficer] as $role) {
            $this->signIn($role);
            $this->get('/employees')->assertInertia(fn (Assert $p) => $p->component('Employees/Index')->where('can_salary', true)->where('rows.data.0.basic_salary', fn ($v) => abs($v - 9000) < 0.01)->where('tiles.payroll', fn ($v) => abs($v - 9000) < 0.01));
            $this->get("/employees/{$e->id}")->assertInertia(fn (Assert $p) => $p->where('can_salary', true)->where('e.basic_salary', fn ($v) => abs($v - 9000) < 0.01));
        }

        $this->signIn(UserRole::BranchManager);
        $this->get('/employees')->assertOk()->assertInertia(fn (Assert $p) => $p->where('can_salary', false)->where('can_edit', false)->missing('rows.data.0.basic_salary')->where('tiles.payroll', null)->where('tiles.expiring', null));
        $this->get("/employees/{$e->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->missing('e.basic_salary')->where('e.national_id', null)->where('documents', null));
        $this->assertStringNotContainsString('basic_salary', $this->get('/employees')->getContent(), 'not even hidden in the page data');
    }

    public function test_nobody_else_may_open_the_staff_file(): void
    {
        $e = $this->employee();

        foreach ([UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist, UserRole::Cashier, UserRole::Accountant, UserRole::Pharmacist, UserRole::LabTech, UserRole::Auditor] as $role) {
            $this->signIn($role);
            $this->get('/employees')->assertForbidden();
            $this->get("/employees/{$e->id}")->assertForbidden();
        }
    }

    // ── the list ────────────────────────────────────────────────────────

    public function test_the_list_filters_by_department_status_and_search_and_counts_each_department(): void
    {
        $this->employee(['name' => 'Sara Adel']);
        $this->employee(['name' => 'Omar Said', 'job_title' => 'Receptionist', 'department' => 'front']);
        $this->employee(['name' => 'Old Timer', 'department' => 'front', 'status' => 'left', 'end_date' => '2026-09-30']);
        $this->signIn(UserRole::Owner);

        $this->get('/employees')->assertInertia(fn (Assert $p) => $p->where('rows.total', 2)->where('counts.all', 2)->where('counts.front', 1)->where('counts.medical', 1)->where('tiles.headcount', 2));
        $this->get('/employees?department=front')->assertInertia(fn (Assert $p) => $p->where('rows.total', 1)->where('rows.data.0.name', 'Omar Said'));
        $this->get('/employees?status=left')->assertInertia(fn (Assert $p) => $p->where('rows.total', 1)->where('rows.data.0.name', 'Old Timer'));
        $this->get('/employees?status=all')->assertInertia(fn (Assert $p) => $p->where('rows.total', 3));
        $this->get('/employees?q=receptionist')->assertInertia(fn (Assert $p) => $p->where('rows.total', 1));
        $this->get('/employees?q=EMP-0001')->assertInertia(fn (Assert $p) => $p->where('rows.total', 1)->where('rows.data.0.name', 'Sara Adel'));
    }

    public function test_a_person_tied_to_a_branch_sees_that_branchs_staff(): void
    {
        $maadi = Branch::query()->firstOrFail();
        $heli  = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $this->employee(['name' => 'In Maadi', 'branch_id' => $maadi->id]);
        $this->employee(['name' => 'In Heliopolis', 'branch_id' => $heli->id]);

        $this->signIn(UserRole::BranchManager, ['branch_id' => $heli->id]);
        $this->get('/employees')->assertInertia(fn (Assert $p) => $p->where('rows.total', 1)->where('rows.data.0.name', 'In Heliopolis'));

        $this->signIn(UserRole::Owner);
        $this->get('/employees')->assertInertia(fn (Assert $p) => $p->where('rows.total', 2));
    }

    public function test_the_tiles_count_new_hires_and_documents_about_to_expire(): void
    {
        $recent = $this->employee(['name' => 'Recent', 'join_date' => '2026-10-15']);
        $this->employee(['name' => 'Veteran', 'join_date' => '2020-01-01']);
        EmployeeDocument::create(['company_id' => $this->company->id, 'employee_id' => $recent->id, 'type' => 'license', 'name' => 'Licence', 'path' => 'x', 'expires_on' => '2026-11-20']);
        EmployeeDocument::create(['company_id' => $this->company->id, 'employee_id' => $recent->id, 'type' => 'id', 'name' => 'Old ID', 'path' => 'x', 'expires_on' => '2026-10-01']);
        EmployeeDocument::create(['company_id' => $this->company->id, 'employee_id' => $recent->id, 'type' => 'contract', 'name' => 'Contract', 'path' => 'x', 'expires_on' => '2027-06-01']);
        EmployeeDocument::create(['company_id' => $this->company->id, 'employee_id' => $recent->id, 'type' => 'other', 'name' => 'No date', 'path' => 'x']);
        $this->signIn(UserRole::Owner);

        $this->get('/employees')->assertInertia(fn (Assert $p) => $p->where('tiles.new_hires', 1)->where('tiles.expiring', 2));
    }

    // ── leaving and coming back ─────────────────────────────────────────

    public function test_a_person_who_leaves_is_marked_with_the_last_day_and_waiting_and_coming_leave_is_cancelled(): void
    {
        $this->signIn(UserRole::Owner);
        $e = $this->employee();
        $waiting = $this->leaveFor($e, '2026-11-15', '2026-11-16');
        $coming  = $this->leaveFor($e, '2026-11-22', '2026-11-23', ['status' => 'approved']);
        $past    = $this->leaveFor($e, '2026-10-05', '2026-10-06', ['status' => 'approved']);

        $this->post("/employees/{$e->id}/end", ['end_date' => '2026-11-01', 'end_reason' => 'Resigned'])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('left', $e->status);
        $this->assertSame('2026-11-01', $e->end_date->toDateString());
        $this->assertSame('Resigned', $e->end_reason);
        $this->assertSame('cancelled', $waiting->refresh()->status);
        $this->assertSame('cancelled', $coming->refresh()->status);
        $this->assertSame('approved', $past->refresh()->status, 'leave already taken stays as it was');
        $this->assertDatabaseHas('audit_logs', ['event' => 'employee.left']);

        $this->again();
        $this->post("/employees/{$e->id}/end", ['end_date' => '2026-11-01'])->assertStatus(422);
    }

    public function test_the_last_day_cannot_be_before_joining_or_in_the_future(): void
    {
        $this->signIn(UserRole::Owner);
        $e = $this->employee(['join_date' => '2026-06-01']);

        $this->post("/employees/{$e->id}/end", ['end_date' => '2026-05-31'])->assertSessionHasErrors('end_date');
        $this->again();
        $this->post("/employees/{$e->id}/end", ['end_date' => '2026-11-03'])->assertSessionHasErrors('end_date');
        $this->again();
        $this->post("/employees/{$e->id}/end", [])->assertSessionHasErrors('end_date');
        $this->assertSame('active', $e->refresh()->status);
    }

    public function test_someone_who_left_can_come_back(): void
    {
        $this->signIn(UserRole::HrOfficer);
        $e = $this->employee(['status' => 'left', 'end_date' => '2026-10-01', 'end_reason' => 'x']);

        $this->post("/employees/{$e->id}/reactivate", ['back_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('active', $e->status);
        $this->assertNull($e->end_date);
        $this->again();
        $this->post("/employees/{$e->id}/reactivate", ['back_on' => '2026-11-02'])->assertStatus(422);
    }

    public function test_coming_back_asks_for_the_day_and_keeps_the_time_away(): void
    {
        $this->signIn(UserRole::HrOfficer);
        $e = $this->employee(['status' => 'left', 'end_date' => '2026-10-10']);
        $back = function (array $body) use ($e) {
            $this->again();

            return $this->post("/employees/{$e->id}/reactivate", $body);
        };

        $back([])->assertSessionHasErrors('back_on');
        foreach (['2026-10-10', '2026-10-01', '2026-11-03', 'soon'] as $bad) {          // the last day, before it, tomorrow
            $back(['back_on' => $bad])->assertSessionHasErrors('back_on');
        }
        $this->assertSame('left', $e->refresh()->status);

        $back(['back_on' => '2026-10-14'])->assertSessionHasNoErrors();
        $this->assertEquals([['from' => '2026-10-11', 'to' => '2026-10-13']], $e->refresh()->away);

        // leaves again, not before the day he came back, and comes back the next day: nothing to keep
        $this->again();
        $this->post("/employees/{$e->id}/end", ['end_date' => '2026-10-13'])->assertSessionHasErrors('end_date');
        $this->again();
        $this->post("/employees/{$e->id}/end", ['end_date' => '2026-10-20'])->assertSessionHasNoErrors();
        $back(['back_on' => '2026-10-21'])->assertSessionHasNoErrors();
        $this->assertEquals([['from' => '2026-10-11', 'to' => '2026-10-13']], $e->refresh()->away);

        $this->again();
        $this->post("/employees/{$e->id}/end", ['end_date' => '2026-10-25'])->assertSessionHasNoErrors();
        $back(['back_on' => '2026-10-30'])->assertSessionHasNoErrors();
        $this->assertEquals([['from' => '2026-10-11', 'to' => '2026-10-13'], ['from' => '2026-10-26', 'to' => '2026-10-29']], $e->refresh()->away);
        $this->assertDatabaseHas('audit_logs', ['event' => 'employee.rejoined']);
    }

    // ── the branch ──────────────────────────────────────────────────────

    public function test_a_person_of_no_branch_stays_of_no_branch_in_a_clinic_with_branches(): void
    {
        $first = Branch::query()->orderBy('id')->value('id');
        $heli  = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $this->signIn(UserRole::HrOfficer);

        $this->post('/employees', $this->body(['branch_id' => null]))->assertSessionHasNoErrors();
        $e = Employee::query()->orderByDesc('id')->firstOrFail();
        $this->assertNull($e->branch_id);

        $this->again();
        $this->patch("/employees/{$e->id}", $this->body(['branch_id' => $heli->id]))->assertSessionHasNoErrors();
        $this->assertSame($heli->id, $e->refresh()->branch_id);
        $this->again();
        $this->patch("/employees/{$e->id}", $this->body())->assertSessionHasNoErrors();
        $this->assertSame($heli->id, $e->refresh()->branch_id, 'a form that does not say leaves it');
        $this->again();
        $this->patch("/employees/{$e->id}", $this->body(['branch_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull($e->refresh()->branch_id);

        $this->get('/employees/create')->assertInertia(fn (Assert $p) => $p->where('default_branch', null)->has('branch_list', 2));
        $this->withSession(['branch_id' => $heli->id])->get('/employees/create')->assertInertia(fn (Assert $p) => $p->where('default_branch', $heli->id));
        $this->withSession(['branch_id' => 0]);

        $this->signIn(UserRole::HrOfficer, ['branch_id' => $first]);
        $this->again();
        $this->post('/employees', $this->body(['name' => 'Of the branch', 'branch_id' => null]))->assertSessionHasNoErrors();
        $this->assertSame($first, Employee::query()->orderByDesc('id')->firstOrFail()->branch_id, 'someone tied to a branch adds to it');
        $this->get('/employees/create')->assertInertia(fn (Assert $p) => $p->where('default_branch', $first)->has('branch_list', 1));
    }

    public function test_a_clinic_with_one_branch_always_has_it(): void
    {
        $only = Branch::query()->orderBy('id')->value('id');
        $this->signIn(UserRole::Owner);

        $this->get('/employees/create')->assertInertia(fn (Assert $p) => $p->where('default_branch', $only));
        $this->post('/employees', $this->body(['branch_id' => null]))->assertSessionHasNoErrors();
        $this->assertSame($only, Employee::query()->firstOrFail()->branch_id);
    }

    // ── allowances ──────────────────────────────────────────────────────

    public function test_an_allowance_keeps_its_arabic_name_and_a_half_filled_row_is_refused(): void
    {
        $this->signIn(UserRole::HrOfficer);

        $this->post('/employees', $this->body(['allowances' => [['name' => 'Transport', 'name_ar' => 'بدل انتقال', 'amount' => 150], ['name' => 'Uniform', 'name_ar' => null, 'amount' => null]]]))->assertSessionHasErrors('allowances.1.amount');
        $this->assertSame(0, Employee::query()->count(), 'nothing is saved when one row is refused');

        $this->again();
        $this->post('/employees', $this->body(['allowances' => [['name' => 'Transport', 'name_ar' => 'بدل انتقال', 'amount' => 150]]]))->assertSessionHasNoErrors();
        $e = Employee::query()->firstOrFail();
        $this->get("/employees/{$e->id}/edit")->assertInertia(fn (Assert $p) => $p->where('e.allowances.0.name', 'Transport')->where('e.allowances.0.name_ar', 'بدل انتقال'));
    }

    public function test_an_allowance_that_is_already_paid_from_the_doctors_terms_is_pointed_out(): void
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $terms  = \App\Models\DoctorContract::create(['company_id' => $this->company->id, 'user_id' => $doctor->id, 'starts_on' => '2026-10-01', 'percent' => null, 'categories' => [], 'fixed_monthly' => 4000, 'in_payroll' => true]);
        $this->signIn(UserRole::HrOfficer);
        $twice = ['user_id' => $doctor->id, 'allowances' => [['name' => 'Monthly amount', 'amount' => 4000]]];

        $this->post('/employees', $this->body($twice))->assertSessionHas('warning', __('ui.em_monthly_twice', ['amount' => '4,000.00']));
        $e = Employee::query()->firstOrFail();
        $this->again();
        $this->patch("/employees/{$e->id}", $this->body(['user_id' => $doctor->id, 'allowances' => [['name' => 'Transport', 'amount' => 300]]]))->assertSessionHas('success')->assertSessionMissing('warning');

        $terms->update(['in_payroll' => false]);
        $this->again();
        $this->patch("/employees/{$e->id}", $this->body($twice))->assertSessionHas('success');
    }

    // ── documents ───────────────────────────────────────────────────────

    public function test_documents_are_kept_privately_with_their_expiry_and_only_the_owner_and_hr_see_them(): void
    {
        $this->signIn(UserRole::HrOfficer);
        $e = $this->employee();

        $this->post("/employees/{$e->id}/documents", ['file' => UploadedFile::fake()->create('licence.pdf', 120, 'application/pdf'), 'type' => 'license', 'expires_on' => '2026-11-20'])->assertSessionHasNoErrors();

        $d = EmployeeDocument::query()->firstOrFail();
        $this->assertSame('licence.pdf', $d->name, 'the file name when no name is typed');
        $this->assertStringStartsWith("companies/{$this->company->id}/employees/{$e->id}/", $d->path);
        Storage::disk('local')->assertExists($d->path);
        $this->get("/employees/{$e->id}/documents/{$d->id}")->assertOk();
        $this->get("/employees/{$e->id}")->assertInertia(fn (Assert $p) => $p->has('documents', 1)->where('documents.0.state', 'soon')->where('documents.0.type', 'license'));

        $this->signIn(UserRole::BranchManager);
        $this->get("/employees/{$e->id}/documents/{$d->id}")->assertForbidden();
        $this->post("/employees/{$e->id}/documents", ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'), 'type' => 'other'])->assertForbidden();
        $this->delete("/employees/{$e->id}/documents/{$d->id}")->assertForbidden();
    }

    public function test_the_state_of_a_document_is_expired_soon_ok_or_nothing(): void
    {
        $this->signIn(UserRole::Owner);
        $e = $this->employee();
        foreach ([['a', '2026-10-31'], ['b', '2026-11-02'], ['c', '2026-12-02'], ['d', '2026-12-03'], ['e', null]] as [$name, $date]) {
            EmployeeDocument::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'type' => 'other', 'name' => $name, 'path' => 'x', 'expires_on' => $date]);
        }

        $this->get("/employees/{$e->id}")->assertInertia(function (Assert $p) {
            $states = collect($p->toArray()['props']['documents'])->sortBy('name')->pluck('state', 'name')->all();
            $this->assertSame(['a' => 'expired', 'b' => 'soon', 'c' => 'soon', 'd' => 'ok', 'e' => null], $states, 'today is soon; 30 days ahead is soon; 31 is ok');
        });
    }

    public function test_a_document_can_be_removed_and_its_file_goes_with_it(): void
    {
        $this->signIn(UserRole::Owner);
        $e = $this->employee();
        $this->post("/employees/{$e->id}/documents", ['file' => UploadedFile::fake()->image('id.png'), 'type' => 'id', 'name' => 'ID card'])->assertSessionHasNoErrors();
        $d = EmployeeDocument::query()->firstOrFail();

        $this->delete("/employees/{$e->id}/documents/{$d->id}")->assertRedirect();

        $this->assertSame(0, EmployeeDocument::query()->count());
        Storage::disk('local')->assertMissing($d->path);
    }

    public function test_a_document_must_be_a_real_kind_of_file_and_belong_to_the_person(): void
    {
        $this->signIn(UserRole::Owner);
        $e = $this->employee(); $other = $this->employee(['name' => 'Someone']);

        $this->post("/employees/{$e->id}/documents", ['file' => UploadedFile::fake()->create('virus.exe', 10), 'type' => 'other'])->assertSessionHasErrors('file');
        $this->again();
        $this->post("/employees/{$e->id}/documents", ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), 'type' => 'selfie'])->assertSessionHasErrors('type');
        $this->again();
        $this->post("/employees/{$e->id}/documents", ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), 'type' => 'other'])->assertSessionHasNoErrors();
        $d = EmployeeDocument::query()->firstOrFail();

        $this->get("/employees/{$other->id}/documents/{$d->id}")->assertNotFound();
        $this->delete("/employees/{$other->id}/documents/{$d->id}")->assertNotFound();
    }

    // ── other clinics, and the database ─────────────────────────────────

    public function test_another_clinics_staff_do_not_exist_for_us(): void
    {
        $other  = $this->makeCompany();
        $theirs = $this->employee(['company_id' => $other->id, 'name' => 'Theirs']);
        $doc    = EmployeeDocument::withoutGlobalScopes()->create(['company_id' => $other->id, 'employee_id' => $theirs->id, 'type' => 'other', 'name' => 'x', 'path' => 'x']);
        $this->signIn(UserRole::Owner);

        $this->get("/employees/{$theirs->id}")->assertNotFound();
        $this->get("/employees/{$theirs->id}/edit")->assertNotFound();
        $this->patch("/employees/{$theirs->id}", $this->body())->assertNotFound();
        $this->post("/employees/{$theirs->id}/end", ['end_date' => '2026-11-01'])->assertNotFound();
        $this->post("/employees/{$theirs->id}/documents", ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), 'type' => 'other'])->assertNotFound();
        $this->get("/employees/{$theirs->id}/documents/{$doc->id}")->assertNotFound();
        $this->get('/employees')->assertInertia(fn (Assert $p) => $p->where('rows.total', 0));
    }

    public function test_the_new_tables_exist_and_all_belong_to_an_organization(): void
    {
        foreach (['employees', 'employee_documents', 'attendance_marks', 'leave_requests'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertTrue(Schema::hasColumn($table, 'company_id'), "{$table} must carry company_id so deleting an organization removes it");
        }
        $this->assertTrue(Schema::hasColumn('doctor_leaves', 'leave_request_id'));
    }

    public function test_the_same_number_cannot_exist_twice_in_one_clinic_but_can_in_two(): void
    {
        $this->employee();
        $other = $this->makeCompany();
        $this->employee(['company_id' => $other->id]);

        $this->assertSame(2, Employee::withoutGlobalScopes()->where('code', 'EMP-0001')->count());

        $this->expectException(\Illuminate\Database\QueryException::class);
        Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'seq' => 9, 'code' => 'EMP-0001', 'name' => 'x', 'job_title' => 'x', 'join_date' => '2026-01-01']);
    }

    // ── the wrong first day back, and a login that carried a monthly amount ──

    public function test_a_first_day_back_that_was_typed_wrong_is_taken_back_and_recorded_again(): void
    {
        $this->signIn(UserRole::HrOfficer);
        $e = $this->employee(['status' => 'left', 'end_date' => '2026-10-10']);
        $send = function (string $what, array $body) use ($e) {
            $this->again();

            return $this->post("/employees/{$e->id}/{$what}", $body);
        };
        $first = ['from' => '2026-10-11', 'to' => '2026-10-13'];
        $send('reactivate', ['back_on' => '2026-10-14'])->assertSessionHasNoErrors();
        $send('end', ['end_date' => '2026-10-20'])->assertSessionHasNoErrors();
        $send('reactivate', ['back_on' => '2026-10-28'])->assertSessionHasNoErrors();                 // it was the 24th
        $this->get("/employees/{$e->id}")->assertInertia(fn (Assert $p) => $p->where('e.left_before', '2026-10-20'));

        foreach (['2026-10-19', '2026-10-21', '2026-10-27'] as $bad) {                                 // only the last day he had takes the return back
            $send('end', ['end_date' => $bad])->assertSessionHasErrors('end_date');
        }
        $send('end', ['end_date' => '2026-10-20'])->assertSessionHasNoErrors();
        $this->assertEquals([$first], $e->refresh()->away, 'the older time away stays');
        $send('reactivate', ['back_on' => '2026-10-24'])->assertSessionHasNoErrors();
        $this->assertEquals([$first, ['from' => '2026-10-21', 'to' => '2026-10-23']], $e->refresh()->away);

        // the return of the first gap can be wrong too, and nothing stays of it
        $e->update(['away' => [$first]]);
        $send('end', ['end_date' => '2026-10-10'])->assertSessionHasNoErrors();
        $this->assertNull($e->refresh()->away);
    }

    public function test_taking_the_login_off_a_file_says_that_the_monthly_amount_stops(): void
    {
        [$doctor, $other] = [$this->makeUser(UserRole::Doctor, $this->company, ['name' => 'Dr. Hossam']), $this->makeUser(UserRole::Doctor, $this->company)];
        $terms = \App\Models\DoctorContract::create(['company_id' => $this->company->id, 'user_id' => $doctor->id, 'starts_on' => '2026-10-01', 'percent' => null, 'categories' => [], 'fixed_monthly' => 4000, 'in_payroll' => true]);
        $this->signIn(UserRole::HrOfficer);
        $this->post('/employees', $this->body(['user_id' => $doctor->id]))->assertSessionHasNoErrors();
        $e    = Employee::query()->firstOrFail();
        $save = function (?int $login) use ($e) {
            $this->again();

            return $this->patch("/employees/{$e->id}", $this->body(['user_id' => $login]))->assertSessionHasNoErrors();
        };
        $says = __('ui.em_monthly_stops', ['name' => 'Dr. Hossam']);

        $save($doctor->id)->assertSessionMissing('warning');
        $save(null)->assertSessionHas('warning', $says);
        $save(null)->assertSessionMissing('warning');
        $save($doctor->id)->assertSessionMissing('warning');
        $save($other->id)->assertSessionHas('warning', $says);

        $save($doctor->id);
        $terms->update(['in_payroll' => false]);
        $save(null)->assertSessionMissing('warning');
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AttendanceMark;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FixedAsset;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\LeaveRequest;
use App\Models\Patient;
use App\Models\QueueEntry;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Models\WaitingEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsBranches;
use Tests\TestCase;

/** Decision B-1, the forms: a branch, a doctor, an employee, an appointment or an invoice of another branch sent by hand is refused, and the choices offer only what is accepted. */
class BranchFormsTest extends TestCase
{
    use RefreshDatabase, BillsPatients, FillsBranches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBranches();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function as(User $user, string $method, string $uri, array $data = [])
    {
        Cache::flush();

        return $this->actingAs($user->fresh())->json($method, $uri, $data);
    }

    private function form(User $user, string $uri): array
    {
        Cache::flush();

        return json_decode(json_encode($this->actingAs($user->fresh())->get($uri)->assertOk()->viewData('page')['props']), true);
    }

    private function owner(): User
    {
        return $this->makeUser(UserRole::Owner, $this->company);
    }

    private function booking(User $doctor, array $over = []): array
    {
        return array_merge(['patient_id' => $this->patient()->id, 'doctor_id' => $doctor->id, 'date' => '2026-11-03', 'time' => '10:00', 'duration_minutes' => 20], $over);
    }

    // ── the branch of a new record ───────────────────────────────

    public function test_a_branch_sent_by_hand_is_refused_on_every_form(): void
    {
        $manager = $this->managerWithEverything();
        \App\Services\PayablesService::ensureCategories($this->company->id);
        $category = ExpenseCategory::withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
        $supplier = Supplier::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Nile Supplies']);
        $forms = [
            ['/expenses', ['expense_date' => '2026-11-02', 'category_id' => $category->id, 'description' => 'Tea', 'net' => 10, 'paid_from' => 'bank'], Expense::class],
            ['/bills', ['supplier_id' => $supplier->id, 'bill_date' => '2026-11-02', 'lines' => [['category_id' => $category->id, 'description' => 'Gloves', 'amount' => 50]]], SupplierBill::class],
            ['/assets', ['name' => 'Chair', 'category' => FixedAsset::CATEGORIES[0], 'purchase_date' => '2026-11-01', 'cost' => 100, 'source' => 'opening', 'life_years' => 5], FixedAsset::class],
            ['/employees', ['name' => 'Nour', 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-11-01', 'basic_salary' => 5000], Employee::class],
        ];
        $hr = $this->pinned(UserRole::HrOfficer);   // the staff file is written by HR, not by the manager
        $by = ['/employees' => $hr, '/employees/create' => $hr];
        foreach ($forms as [$uri, $data, $class]) {
            $this->as($by[$uri] ?? $manager, 'POST', $uri, $data + ['branch_id' => $this->helio->id])->assertJsonValidationErrors('branch_id');
            $this->assertSame(0, $class::withoutGlobalScopes()->count(), $uri);
        }
        foreach (array_slice($forms, 1) as [$uri, $data, $class]) {   // an expense needs money in the bank first
            $this->as($by[$uri] ?? $manager, 'POST', $uri, $data + ['branch_id' => $this->maadi->id])->assertRedirect();
            $this->assertSame($this->maadi->id, $class::withoutGlobalScopes()->sole()->branch_id, $uri);
        }
        // the owner still records for any branch
        $this->as($this->owner(), 'POST', '/bills', $forms[1][1] + ['branch_id' => $this->helio->id])->assertRedirect();
        $this->assertSame($this->helio->id, SupplierBill::withoutGlobalScopes()->latest('id')->first()->branch_id);

        foreach (['/expenses', '/bills/new', '/assets/create', '/employees/create'] as $uri) {
            $this->assertSame(['Maadi'], array_column($this->form($by[$uri] ?? $manager, $uri)['branch_list'], 'name'), $uri);
            $this->assertSame(['Maadi', 'Heliopolis'], array_column($this->form($this->owner(), $uri)['branch_list'], 'name'), $uri);
        }
    }

    public function test_an_asset_the_branches_share_stays_shared_when_a_pinned_person_edits_it(): void
    {
        $asset = $this->fillBranch($this->maadi)[FixedAsset::class];
        $asset->update(['branch_id' => null]);
        $manager = $this->managerWithEverything();
        $data = ['name' => 'Generator', 'category' => FixedAsset::CATEGORIES[0], 'purchase_date' => '2026-10-01', 'cost' => 1200, 'life_years' => 1];

        $this->as($manager, 'PATCH', "/assets/{$asset->id}", $data + ['branch_id' => $this->maadi->id])->assertJsonValidationErrors('branch_id');
        $this->as($manager, 'PATCH', "/assets/{$asset->id}", $data + ['branch_id' => null])->assertRedirect();
        $this->assertSame(['Generator', null], [$asset->fresh()->name, $asset->fresh()->branch_id]);

        // and an asset of the branch is not made a shared one
        $asset->update(['branch_id' => $this->maadi->id]);
        $this->as($manager, 'PATCH', "/assets/{$asset->id}", $data + ['branch_id' => null])->assertJsonValidationErrors('branch_id');
        $this->as($manager, 'POST', '/assets', $data + ['source' => 'opening'])->assertJsonValidationErrors('branch_id');
    }

    // ── booking ──────────────────────────────────────────────────

    public function test_a_doctor_of_another_branch_is_not_booked(): void
    {
        $theirs = $this->pinned(UserRole::Doctor, $this->helio);
        $ours = $this->pinned(UserRole::Doctor);
        $visiting = $this->makeUser(UserRole::Doctor, $this->company);
        $desk = $this->pinned(UserRole::Receptionist);
        $day = ['date' => '2026-11-03', 'duration' => 20];

        $this->as($desk, 'POST', '/appointments', $this->booking($theirs))->assertJsonValidationErrors('doctor_id');
        $this->as($desk, 'GET', '/appointments/availability?'.http_build_query($day + ['doctor_id' => $theirs->id]))->assertJsonValidationErrors('doctor_id');
        $this->as($desk, 'POST', '/appointments/waiting', ['patient_id' => $this->patient()->id, 'doctor_id' => $theirs->id])->assertJsonValidationErrors('doctor_id');
        $this->as($desk, 'POST', '/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $theirs->id])->assertJsonValidationErrors('doctor_id');
        $this->as($desk, 'POST', '/invoices', ['patient_id' => $this->patient()->id, 'doctor_id' => $theirs->id])->assertJsonValidationErrors('doctor_id');
        $this->assertSame([0, 0, 0, 0], [Appointment::count(), WaitingEntry::count(), QueueEntry::count(), Invoice::count()]);

        foreach ([$ours, $visiting] as $doctor) {
            $this->as($desk, 'GET', '/appointments/availability?'.http_build_query($day + ['doctor_id' => $doctor->id]))->assertOk();
            // the branch in the request is not read: it is the branch of the desk
            $this->as($desk, 'POST', '/appointments', $this->booking($doctor, ['branch_id' => $this->helio->id]))->assertRedirect();
            $this->assertSame($this->maadi->id, Appointment::withoutGlobalScopes()->latest('id')->first()->branch_id);
            $this->as($desk, 'POST', '/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $doctor->id])->assertRedirect();
            $this->assertSame($this->maadi->id, QueueEntry::withoutGlobalScopes()->latest('id')->first()->branch_id);
        }
        $this->as($this->owner(), 'POST', '/appointments', $this->booking($theirs))->assertRedirect();
        $this->assertSame($this->helio->id, Appointment::withoutGlobalScopes()->latest('id')->first()->branch_id);
    }

    public function test_an_appointment_the_owner_made_here_with_a_doctor_of_another_branch_is_moved_and_checked_in(): void
    {
        $theirs = $this->pinned(UserRole::Doctor, $this->helio, ['name' => 'Dr. Visiting']);
        $desk = $this->pinned(UserRole::Receptionist);
        $a = Appointment::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->maadi->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $theirs->id]);

        $column = collect($this->form($desk, '/appointments?date=2026-11-02')['doctors'])->firstWhere('id', $theirs->id);
        $this->assertFalse($column['bookable']);
        $ask = ['doctor_id' => $theirs->id, 'date' => '2026-11-04', 'duration' => 20];
        $this->as($desk, 'GET', '/appointments/availability?'.http_build_query($ask + ['except' => $a->id]))->assertOk();
        $this->as($desk, 'PATCH', "/appointments/{$a->id}", ['doctor_id' => $theirs->id, 'date' => '2026-11-04', 'time' => '11:00', 'duration_minutes' => 20, 'branch_id' => $this->helio->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['2026-11-04 11:00', $this->maadi->id], [$a->fresh()->starts_at->format('Y-m-d H:i'), $a->fresh()->branch_id]);

        $a->update(['starts_at' => '2026-11-02 11:00', 'ends_at' => '2026-11-02 11:20']);
        $this->as($desk, 'POST', '/queue/checkin', ['appointment_id' => $a->id])->assertRedirect();
        $this->assertSame([$this->maadi->id, $theirs->id], [QueueEntry::withoutGlobalScopes()->sole()->branch_id, QueueEntry::withoutGlobalScopes()->sole()->doctor_id]);
    }

    public function test_a_doctor_moves_their_own_appointment_of_another_branch_and_it_stays_there(): void
    {
        $doctor = $this->pinned(UserRole::Doctor, $this->helio);
        $a = Appointment::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->maadi->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $doctor->id]);

        $this->as($doctor, 'PATCH', "/appointments/{$a->id}", ['doctor_id' => $doctor->id, 'date' => '2026-11-04', 'time' => '11:00', 'duration_minutes' => 20])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['2026-11-04 11:00', $this->maadi->id], [$a->fresh()->starts_at->format('Y-m-d H:i'), $a->fresh()->branch_id]);
        $this->as($this->pinned(UserRole::Doctor, $this->helio), 'PATCH', "/appointments/{$a->id}", [])->assertNotFound();
    }

    public function test_a_doctor_who_moved_gives_their_old_appointment_to_a_colleague_and_it_comes_along(): void
    {
        $moved = $this->pinned(UserRole::Doctor);
        $desk = $this->pinned(UserRole::Receptionist);
        $colleagues = ['here' => $this->pinned(UserRole::Doctor), 'both branches' => $this->makeUser(UserRole::Doctor, $this->company)];
        // a colleague of this branch works here only; one of both branches can see the patient where the booking is
        foreach (['here' => $this->maadi->id, 'both branches' => $this->helio->id] as $who => $branch) {
            $a = Appointment::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->helio->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $moved->id]);
            $this->as($moved, 'PATCH', "/appointments/{$a->id}", ['doctor_id' => $colleagues[$who]->id, 'date' => '2026-11-04', 'time' => '11:00', 'duration_minutes' => 20])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame([$colleagues[$who]->id, $branch], [$a->fresh()->doctor_id, $a->fresh()->branch_id], $who);
            $line = \App\Models\AuditLog::query()->where('event', 'appointment.rescheduled')->where('subject_id', $a->id)->sole()->description;
            $this->assertSame($branch === $this->maadi->id, str_contains($line, 'Heliopolis → Maadi'), "The activity log says when a booking changes branch, and only then: {$line}");
            $this->assertSame($branch === $this->maadi->id, in_array($a->id, array_column($this->form($desk, '/appointments?date=2026-11-04')['appointments'], 'id'), true), $who);
        }
    }

    public function test_a_patient_still_in_the_queue_of_another_branch_is_refused_with_the_name_of_the_branch(): void
    {
        $this->helio->update(['name_ar' => 'مصر الجديدة']);
        $patient = $this->patient();
        $entry = $this->row(QueueEntry::class, ['branch_id' => $this->helio->id, 'patient_id' => $patient->id, 'doctor_id' => $this->pinned(UserRole::Doctor, $this->helio)->id, 'queue_date' => today(), 'status' => 'billing', 'arrived_at' => now()]);
        $desk = $this->pinned(UserRole::Receptionist);
        $doctor = $this->pinned(UserRole::Doctor);
        $check = fn (User $u) => $this->as($u, 'POST', '/queue/checkin', ['patient_id' => $patient->id, 'doctor_id' => $doctor->id]);

        $this->assertStringContainsString('Heliopolis', $check($desk)->assertJsonValidationErrors('patient_id')->json('errors.patient_id.0'));
        $desk->update(['language' => 'ar']);
        $this->assertStringContainsString('مصر الجديدة', $check($desk)->json('errors.patient_id.0'));

        // in the same queue the message is the short one
        $entry->update(['branch_id' => $this->maadi->id]);
        $desk->update(['language' => 'en']);
        $this->assertSame(__('ui.qu_already_in', [], 'en'), $check($desk)->json('errors.patient_id.0'));
        $entry->update(['status' => 'done']);
        $check($desk)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_a_refused_check_in_of_a_booked_patient_is_shown_on_the_screen(): void
    {
        $theirs = $this->fillBranch($this->helio);
        $theirs[QueueEntry::class]->update(['queue_date' => today(), 'status' => 'billing']);
        $desk = $this->pinned(UserRole::Receptionist);
        $doctor = $this->pinned(UserRole::Doctor);
        $book = fn (Patient $p) => Appointment::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->maadi->id, 'patient_id' => $p->id, 'doctor_id' => $doctor->id, 'status' => 'booked', 'starts_at' => now()->addMinutes(10), 'ends_at' => now()->addMinutes(30)]);
        $press = function (Appointment $a) use ($desk) {
            \Illuminate\Support\Facades\Cache::flush();

            return $this->actingAs($desk->fresh())->from('/queue')->post('/queue/checkin', ['appointment_id' => $a->id])->assertRedirect('/queue');
        };

        // the lists show what is flashed, and they have no field to write the message under
        $there = $book($theirs[Patient::class]);
        $press($there)->assertSessionHas('error', __('ui.qu_already_in_branch', ['branch' => 'Heliopolis'], 'en'))->assertSessionHasErrors('patient_id');
        $this->assertSame('booked', $there->fresh()->status);

        $patient = $this->patient();
        $press($book($patient))->assertSessionHas('success')->assertSessionMissing('error');
        $press($book($patient))->assertSessionHas('error', __('ui.qu_already_in', [], 'en'));
    }

    public function test_an_appointment_is_moved_to_another_doctor(): void
    {
        [$one, $two] = [$this->pinned(UserRole::Doctor), $this->pinned(UserRole::Doctor)];
        $theirs = $this->pinned(UserRole::Doctor, $this->helio);
        $a = Appointment::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->maadi->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $one->id]);

        // [who, to whom, accepted]
        foreach ([[$this->owner(), $theirs, true], [$this->owner(), $two, true], [$this->pinned(UserRole::Receptionist), $one, true], [$this->pinned(UserRole::Receptionist), $theirs, false]] as $n => [$user, $doctor, $accepted]) {
            $free = $this->as($user, 'GET', '/appointments/availability?'.http_build_query(['doctor_id' => $doctor->id, 'date' => '2026-11-04', 'duration' => 20, 'except' => $a->id]));
            $move = $this->as($user, 'PATCH', "/appointments/{$a->id}", ['doctor_id' => $doctor->id, 'date' => '2026-11-04', 'time' => '11:00', 'duration_minutes' => 20]);
            $accepted ? $free->assertOk() : $free->assertJsonValidationErrors('doctor_id');
            $accepted ? $move->assertRedirect()->assertSessionHasNoErrors() : $move->assertJsonValidationErrors('doctor_id');
            $this->assertSame($accepted, $a->fresh()->doctor_id === $doctor->id, "case {$n}");
        }
    }

    public function test_numbers_of_another_branch_in_a_booking_are_ignored_or_refused(): void
    {
        $rows = $this->fillBranch($this->helio);
        $desk = $this->pinned(UserRole::Receptionist);
        $ours = $this->pinned(UserRole::Doctor);
        $theirs = $rows[Appointment::class];

        $this->as($desk, 'POST', '/queue/checkin', ['appointment_id' => $theirs->id])->assertNotFound();
        $this->as($desk, 'GET', '/appointments/availability?'.http_build_query(['doctor_id' => $rows[User::class]->id, 'date' => '2026-11-03', 'duration' => 20, 'except' => $theirs->id]))->assertJsonValidationErrors('doctor_id');
        $this->as($desk, 'POST', '/appointments', $this->booking($ours, ['patient_id' => $rows[Patient::class]->id, 'waiting_id' => $rows[WaitingEntry::class]->id]))->assertRedirect();
        $this->assertSame('open', $rows[WaitingEntry::class]->fresh()->status);

        $mine = $this->row(WaitingEntry::class, ['patient_id' => $rows[Patient::class]->id, 'created_by' => $desk->id]);
        $this->as($desk, 'POST', '/appointments', $this->booking($ours, ['patient_id' => $rows[Patient::class]->id, 'waiting_id' => $mine->id, 'time' => '12:00']))->assertRedirect();
        $this->assertSame('booked', $mine->fresh()->status);
    }

    // ── staff ────────────────────────────────────────────────────

    public function test_an_employee_of_another_branch_is_not_marked_given_leave_or_linked(): void
    {
        $theirs = $this->fillBranch($this->helio);
        $ours = $this->fillBranch($this->maadi);
        $manager = $this->managerWithEverything();
        LeaveRequest::withoutGlobalScopes()->delete();

        $mark = fn ($e) => ['employee_id' => $e->id, 'date' => '2026-11-01', 'status' => 'absent'];
        $leave = fn ($e) => ['employee_id' => $e->id, 'type' => 'annual', 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-15'];
        $this->as($manager, 'PUT', '/attendance/mark', $mark($theirs[Employee::class]))->assertNotFound();
        $this->as($manager, 'POST', '/leave', $leave($theirs[Employee::class]))->assertNotFound();
        $this->assertSame([0, 0], [AttendanceMark::withoutGlobalScopes()->count(), LeaveRequest::withoutGlobalScopes()->count()]);
        $this->as($manager, 'PUT', '/attendance/mark', $mark($ours[Employee::class]))->assertRedirect();
        $this->as($manager, 'POST', '/leave', $leave($ours[Employee::class]))->assertRedirect();
        $this->assertSame([1, 1], [AttendanceMark::withoutGlobalScopes()->count(), LeaveRequest::withoutGlobalScopes()->count()]);

        // the login of an employee
        $hr = $this->pinned(UserRole::HrOfficer);
        $e = $ours[Employee::class];
        $data = ['name' => $e->name, 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-01-01', 'basic_salary' => 9000, 'branch_id' => $this->maadi->id];
        $offered = array_column($this->form($hr, "/employees/{$e->id}/edit")['logins'], 'id');
        $this->assertNotContains($theirs[User::class]->id, $offered);
        $this->assertContains($ours[User::class]->id, $offered);
        $this->as($hr, 'PATCH', "/employees/{$e->id}", $data + ['user_id' => $theirs[User::class]->id])->assertJsonValidationErrors('user_id');
        // the one that is linked already may stay, also when the person has moved
        $e->update(['user_id' => $theirs[User::class]->id]);
        $this->assertContains($theirs[User::class]->id, array_column($this->form($hr, "/employees/{$e->id}/edit")['logins'], 'id'));
        $this->as($hr, 'PATCH', "/employees/{$e->id}", $data + ['user_id' => $theirs[User::class]->id])->assertRedirect()->assertSessionHasNoErrors();
    }

    // ── claims and commissions ───────────────────────────────────

    public function test_an_invoice_of_another_branch_does_not_go_into_a_claim(): void
    {
        $insurer = Insurer::factory()->create(['company_id' => $this->company->id]);
        $over = ['insurer_id' => $insurer->id, 'patient_share' => 60, 'insurer_share' => 240];
        $ours = $this->invoiceIn($this->maadi, $this->patient(), 300, $over);
        $theirs = $this->invoiceIn($this->helio, $this->patient(), 300, $over);
        $opening = $this->invoiceIn(null, null, 300, ['patient_share' => 0, 'insurer_share' => 300] + $over + ['is_opening' => true]);
        $manager = $this->managerWithEverything();

        $offered = $this->as($manager, 'GET', "/claims/claimable?insurer_id={$insurer->id}")->assertOk()->json('invoices');
        $this->assertSame([$ours->id], array_column($offered, 'id'));
        foreach ([$theirs, $opening] as $invoice) {
            $this->as($manager, 'POST', '/claims', ['insurer_id' => $insurer->id, 'invoice_ids' => [$ours->id, $invoice->id]])->assertStatus(422);
        }
        $this->assertSame(0, Claim::withoutGlobalScopes()->count());
        $this->as($manager, 'POST', '/claims', ['insurer_id' => $insurer->id, 'invoice_ids' => [$ours->id]])->assertRedirect();
        $claim = Claim::withoutGlobalScopes()->sole();
        $this->as($manager, 'POST', "/claims/{$claim->id}/add", ['invoice_ids' => [$theirs->id]])->assertStatus(422);
        $this->assertSame(1, $claim->lines()->count());
        // ours is in the claim now, and the owner is still offered the other two
        $this->assertEqualsCanonicalizing([$theirs->id, $opening->id], array_column($this->as($this->owner(), 'GET', "/claims/claimable?insurer_id={$insurer->id}")->json('invoices'), 'id'));
    }

    public function test_running_commissions_adds_only_for_the_doctors_of_the_branch(): void
    {
        $manager = $this->managerWithEverything();
        $doctors = ['ours' => $this->pinned(UserRole::Doctor), 'theirs' => $this->pinned(UserRole::Doctor, $this->helio), 'both' => $this->makeUser(UserRole::Doctor, $this->company)];
        $service = $this->service(400);
        $owner = $this->owner();
        $this->actingAs($owner);
        $this->openShift(0);
        foreach ($doctors as $d) {
            \App\Models\DoctorContract::create(['company_id' => $this->company->id, 'user_id' => $d->id, 'starts_on' => '2026-01-01', 'percent' => 40, 'categories' => \App\Models\DoctorContract::DEFAULT_CATEGORIES]);
            $invoice = $this->issuedInvoice([[$service, 1]]);
            $invoice->update(['doctor_id' => $d->id]);
            $this->pay($invoice, ['method' => 'cash', 'amount' => $invoice->fresh()->due()])->assertSessionHasNoErrors();
        }

        $this->as($manager, 'POST', '/doctors/run', ['doctor_id' => $doctors['theirs']->id])->assertRedirect();
        $this->assertSame(0, \App\Models\CommissionStatement::withoutGlobalScopes()->count());
        $this->as($manager, 'POST', '/doctors/run')->assertRedirect();
        $this->assertSame([$doctors['ours']->id], \App\Models\CommissionStatement::withoutGlobalScopes()->pluck('user_id')->all());
        $this->as($manager, 'POST', "/doctors/{$doctors['both']->id}/pay", ['amount' => 1, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertNotFound();
        $this->as($owner, 'POST', '/doctors/run')->assertRedirect();
        $this->assertSame(3, \App\Models\CommissionStatement::withoutGlobalScopes()->count());
    }

    // ── a clinic with one branch ─────────────────────────────────

    public function test_with_one_branch_nothing_is_refused_or_hidden(): void
    {
        $this->helio->delete();
        $manager = $this->managerWithEverything();
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $this->as($manager, 'POST', '/appointments', $this->booking($doctor))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($this->form($manager, '/appointments')['branch_locked']);
        $this->assertTrue($this->form($manager, '/assets')['can_depreciate']);
        $this->fillBranch($this->maadi);
        User::withoutGlobalScopes()->where('role', 'doctor')->update(['branch_id' => null]);
        $this->assertCount(2, $this->form($manager, '/doctors')['doctors']);
    }
}

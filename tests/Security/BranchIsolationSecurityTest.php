<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\DoctorPayment;
use App\Models\FixedAsset;
use App\Models\Insurer;
use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\PackageSession;
use App\Models\Patient;
use App\Models\PatientPackage;
use App\Models\Payment;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Visit;
use App\Models\WaitingEntry;
use App\Services\CashBalance;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsBranches;
use Tests\TestCase;

/**
 * Inside one clinic group with several branches: a person pinned to one branch.
 *
 * Tested here: the lists are limited to the person's branch, the branch switcher is closed to them, and the cases where a record
 * belongs to two branches at once (a receipt and its invoice, a bill and its payment, a doctor who moved). Every address is swept in
 * BranchSweepSecurityTest; the lists and the forms are in tests/Feature/BranchListsTest and BranchFormsTest.
 */
#[Group('security')]
class BranchIsolationSecurityTest extends TestCase
{
    use RefreshDatabase, BillsPatients, FillsBranches;

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function twoBranches(): array
    {
        $company = $this->makeCompany();
        $main = Branch::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
        $second = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Second']);

        return [$company, $main, $second];
    }

    public function test_the_patient_list_of_a_pinned_person_shows_only_their_branch(): void
    {
        [$company, $main, $second] = $this->twoBranches();
        Patient::factory()->create(['company_id' => $company->id, 'branch_id' => $main->id, 'name' => 'ZZMainBranchPatientQQ']);
        Patient::factory()->create(['company_id' => $company->id, 'branch_id' => $second->id, 'name' => 'ZZSecondBranchPatientQQ']);
        $desk = $this->makeUser(UserRole::Receptionist, $company, ['branch_id' => $main->id]);

        $r = $this->actingAs($desk)->get('/patients');

        $r->assertOk();
        $this->assertStringContainsString('ZZMainBranchPatientQQ', $r->getContent());
        $this->assertStringNotContainsString('ZZSecondBranchPatientQQ', $r->getContent(), '[SEC-BRANCH-LIST · HIGH] A person pinned to one branch sees the patients of another branch.');
    }

    public function test_a_pinned_person_cannot_switch_to_another_branch_or_to_all(): void
    {
        [$company, $main, $second] = $this->twoBranches();
        $desk = $this->makeUser(UserRole::Cashier, $company, ['branch_id' => $main->id]);

        $this->actingAs($desk)->post('/branch', ['branch_id' => $second->id])->assertForbidden();
        $this->post('/branch', ['branch_id' => 0])->assertForbidden();
    }

    /** The answer to a request, with the double-submission guard cleared. */
    private function as(User $user, string $method, string $uri, array $data = [])
    {
        Cache::flush();

        return $this->actingAs($user->fresh())->call($method, $uri, $data);
    }

    private function props($response): array
    {
        return $response->assertOk()->viewData('page')['props'];
    }

    public function test_a_pinned_person_cannot_open_a_record_of_another_branch_by_typing_its_address(): void
    {
        $this->startBranches();
        $theirs = $this->invoiceIn($this->helio, $this->patient());
        $mine = $this->invoiceIn($this->maadi, $this->patient());
        $manager = $this->managerWithEverything();

        $this->as($manager, 'GET', "/invoices/{$theirs->id}")->assertNotFound();
        $this->as($manager, 'GET', "/invoices/{$mine->id}")->assertOk();
    }

    public function test_a_person_moved_to_another_branch_sees_the_new_branch_at_once(): void
    {
        $this->startBranches();
        $theirs = $this->invoiceIn($this->helio, $this->patient());
        $manager = $this->managerWithEverything();
        $this->as($manager, 'GET', "/invoices/{$theirs->id}")->assertNotFound();

        $manager->update(['branch_id' => $this->helio->id]);
        $this->as($manager, 'GET', "/invoices/{$theirs->id}")->assertOk();
    }

    // ── Clinical records: read, not changed ──────────────────────

    public function test_a_visit_of_another_branch_is_read_only(): void
    {
        $this->startBranches();
        $visit = $this->fillBranch($this->helio)[Visit::class];
        $manager = $this->managerWithEverything();

        $this->assertFalse($this->props($this->as($manager, 'GET', "/visits/{$visit->id}"))['can_edit']);
        $this->as($manager, 'PATCH', "/visits/{$visit->id}", ['chief_complaint' => 'Changed'])->assertForbidden();
        $this->assertNull($visit->fresh()->chief_complaint);
        $visit->update(['status' => 'finished', 'finished_at' => now()]);
        $this->as($manager, 'POST', "/visits/{$visit->id}/reopen")->assertForbidden();
        $this->as($manager, 'POST', "/visits/{$visit->id}/prescription/printed")->assertSuccessful();

        // without the clinical record it does not open at all
        $this->as($this->pinned(UserRole::Receptionist), 'GET', "/visits/{$visit->id}")->assertForbidden();
    }

    public function test_a_doctor_who_moved_finishes_the_visit_they_had_open(): void
    {
        $this->startBranches();
        $rows = $this->fillBranch($this->helio);
        $doctor = $rows[User::class];
        $doctor->update(['branch_id' => $this->maadi->id]);
        $visit = $rows[Visit::class];

        $this->assertTrue($this->props($this->as($doctor, 'GET', "/visits/{$visit->id}"))['can_edit']);
        $this->as($doctor, 'PATCH', "/visits/{$visit->id}", ['chief_complaint' => 'Cough'])->assertOk();
        $this->assertSame('Cough', $visit->fresh()->chief_complaint);
    }

    public function test_a_doctor_who_moved_reads_the_visits_they_finished_and_does_not_reopen_them(): void
    {
        $this->startBranches();
        $rows = $this->fillBranch($this->helio);
        $doctor = $rows[User::class];
        $visit = $rows[Visit::class];
        $visit->update(['status' => 'finished', 'finished_at' => now()]);
        $doctor->update(['branch_id' => $this->maadi->id]);

        $this->assertFalse($this->props($this->as($doctor, 'GET', "/visits/{$visit->id}"))['can_edit']);
        $this->as($doctor, 'POST', "/visits/{$visit->id}/reopen")->assertForbidden();
        $this->assertSame('finished', $visit->fresh()->status);

        // the branch of the visit still corrects it, and so does the doctor while they work there
        $this->as($this->managerWithEverything($this->helio), 'POST', "/visits/{$visit->id}/reopen")->assertRedirect();
        $this->assertSame('open', $visit->fresh()->status);
        $visit->fresh()->update(['status' => 'finished']);
        $doctor->update(['branch_id' => $this->helio->id]);
        $this->as($doctor, 'POST', "/visits/{$visit->id}/reopen")->assertRedirect();
        $this->assertSame('open', $visit->fresh()->status);
    }

    public function test_a_result_of_another_branch_is_read_with_the_clinical_record_and_never_changed(): void
    {
        $this->startBranches();
        $inv = $this->fillBranch($this->helio)[Investigation::class];
        $inv->update(['status' => 'requested', 'released_at' => null]);
        \App\Models\ServiceResultField::create(['company_id' => $this->company->id, 'service_id' => $inv->service_id, 'name' => 'Hemoglobin', 'unit' => 'g/dL', 'sort' => 0]);
        $nurse = $this->pinned(UserRole::Nurse);

        $props = $this->props($this->as($nurse, 'GET', "/investigations/{$inv->id}"));
        $this->assertSame([false, false, false, false], [$props['can_start'], $props['can_write'], $props['can_reopen'], $props['can_delete']], 'The screen offers a button the server refuses.');
        $this->assertSame(0, $inv->results()->count(), 'Opening it to read wrote empty result lines.');
        $this->as($nurse, 'POST', "/investigations/{$inv->id}/start")->assertForbidden();
        $this->as($nurse, 'DELETE', "/investigations/{$inv->id}")->assertForbidden();
        $this->assertNotNull($inv->fresh());

        // the lab technician has no clinical record: the request of the other branch is closed to them
        $this->as($this->pinned(UserRole::LabTech), 'GET', "/investigations/{$inv->id}")->assertForbidden();
    }

    public function test_the_previous_result_of_the_patient_is_still_shown_to_the_technician(): void
    {
        $this->startBranches();
        $old = $this->fillBranch($this->helio)[Investigation::class];
        $old->update(['released_at' => '2026-10-01 10:00', 'requested_at' => '2026-10-01 09:00']);
        $this->row(\App\Models\InvestigationResult::class, ['investigation_id' => $old->id, 'name' => 'Hemoglobin', 'value' => '9.5', 'sort' => 0]);
        \App\Models\ServiceResultField::create(['company_id' => $this->company->id, 'service_id' => $old->service_id, 'name' => 'Hemoglobin', 'unit' => 'g/dL', 'sort' => 0]);
        $new = $this->row(Investigation::class, ['branch_id' => $this->maadi->id, 'patient_id' => $old->patient_id, 'service_id' => $old->service_id, 'kind' => 'lab', 'name' => $old->name, 'requested_at' => now(), 'status' => 'requested']);

        $r = $this->as($this->pinned(UserRole::LabTech), 'GET', "/investigations/{$new->id}");
        $this->assertStringContainsString('9.5', json_encode($this->props($r)));
    }

    // ── Packages ─────────────────────────────────────────────────

    public function test_a_package_of_another_branch_takes_a_session_and_nothing_else(): void
    {
        $this->startBranches();
        $rows = $this->fillBranch($this->helio);
        $package = $rows[PatientPackage::class];
        $session = $rows[PackageSession::class];
        $rows[Invoice::class]->update(['paid_amount' => 300]);
        $manager = $this->managerWithEverything();

        $props = $this->props($this->as($manager, 'GET', "/packages/{$package->id}"));
        $this->assertFalse($props['can']['manage']);
        $before = PackageSession::withoutGlobalScopes()->count();
        $this->as($manager, 'POST', "/packages/{$package->id}/sessions", ['performed_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->assertSame($before + 1, PackageSession::withoutGlobalScopes()->count());

        $this->as($manager, 'POST', "/packages/{$package->id}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->as($manager, 'POST', "/packages/{$package->id}/expire", ['reason' => 'x'])->assertForbidden();
        $this->as($manager, 'POST', "/package-sessions/{$session->id}/void", ['reason' => 'x'])->assertForbidden();
    }

    public function test_a_cashier_without_the_patients_screen_cannot_reach_a_package_of_another_branch(): void
    {
        $this->startBranches();
        $package = $this->fillBranch($this->helio)[PatientPackage::class];
        $cashier = $this->pinned(UserRole::Cashier);

        $this->as($cashier, 'GET', "/packages/{$package->id}")->assertNotFound();
        $this->as($cashier, 'POST', "/packages/{$package->id}/sessions", ['performed_on' => '2026-11-02'])->assertNotFound();
    }

    // ── Money: every record a cancellation changes has to be of the branch ──

    public function test_a_receipt_taken_in_another_branch_for_our_invoice_is_printed_but_not_voided(): void
    {
        $this->startBranches();
        $theirs = $this->fillBranch($this->helio);
        $invoice = $this->invoiceIn($this->maadi, $theirs[Patient::class], 300, ['paid_amount' => 100]);
        $receipt = $theirs[Payment::class];
        $receipt->update(['invoice_id' => $invoice->id]);
        $manager = $this->managerWithEverything();

        $this->as($manager, 'GET', "/payments/{$receipt->id}")->assertOk();
        $line = collect($this->props($this->as($manager, 'GET', "/invoices/{$invoice->id}"))['billing']['payments'])->firstWhere('id', $receipt->id);
        $this->assertFalse($line['can_void']);
        $this->as($manager, 'POST', "/payments/{$receipt->id}/void", ['reason' => 'x'])->assertForbidden();
        $this->assertSame('posted', $receipt->fresh()->status);
    }

    public function test_a_receipt_in_our_till_for_an_invoice_of_another_branch_is_not_voided_by_our_manager(): void
    {
        $this->startBranches();
        // the owner collects a Heliopolis invoice while his shift is in Maadi
        $owner = $this->makeUser(UserRole::Owner, $this->company);
        $this->actingAs($owner);
        $this->withSession(['branch_id' => $this->maadi->id]);
        $this->openShift(0);
        $invoice = $this->invoiceIn($this->helio, $this->patient());
        $this->pay($invoice, ['method' => 'cash', 'amount' => 100])->assertSessionHasNoErrors();
        $receipt = Payment::withoutGlobalScopes()->where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame($this->maadi->id, $receipt->branch_id);

        $manager = $this->managerWithEverything();
        $this->as($manager, 'GET', "/payments/{$receipt->id}")->assertOk();
        $this->as($manager, 'POST', "/payments/{$receipt->id}/void", ['reason' => 'x'])->assertForbidden();
        $this->assertSame('posted', $receipt->fresh()->status);
    }

    public function test_a_receipt_on_a_patients_opening_debt_can_still_be_voided(): void
    {
        $this->startBranches();
        $manager = $this->managerWithEverything();
        $this->actingAs($manager);
        $this->openShift(0);
        $debt = $this->invoiceIn(null, $this->patient(), 300, ['is_opening' => true, 'number' => 'OB-1']);
        $this->as($manager, 'GET', "/invoices/{$debt->id}")->assertOk();
        $this->pay($debt, ['method' => 'cash', 'amount' => 100])->assertSessionHasNoErrors();
        $receipt = Payment::withoutGlobalScopes()->where('invoice_id', $debt->id)->firstOrFail();

        $this->as($manager, 'POST', "/payments/{$receipt->id}/void", ['reason' => 'Wrong patient'])->assertSessionHasNoErrors();
        $this->assertSame('voided', $receipt->fresh()->status);
    }

    public function test_a_cashier_who_moved_voids_a_receipt_of_the_shift_they_still_have_open(): void
    {
        $this->startBranches();
        $manager = $this->managerWithEverything($this->helio);
        $this->actingAs($manager);
        $this->openShift(0);
        $invoice = $this->invoiceIn($this->helio, $this->patient());
        $this->pay($invoice, ['method' => 'cash', 'amount' => 100])->assertSessionHasNoErrors();
        $receipt = Payment::withoutGlobalScopes()->where('invoice_id', $invoice->id)->firstOrFail();
        $manager->update(['branch_id' => $this->maadi->id]);

        $this->as($manager, 'GET', "/payments/{$receipt->id}")->assertOk();
        $this->as($manager, 'POST', "/payments/{$receipt->id}/void", ['reason' => 'Wrong amount'])->assertSessionHasNoErrors();
        $this->assertSame('voided', $receipt->fresh()->status);
    }

    public function test_a_payment_of_another_branchs_bill_recorded_in_our_branch_is_not_ours(): void
    {
        $this->startBranches();
        $theirs = $this->fillBranch($this->helio);
        $payment = $theirs[SupplierPayment::class];
        $payment->update(['branch_id' => $this->maadi->id]);   // an accountant who is not pinned paid it: it lands on the first branch
        $tills = fn () => array_map(fn (Branch $b) => CashBalance::ledger($this->company->id, $b->id), [$this->maadi, $this->helio]);
        $before = $tills();
        $this->as($this->managerWithEverything(), 'POST', "/bill-payments/{$payment->id}/void", ['reason' => 'x'])->assertNotFound();
        $theirManager = $this->managerWithEverything($this->helio);
        $bill = $theirs[SupplierBill::class];
        $this->as($theirManager, 'GET', "/bills/{$bill->id}")->assertOk();
        $this->as($theirManager, 'POST', "/bill-payments/{$payment->id}/void", ['reason' => 'x'])->assertForbidden();
        $this->assertSame('posted', $payment->fresh()->status);
        $this->assertSame($before, $tills());
    }

    public function test_an_asset_that_moved_opens_but_is_not_cancelled_with_a_bill_or_loan_of_another_branch(): void
    {
        $this->startBranches();
        $theirs = $this->fillBranch($this->helio);
        $loan = Loan::withoutGlobalScopes()->where('branch_id', $this->helio->id)->firstOrFail();
        $asset = $theirs[FixedAsset::class];
        $manager = $this->managerWithEverything();

        foreach ([['supplier_bill_id' => $theirs[SupplierBill::class]->id], ['supplier_bill_id' => null, 'loan_id' => $loan->id]] as $link) {
            $asset->update(['branch_id' => $this->maadi->id] + $link);
            $this->as($manager, 'GET', "/assets/{$asset->id}")->assertOk();
            $this->as($manager, 'POST', "/assets/{$asset->id}/cancel", ['reason' => 'x'])->assertForbidden();
            $this->assertSame('active', $asset->fresh()->status);
        }
        $installment = $theirs[LoanInstallment::class];
        $this->as($manager, 'POST', "/loan-installments/{$installment->id}/pay", ['paid_on' => '2026-11-02', 'paid_from' => 'cash'])->assertNotFound();
        $this->as($manager, 'POST', "/loan-installments/{$installment->id}/void", ['reason' => 'x'])->assertNotFound();
    }

    public function test_an_asset_paid_by_another_branch_is_not_cancelled_after_it_moved(): void
    {
        $this->startBranches();
        foreach ([$this->maadi, $this->helio] as $b) {
            JournalService::post($this->company->id, '2026-10-01', 'Cash in', [['account' => '1000', 'debit' => 5000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 5000]], null, $b->id);
        }
        $owner = $this->makeUser(UserRole::Owner, $this->company);
        $manager = $this->managerWithEverything();
        $till = fn (Branch $b) => CashBalance::ledger($this->company->id, $b->id);
        $form = ['name' => 'Bed', 'category' => FixedAsset::CATEGORIES[0], 'purchase_date' => '2026-11-01', 'cost' => 1200, 'source' => 'purchase', 'life_years' => 5, 'funding' => 'paid', 'paid_from' => 'cash'];
        $buy = function (Branch $b) use ($owner, $form) {
            $this->as($owner, 'POST', '/assets', $form + ['branch_id' => $b->id])->assertSessionHasNoErrors();

            return FixedAsset::withoutGlobalScopes()->latest('id')->firstOrFail();
        };

        $moved = $buy($this->helio);
        $this->assertSame(3800.0, $till($this->helio));
        $this->as($owner, 'PATCH', "/assets/{$moved->id}", $form + ['branch_id' => $this->maadi->id])->assertSessionHasNoErrors();
        $this->assertSame($this->maadi->id, $moved->fresh()->branch_id);

        $this->assertFalse($this->props($this->as($manager, 'GET', "/assets/{$moved->id}"))['can_cancel']);
        $this->as($manager, 'POST', "/assets/{$moved->id}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->assertSame([3800.0, 'active'], [$till($this->helio), $moved->fresh()->status]);

        // one the branch bought itself is cancelled, and its own till gets the money back
        $own = $buy($this->maadi);
        $this->assertSame(3800.0, $till($this->maadi));
        $this->as($manager, 'POST', "/assets/{$own->id}/cancel", ['reason' => 'x'])->assertRedirect();
        $this->assertSame([5000.0, 'cancelled'], [$till($this->maadi), $own->fresh()->status]);

        // the owner still cancels the one that moved
        $this->as($owner, 'POST', "/assets/{$moved->id}/cancel", ['reason' => 'x'])->assertRedirect();
        $this->assertSame(5000.0, $till($this->helio));
    }

    public function test_the_commission_of_a_doctor_who_moved_is_seen_by_the_new_branch_and_not_voided_there(): void
    {
        $this->startBranches();
        $rows = $this->fillBranch($this->maadi);
        $doctor = $rows[User::class];
        $payment = $rows[DoctorPayment::class];
        $doctor->update(['branch_id' => $this->helio->id]);

        $new = $this->managerWithEverything($this->helio);
        $this->as($new, 'GET', "/doctors/{$doctor->id}")->assertOk();
        $this->as($new, 'POST', "/doctor-payments/{$payment->id}/void", ['reason' => 'x'])->assertForbidden();
        $this->as($new, 'POST', '/commissions/'.$rows[\App\Models\CommissionStatement::class]->id.'/cancel', ['reason' => 'x'])->assertForbidden();
        $this->as($this->managerWithEverything(), 'GET', "/doctors/{$doctor->id}")->assertNotFound();
        $this->assertSame('posted', $payment->fresh()->status);
    }

    public function test_the_commission_of_a_doctor_of_two_branches_is_for_the_owner_and_the_accountant(): void
    {
        $this->startBranches();
        $rows = $this->fillBranch($this->maadi);
        $doctor = $rows[User::class];
        $doctor->update(['branch_id' => null]);

        $this->as($this->managerWithEverything(), 'GET', "/doctors/{$doctor->id}")->assertNotFound();
        $this->as($this->managerWithEverything(), 'POST', "/doctor-payments/{$rows[DoctorPayment::class]->id}/void", ['reason' => 'x'])->assertNotFound();
        $this->as($this->makeUser(UserRole::Accountant, $this->company), 'GET', "/doctors/{$doctor->id}")->assertOk();
    }

    // ── Claims and opening balances ──────────────────────────────

    public function test_a_claim_is_opened_only_when_every_invoice_in_it_is_of_the_branch(): void
    {
        $this->startBranches();
        $insurer = Insurer::factory()->create(['company_id' => $this->company->id]);
        $over = ['insurer_id' => $insurer->id, 'patient_share' => 60, 'insurer_share' => 240];
        $ours = $this->invoiceIn($this->maadi, $this->patient(), 300, $over);
        $theirs = $this->invoiceIn($this->helio, $this->patient(), 300, $over);
        $patientOpening = $this->invoiceIn(null, $this->patient(), 300, $over + ['is_opening' => true]);
        $insurerOpening = $this->invoiceIn(null, null, 300, ['patient_share' => 0, 'insurer_share' => 300] + $over + ['is_opening' => true]);
        $manager = $this->managerWithEverything();

        $mixed = $this->claimOf($insurer, [$ours, $theirs]);
        $this->as($manager, 'GET', "/claims/{$mixed->id}")->assertNotFound();
        $mixed->lines()->withoutGlobalScopes()->where('invoice_id', $theirs->id)->update(['state' => 'returned']);
        $this->as($manager, 'GET', "/claims/{$mixed->id}")->assertNotFound();

        $this->as($manager, 'GET', '/claims/'.$this->claimOf($insurer, [$ours])->id)->assertOk();
        $this->as($manager, 'GET', '/claims/'.$this->claimOf($insurer, [], ['status' => 'draft'])->id)->assertOk();
        $this->as($manager, 'GET', '/claims/'.$this->claimOf($insurer, [$insurerOpening])->id)->assertNotFound();
        $this->as($manager, 'GET', "/invoices/{$insurerOpening->id}")->assertNotFound();
        $this->as($manager, 'GET', "/invoices/{$patientOpening->id}")->assertOk();
        $this->as($this->makeUser(UserRole::Accountant, $this->company), 'GET', "/claims/{$mixed->id}")->assertOk();
    }

    public function test_an_opening_supplier_bill_is_for_the_owner_and_the_accountant(): void
    {
        $this->startBranches();
        $bill = $this->fillBranch($this->maadi)[SupplierBill::class];
        $bill->update(['branch_id' => null, 'is_opening' => true]);

        $this->as($this->managerWithEverything(), 'GET', "/bills/{$bill->id}")->assertNotFound();
        $this->as($this->managerWithEverything(), 'POST', "/bills/{$bill->id}/pay", ['paid_on' => '2026-11-02', 'amount' => 100, 'paid_from' => 'cash'])->assertNotFound();
        $this->as($this->makeUser(UserRole::Accountant, $this->company), 'GET', "/bills/{$bill->id}")->assertOk();
    }

    // ── The waiting list ─────────────────────────────────────────

    public function test_a_patient_waiting_for_any_doctor_belongs_to_the_branch_of_whoever_added_them(): void
    {
        $this->startBranches();
        $manager = $this->managerWithEverything();
        $patient = $this->patient();
        $visiting = $this->makeUser(UserRole::Doctor, $this->company);   // works in both branches: not pinned
        $theirDesk = $this->pinned(UserRole::Receptionist, $this->helio);
        $owner = $this->makeUser(UserRole::Owner, $this->company);

        foreach ([null, $visiting->id] as $doctorId) {
            $theirs = $this->row(WaitingEntry::class, ['patient_id' => $patient->id, 'doctor_id' => $doctorId, 'created_by' => $theirDesk->id]);
            $this->as($manager, 'DELETE', "/appointments/waiting/{$theirs->id}")->assertNotFound();
            $everyones = $this->row(WaitingEntry::class, ['patient_id' => $patient->id, 'doctor_id' => $doctorId, 'created_by' => $owner->id]);
            $this->as($manager, 'DELETE', "/appointments/waiting/{$everyones->id}")->assertRedirect();
        }
    }
}

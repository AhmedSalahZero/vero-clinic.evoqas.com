<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Services\AgingService;
use App\Services\JournalService;
use App\Services\PayablesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 6, step 5 — who owes us and who we owe, by how late it is, and that the list agrees with the books. */
class AgingTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['vat' => true, 'wht' => true, 'insurance' => true])]);
        PayablesService::ensureCategories($this->company->id);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function report(string $tab): array
    {
        return AgingService::report($this->company->id, $tab);
    }

    private function row(array $report, int $partyId): ?array
    {
        return collect($report['rows'])->first(fn ($r) => $r['party']['id'] === $partyId);
    }

    public function test_a_patients_unpaid_invoice_ages_from_its_date(): void
    {
        $this->signIn(UserRole::BranchManager);
        $this->openShift(0);
        $patient = $this->patient();
        $this->issuedInvoice([[$this->service(500), 1]], [], $patient);

        $r = $this->report('patients');
        $this->assertEqualsWithDelta(500, $r['totals']['current'], 0.001);                  // issued today: not late
        $this->assertEqualsWithDelta(500, $this->row($r, $patient->id)['total'], 0.001);

        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->assertEqualsWithDelta(500, $this->report('patients')['totals']['d1_30'], 0.001);

        Carbon::setTestNow('2027-02-10 10:00:00');
        $r = $this->report('patients');
        $this->assertEqualsWithDelta(500, $r['totals']['over_90'], 0.001);
        $this->assertEqualsWithDelta(500, $r['late'], 0.001);
    }

    public function test_what_a_patient_paid_is_no_longer_owed_and_the_list_agrees_with_the_books(): void
    {
        $this->signIn(UserRole::BranchManager);
        $this->openShift(0);
        $patient = $this->patient();
        $invoice = $this->issuedInvoice([[$this->service(500), 1]], [], $patient);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 200])->assertSessionHasNoErrors();

        $r = $this->report('patients');
        $this->assertEqualsWithDelta(300, $r['total'], 0.001);
        $this->assertEqualsWithDelta(0, $r['difference'], 0.001);
    }

    public function test_an_insurer_owes_from_the_invoice_date_plus_its_credit_days(): void
    {
        $this->signIn(UserRole::BranchManager);
        $this->openShift(0);
        $contract = $this->insurer('MedNet', 20, 30);
        $this->insuredInvoice($contract, [[$this->service(1000), 1]]);

        $r = $this->report('insurers');
        $this->assertEqualsWithDelta(800, $r['totals']['current'], 0.001);
        $this->assertEqualsWithDelta(0, $r['difference'], 0.001);

        Carbon::setTestNow('2026-12-02 10:00:00');                       // exactly due: still not late
        $this->assertEqualsWithDelta(800, $this->report('insurers')['totals']['current'], 0.001);

        Carbon::setTestNow('2027-01-15 10:00:00');                       // 44 days late
        $this->assertEqualsWithDelta(800, $this->report('insurers')['totals']['d31_60'], 0.001);
    }

    private function bill(Supplier $s, float $amount, string $due, string $date = '2026-10-01')
    {
        return $this->post('/bills', ['supplier_id' => $s->id, 'bill_date' => $date, 'due_date' => $due, 'vat' => false, 'wht' => false,
            'lines' => [['category_id' => ExpenseCategory::query()->where('account_code', '5300')->value('id'), 'description' => 'Rent', 'amount' => $amount]]]);
    }

    public function test_what_we_owe_suppliers_ages_from_the_due_date_and_agrees_with_the_books(): void
    {
        $this->signIn(UserRole::Owner);
        $a = Supplier::create(['company_id' => $this->company->id, 'name' => 'A']);
        $b = Supplier::create(['company_id' => $this->company->id, 'name' => 'B']);
        $this->bill($a, 100, '2026-11-30')->assertSessionHasNoErrors();            // not yet due
        $this->bill($a, 200, '2026-10-30')->assertSessionHasNoErrors();            // 3 days late
        $this->bill($b, 400, '2026-08-01', '2026-07-01')->assertSessionHasNoErrors();   // 93 days late

        $r = $this->report('suppliers');
        $this->assertEqualsWithDelta(100, $r['totals']['current'], 0.001);
        $this->assertEqualsWithDelta(200, $r['totals']['d1_30'], 0.001);
        $this->assertEqualsWithDelta(400, $r['totals']['over_90'], 0.001);
        $this->assertEqualsWithDelta(300, $this->row($r, $a->id)['total'], 0.001);
        $this->assertEqualsWithDelta(700, $r['total'], 0.001);
        $this->assertEqualsWithDelta(0, $r['difference'], 0.001);
        $this->assertSame($b->id, $r['rows'][0]['party']['id']);      // the biggest debt first
    }

    public function test_a_bill_without_a_due_date_is_due_on_its_own_date_and_a_cancelled_one_is_gone(): void
    {
        $this->signIn(UserRole::Owner);
        $s = Supplier::create(['company_id' => $this->company->id, 'name' => 'A']);
        $this->post('/bills', ['supplier_id' => $s->id, 'bill_date' => '2026-10-01', 'vat' => false, 'wht' => false,
            'lines' => [['category_id' => ExpenseCategory::query()->where('account_code', '5300')->value('id'), 'description' => 'Rent', 'amount' => 100]]])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(100, $this->report('suppliers')['totals']['d31_60'], 0.001);      // 32 days since 1 Oct

        $bill = \App\Models\SupplierBill::query()->firstOrFail();
        $this->post("/bills/{$bill->id}/cancel", ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(0, $this->report('suppliers')['total'], 0.001);
    }

    public function test_a_part_paid_bill_owes_only_the_rest(): void
    {
        $this->signIn(UserRole::Owner);
        JournalService::post($this->company->id, '2026-10-01', 'Funds', [['account' => '1000', 'debit' => 500, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 500]], null, Branch::query()->value('id'));
        $s = Supplier::create(['company_id' => $this->company->id, 'name' => 'A']);
        $this->bill($s, 300, '2026-10-30')->assertSessionHasNoErrors();
        $bill = \App\Models\SupplierBill::query()->firstOrFail();
        $this->post("/bills/{$bill->id}/pay", ['amount' => 120, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(180, $this->report('suppliers')['total'], 0.001);
    }

    public function test_the_page_opens_for_owner_accountant_and_auditor_only_and_defaults_to_patients(): void
    {
        foreach ([UserRole::Owner, UserRole::Accountant, UserRole::Auditor] as $role) {
            $this->signIn($role);
            $this->get('/aging')->assertOk()->assertInertia(fn ($p) => $p->component('Aging/Index')->where('tab', 'patients'));
            $this->get('/aging?tab=suppliers')->assertOk()->assertInertia(fn ($p) => $p->where('tab', 'suppliers')->where('report.tab', 'suppliers'));
            $this->get('/aging?tab=nonsense')->assertOk()->assertInertia(fn ($p) => $p->where('tab', 'patients'));
        }
        foreach ([UserRole::Doctor, UserRole::Receptionist, UserRole::Cashier, UserRole::BranchManager] as $role) {
            $this->signIn($role);
            $this->get('/aging')->assertForbidden();
        }
    }

    public function test_another_clinics_debts_are_not_included(): void
    {
        $other = $this->makeCompany(['currency' => 'EGP']);
        $this->actingAs($this->makeUser(UserRole::Owner, $other));
        $s = Supplier::create(['company_id' => $other->id, 'name' => 'Theirs']);
        PayablesService::ensureCategories($other->id);
        $this->post('/bills', ['supplier_id' => $s->id, 'bill_date' => '2026-10-01', 'vat' => false, 'wht' => false,
            'lines' => [['category_id' => ExpenseCategory::withoutGlobalScopes()->where('company_id', $other->id)->where('account_code', '5300')->value('id'), 'description' => 'Rent', 'amount' => 999]]])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0, $this->report('suppliers')['total'], 0.001);
        $this->assertEqualsWithDelta(999, AgingService::report($other->id, 'suppliers')['total'], 0.001);
    }

    public function test_the_menu_entry_opens_the_page(): void
    {
        $this->signIn(UserRole::Owner);
        $this->get('/m/aging')->assertRedirect('/aging');
    }
}

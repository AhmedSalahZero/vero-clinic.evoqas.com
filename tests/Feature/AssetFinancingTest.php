<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\FixedAsset;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Services\AgingService;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/**
 * Phase 8, step 4 (continued) — buying an asset on credit (a payment plan), in installments, or through a bank loan; and depreciation starting the month
 * AFTER the purchase. "Now" is Monday 2 Nov 2026.
 */
class AssetFinancingTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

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

    private function again(): void
    {
        Cache::flush();
    }

    private function branchId(): int
    {
        return (int) Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
    }

    private function fund(string $to, float $amount): void
    {
        JournalService::post($this->company->id, '2026-01-01', 'Test funds', [
            ['account' => $to === 'cash' ? '1000' : '1010', 'debit' => $amount, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => $amount],
        ], null, $this->branchId());
    }

    private function supplier(string $name = 'MedSupply'): Supplier
    {
        return Supplier::create(['company_id' => $this->company->id, 'name' => $name]);
    }

    private function body(array $over = []): array
    {
        return array_merge(['name' => 'Ultrasound', 'category' => 'medical', 'purchase_date' => '2026-11-02', 'cost' => 30000, 'source' => 'purchase', 'life_years' => 5, 'start_month' => '2026-12'], $over);
    }

    /** 30,000 bought: 10,000 paid now in cash, 20,000 owed to the supplier — 60% on 1 Dec and 8,000 on 1 Jan. */
    private function credit(array $over = []): array
    {
        return $this->body(array_merge([
            'funding' => 'credit', 'down_payment' => 10000, 'paid_from' => 'cash', 'supplier_id' => $this->supplierId ??= $this->supplier()->id,
            'plan' => [['mode' => 'percent', 'value' => 60, 'due_date' => '2026-12-01'], ['mode' => 'amount', 'value' => 8000, 'due_date' => '2027-01-01']],
        ], $over));
    }

    private ?int $supplierId = null;

    /** 50,000 of furniture: 5,000 paid from the bank, 45,000 lent by the bank in three repayments of 15,000 plus 900 interest. */
    private function loan(array $over = []): array
    {
        return $this->body(array_merge([
            'category' => 'furniture', 'cost' => 50000, 'funding' => 'loan', 'down_payment' => 5000, 'paid_from' => 'bank', 'lender' => 'National Bank',
            'loan_rows' => [['due_date' => '2026-12-01', 'principal' => 15000, 'interest' => 900], ['due_date' => '2027-01-01', 'principal' => 15000, 'interest' => 900], ['due_date' => '2027-02-01', 'principal' => 15000, 'interest' => 900]],
        ], $over));
    }

    private function buy(array $body): FixedAsset
    {
        $this->again();
        $this->post('/assets', $body)->assertSessionHasNoErrors();

        return FixedAsset::query()->orderByDesc('id')->firstOrFail();
    }

    // ── depreciation starts the month after the purchase ────────────────

    public function test_depreciation_starts_the_month_after_the_purchase_unless_another_month_is_chosen(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 100000);

        $a = $this->buy(array_diff_key($this->body(['paid_from' => 'cash', 'purchase_date' => '2026-01-10']), ['start_month' => 1]));
        $this->assertSame('2026-02', $a->start_month);

        $dec = $this->buy(array_diff_key($this->body(['name' => 'December', 'paid_from' => 'cash', 'purchase_date' => '2026-10-31']), ['start_month' => 1]));
        $this->assertSame('2026-11', $dec->start_month);

        $chosen = $this->buy($this->body(['name' => 'Chosen', 'paid_from' => 'cash', 'start_month' => '2026-05', 'purchase_date' => '2026-01-10']));
        $this->assertSame('2026-05', $chosen->start_month);

        $owned = $this->buy(array_diff_key($this->body(['name' => 'Owned', 'source' => 'opening', 'opening_accumulated' => 1000, 'purchase_date' => '2020-03-01']), ['start_month' => 1]));
        $this->assertSame('2026-11', $owned->start_month, 'an asset already owned starts this month');

        // so an asset bought in January is not charged for January
        $this->again();
        $this->post('/assets/depreciation', ['month' => '2026-01'])->assertSessionHasErrors('month');
    }

    // ── on credit, with a payment plan ──────────────────────────────────

    public function test_a_credit_purchase_puts_the_cost_in_the_books_part_paid_now_and_the_rest_owed_to_the_supplier(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);

        $a = $this->buy($this->credit());

        $this->assertSame('credit', $a->funding);
        $this->assertEquals(10000, $a->down_payment);
        $this->assertNotNull($a->supplier_bill_id);
        $this->assertSame([['1000', 0.0, 10000.0], ['1300', 30000.0, 0.0], ['2000', 0.0, 20000.0]], $this->linesOf($a->purchase_entry_id));
        $this->assertEqualsWithDelta(40000, $this->ledger('1000'), 0.001);
        $this->assertEqualsWithDelta(-20000, $this->ledger('2000'), 0.001);
    }

    public function test_the_credit_becomes_a_supplier_bill_with_its_payment_plan(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);

        $a = $this->buy($this->credit());

        $bill = SupplierBill::query()->findOrFail($a->supplier_bill_id);
        $this->assertSame('posted', $bill->status);
        $this->assertEquals(20000, $bill->payable);
        $this->assertEquals(0, $bill->paid_amount);
        $this->assertSame($a->id, (int) $bill->fixed_asset_id);
        $this->assertSame($a->purchase_entry_id, (int) $bill->journal_entry_id);
        $this->assertSame('2026-12-01', $bill->due_date->toDateString(), 'the first payment is when the bill is due');
        $this->assertSame([[1, '2026-12-01', 12000.0], [2, '2027-01-01', 8000.0]], $bill->installments()->get()->map(fn ($i) => [$i->sequence, $i->due_date->toDateString(), $i->amount])->all());
        $this->assertMatchesRegularExpression('/^BL-2026-11-\d{5}$/', $bill->number);
    }

    public function test_the_plan_can_be_equal_installments_all_on_credit_or_a_single_payment(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);

        $equal = $this->buy($this->credit(['down_payment' => 0, 'paid_from' => null, 'cost' => 10000, 'plan' => [
            ['mode' => 'amount', 'value' => 3333.33, 'due_date' => '2026-12-01'], ['mode' => 'amount', 'value' => 3333.33, 'due_date' => '2027-01-01'], ['mode' => 'amount', 'value' => 3333.34, 'due_date' => '2027-02-01']]]));
        $this->assertSame([['1300', 10000.0, 0.0], ['2000', 0.0, 10000.0]], $this->linesOf($equal->purchase_entry_id));
        $this->assertSame(3, SupplierBill::query()->find($equal->supplier_bill_id)->installments()->count());

        $single = $this->buy($this->credit(['name' => 'Single', 'down_payment' => 0, 'paid_from' => null, 'cost' => 5000, 'plan' => [['mode' => 'percent', 'value' => 100, 'due_date' => '2026-11-30']]]));
        $this->assertEquals(5000, SupplierBill::query()->find($single->supplier_bill_id)->payable);
    }

    public function test_the_percentages_are_worked_on_what_is_on_credit_and_a_few_cents_of_rounding_go_on_the_last_row(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);

        $a = $this->buy($this->credit(['down_payment' => 0, 'paid_from' => null, 'cost' => 100, 'plan' => [
            ['mode' => 'percent', 'value' => 33.333, 'due_date' => '2026-12-01'], ['mode' => 'percent', 'value' => 33.333, 'due_date' => '2027-01-01'], ['mode' => 'percent', 'value' => 33.334, 'due_date' => '2027-02-01']]]));

        $this->assertSame([33.33, 33.33, 33.34], SupplierBill::query()->find($a->supplier_bill_id)->installments()->pluck('amount')->map(fn ($v) => (float) $v)->all());
    }

    public function test_a_plan_that_does_not_add_up_is_refused_and_says_by_how_much(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);

        $this->again();
        $res = $this->post('/assets', $this->credit(['plan' => [['mode' => 'percent', 'value' => 60, 'due_date' => '2026-12-01'], ['mode' => 'percent', 'value' => 50, 'due_date' => '2027-01-01']]]));
        $res->assertSessionHasErrors('plan');
        $this->assertStringContainsString('22,000.00', session('errors')->first('plan'));
        $this->assertStringContainsString('2,000.00', session('errors')->first('plan'), 'the difference');

        $this->assertSame(0, FixedAsset::query()->count());
        $this->assertSame(0, SupplierBill::query()->count());
        $this->assertEqualsWithDelta(50000, $this->ledger('1000'), 0.001, 'nothing half-made');
    }

    public function test_the_credit_purchase_is_checked(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $stranger = Supplier::withoutGlobalScopes()->create(['company_id' => $this->makeCompany()->id, 'name' => 'Stranger']);
        $idle = Supplier::create(['company_id' => $this->company->id, 'name' => 'Idle', 'is_active' => false]);
        $good = [['mode' => 'amount', 'value' => 20000, 'due_date' => '2026-12-01']];
        $cases = [
            'plan' => ['plan' => []], 'supplier_id' => ['supplier_id' => null], 'down_payment' => ['down_payment' => 30000], 'paid_from' => ['paid_from' => null],
        ];

        foreach ($cases as $field => $over) {
            $this->again();
            $this->post('/assets', $this->credit(array_merge(['plan' => $good], $over)))->assertSessionHasErrors($field);
        }
        $this->again();
        $this->post('/assets', $this->credit(['plan' => $good, 'supplier_id' => $stranger->id]))->assertSessionHasErrors('supplier_id');
        $this->again();
        $this->post('/assets', $this->credit(['plan' => $good, 'supplier_id' => $idle->id]))->assertSessionHasErrors('supplier_id');
        $this->again();
        $this->post('/assets', $this->credit(['plan' => [['mode' => 'amount', 'value' => 20000, 'due_date' => '2026-10-31']]]))->assertSessionHasErrors('plan');          // due before it was bought
        $this->again();
        $this->post('/assets', $this->credit(['plan' => [['mode' => 'amount', 'value' => 0, 'due_date' => '2026-12-01']]]))->assertSessionHasErrors('plan.0.value');
        $this->again();
        $this->post('/assets', $this->credit(['plan' => [['mode' => 'weekly', 'value' => 5, 'due_date' => '2026-12-01']]]))->assertSessionHasErrors('plan.0.mode');
        $this->assertSame(0, FixedAsset::query()->count());
    }

    public function test_the_part_paid_now_needs_cash_that_is_there(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);

        $this->again();
        $this->post('/assets', $this->credit())->assertSessionHasErrors('cost');                       // 10,000 now, only 5,000 in the drawer

        $this->assertSame(0, FixedAsset::query()->count());
        $this->assertSame(0, SupplierBill::query()->count());
    }

    public function test_money_paid_on_the_bill_is_shared_between_the_installments_oldest_first(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy($this->credit());
        $bill = SupplierBill::query()->findOrFail($a->supplier_bill_id);

        $this->again();
        $this->post("/bills/{$bill->id}/pay", ['amount' => 15000, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $this->assertEquals(15000, $bill->refresh()->paid_amount);
        $this->assertSame([[12000.0, 0.0], [3000.0, 5000.0]], array_map(fn ($r) => [$r['paid'], $r['remaining']], $bill->plan()));
        $this->get("/assets/{$a->id}")->assertInertia(fn (Assert $p) => $p->where('funding.kind', 'credit')->where('funding.bill.number', $bill->number)->where('funding.bill.plan.0.remaining', fn ($v) => abs($v) < 0.01)
            ->where('funding.bill.plan.1.remaining', fn ($v) => abs($v - 5000) < 0.01)->where('funding.bill.balance', fn ($v) => abs($v - 5000) < 0.01));
        $this->assertEqualsWithDelta(-5000, $this->ledger('2000'), 0.001);
    }

    public function test_the_payment_ageing_follows_each_installment_on_its_own_due_date(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy($this->credit());

        $report = AgingService::report($this->company->id, 'suppliers', '2026-12-15');             // the first installment (12,000) is 14 days late, the second not yet due

        $this->assertEqualsWithDelta(20000, $report['rows'][0]['total'], 0.001);
        $this->assertEqualsWithDelta(12000, $report['rows'][0]['late'], 0.001);

        $this->again();
        $this->post('/bills/'.$a->supplier_bill_id.'/pay', ['amount' => 12000, 'paid_from' => 'cash', 'paid_on' => '2026-11-02']);
        $after = AgingService::report($this->company->id, 'suppliers', '2026-12-15');
        $this->assertEqualsWithDelta(8000, $after['rows'][0]['total'], 0.001);
        $this->assertEqualsWithDelta(0, $after['rows'][0]['late'], 0.001, 'the late installment was paid first');
    }

    public function test_an_ordinary_bill_still_ages_by_its_single_due_date(): void
    {
        $this->signIn(UserRole::Owner);
        $supplier = $this->supplier();
        $bill = SupplierBill::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'number' => 'BL-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'supplier_id' => $supplier->id, 'bill_date' => '2026-10-01', 'due_date' => '2026-10-15',
            'net' => 500, 'payable' => 500, 'paid_amount' => 0, 'status' => 'posted']);

        $report = AgingService::report($this->company->id, 'suppliers', '2026-11-02');

        $this->assertEqualsWithDelta(500, $report['rows'][0]['late'], 0.001);
        $this->assertSame(0, $bill->installments()->count());
    }

    public function test_such_a_bill_cannot_be_cancelled_on_its_own_and_shows_the_asset_it_bought(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy($this->credit());
        $bill = SupplierBill::query()->findOrFail($a->supplier_bill_id);

        $this->again();
        $this->post("/bills/{$bill->id}/cancel", ['reason' => 'Mistake'])->assertSessionHasErrors('reason');
        $this->assertSame('posted', $bill->refresh()->status);

        $this->get("/bills/{$bill->id}")->assertInertia(fn (Assert $p) => $p->component('Bills/Show')->where('bill.asset.code', 'FA-0001')->has('bill.plan', 2)->has('bill.lines', 0));
    }

    public function test_removing_the_asset_before_depreciation_takes_the_bill_back_too_unless_something_was_paid_on_it(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy($this->credit());
        $paidOne = $this->buy($this->credit(['name' => 'Paid on']));
        $this->again();
        $this->post("/bills/{$paidOne->supplier_bill_id}/pay", ['amount' => 100, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $this->again();
        $this->post("/assets/{$paidOne->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('reason');                // a payment was made
        $this->assertSame('active', $paidOne->refresh()->status);

        $this->again();
        $this->post("/assets/{$a->id}/cancel", ['reason' => 'Entered twice'])->assertRedirect('/assets');
        $this->assertSame('cancelled', SupplierBill::query()->find($a->supplier_bill_id)->status);
        $this->assertEqualsWithDelta(-19900, $this->ledger('2000'), 0.001, 'only the cancelled asset’s 20,000 was reversed; the other still owes 20,000 less the 100 paid');
    }

    public function test_an_asset_bought_on_credit_can_be_sold_while_the_supplier_is_still_owed(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy($this->credit(['start_month' => '2026-10', 'purchase_date' => '2026-10-05']));

        $this->again();
        $this->post("/assets/{$a->id}/dispose", ['method' => 'scrapped', 'date' => '2026-11-02'])->assertSessionHasNoErrors();

        $this->assertSame('disposed', $a->refresh()->status);
        $this->assertEqualsWithDelta(-20000, $this->ledger('2000'), 0.001, 'we still owe the supplier');
    }

    public function test_the_books_check_agrees_about_what_suppliers_are_owed_after_a_credit_purchase(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy($this->credit());
        $this->again();
        $this->post('/bills/'.$a->supplier_bill_id.'/pay', ['amount' => 5000, 'paid_from' => 'cash', 'paid_on' => '2026-11-02']);

        $this->signIn(UserRole::Accountant);
        $this->get('/auditor/checks')->assertInertia(fn (Assert $p) => $p->where('report.checks', fn ($c) => collect($c)->firstWhere('key', 'supplier_payables')['ok'] === true));
    }

    // ── through a bank loan ─────────────────────────────────────────────

    public function test_a_loan_purchase_records_the_loan_and_its_repayment_schedule(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 50000);

        $a = $this->buy($this->loan());

        $this->assertSame('loan', $a->funding);
        $this->assertEquals(5000, $a->down_payment);
        $this->assertSame([['1010', 0.0, 5000.0], ['1310', 50000.0, 0.0], ['2500', 0.0, 45000.0]], $this->linesOf($a->purchase_entry_id));
        $this->assertEqualsWithDelta(-45000, $this->ledger('2500'), 0.001);
        $this->assertEqualsWithDelta(45000, $this->ledger('1010'), 0.001);

        $loan = Loan::query()->findOrFail($a->loan_id);
        $this->assertSame('LN-0001', $loan->code);
        $this->assertSame('National Bank', $loan->lender);
        $this->assertEquals(45000, $loan->principal);
        $this->assertSame('active', $loan->status);
        $this->assertSame($a->id, (int) $loan->asset_id);
        $this->assertEquals(45000, $loan->outstanding());
        $this->assertSame([[1, '2026-12-01', 15000.0, 900.0], [2, '2027-01-01', 15000.0, 900.0], [3, '2027-02-01', 15000.0, 900.0]],
            $loan->installments()->get()->map(fn ($i) => [$i->sequence, $i->due_date->toDateString(), $i->principal, $i->interest])->all());
    }

    public function test_a_loan_can_cover_everything_with_nothing_paid_now(): void
    {
        $this->signIn(UserRole::Owner);

        $a = $this->buy($this->loan(['down_payment' => 0, 'paid_from' => null, 'cost' => 3000, 'loan_rows' => [['due_date' => '2026-12-01', 'principal' => 3000]]]));

        $this->assertSame([['1310', 3000.0, 0.0], ['2500', 0.0, 3000.0]], $this->linesOf($a->purchase_entry_id));
        $this->assertEquals(0, Loan::query()->firstOrFail()->installments()->firstOrFail()->interest, 'interest is optional');
    }

    public function test_the_loan_is_checked(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 50000);
        $rows = $this->loan()['loan_rows'];

        $cases = [
            'lender' => ['lender' => ''], 'loan_rows' => ['loan_rows' => []], 'down_payment' => ['down_payment' => 50000],
            'loan_rows.0.principal' => ['loan_rows' => [['due_date' => '2026-12-01', 'principal' => 0, 'interest' => 5]]], 'loan_rows.0.due_date' => ['loan_rows' => [['due_date' => 'soon', 'principal' => 45000]]],
        ];
        foreach ($cases as $field => $over) {
            $this->again();
            $this->post('/assets', $this->loan($over))->assertSessionHasErrors($field);
        }
        $this->again();
        $this->post('/assets', $this->loan(['loan_rows' => [$rows[0], $rows[1]]]))->assertSessionHasErrors('loan_rows');            // 30,000 of 45,000
        $this->again();
        $this->post('/assets', $this->loan(['loan_rows' => [['due_date' => '2026-10-01', 'principal' => 45000]]]))->assertSessionHasErrors('loan_rows');   // due before it was bought
        $this->assertSame(0, FixedAsset::query()->count());
        $this->assertSame(0, Loan::query()->count());
    }

    public function test_a_repayment_takes_the_principal_off_the_loan_and_books_the_interest_as_a_cost(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 60000);
        $a = $this->buy($this->loan());
        $first = Loan::query()->firstOrFail()->installments()->firstOrFail();

        $this->again();
        $this->post("/loan-installments/{$first->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $first->refresh();
        $this->assertSame('paid', $first->status);
        $this->assertSame('2026-11-02', $first->paid_on->toDateString());
        $this->assertSame([['1010', 0.0, 15900.0], ['2500', 15000.0, 0.0], ['5370', 900.0, 0.0]], $this->linesOf($first->payment_entry_id));
        $loan = Loan::query()->firstOrFail();
        $this->assertEquals(30000, $loan->outstanding());
        $this->assertSame('active', $loan->status);
        $this->assertEqualsWithDelta(-30000, $this->ledger('2500'), 0.001);
        $this->assertEqualsWithDelta(900, $this->ledger('5370'), 0.001);
        $this->assertDatabaseHas('audit_logs', ['event' => 'loan.repaid']);

        $this->again();
        $this->post("/loan-installments/{$first->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('status');      // not twice
    }

    public function test_the_last_repayment_closes_the_loan_and_cancelling_a_repayment_reopens_it(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 100000);
        $this->buy($this->loan());
        $loan = Loan::query()->firstOrFail();

        foreach ($loan->installments()->get() as $i) {
            $this->again();
            $this->post("/loan-installments/{$i->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        }
        $this->assertSame('closed', $loan->refresh()->status);
        $this->assertEqualsWithDelta(0, $this->ledger('2500'), 0.001);

        $last = $loan->installments()->get()->last();
        $this->again();
        $this->post("/loan-installments/{$last->id}/void", [])->assertSessionHasErrors('reason');
        $this->again();
        $this->post("/loan-installments/{$last->id}/void", ['reason' => 'Wrong account'])->assertSessionHasNoErrors();

        $last->refresh();
        $this->assertSame('due', $last->status);
        $this->assertNull($last->payment_entry_id);
        $this->assertSame('active', $loan->refresh()->status);
        $this->assertEqualsWithDelta(-15000, $this->ledger('2500'), 0.001, 'owed to the bank again');
        $this->assertEqualsWithDelta(1800, $this->ledger('5370'), 0.001, 'the interest of that repayment came back out');
        $this->again();
        $this->post("/loan-installments/{$last->id}/void", ['reason' => 'again'])->assertSessionHasErrors('reason');
    }

    public function test_a_repayment_needs_the_money_and_a_date_that_is_not_in_the_future(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 6000);
        $this->buy($this->loan());                                      // 6,000 in the bank less the 5,000 paid now leaves 1,000 (the loan is paid to the supplier, it never reaches the bank)
        $i = Loan::query()->firstOrFail()->installments()->firstOrFail();

        $this->again();
        $this->post("/loan-installments/{$i->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('amount');         // 15,900 due, 1,000 in the bank
        $this->again();
        $this->post("/loan-installments/{$i->id}/pay", ['paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('amount');
        $this->again();
        $this->post("/loan-installments/{$i->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-09'])->assertSessionHasErrors('paid_on');
        $this->again();
        $this->post("/loan-installments/{$i->id}/pay", ['paid_from' => 'cheque', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('paid_from');
        $this->assertSame('due', $i->refresh()->status);
    }

    public function test_an_asset_bought_through_a_loan_is_removed_with_the_loan_unless_a_repayment_was_paid(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 100000);
        $a = $this->buy($this->loan());
        $b = $this->buy($this->loan(['name' => 'Second']));
        $this->again();
        $this->post('/loan-installments/'.Loan::query()->find($b->loan_id)->installments()->firstOrFail()->id.'/pay', ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $this->again();
        $this->post("/assets/{$b->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->again();
        $this->post("/assets/{$a->id}/cancel", ['reason' => 'Entered twice'])->assertRedirect('/assets');

        $this->assertSame('cancelled', Loan::query()->find($a->loan_id)->status);
        $this->assertSame('cancelled', $a->refresh()->status);
        $this->assertEqualsWithDelta(-30000, $this->ledger('2500'), 0.001, 'the cancelled loan’s 45,000 came off; the second loan still owes 30,000 after its first repayment');
    }

    public function test_only_the_owner_and_the_accountant_pay_a_loan_and_other_clinics_loans_do_not_exist(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 100000);
        $this->buy($this->loan());
        $mine = Loan::query()->firstOrFail()->installments()->firstOrFail();
        $other = $this->makeCompany();
        $theirLoan = Loan::withoutGlobalScopes()->create(['company_id' => $other->id, 'seq' => 1, 'code' => 'LN-0001', 'lender' => 'Theirs', 'principal' => 100, 'start_date' => '2026-01-01']);
        $theirs = LoanInstallment::withoutGlobalScopes()->create(['company_id' => $other->id, 'loan_id' => $theirLoan->id, 'sequence' => 1, 'due_date' => '2026-12-01', 'principal' => 100]);

        $this->post("/loan-installments/{$theirs->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertNotFound();
        $this->post("/loan-installments/{$theirs->id}/void", ['reason' => 'x'])->assertNotFound();

        foreach ([UserRole::BranchManager, UserRole::HrOfficer, UserRole::Doctor, UserRole::Cashier, UserRole::Auditor] as $role) {
            $this->again();
            $this->signIn($role);
            $this->post("/loan-installments/{$mine->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertForbidden();
        }

        $this->again();
        $this->signIn(UserRole::Accountant);
        $this->post("/loan-installments/{$mine->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
    }

    // ── the screens, the statements, the database ───────────────────────

    public function test_the_loans_and_credit_tab_shows_what_is_owed_and_the_next_payment(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 100000);
        $this->fund('cash', 50000);
        $c = $this->buy($this->credit());
        $l = $this->buy($this->loan());
        $this->again();
        $this->post('/loan-installments/'.Loan::query()->firstOrFail()->installments()->firstOrFail()->id.'/pay', ['paid_from' => 'bank', 'paid_on' => '2026-11-02']);

        $this->get('/assets?tab=financing')->assertInertia(fn (Assert $p) => $p->component('Assets/Index')->where('tab', 'financing')
            ->has('financing.loans', 1)->where('financing.loans.0.lender', 'National Bank')->where('financing.loans.0.outstanding', fn ($v) => abs($v - 30000) < 0.01)
            ->where('financing.loans.0.next.date', '2027-01-01')->where('financing.loans.0.asset.code', $l->code)
            ->has('financing.credit', 1)->where('financing.credit.0.balance', fn ($v) => abs($v - 20000) < 0.01)->where('financing.credit.0.next.date', '2026-12-01')->where('financing.credit.0.asset.code', $c->code));
    }

    public function test_the_asset_page_and_form_carry_what_the_screens_need(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 100000);
        $this->supplier('Zed Supplies');
        $l = $this->buy($this->loan());

        $this->get("/assets/{$l->id}")->assertInertia(fn (Assert $p) => $p->where('funding.kind', 'loan')->where('funding.down_payment', fn ($v) => abs($v - 5000) < 0.01)->where('funding.loan.code', 'LN-0001')
            ->has('funding.loan.installments', 3)->where('funding.loan.installments.0.total', fn ($v) => abs($v - 15900) < 0.01)->where('funding.bill', null));
        $this->get('/assets/create')->assertInertia(fn (Assert $p) => $p->has('suppliers', 1)->where('suppliers.0.name', 'Zed Supplies'));
    }

    public function test_the_loan_interest_is_other_expense_in_the_statements_and_the_account_exists(): void
    {
        $this->assertContains('5370', \App\Support\StatementMath::OTHER_EXPENSE);
        $this->assertTrue(\App\Models\Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', '5370')->exists());
    }

    public function test_the_new_tables_exist_and_all_belong_to_an_organization(): void
    {
        foreach (['loans', 'loan_installments', 'supplier_bill_installments'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertTrue(Schema::hasColumn($table, 'company_id'), "{$table} must carry company_id so deleting an organization removes it");
        }
        foreach (['funding', 'down_payment', 'supplier_id', 'supplier_bill_id', 'loan_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('fixed_assets', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('supplier_bills', 'fixed_asset_id'));
    }

    public function test_the_books_balance_after_credit_loan_repayments_and_a_sale(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->fund('bank', 100000);
        $c = $this->buy($this->credit(['start_month' => '2026-10', 'purchase_date' => '2026-10-05']));
        $this->buy($this->loan());
        $this->again();
        $this->post('/loan-installments/'.Loan::query()->firstOrFail()->installments()->firstOrFail()->id.'/pay', ['paid_from' => 'bank', 'paid_on' => '2026-11-02']);
        $this->again();
        $this->post('/bills/'.$c->supplier_bill_id.'/pay', ['amount' => 4000, 'paid_from' => 'cash', 'paid_on' => '2026-11-02']);
        $this->again();
        $this->post("/assets/{$c->id}/dispose", ['method' => 'sold', 'date' => '2026-11-02', 'proceeds' => 25000, 'proceeds_to' => 'cash']);

        $this->assertEqualsWithDelta(0, (float) DB::table('journal_lines')->where('company_id', $this->company->id)->selectRaw('sum(debit) - sum(credit) as d')->value('d'), 0.001);
        $this->assertEqualsWithDelta(-16000, $this->ledger('2000'), 0.001, '20,000 owed less the 4,000 paid');
        $this->assertEqualsWithDelta(-30000, $this->ledger('2500'), 0.001, '45,000 borrowed less the 15,000 repaid');
    }

    public function test_a_repayment_cannot_be_dated_before_the_loan(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 60000);
        $this->buy($this->loan());                                                      // on 2 November
        $first = Loan::query()->firstOrFail()->installments()->firstOrFail();

        $this->again();
        $this->post("/loan-installments/{$first->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-01'])->assertSessionHasErrors(['paid_on' => __('ui.fa_loan_before')]);
        $this->assertSame('due', $first->refresh()->status);
        $this->assertEqualsWithDelta(55000, $this->ledger('1010'), 0.001);

        $this->again();
        $this->post("/loan-installments/{$first->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->assertSame('paid', $first->refresh()->status);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Services\BooksCheck;
use App\Services\JournalService;
use App\Services\PayablesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 6, step 3 — supplier bills: VAT we can claim, tax we withhold, paying in part or in full, and "who we owe". */
class BillsTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->company->update(['features' => ['vat' => true, 'wht' => true]]);
        PayablesService::ensureCategories($this->company->id);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function branch(): int
    {
        return Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
    }

    private function fund(string $to, float $amount, string $date = '2026-10-01'): void
    {
        JournalService::post($this->company->id, $date, 'Test funds', [
            ['account' => $to === 'cash' ? '1000' : '1010', 'debit' => $amount, 'credit' => 0],
            ['account' => '3000', 'debit' => 0, 'credit' => $amount],
        ], null, $this->branch());
    }

    private function supplier(string $name = 'MedSupply'): Supplier
    {
        return Supplier::create(['company_id' => $this->company->id, 'name' => $name]);
    }

    private function category(string $code = '5300'): int
    {
        return ExpenseCategory::query()->where('company_id', $this->company->id)->where('account_code', $code)->value('id');
    }

    private function bill(array $over = [], ?Supplier $s = null)
    {
        $s ??= Supplier::query()->first() ?? $this->supplier();

        return $this->post('/bills', array_merge([
            'supplier_id' => $s->id, 'bill_date' => '2026-11-01', 'due_date' => '2026-11-30', 'vat' => true, 'wht' => true,
            'lines' => [['category_id' => $this->category(), 'description' => 'Rent', 'amount' => 1000]],
        ], $over));
    }

    private function recorded(array $over = []): SupplierBill
    {
        $this->bill($over)->assertSessionHasNoErrors();

        return SupplierBill::query()->latest('id')->firstOrFail();
    }

    private function payIt(SupplierBill $b, array $over = [])
    {
        return $this->post("/bills/{$b->id}/pay", array_merge(['amount' => 100, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'], $over));
    }

    public function test_a_bill_with_vat_and_withholding_posts_exactly_as_the_sheet_says(): void
    {
        $this->signIn(UserRole::Owner);
        $b = $this->recorded();

        $this->assertMatchesRegularExpression('/^BL-2026-11-\d{5}$/', $b->number);
        $this->assertEqualsWithDelta(140, (float) $b->vat, 0.001);
        $this->assertEqualsWithDelta(10, (float) $b->wht, 0.001);
        $this->assertEqualsWithDelta(1130, (float) $b->payable, 0.001);
        $this->assertSame([['1150', 140.0, 0.0], ['2000', 0.0, 1130.0], ['2150', 0.0, 10.0], ['5300', 1000.0, 0.0]], $this->linesOf($b->journal_entry_id));
        $this->assertSame('unpaid', $b->payStatus());
    }

    public function test_the_withholding_rate_can_be_changed_on_the_bill(): void
    {
        $this->signIn(UserRole::Owner);
        $b = $this->recorded(['wht_rate' => 5]);

        $this->assertEqualsWithDelta(50, (float) $b->wht, 0.001);
        $this->assertEqualsWithDelta(1090, (float) $b->payable, 0.001);
    }

    public function test_without_the_switches_there_is_no_vat_and_no_withholding(): void
    {
        $this->signIn(UserRole::Owner);
        $b = $this->recorded(['vat' => false, 'wht' => false]);

        $this->assertEqualsWithDelta(1000, (float) $b->payable, 0.001);
        $this->assertSame([['2000', 0.0, 1000.0], ['5300', 1000.0, 0.0]], $this->linesOf($b->journal_entry_id));
    }

    public function test_withholding_is_not_applied_when_the_clinic_does_not_use_it(): void
    {
        $this->company->update(['features' => ['vat' => true]]);
        $this->signIn(UserRole::Owner);
        $b = $this->recorded();

        $this->assertEqualsWithDelta(0, (float) $b->wht, 0.001);
        $this->assertEqualsWithDelta(1140, (float) $b->payable, 0.001);
    }

    public function test_two_lines_on_two_accounts_make_one_balanced_entry(): void
    {
        $this->signIn(UserRole::Owner);
        $b = $this->recorded(['vat' => false, 'wht' => false, 'lines' => [
            ['category_id' => $this->category('5300'), 'description' => 'Rent', 'amount' => 700],
            ['category_id' => $this->category('5340'), 'description' => 'Cleaning', 'amount' => 300],
        ]]);

        $this->assertSame([['2000', 0.0, 1000.0], ['5300', 700.0, 0.0], ['5340', 300.0, 0.0]], $this->linesOf($b->journal_entry_id));
    }

    public function test_a_bill_needs_a_supplier_a_line_and_sensible_dates(): void
    {
        $this->signIn(UserRole::Owner);
        $this->supplier();

        $this->bill(['supplier_id' => 99999])->assertSessionHasErrors('supplier_id');
        $this->bill(['lines' => []])->assertSessionHasErrors('lines');
        $this->bill(['bill_date' => '2026-11-03'])->assertSessionHasErrors('bill_date');
        $this->bill(['due_date' => '2026-10-01'])->assertSessionHasErrors('due_date');
        $this->assertSame(0, SupplierBill::query()->count());

        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);
        $this->bill(['bill_date' => '2026-10-10', 'due_date' => null])->assertSessionHasErrors('bill_date');
    }

    public function test_paying_in_part_then_in_full_moves_the_status_and_the_books(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 2000);
        $b = $this->recorded();

        $this->payIt($b, ['amount' => 400])->assertSessionHasNoErrors();
        $b->refresh();
        $this->assertSame('part', $b->payStatus());
        $this->assertEqualsWithDelta(730, $b->balance(), 0.001);
        $p = SupplierPayment::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^PY-2026-11-\d{5}$/', $p->number);
        $this->assertSame([['1000', 0.0, 400.0], ['2000', 400.0, 0.0]], $this->linesOf($p->journal_entry_id));

        $this->payIt($b, ['amount' => 730])->assertSessionHasNoErrors();
        $this->assertSame('paid', $b->refresh()->payStatus());
        $this->assertEqualsWithDelta(0, $this->ledger('2000') * -1, 0.001);
        $this->assertEqualsWithDelta(870, $this->ledger('1000'), 0.001);     // 2000 - 400 - 730
    }

    /** The accountant has no branch of his own: the payment used to land on the first branch, whichever branch the bill was of. */
    public function test_a_payment_is_posted_on_the_branch_of_the_bill(): void
    {
        $this->signIn(UserRole::Accountant);
        $second = Branch::create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        $this->fund('bank', 5000);
        $this->fund('cash', 5000);                                                   // in the first branch only
        $b = $this->recorded(['branch_id' => $second->id]);

        $this->payIt($b, ['paid_from' => 'cash'])->assertSessionHasErrors('amount');
        $this->payIt($b, ['paid_from' => 'bank'])->assertSessionHasNoErrors();

        $p = SupplierPayment::firstOrFail();
        $this->assertSame([$second->id, $second->id], [$p->branch_id, \App\Models\JournalEntry::findOrFail($p->journal_entry_id)->branch_id]);
    }

    public function test_the_bill_page_shows_the_cash_of_the_branch_that_pays_it(): void
    {
        $this->signIn(UserRole::Accountant);
        $second = Branch::create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        $this->fund('cash', 5000);
        $bill = $this->recorded(['branch_id' => $second->id]);

        $this->get("/bills/{$bill->id}")->assertInertia(fn (\Inertia\Testing\AssertableInertia $p) => $p->where('balances.cash', 0));
    }

    public function test_one_cannot_pay_more_than_is_owed(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);
        $b = $this->recorded();

        $this->payIt($b, ['amount' => 1130.01])->assertSessionHasErrors('amount');
        $this->payIt($b, ['amount' => 0])->assertSessionHasErrors('amount');
    }

    public function test_paying_never_makes_cash_or_bank_negative(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 300);
        $this->fund('bank', 50);
        $b = $this->recorded();

        $this->payIt($b, ['amount' => 300.01])->assertSessionHasErrors('amount');
        $this->payIt($b, ['amount' => 60, 'paid_from' => 'bank'])->assertSessionHasErrors('amount');
        $this->assertSame(0, SupplierPayment::query()->count());

        $this->payIt($b, ['amount' => 300])->assertSessionHasNoErrors();   // exactly what is in the drawer
    }

    public function test_a_backdated_payment_is_checked_on_its_own_day_and_every_later_day(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 1000, '2026-10-01');
        $b = $this->recorded(['bill_date' => '2026-10-02', 'due_date' => null, 'vat' => false, 'wht' => false]);
        // An expense on 20 Oct takes 900 out, leaving 100.
        $this->post('/expenses', ['expense_date' => '2026-10-20', 'category_id' => $this->category(), 'description' => 'Rent', 'net' => 900, 'paid_from' => 'cash'])->assertSessionHasNoErrors();

        $this->payIt($b, ['amount' => 200, 'paid_on' => '2026-10-05'])->assertSessionHasErrors('amount');
        $this->payIt($b, ['amount' => 100, 'paid_on' => '2026-10-05'])->assertSessionHasNoErrors();
    }

    public function test_a_payment_cannot_be_dated_before_the_bill_or_in_the_future(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);
        $b = $this->recorded();

        $this->payIt($b, ['paid_on' => '2026-10-31'])->assertSessionHasErrors('paid_on');
        $this->payIt($b, ['paid_on' => '2026-11-03'])->assertSessionHasErrors('paid_on');
    }

    public function test_a_payment_in_a_closed_month_is_refused(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);
        $b = $this->recorded(['bill_date' => '2026-10-02', 'due_date' => null]);
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->payIt($b, ['paid_on' => '2026-10-15'])->assertSessionHasErrors('paid_on');
    }

    public function test_voiding_a_payment_reopens_the_balance_and_is_dated_today(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 2000);
        $b = $this->recorded();
        $this->payIt($b, ['amount' => 500, 'paid_on' => '2026-11-01'])->assertSessionHasNoErrors();
        $p = SupplierPayment::query()->firstOrFail();

        $this->post("/bill-payments/{$p->id}/void", ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->post("/bill-payments/{$p->id}/void", ['reason' => 'Paid by mistake'])->assertSessionHasNoErrors();

        $this->assertSame('voided', $p->refresh()->status);
        $this->assertSame('unpaid', $b->refresh()->payStatus());
        $this->assertEqualsWithDelta(1130, $b->balance(), 0.001);
        $this->assertEqualsWithDelta(2000, $this->ledger('1000'), 0.001);
        $rev = \App\Models\JournalEntry::withoutGlobalScopes()->where('reverses_id', $p->journal_entry_id)->firstOrFail();
        $this->assertSame('2026-11-02', $rev->date->toDateString());

        $this->post("/bill-payments/{$p->id}/void", ['reason' => 'Again please'])->assertSessionHasErrors('reason');
    }

    public function test_a_bill_can_be_cancelled_only_while_nothing_is_paid(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 2000);
        $paid = $this->recorded();
        $this->payIt($paid, ['amount' => 10])->assertSessionHasNoErrors();
        $this->post("/bills/{$paid->id}/cancel", ['reason' => 'Wrong supplier'])->assertSessionHasErrors('reason');

        \Illuminate\Support\Facades\Cache::flush();   // the double-click guard would swallow an identical second bill
        $open = $this->recorded();
        $this->post("/bills/{$open->id}/cancel", ['reason' => 'Wrong supplier'])->assertSessionHasNoErrors();
        $open->refresh();
        $this->assertSame('cancelled', $open->status);
        $this->assertEqualsWithDelta(0, $open->balance(), 0.001);
        $this->payIt($open)->assertSessionHasErrors('amount');
        $this->assertTrue(BooksCheck::run($this->company->id)['all_ok']);
    }

    public function test_the_pharmacist_records_bills_but_cannot_pay_or_cancel(): void
    {
        $this->signIn(UserRole::Pharmacist);
        $this->fund('cash', 2000);
        $b = $this->recorded();

        $this->payIt($b)->assertForbidden();
        $this->post("/bills/{$b->id}/cancel", ['reason' => 'Nope nope'])->assertForbidden();

        $this->signIn(UserRole::Owner);
        $this->payIt($b)->assertSessionHasNoErrors();
        $p = SupplierPayment::query()->firstOrFail();
        $this->signIn(UserRole::Pharmacist);
        $this->post("/bill-payments/{$p->id}/void", ['reason' => 'Nope nope'])->assertForbidden();
    }

    public function test_who_may_open_the_pages(): void
    {
        foreach ([UserRole::Owner, UserRole::Accountant, UserRole::BranchManager, UserRole::Pharmacist] as $role) {
            $this->signIn($role);
            $this->get('/bills')->assertOk();
            $this->get('/bills/new')->assertOk();
        }
        foreach ([UserRole::Doctor, UserRole::Receptionist, UserRole::Cashier] as $role) {
            $this->signIn($role);
            $this->get('/bills')->assertForbidden();
        }
    }

    public function test_the_supplier_statement_runs_bill_by_payment_to_what_is_owed(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);
        $s = $this->supplier();
        $b = $this->recorded();
        $this->payIt($b, ['amount' => 400])->assertSessionHasNoErrors();

        $this->get("/suppliers/{$s->id}")->assertOk()->assertInertia(fn ($p) => $p
            ->component('Bills/Supplier')
            ->where('owed', fn ($v) => abs($v - 730) < 0.001)
            ->has('rows', 2)
            ->where('rows.0.kind', 'bill')->where('rows.1.kind', 'payment')
            ->where('rows.1.balance', fn ($v) => abs($v - 730) < 0.001));
    }

    public function test_who_we_owe_agrees_with_the_books(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);
        $a = $this->supplier('A');
        $b = $this->supplier('B');
        $one = $this->recorded(['supplier_id' => $a->id]);
        $this->recorded(['supplier_id' => $b->id, 'vat' => false, 'wht' => false]);
        $this->payIt($one, ['amount' => 130])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(1000, $a->fresh()->owed(), 0.001);
        $this->assertEqualsWithDelta(1000, $b->fresh()->owed(), 0.001);
        $this->assertEqualsWithDelta(2000, -$this->ledger('2000'), 0.001);
        $this->assertTrue(BooksCheck::run($this->company->id)['all_ok']);
    }

    public function test_the_whole_story_agrees(): void
    {
        // Done when: a bill, its tax deduction, its payment and its place in "who we owe" all post and agree.
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 3000);
        $b = $this->recorded();                                   // owes 1,130; VAT 140 claimable; 10 withheld to pay the tax office
        $this->payIt($b, ['amount' => 1130, 'paid_from' => 'bank'])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(1870, $this->ledger('1010'), 0.001);
        $this->assertEqualsWithDelta(0, $this->ledger('2000'), 0.001);
        $this->assertEqualsWithDelta(140, $this->ledger('1150'), 0.001);
        $this->assertEqualsWithDelta(-10, $this->ledger('2150'), 0.001);
        $this->assertEqualsWithDelta(1000, $this->ledger('5300'), 0.001);
        $this->assertSame('paid', $b->refresh()->payStatus());
        $this->assertTrue(BooksCheck::run($this->company->id)['all_ok']);
    }

    public function test_suppliers_are_private_to_each_clinic(): void
    {
        $this->signIn(UserRole::Owner);
        $s = $this->supplier();
        $b = $this->recorded();

        $other = $this->makeCompany(['currency' => 'EGP']);
        $this->actingAs($this->makeUser(UserRole::Owner, $other));
        $this->get("/suppliers/{$s->id}")->assertNotFound();
        $this->get("/bills/{$b->id}")->assertNotFound();
        $this->post("/bills/{$b->id}/cancel", ['reason' => 'Not yours'])->assertNotFound();
        $this->post('/bills', ['supplier_id' => $s->id, 'bill_date' => '2026-11-01', 'lines' => [['category_id' => 1, 'description' => 'x', 'amount' => 5]]])->assertSessionHasErrors('supplier_id');
    }

    public function test_a_supplier_needs_a_name_and_a_bill_receipt_downloads(): void
    {
        Storage::fake('local');
        $this->signIn(UserRole::Owner);

        $this->post('/suppliers', ['name' => ''])->assertSessionHasErrors('name');
        $this->post('/suppliers', ['name' => 'CleanCo'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('suppliers', ['company_id' => $this->company->id, 'name' => 'CleanCo']);

        $this->bill(['receipt' => \Illuminate\Http\UploadedFile::fake()->create('bill.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
        $b = SupplierBill::query()->firstOrFail();
        $this->get("/bills/{$b->id}/receipt")->assertOk();
    }

    public function test_the_audit_trail_records_bills_and_payments(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);
        $b = $this->recorded();
        $this->payIt($b)->assertSessionHasNoErrors();

        foreach (['bill.recorded', 'bill.paid'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['event' => $event, 'company_id' => $this->company->id]);
        }
    }

    // ── before the opening day ──────────────────────────────────────────

    private function opened(string $asOf = '2026-10-01'): \App\Models\OpeningBalance
    {
        \Illuminate\Support\Facades\Cache::flush();
        $this->post('/opening-balances', ['as_of' => $asOf, 'bank' => 10000, 'suppliers' => [['supplier_id' => $this->supplier('Nile')->id, 'amount' => 700]]])->assertSessionHasNoErrors();

        return \App\Models\OpeningBalance::query()->firstOrFail();
    }

    public function test_a_bill_from_before_the_opening_day_is_refused_and_one_of_that_day_is_recorded(): void
    {
        $this->signIn(UserRole::Owner);
        $opening = $this->opened();
        $why = ['bill_date' => __('ui.ob_before_start', ['date' => '2026-10-01'])];
        $on  = fn (string $day) => $this->bill(['bill_date' => $day, 'vat' => false, 'wht' => false]);

        $on('2026-09-30')->assertSessionHasErrors($why);
        $this->assertEqualsWithDelta(-700, $this->ledger('2000'), 0.001, 'only what the opening says');
        $on('2026-10-01')->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(-1700, $this->ledger('2000'), 0.001);

        // the opening taken back: nothing says when the clinic started
        SupplierBill::query()->where('is_opening', false)->get()->each(fn ($b) => PayablesService::cancelBill($b, auth()->user(), 'Test'));
        $opening->update(['status' => 'cleared']);
        \Illuminate\Support\Facades\Cache::flush();
        $on('2026-09-30')->assertSessionHasNoErrors();
    }

    public function test_without_opening_balances_an_old_bill_is_recorded(): void
    {
        $this->signIn(UserRole::Owner);
        $this->bill(['bill_date' => '2026-01-05'])->assertSessionHasNoErrors();
        $this->assertSame(1, SupplierBill::query()->count());
    }

    // ── the branch and the note ─────────────────────────────────────────

    public function test_a_bill_goes_to_the_branch_that_was_chosen(): void
    {
        $dokki = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Dokki', 'code' => 'DOK']);
        $this->signIn(UserRole::Owner);

        $this->get('/bills/new')->assertInertia(fn ($p) => $p->has('branch_list', 2));
        $b = $this->recorded(['branch_id' => $dokki->id]);
        $this->assertSame($dokki->id, $b->branch_id);
        $this->assertSame($dokki->id, \App\Models\JournalEntry::query()->findOrFail($b->journal_entry_id)->branch_id);
        \Illuminate\Support\Facades\Cache::flush();
        $this->bill(['branch_id' => 999999])->assertSessionHasErrors('branch_id');
    }

    public function test_the_note_of_a_bill_is_shown_but_not_the_one_the_program_wrote(): void
    {
        $this->company->update(['features' => ['vat' => true, 'wht' => true, 'assets' => true]]);
        $this->signIn(UserRole::Owner);
        $this->opened('2026-11-01');
        $b = $this->recorded(['notes' => 'Ask for the delivery note']);
        $this->get("/bills/{$b->id}")->assertInertia(fn ($p) => $p->where('bill.notes', 'Ask for the delivery note'));

        $opening = SupplierBill::query()->where('is_opening', true)->firstOrFail();
        $this->assertNotNull($opening->notes);
        $this->get("/bills/{$opening->id}")->assertInertia(fn ($p) => $p->where('bill.notes', null));

        \Illuminate\Support\Facades\Cache::flush();
        $this->post('/assets', ['name' => 'Chair', 'category' => 'furniture', 'purchase_date' => '2026-11-02', 'cost' => 1000, 'source' => 'purchase', 'life_years' => 5, 'start_month' => '2026-12', 'funding' => 'credit', 'down_payment' => 0,
            'supplier_id' => $b->supplier_id, 'plan' => [['mode' => 'amount', 'value' => 1000, 'due_date' => '2026-12-01']]])->assertSessionHasNoErrors();
        $asset = SupplierBill::query()->whereNotNull('fixed_asset_id')->firstOrFail();
        $this->get("/bills/{$asset->id}")->assertInertia(fn ($p) => $p->where('bill.notes', null));
    }

    // ── changing a supplier ─────────────────────────────────────────────

    public function test_a_supplier_is_changed_and_his_bills_and_what_we_owe_stay(): void
    {
        $this->signIn(UserRole::Owner);
        $s = $this->supplier();
        $this->supplier('Nile');
        $this->recorded(['vat' => false, 'wht' => false]);
        $change = function (array $d) use ($s) {
            \Illuminate\Support\Facades\Cache::flush();

            return $this->patch("/suppliers/{$s->id}", $d);
        };

        $change(['name' => 'Nile'])->assertSessionHasErrors('name');
        $change(['name' => ''])->assertSessionHasErrors('name');
        $change(['name' => 'MedSupply', 'phone' => '0100', 'tax_number' => '555-111'])->assertSessionHasNoErrors();         // his own name is not taken
        $change(['name' => 'MedSupply Egypt', 'name_ar' => 'ميد سبلاي', 'phone' => '0100', 'tax_number' => '555-111'])->assertSessionHasNoErrors();

        $this->assertSame(['MedSupply Egypt', 'ميد سبلاي', '0100', '555-111'], array_values($s->refresh()->only(['name', 'name_ar', 'phone', 'tax_number'])));
        $this->get("/suppliers/{$s->id}")->assertInertia(fn ($p) => $p->where('supplier.tax_number', '555-111')->where('owed', fn ($v) => (float) $v === 1000.0)->has('rows', 1));
        $this->assertSame(2, \App\Models\AuditLog::query()->where('event', 'supplier.updated')->count());
    }

    public function test_who_may_change_a_supplier(): void
    {
        $s = $this->supplier();
        $this->signIn(UserRole::Auditor);
        $this->patch("/suppliers/{$s->id}", ['name' => 'Mine'])->assertForbidden();
        $this->actingAs($this->makeUser(UserRole::Owner, $this->makeCompany()));
        $this->patch("/suppliers/{$s->id}", ['name' => 'Mine'])->assertNotFound();
        $this->assertSame('MedSupply', Supplier::withoutGlobalScopes()->findOrFail($s->id)->name);
    }
}

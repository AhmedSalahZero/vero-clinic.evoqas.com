<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Models\TaxFiling;
use App\Models\TaxPayment;
use App\Services\BooksCheck;
use App\Services\CashBalance;
use App\Services\JournalService;
use App\Services\PayablesService;
use App\Services\TaxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 6, step 5 — the VAT return of a month (sales minus purchases), filing, paying the tax office, and the tax we withheld. */
class TaxTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['vat' => true, 'wht' => true])]);
        PayablesService::ensureCategories($this->company->id);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function main(): int
    {
        return Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
    }

    private function entry(string $date, array $lines): \App\Models\JournalEntry
    {
        return JournalService::post($this->company->id, $date, 'Test', array_map(fn ($l) => ['account' => $l[0], 'debit' => $l[1], 'credit' => $l[2]], $lines), null, $this->main());
    }

    /** October: sales VAT 140 on 1,000; purchase VAT 70 on 500; the bank holds 5,000. */
    private function october(): void
    {
        $this->entry('2026-01-02', [['1010', 5000, 0], ['3000', 0, 5000]]);
        $this->entry('2026-10-10', [['1100', 1140, 0], ['4010', 0, 1000], ['2100', 0, 140]]);
        $this->entry('2026-10-12', [['5300', 500, 0], ['1150', 70, 0], ['2000', 0, 570]]);
    }

    private function vat(int $y = 2026, int $m = 10): array
    {
        return TaxService::vatMonth($this->company->id, $y, $m);
    }

    private function payVat(float $amount, array $over = [])
    {
        return $this->post('/tax/payments', array_merge(['kind' => 'vat', 'amount' => $amount, 'paid_from' => 'bank', 'paid_on' => '2026-11-02'], $over));
    }

    public function test_the_return_is_sales_vat_minus_purchase_vat(): void
    {
        $this->october();
        $v = $this->vat();

        $this->assertEqualsWithDelta(140, $v['output'], 0.001);
        $this->assertEqualsWithDelta(70, $v['input'], 0.001);
        $this->assertEqualsWithDelta(70, $v['net'], 0.001);
        $this->assertEqualsWithDelta(70, $v['position'], 0.001);
        $this->assertEqualsWithDelta(70, $v['to_pay'], 0.001);
        $this->assertEqualsWithDelta(0, $v['carry_forward'], 0.001);
    }

    public function test_vat_given_back_on_a_refund_lowers_the_vat_on_sales(): void
    {
        $this->october();
        $this->entry('2026-10-20', [['2100', 14, 0], ['1100', 0, 14]]);
        $v = $this->vat();

        $this->assertEqualsWithDelta(140, $v['charged'], 0.001);
        $this->assertEqualsWithDelta(14, $v['given_back'], 0.001);
        $this->assertEqualsWithDelta(126, $v['output'], 0.001);
    }

    public function test_more_vat_on_purchases_than_on_sales_is_carried_forward_and_used_next_month(): void
    {
        $this->entry('2026-09-10', [['1100', 114, 0], ['4010', 0, 100], ['2100', 0, 14]]);
        $this->entry('2026-09-12', [['5300', 500, 0], ['1150', 70, 0], ['2000', 0, 570]]);
        $sep = $this->vat(2026, 9);
        $this->assertEqualsWithDelta(-56, $sep['position'], 0.001);
        $this->assertEqualsWithDelta(56, $sep['carry_forward'], 0.001);

        $this->entry('2026-10-10', [['1100', 228, 0], ['4010', 0, 200], ['2100', 0, 28]]);
        $oct = $this->vat(2026, 10);
        $this->assertEqualsWithDelta(-56, $oct['brought_forward'], 0.001);
        $this->assertEqualsWithDelta(-28, $oct['position'], 0.001);      // 28 charged, 56 in our favour: 28 still in our favour
    }

    public function test_taxed_and_exempt_sales_come_from_the_invoices_of_the_month(): void
    {
        $this->signIn(UserRole::BranchManager);
        $this->openShift(0);
        $invoice = $this->issuedInvoice([[$this->service(1000, 'derm', true), 1], [$this->service(400), 1]]);

        $v = $this->vat(2026, 11);
        $this->assertEqualsWithDelta(1000, $v['taxable_sales'], 0.001);
        $this->assertEqualsWithDelta(400, $v['exempt_sales'], 0.001);
        $this->assertEqualsWithDelta((float) $invoice->vat_amount, $v['charged'], 0.001);
        $this->assertEqualsWithDelta(0, $this->vat(2026, 10)['taxable_sales'], 0.001);
    }

    public function test_paying_the_tax_office_reduces_what_is_owed_and_is_not_counted_as_sales_vat(): void
    {
        $this->october();
        $this->signIn(UserRole::Accountant);

        $this->payVat(71)->assertSessionHasErrors('amount');             // more than is owed
        $this->payVat(70, ['paid_on' => '2026-10-30'])->assertSessionHasNoErrors();      // dated inside October

        $p = TaxPayment::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^TX-2026-10-\d{5}$/', $p->number);
        $this->assertSame([['1010', 0.0, 70.0], ['2100', 70.0, 0.0]], $this->linesOf($p->journal_entry_id));
        $this->assertEqualsWithDelta(0, TaxService::vatPosition($this->company->id, '2026-11-02'), 0.001);
        $this->assertEqualsWithDelta(140, $this->vat(2026, 10)['output'], 0.001);     // the payment is not "VAT given back"
        $this->assertEqualsWithDelta(0, TaxService::outstanding($this->company->id, 'vat'), 0.001);
        $this->payVat(1)->assertSessionHasErrors('amount');
    }

    public function test_a_payment_in_november_shows_in_novembers_return_and_lowers_the_balance_carried_in(): void
    {
        $this->october();
        $this->signIn(UserRole::Owner);
        $this->payVat(30)->assertSessionHasNoErrors();

        $nov = $this->vat(2026, 11);
        $this->assertEqualsWithDelta(70, $nov['brought_forward'], 0.001);
        $this->assertEqualsWithDelta(30, $nov['paid'], 0.001);
        $this->assertEqualsWithDelta(40, $nov['position'], 0.001);
    }

    public function test_the_bank_and_cash_never_go_negative_when_paying_the_tax_office(): void
    {
        $this->entry('2026-10-10', [['1100', 1140, 0], ['4010', 0, 1000], ['2100', 0, 140]]);   // 140 owed, nothing in the bank
        $this->signIn(UserRole::Owner);

        $this->payVat(100)->assertSessionHasErrors('amount');
        $this->assertSame(0, TaxPayment::query()->count());
    }

    public function test_a_payment_cannot_be_in_the_future_or_in_a_closed_month(): void
    {
        $this->october();
        $this->signIn(UserRole::Owner);
        $this->payVat(10, ['paid_on' => '2026-11-03'])->assertSessionHasErrors('paid_on');
        \App\Models\AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);
        $this->payVat(10, ['paid_on' => '2026-10-25'])->assertSessionHasErrors('paid_on');
    }

    public function test_voiding_a_payment_puts_the_amount_back_and_is_dated_today(): void
    {
        $this->october();
        $this->signIn(UserRole::Owner);
        $this->payVat(70, ['paid_on' => '2026-11-01'])->assertSessionHasNoErrors();
        $p = TaxPayment::query()->firstOrFail();

        $this->post("/tax/payments/{$p->id}/void", ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->post("/tax/payments/{$p->id}/void", ['reason' => 'Paid by mistake'])->assertSessionHasNoErrors();

        $this->assertSame('voided', $p->refresh()->status);
        $this->assertEqualsWithDelta(70, TaxService::outstanding($this->company->id, 'vat'), 0.001);
        $rev = \App\Models\JournalEntry::withoutGlobalScopes()->where('reverses_id', $p->journal_entry_id)->firstOrFail();
        $this->assertSame('2026-11-02', $rev->date->toDateString());
        $this->post("/tax/payments/{$p->id}/void", ['reason' => 'Again please'])->assertSessionHasErrors('reason');
    }

    public function test_marking_a_month_as_filed_locks_vat_for_that_month_only(): void
    {
        $this->october();
        $this->signIn(UserRole::Accountant);

        $this->post('/tax/file', ['month' => '2026-10'])->assertSessionHasNoErrors();
        $f = TaxFiling::query()->firstOrFail();
        $this->assertEqualsWithDelta(70, $f->figures['position'], 0.001);
        $this->assertDatabaseHas('audit_logs', ['event' => 'tax.vat_filed', 'company_id' => $this->company->id]);

        // nothing can touch the VAT accounts on a day of October ...
        try {
            $this->entry('2026-10-25', [['1100', 114, 0], ['4010', 0, 100], ['2100', 0, 14]]);
            $this->fail('A VAT entry in a filed month should be refused.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        // ... but anything that is not VAT can, and so can a VAT entry in another month
        $this->entry('2026-10-25', [['5900', 10, 0], ['1010', 0, 10]]);
        $this->entry('2026-11-02', [['1100', 114, 0], ['4010', 0, 100], ['2100', 0, 14]]);
        $this->assertEqualsWithDelta(70, $this->vat()['position'], 0.001);
    }

    public function test_a_correction_to_a_filed_month_lands_in_the_month_it_is_made(): void
    {
        $this->october();
        $e = \App\Models\JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->whereDate('date', '2026-10-10')->firstOrFail();
        $this->signIn(UserRole::Accountant);
        $this->post('/tax/file', ['month' => '2026-10'])->assertSessionHasNoErrors();

        JournalService::reverse($e, 'Wrong invoice');       // dated today, 2 Nov

        $this->assertEqualsWithDelta(140, $this->vat(2026, 10)['output'], 0.001);      // October stays as filed
        $this->assertEqualsWithDelta(-140, $this->vat(2026, 11)['output'], 0.001);     // and November takes the correction
    }

    public function test_only_a_finished_month_can_be_filed_and_only_once(): void
    {
        $this->october();
        $this->signIn(UserRole::Owner);

        $this->post('/tax/file', ['month' => '2026-11'])->assertSessionHasErrors('month');     // the current month is not over
        $this->post('/tax/file', ['month' => '2026-10'])->assertSessionHasNoErrors();
        \Illuminate\Support\Facades\Cache::flush();   // the double-click guard would swallow an identical repeat
        $this->post('/tax/file', ['month' => '2026-10'])->assertSessionHasErrors('month');
        $this->assertSame(1, TaxFiling::query()->count());
    }

    public function test_only_the_owner_can_reopen_a_filed_month_and_it_needs_a_reason(): void
    {
        $this->october();
        $this->signIn(UserRole::Accountant);
        $this->post('/tax/file', ['month' => '2026-10'])->assertSessionHasNoErrors();
        $this->post('/tax/reopen', ['month' => '2026-10', 'reason' => 'Wrong figure'])->assertForbidden();

        $this->signIn(UserRole::Owner);
        $this->post('/tax/reopen', ['month' => '2026-10', 'reason' => 'x'])->assertSessionHasErrors('reason');
        $this->post('/tax/reopen', ['month' => '2026-10', 'reason' => 'Wrong figure'])->assertSessionHasNoErrors();
        $this->assertSame(0, TaxFiling::query()->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'tax.vat_reopened', 'company_id' => $this->company->id]);
        $this->entry('2026-10-25', [['1100', 114, 0], ['4010', 0, 100], ['2100', 0, 14]]);    // open again
    }

    public function test_the_auditor_reads_but_cannot_file_or_pay(): void
    {
        $this->october();
        $this->signIn(UserRole::Auditor);

        $this->get('/tax?month=2026-10')->assertOk()->assertInertia(fn ($p) => $p->component('Tax/Index')->where('can_file', false)->where('can_pay', false));
        $this->post('/tax/file', ['month' => '2026-10'])->assertForbidden();
        $this->payVat(10)->assertForbidden();
    }

    public function test_the_page_carries_the_month_the_filed_mark_and_what_can_be_paid(): void
    {
        $this->october();
        $this->signIn(UserRole::Owner);

        $this->get('/tax?month=2026-10')->assertOk()->assertInertia(fn ($p) => $p
            ->where('month', '2026-10')->where('tab', 'vat')->where('filed', false)->where('can_file', true)->where('can_reopen', true)
            ->where('outstanding', fn ($v) => abs($v - 70) < 0.001)->where('vat.position', fn ($v) => abs($v - 70) < 0.001));
        $this->get('/tax')->assertOk()->assertInertia(fn ($p) => $p->where('month', '2026-10'));            // defaults to last month
        $this->get('/tax?month=banana')->assertOk()->assertInertia(fn ($p) => $p->where('month', '2026-10'));
        $this->get('/tax?month=2026-11')->assertInertia(fn ($p) => $p->where('can_file', false));
    }

    public function test_the_page_is_only_for_owner_accountant_and_auditor(): void
    {
        foreach ([UserRole::Doctor, UserRole::Receptionist, UserRole::Cashier, UserRole::BranchManager] as $role) {
            $this->signIn($role);
            $this->get('/tax')->assertForbidden();
        }
    }

    public function test_the_excel_return_is_a_real_workbook(): void
    {
        $this->october();
        $this->signIn(UserRole::Owner);

        $res = $this->get('/tax/vat.xlsx?month=2026-10')->assertOk();
        $this->assertStringContainsString('vat-2026-10.xlsx', $res->headers->get('Content-Disposition'));
        $file = tempnam(sys_get_temp_dir(), 'vat');
        file_put_contents($file, $res->getContent());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<v>140</v>', $sheet);
        $this->assertStringContainsString('<v>70</v>', $sheet);
        $zip->close();
        @unlink($file);
        $this->get('/tax/vat.xlsx?month=2026-10&lang=ar')->assertOk();
    }

    // ── withholding ────────────────────────────────────────────────────

    private function supplierBillWithWht(): void
    {
        $s = Supplier::create(['company_id' => $this->company->id, 'name' => 'MedSupply']);
        $this->post('/bills', ['supplier_id' => $s->id, 'bill_date' => '2026-10-05', 'vat' => true, 'wht' => true,
            'lines' => [['category_id' => ExpenseCategory::query()->where('account_code', '5300')->value('id'), 'description' => 'Rent', 'amount' => 1000]]])->assertSessionHasNoErrors();
    }

    public function test_the_tax_we_withheld_from_a_supplier_is_owed_until_we_pay_it_over(): void
    {
        $this->signIn(UserRole::Owner);
        $this->entry('2026-01-02', [['1010', 5000, 0], ['3000', 0, 5000]]);
        $this->supplierBillWithWht();       // 1,000 + 14% VAT - 1% withheld: the supplier is owed 1,130 and 10 is owed to the tax office

        $w = TaxService::withholding($this->company->id, 2026, 10);
        $this->assertEqualsWithDelta(10, $w['withheld_by_us'], 0.001);
        $this->assertEqualsWithDelta(10, $w['we_owe'], 0.001);

        $this->post('/tax/payments', ['kind' => 'wht', 'amount' => 11, 'paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('amount');
        $this->post('/tax/payments', ['kind' => 'wht', 'amount' => 10, 'paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $p = TaxPayment::query()->firstOrFail();
        $this->assertSame([['1010', 0.0, 10.0], ['2150', 10.0, 0.0]], $this->linesOf($p->journal_entry_id));
        $w = TaxService::withholding($this->company->id, 2026, 11);
        $this->assertEqualsWithDelta(0, $w['we_owe'], 0.001);
        $this->assertEqualsWithDelta(10, $w['paid_over'], 0.001);
    }

    public function test_the_withholding_tab_and_payments_need_the_withholding_feature(): void
    {
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['wht' => false])]);
        $this->signIn(UserRole::Owner);

        $this->get('/tax?tab=wht')->assertOk()->assertInertia(fn ($p) => $p->where('tab', 'vat')->where('wht_on', false));
        $this->post('/tax/payments', ['kind' => 'wht', 'amount' => 1, 'paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertForbidden();
    }

    public function test_the_page_shows_what_insurers_withheld_from_us(): void
    {
        $this->signIn(UserRole::Owner);
        $this->entry('2026-10-15', [['1160', 60, 0], ['1010', 340, 0], ['1110', 0, 400]]);       // an insurer paid 340 and withheld 60

        $w = TaxService::withholding($this->company->id, 2026, 10);
        $this->assertEqualsWithDelta(60, $w['withheld_from_us'], 0.001);
        $this->assertEqualsWithDelta(60, $w['to_collect'], 0.001);
        $this->get('/tax?tab=wht&month=2026-10')->assertOk()->assertInertia(fn ($p) => $p->where('tab', 'wht')->where('wht.to_collect', fn ($v) => abs($v - 60) < 0.001));
    }

    public function test_everything_agrees_with_the_books_after_real_documents(): void
    {
        $this->signIn(UserRole::Owner);
        $this->entry('2026-01-02', [['1010', 9000, 0], ['1000', 1000, 0], ['3000', 0, 10000]]);
        $this->supplierBillWithWht();                                                                     // VAT 140 to claim, 10 withheld
        $this->post('/expenses', ['expense_date' => '2026-10-07', 'category_id' => ExpenseCategory::query()->where('account_code', '5310')->value('id'), 'description' => 'Power', 'net' => 200, 'vat' => true, 'paid_from' => 'cash'])->assertSessionHasNoErrors();
        $this->signIn(UserRole::BranchManager);
        $this->openShift(0);
        $this->issuedInvoice([[$this->service(2000, 'derm', true), 1]]);                                  // VAT charged: 280
        $this->signIn(UserRole::Owner);
        $this->post('/tax/payments', ['kind' => 'wht', 'amount' => 10, 'paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->payVat(10)->assertSessionHasNoErrors();

        $r = BooksCheck::run($this->company->id);
        $bad = collect($r['checks'])->reject(fn ($c) => $c['ok'])->pluck('key')->all();
        $this->assertSame([], $bad);
        $this->assertContains('vat_output', collect($r['checks'])->pluck('key')->all());
    }

    public function test_the_menu_entry_opens_the_page(): void
    {
        $this->signIn(UserRole::Owner);
        $this->get('/m/tax')->assertRedirect('/tax');
    }

    // ── withholding without VAT ─────────────────────────────────────────

    private function features(bool $vat, bool $wht): void
    {
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['vat' => $vat, 'wht' => $wht])]);
    }

    public function test_a_clinic_with_withholding_only_gets_that_tab_and_no_vat_actions(): void
    {
        $this->entry('2026-01-02', [['1010', 5000, 0], ['3000', 0, 5000]]);
        $this->entry('2026-10-12', [['5300', 1000, 0], ['2150', 0, 10], ['2000', 0, 990]]);
        $this->features(false, true);
        $this->signIn(UserRole::Owner);
        $month = ['month' => '2026-10'];

        foreach (['/tax', '/tax?tab=vat', '/tax?tab=wht'] as $url) {
            $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where('tab', 'wht')->where('vat_on', false)->where('wht_on', true)->where('vat', null));
        }
        $pay = fn (string $kind) => $this->post('/tax/payments', ['kind' => $kind, 'amount' => 10, 'paid_from' => 'bank', 'paid_on' => '2026-11-02']);
        $pay('wht')->assertSessionHasNoErrors();
        $this->assertSame(1, TaxPayment::query()->count());
        $pay('vat')->assertForbidden();
        $this->post('/tax/file', $month)->assertForbidden();
        $this->post('/tax/reopen', $month + ['reason' => 'Mistake'])->assertForbidden();
        $this->get('/tax/vat.xlsx?month=2026-10')->assertForbidden();
        $this->assertSame(0, TaxFiling::query()->count());
    }

    public function test_with_neither_tax_the_page_is_closed(): void
    {
        $this->features(false, false);
        $this->signIn(UserRole::Owner);
        $this->get('/tax')->assertForbidden();
    }

    // ── whose cash pays ─────────────────────────────────────────────────

    /** Heliopolis next to the first branch: 5,000 in cash here and 300 there, 5,000 in the bank, 70 of VAT owed. */
    private function twoTills(): Branch
    {
        $this->october();
        $helio = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        foreach ([[$this->main(), 5000], [$helio->id, 300]] as [$branch, $n]) {
            JournalService::post($this->company->id, '2026-10-01', 'Cash', [['account' => '1000', 'debit' => $n, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => $n]], null, $branch);
        }

        return $helio;
    }

    /** Cash here, cash there, the bank. */
    private function tills(Branch $helio): array
    {
        return [CashBalance::ledger($this->company->id, $this->main()), CashBalance::ledger($this->company->id, $helio->id), CashBalance::ledger($this->company->id, null, '1010')];
    }

    private function taxPage(): array
    {
        return json_decode(json_encode($this->get('/tax?month=2026-11')->assertOk()->viewData('page')['props']), true);
    }

    /** The accountant sees all branches and pays 40 out of the safe of Heliopolis. */
    public function test_tax_paid_in_cash_leaves_the_branch_that_was_chosen(): void
    {
        $helio = $this->twoTills();
        $wrong = fn () => collect(BooksCheck::run($this->company->id)['checks'])->where('ok', false)->pluck('key')->all();
        $before = $wrong();                                        // October is typed by hand here, without invoices
        $this->signIn(UserRole::Accountant);
        $page = $this->taxPage();
        $this->assertSame([[$this->main(), $helio->id], $this->main()], [array_column($page['cash_branches'], 'id'), $page['cash_branch']]);

        $this->payVat(40, ['paid_from' => 'cash', 'cash_branch_id' => $helio->id])->assertSessionHasNoErrors();
        $this->assertSame([5000.0, 260.0, 5000.0], $this->tills($helio));
        $p = TaxPayment::query()->sole();
        $this->assertSame([$helio->id, $helio->id], [$p->branch_id, \App\Models\JournalEntry::query()->find($p->journal_entry_id)->branch_id]);
        $this->assertSame($before, $wrong());

        $this->post("/tax/payments/{$p->id}/void", ['reason' => 'Paid by mistake'])->assertSessionHasNoErrors();
        $this->assertSame([5000.0, 300.0, 5000.0], $this->tills($helio));
    }

    public function test_the_chosen_branch_must_be_of_the_clinic_and_have_the_cash(): void
    {
        $helio = $this->twoTills();
        $this->entry('2026-10-20', [['1100', 400, 0], ['2100', 0, 400]]);        // 470 owed
        $this->signIn(UserRole::Accountant);
        $other = Branch::factory()->create(['company_id' => \App\Models\Company::factory()->create()->id]);

        $this->payVat(40, ['paid_from' => 'cash', 'cash_branch_id' => $other->id])->assertSessionHasErrors('cash_branch_id');
        $this->payVat(301, ['paid_from' => 'cash', 'cash_branch_id' => $helio->id])->assertSessionHasErrors('amount');
        $this->assertSame(0, TaxPayment::query()->count());
        $this->payVat(300, ['paid_from' => 'cash', 'cash_branch_id' => $helio->id])->assertSessionHasNoErrors();
        $this->assertSame([5000.0, 0.0, 5000.0], $this->tills($helio));
    }

    public function test_tax_from_the_bank_or_without_a_choice_is_paid_as_before(): void
    {
        $helio = $this->twoTills();
        $this->signIn(UserRole::Accountant);
        $this->payVat(10, ['cash_branch_id' => $helio->id])->assertSessionHasNoErrors();
        $this->assertSame($this->main(), TaxPayment::query()->sole()->branch_id, 'the bank is not of a branch');
        $this->payVat(20, ['paid_from' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame([4980.0, 300.0, 4990.0], $this->tills($helio));
    }

    public function test_nothing_is_asked_in_a_clinic_with_one_branch_or_of_somebody_tied_to_one(): void
    {
        $this->october();
        $this->signIn(UserRole::Accountant);
        $this->assertSame([], $this->taxPage()['cash_branches']);

        $helio = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        $this->signIn(UserRole::Accountant, ['branch_id' => $helio->id]);
        $page = $this->taxPage();
        $this->assertSame([[], $helio->id], [$page['cash_branches'], $page['cash_branch']]);
        $this->payVat(10, ['paid_from' => 'cash', 'cash_branch_id' => $this->main()])->assertSessionHasErrors('cash_branch_id');
    }

    /** The money goes back to the safe it came from, so somebody tied to the first branch does not take back what Heliopolis paid. */
    public function test_cash_of_another_branch_is_not_taken_back_by_somebody_tied_to_one(): void
    {
        $helio = $this->twoTills();
        $this->signIn(UserRole::Accountant);
        $this->payVat(10, ['paid_from' => 'cash', 'cash_branch_id' => $helio->id])->assertSessionHasNoErrors();
        $this->payVat(11, ['paid_from' => 'cash', 'cash_branch_id' => $this->main()])->assertSessionHasNoErrors();
        $this->payVat(12)->assertSessionHasNoErrors();
        [$there, $here, $bank] = TaxPayment::query()->orderBy('id')->pluck('id')->all();

        $this->signIn(UserRole::Accountant, ['branch_id' => $this->main()]);
        $this->assertSame([$there => false, $here => true, $bank => true], collect($this->taxPage()['payments'])->sortBy('id')->pluck('can_void', 'id')->all());
        $this->post("/tax/payments/{$there}/void", ['reason' => 'Mistake'])->assertForbidden();
        $this->post("/tax/payments/{$here}/void", ['reason' => 'Mistake'])->assertSessionHasNoErrors();

        $this->signIn(UserRole::Accountant, ['branch_id' => $helio->id]);
        $this->post("/tax/payments/{$bank}/void", ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->assertSame(['posted', 'voided', 'voided'], TaxPayment::query()->orderBy('id')->pluck('status')->all());
    }
}

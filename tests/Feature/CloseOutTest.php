<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OpeningBalance;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Services\AgingService;
use App\Services\BooksCheck;
use App\Services\ClaimService;
use App\Services\JournalService;
use App\Services\PayablesService;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 6 close-out — opening insurer and supplier balances, the last books checks, the menu groups, and Excel on lists. */
class CloseOutTest extends TestCase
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

    private function main(): int
    {
        return Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
    }

    private function entry(string $date, array $lines): JournalEntry
    {
        return JournalService::post($this->company->id, $date, 'Test', array_map(fn ($l) => ['account' => $l[0], 'debit' => $l[1], 'credit' => $l[2]], $lines), null, $this->main());
    }

    private function check(string $key): array
    {
        return collect(BooksCheck::run($this->company->id)['checks'])->firstWhere('key', $key);
    }

    // ── opening insurer and supplier balances ───────────────────────────

    /** Bank 1,000; MedNet owes 800; we owe a supplier 300 → the owners are worth 1,500. */
    private function openWithParties(): array
    {
        $insurer  = Insurer::factory()->create(['company_id' => $this->company->id, 'name' => 'MedNet', 'credit_terms_days' => 30]);
        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'MediSupply', 'is_active' => true]);
        $this->signIn(UserRole::Owner);
        Cache::flush();
        $this->post('/opening-balances', [
            'as_of' => '2026-11-01', 'bank' => 1000,
            'insurers' => [['insurer_id' => $insurer->id, 'amount' => 800]], 'suppliers' => [['supplier_id' => $supplier->id, 'amount' => 300]],
        ])->assertSessionHasNoErrors();

        return [$insurer, $supplier];
    }

    public function test_opening_insurers_and_suppliers_post_in_one_balanced_entry_with_the_owners_share_worked_out(): void
    {
        $this->openWithParties();

        $this->assertEqualsWithDelta(800, $this->ledger('1110'), 0.001);
        $this->assertEqualsWithDelta(-300, $this->ledger('2000'), 0.001);
        $this->assertEqualsWithDelta(-1500, $this->ledger('3000'), 0.001);
        $o = OpeningBalance::query()->firstOrFail();
        $this->assertEqualsWithDelta(1800, (float) $o->assets, 0.001);
        $this->assertEqualsWithDelta(300, (float) $o->liabilities, 0.001);
        $this->assertTrue(BooksCheck::run($this->company->id)['all_ok']);
    }

    public function test_what_an_insurer_owed_can_be_claimed_and_shows_in_the_aging(): void
    {
        [$insurer] = $this->openWithParties();

        $inv = Invoice::query()->where('insurer_id', $insurer->id)->firstOrFail();
        $this->assertNull($inv->patient_id);
        $this->assertEqualsWithDelta(800, (float) $inv->insurer_share, 0.001);
        $this->assertEqualsWithDelta(0, (float) $inv->patient_share, 0.001);
        $this->assertSame(1, ClaimService::claimable($insurer->id)->count());
        $this->assertEqualsWithDelta(800, AgingService::report($this->company->id, 'insurers')['total'], 0.001);
        $this->assertEqualsWithDelta(0, AgingService::report($this->company->id, 'patients')['total'], 0.001);
    }

    public function test_the_opening_balance_of_an_insurer_opens_like_any_invoice(): void
    {
        [$insurer] = $this->openWithParties();
        $inv = Invoice::query()->where('insurer_id', $insurer->id)->firstOrFail();

        $this->get("/invoices/{$inv->id}")->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $p) => $p->component('Invoices/Show')
            ->where('invoice.patient', null)->where('invoice.insurer.name', 'MedNet')->where('billing.insurer.due', 800)->where('billing.patient_credit', 0)->where('billing.can_collect', false));
    }

    public function test_what_a_supplier_was_owed_is_a_bill_that_can_be_paid_but_not_cancelled(): void
    {
        [, $supplier] = $this->openWithParties();

        $bill = SupplierBill::query()->where('supplier_id', $supplier->id)->firstOrFail();
        $this->assertTrue($bill->is_opening);
        $this->assertEqualsWithDelta(300, (float) $bill->payable, 0.001);
        $this->assertEqualsWithDelta(300, AgingService::report($this->company->id, 'suppliers')['total'], 0.001);

        $this->post("/bills/{$bill->id}/pay", ['amount' => 100, 'paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(200, $bill->fresh()->balance(), 0.001);
        $this->assertEqualsWithDelta(-200, $this->ledger('2000'), 0.001);
        $this->assertTrue($this->check('supplier_payables')['ok']);

        $this->expectException(ValidationException::class);
        PayablesService::cancelBill($bill->fresh(), auth()->user(), 'Mistake');
    }

    public function test_clearing_the_opening_takes_the_insurer_and_supplier_balances_with_it(): void
    {
        $this->openWithParties();
        $o = OpeningBalance::query()->firstOrFail();
        Cache::flush();
        $this->post("/opening-balances/{$o->id}/clear", ['reason' => 'Wrong figures'])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0, $this->ledger('1110'), 0.001);
        $this->assertEqualsWithDelta(0, $this->ledger('2000'), 0.001);
        $this->assertSame('cancelled', Invoice::query()->whereNull('patient_id')->firstOrFail()->status);
        $this->assertSame('cancelled', SupplierBill::query()->firstOrFail()->status);
    }

    public function test_an_insurer_or_supplier_of_another_clinic_is_refused(): void
    {
        $other = $this->makeCompany();
        $foreign = Insurer::factory()->create(['company_id' => $other->id, 'name' => 'Foreign']);
        $this->signIn(UserRole::Owner);
        Cache::flush();

        $this->post('/opening-balances', ['as_of' => '2026-11-01', 'bank' => 10, 'insurers' => [['insurer_id' => $foreign->id, 'amount' => 5]]])->assertSessionHasErrors('insurers.0.insurer_id');
    }

    // ── the last books checks ───────────────────────────────────────────

    public function test_there_is_nothing_left_pending_and_all_three_new_checks_agree_on_a_clean_book(): void
    {
        $this->entry('2026-01-02', [['1010', 5000, 0], ['3000', 0, 5000]]);

        $r = BooksCheck::run($this->company->id);
        $this->assertSame([], $r['pending']);
        foreach (['patient_credits', 'wht_receivable', 'cash_bank'] as $k) {
            $this->assertTrue($this->check($k)['ok'], $k);
        }
        $this->assertTrue($r['all_ok']);
    }

    public function test_money_in_the_credit_account_without_a_patient_behind_it_turns_the_check_red(): void
    {
        $this->entry('2026-11-01', [['1010', 100, 0], ['2300', 0, 100]]);

        $c = $this->check('patient_credits');
        $this->assertFalse($c['ok']);
        $this->assertEqualsWithDelta(100, $c['difference'], 0.001);
    }

    public function test_an_advance_taken_at_the_cashier_agrees_with_the_books(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift(0);
        $p = $this->patient();
        $this->post("/patients/{$p->id}/advances", ['amount' => 250, 'method' => 'cash'])->assertSessionHasNoErrors();

        $this->assertTrue($this->check('patient_credits')['ok']);
        $this->assertEqualsWithDelta(250, $this->check('patient_credits')['ledger'], 0.001);
    }

    public function test_tax_withheld_from_us_with_no_insurance_payment_behind_it_turns_the_check_red(): void
    {
        $this->entry('2026-11-01', [['1160', 40, 0], ['3000', 0, 40]]);

        $this->assertFalse($this->check('wht_receivable')['ok']);
    }

    public function test_cash_that_went_below_zero_turns_the_cash_check_red(): void
    {
        $this->entry('2026-11-01', [['5300', 50, 0], ['1000', 0, 50]]);

        $c = $this->check('cash_bank');
        $this->assertFalse($c['ok']);
        $this->assertSame(1, $c['count']);
    }

    public function test_the_cash_check_agrees_with_the_cash_flow_over_a_busy_book(): void
    {
        $this->entry('2026-01-02', [['1010', 5000, 0], ['3000', 0, 5000]]);
        $this->entry('2026-03-10', [['1010', 3000, 0], ['4010', 0, 3000]]);
        $this->entry('2026-05-05', [['5300', 1000, 0], ['1010', 0, 1000]]);
        $this->entry('2026-06-01', [['1300', 800, 0], ['1010', 0, 800]]);          // equipment: investing
        $this->entry('2026-07-01', [['1010', 2000, 0], ['2500', 0, 2000]]);        // a loan: financing

        $c = $this->check('cash_bank');
        $this->assertTrue($c['ok']);
        $this->assertEqualsWithDelta(8200, $c['ledger'], 0.001);
    }

    // ── the menu ────────────────────────────────────────────────────────

    public function test_the_money_and_the_auditor_groups_exist_and_accounting_is_gone(): void
    {
        $owner = $this->makeUser(UserRole::Owner, $this->company);
        $names = collect(Navigation::menu($owner))->pluck('en')->all();

        $this->assertContains('Money', $names);
        $this->assertContains('For the auditor', $names);
        $this->assertNotContains('Accounting', $names);
    }

    public function test_the_auditor_area_is_one_entry_in_the_side_menu_but_its_tabs_stay_permissions(): void
    {
        $acc   = $this->makeUser(UserRole::Accountant, $this->company);
        $menu  = collect(Navigation::menu($acc));
        $group = $menu->firstWhere('en', 'For the auditor');

        $this->assertSame(['auditor'], collect($group['items'])->pluck('id')->all());
        $this->assertSame('/auditor/journal', $group['items'][0]['href']);
        foreach (['journal', 'ledger', 'coa', 'trial', 'bookscheck', 'closing'] as $tab) {
            $this->assertTrue(Navigation::allows($acc, $tab), $tab);
            $this->assertNotContains($tab, $menu->flatMap(fn ($g) => collect($g['items'])->pluck('id'))->all(), "{$tab} is a tab, not a menu entry");
        }
    }

    public function test_money_screens_sit_in_money_and_the_cashier_sees_no_auditor_entry(): void
    {
        $ids = fn ($u, $g) => collect(Navigation::menu($u))->firstWhere('en', $g)['items'] ?? [];
        $acc = $this->makeUser(UserRole::Accountant, $this->company);

        $money = collect($ids($acc, 'Money'))->pluck('id')->all();
        foreach (['expenses', 'payables', 'aging', 'is', 'bs', 'cf', 'periods', 'opening'] as $id) {
            $this->assertContains($id, $money, $id);
        }
        $cashier = $this->makeUser(UserRole::Cashier, $this->company);
        $this->assertSame([], $ids($cashier, 'For the auditor'));
        $this->assertSame([], $ids($cashier, 'Money'));
    }

    public function test_a_person_given_only_the_trial_balance_still_gets_the_auditor_entry_pointing_at_it(): void
    {
        $u = $this->makeUser(UserRole::Accountant, $this->company, ['permissions' => ['trial']]);
        $group = collect(Navigation::menu($u))->firstWhere('en', 'For the auditor');

        $this->assertSame('/auditor/trial', $group['items'][0]['href']);
        $this->actingAs($u)->get('/auditor')->assertRedirect('/auditor/trial');
    }

    public function test_the_auditor_address_sends_each_person_to_their_first_tab_and_refuses_the_rest(): void
    {
        $this->actingAs($this->makeUser(UserRole::Auditor, $this->company))->get('/auditor')->assertRedirect('/auditor/journal');
        $this->actingAs($this->makeUser(UserRole::Cashier, $this->company))->get('/auditor')->assertForbidden();
    }

    // ── Excel on lists ──────────────────────────────────────────────────

    private function assertXlsx($response, string $name): void
    {
        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertStringContainsString($name, $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', $response->getContent(), 'a real xlsx file is a zip');
    }

    public function test_the_auditor_lists_download_as_excel(): void
    {
        $this->entry('2026-11-01', [['1010', 100, 0], ['3000', 0, 100]]);
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company));

        $this->assertXlsx($this->get('/auditor/journal?from=2026-11-01&to=2026-11-30&export=xlsx'), 'journal');
        $this->assertXlsx($this->get('/auditor/ledger?export=xlsx'), 'ledger');
        $this->assertXlsx($this->get('/auditor/ledger/1010?export=xlsx'), 'account-1010');
        $this->assertXlsx($this->get('/auditor/trial?export=xlsx'), 'trial-balance');
        $this->assertXlsx($this->get('/auditor/chart?export=xlsx'), 'chart-of-accounts');
    }

    public function test_aging_expenses_and_bills_download_as_excel_in_arabic_too(): void
    {
        $this->signIn(UserRole::Owner);
        PayablesService::ensureCategories($this->company->id);

        $this->assertXlsx($this->get('/aging?tab=suppliers&export=xlsx'), 'aging-suppliers');
        $this->assertXlsx($this->get('/expenses?export=xlsx&lang=ar'), 'expenses');
        $this->assertXlsx($this->get('/bills?export=xlsx'), 'bills');
    }

    public function test_the_excel_holds_every_row_not_just_one_page(): void
    {
        $this->signIn(UserRole::Owner);
        for ($i = 0; $i < 40; $i++) {
            $this->entry('2026-11-01', [['1010', 1 + $i, 0], ['3000', 0, 1 + $i]]);
        }

        $zip = new \ZipArchive();
        $f = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($f, $this->get('/auditor/journal?from=2026-11-01&to=2026-11-30&export=xlsx')->getContent());
        $zip->open($f);
        $rows = substr_count($zip->getFromName('xl/worksheets/sheet1.xml'), '<row');
        $this->assertGreaterThan(40, $rows);       // 40 entries plus the heading rows (the screen shows 30 per page)
    }

    public function test_the_excel_follows_the_same_access_rules_as_the_screen(): void
    {
        $this->signIn(UserRole::Cashier);

        $this->get('/auditor/journal?export=xlsx')->assertForbidden();
        $this->get('/aging?export=xlsx')->assertForbidden();
    }
}

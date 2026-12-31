<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CashierShift;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\LoanInstallment;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\BooksCheck;
use App\Services\CashBalance;
use App\Services\JournalService;
use App\Services\PayablesService;
use App\Services\PaymentService;
use App\Services\StatementService;
use App\Services\TaxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsBranches;
use Tests\TestCase;

/**
 * A cost of the whole clinic (an ad of 6,000): it shows under All branches and in no single branch, and the cash still leaves one real branch.
 * Maadi took 10,000 for its work and holds 9,000 in cash, Heliopolis holds 1,000, the bank 8,000.
 */
class WholeClinicCostsTest extends TestCase
{
    use BillsPatients, FillsBranches, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBranches();
        $this->company->update(['features' => ['vat' => true, 'wht' => true, 'branches' => true, 'assets' => true]]);
        PayablesService::ensureCategories($this->company->id);
        $this->owner = $this->makeUser(UserRole::Owner, $this->company);
        $put = fn (string $to, string $from, float $n, ?int $branch) => JournalService::post($this->company->id, '2026-10-01', 'Start', [['account' => $to, 'debit' => $n, 'credit' => 0], ['account' => $from, 'debit' => 0, 'credit' => $n]], null, $branch);
        $put('1000', '4010', 9000, $this->maadi->id);
        $put('1010', '4010', 1000, $this->maadi->id);
        $put('1000', '3000', 1000, $this->helio->id);
        $put('1010', '3000', 7000, null);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function send(string $uri, array $data, ?User $by = null)
    {
        Cache::flush();

        return $this->actingAs(($by ?? $this->owner)->fresh())->post($uri, $data);
    }

    private function props(string $uri, ?User $by = null): array
    {
        Cache::flush();

        return json_decode(json_encode($this->actingAs(($by ?? $this->owner)->fresh())->get($uri)->assertOk()->viewData('page')['props']), true);
    }

    private function category(string $code = '5320'): int
    {
        return ExpenseCategory::query()->where('company_id', $this->company->id)->where('account_code', $code)->value('id');
    }

    /** The ad, for the whole clinic, in cash of Maadi unless said otherwise. */
    private function ad(array $over = [], ?User $by = null)
    {
        return $this->send('/expenses', array_merge(['expense_date' => today()->toDateString(), 'category_id' => $this->category(), 'description' => 'Facebook ad', 'net' => 6000, 'paid_from' => 'cash',
            'branch_id' => null, 'cash_branch_id' => $this->maadi->id], $over), $by);
    }

    private function bill(array $over = [], ?User $by = null)
    {
        $supplier = Supplier::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->company->id, 'name' => 'Nile Media']);

        return $this->send('/bills', array_merge(['supplier_id' => $supplier->id, 'bill_date' => today()->toDateString(), 'branch_id' => null,
            'lines' => [['category_id' => $this->category(), 'description' => 'Facebook ad', 'amount' => 6000]]], $over), $by);
    }

    /** Profit of Maadi, of Heliopolis and of all branches, for the year. */
    private function profits(): array
    {
        $of = fn (?int $b) => StatementService::income($this->company->id, '2026-01-01', '2026-12-31', $b)['net_profit'];

        return [(float) $of($this->maadi->id), (float) $of($this->helio->id), (float) $of(null)];
    }

    private function cash(): array
    {
        return [CashBalance::ledger($this->company->id, $this->maadi->id), CashBalance::ledger($this->company->id, $this->helio->id), CashBalance::ledger($this->company->id, null, '1010')];
    }

    private function checked(): void
    {
        $this->assertSame([], collect(BooksCheck::run($this->company->id)['checks'])->where('ok', false)->values()->all());
        $b = StatementService::balance($this->company->id, today()->toDateString());
        $this->assertSame(0.0, round((float) ($b['difference'] ?? 0), 2));
    }

    /** Every entry of a document: branch, then account => debit minus credit. */
    private function entries(string $class, int $id): array
    {
        return JournalEntry::withoutGlobalScopes()->where('source_type', $class)->where('source_id', $id)->orderBy('id')->get()
            ->map(fn ($e) => [$e->branch_id, $e->lines()->withoutGlobalScopes()->with('account')->get()->mapWithKeys(fn ($l) => [$l->account->code => round($l->debit - $l->credit, 2)])->all()])->all();
    }

    public function test_control_an_expense_of_a_branch_is_one_entry_there(): void
    {
        $this->ad(['branch_id' => $this->maadi->id])->assertSessionHasNoErrors();

        $e = Expense::query()->sole();
        $this->assertSame($this->maadi->id, $e->branch_id);
        $this->assertSame([[$this->maadi->id, ['5320' => 6000.0, '1000' => -6000.0]]], $this->entries(Expense::class, $e->id));
        $this->assertSame([4000.0, 0.0, 4000.0], $this->profits());
        $this->checked();
    }

    public function test_cash_leaves_the_branch_that_paid_and_the_cost_is_in_no_branch(): void
    {
        $this->ad()->assertSessionHasNoErrors();

        $e = Expense::query()->sole();
        $this->assertNull($e->branch_id);
        $this->assertSame([[null, ['5320' => 6000.0, '2000' => -6000.0]], [$this->maadi->id, ['2000' => 6000.0, '1000' => -6000.0]]], $this->entries(Expense::class, $e->id));
        $this->assertSame([10000.0, 0.0, 4000.0], $this->profits());
        $this->assertSame([3000.0, 1000.0, 8000.0], $this->cash());
        $this->checked();
    }

    public function test_the_cash_of_the_branch_that_pays_must_be_enough(): void
    {
        $this->ad(['cash_branch_id' => $this->helio->id])->assertSessionHasErrors('amount');
        $this->assertSame([0, 4], [Expense::query()->count(), JournalEntry::query()->count()]);

        $this->ad(['cash_branch_id' => $this->helio->id, 'net' => 1000])->assertSessionHasNoErrors();
        $this->assertSame([9000.0, 0.0, 8000.0], $this->cash());
    }

    public function test_from_the_bank_is_one_entry_without_a_branch(): void
    {
        $this->ad(['paid_from' => 'bank'])->assertSessionHasNoErrors();

        $this->assertSame([[null, ['5320' => 6000.0, '1010' => -6000.0]]], $this->entries(Expense::class, Expense::query()->sole()->id));
        $this->assertSame([10000.0, 0.0, 4000.0], $this->profits());
        $this->assertSame([9000.0, 1000.0, 2000.0], $this->cash());
        $this->checked();

        $this->send('/expenses/'.Expense::query()->sole()->id.'/void', ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->assertSame([10000.0, 0.0, 10000.0], $this->profits());
        $this->assertSame([9000.0, 1000.0, 8000.0], $this->cash());
        $this->checked();
    }

    public function test_vat_on_it_is_claimed_once(): void
    {
        $this->ad(['vat' => true])->assertSessionHasNoErrors();   // 6,000 + 840

        $id = Expense::query()->sole()->id;
        $this->assertSame([[null, ['5320' => 6000.0, '1150' => 840.0, '2000' => -6840.0]], [$this->maadi->id, ['2000' => 6840.0, '1000' => -6840.0]]], $this->entries(Expense::class, $id));
        $this->assertSame([2160.0, 1000.0, 8000.0], $this->cash());
        $this->assertSame(-840.0, TaxService::vatPosition($this->company->id, today()->toDateString()));
        $this->checked();

        $this->send("/expenses/{$id}/void", ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->assertSame(0.0, TaxService::vatPosition($this->company->id, today()->toDateString()));
        $this->checked();
    }

    public function test_voided_in_the_same_month_or_a_later_one(): void
    {
        $this->ad()->assertSessionHasNoErrors();
        $first = Expense::query()->sole();
        $this->send("/expenses/{$first->id}/void", ['reason' => 'Mistake'])->assertSessionHasNoErrors();

        $this->assertCount(4, $this->entries(Expense::class, $first->id));
        $this->assertSame([10000.0, 0.0, 10000.0], $this->profits());
        $this->assertSame([9000.0, 1000.0, 8000.0], $this->cash());
        $this->checked();
        $this->send("/expenses/{$first->id}/void", ['reason' => 'Again'])->assertSessionHasErrors('reason');

        $this->ad()->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->send('/expenses/'.Expense::query()->latest('id')->first()->id.'/void', ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $month = fn (string $from, string $to) => (float) StatementService::income($this->company->id, $from, $to, null)['net_profit'];
        $this->assertSame([-6000.0, 6000.0], [$month('2026-11-01', '2026-11-30'), $month('2026-12-01', '2026-12-31')]);
        $this->assertSame([9000.0, 1000.0, 8000.0], $this->cash());
        $this->checked();
    }

    private function drawer(): CashierShift
    {
        $cashier = $this->pinned(UserRole::Cashier);
        $this->send('/cashier/shifts', ['opening_float' => 7000], $cashier)->assertSessionHasNoErrors();

        return CashierShift::query()->latest('id')->firstOrFail();
    }

    private function close(CashierShift $s, float $counted): void
    {
        $this->send("/cashier/shifts/{$s->id}/close", ['counted_cash' => $counted], $s->cashier)->assertSessionHasNoErrors();
    }

    public function test_from_an_open_drawer_the_count_is_right(): void
    {
        $s = $this->drawer();
        $this->ad()->assertSessionHasErrors('drawer');                       // it has to be said, as for a cost of the branch
        $this->ad(['drawer' => (string) $s->id])->assertSessionHasNoErrors();

        $t = PaymentService::totals($s->refresh());
        $this->assertSame([1000.0, 6000.0], [$t['expected'], $t['expenses']]);
        $this->close($s, 1000);
        $this->assertEquals(0, $s->refresh()->variance);
        $this->assertSame([3000.0, 1000.0, 8000.0], $this->cash());
        $this->assertSame([10000.0, 0.0, 4000.0], $this->profits());
        $this->checked();
    }

    public function test_from_a_drawer_of_the_other_branch_is_refused(): void
    {
        $s = $this->drawer();
        $this->ad(['drawer' => (string) $s->id, 'cash_branch_id' => $this->helio->id, 'net' => 500])->assertSessionHasErrors('drawer');
        $this->assertSame(0, Expense::query()->count());
    }

    public function test_it_takes_the_place_of_a_shortage_and_both_answers_of_a_void_are_right(): void
    {
        foreach (['mistake' => [3000.0, 6000.0], 'returned' => [9000.0, 0.0]] as $money => [$cash, $short]) {
            $s = $this->drawer();
            $this->close($s, 1000);                                          // 6,000 short
            $this->assertSame([3000.0, 6000.0], [$this->cash()[0], $this->ledger('5910')]);

            $this->ad(['drawer' => (string) $s->id])->assertSessionHasNoErrors();
            $e = Expense::query()->latest('id')->first();
            $this->assertSame([[null, ['5320' => 6000.0, '2000' => -6000.0]], [$this->maadi->id, ['2000' => 6000.0, '5910' => -6000.0]]], $this->entries(Expense::class, $e->id));
            $this->assertSame([3000.0, 0.0], [$this->cash()[0], $this->ledger('5910')]);
            $this->assertSame([10000.0, 0.0, 4000.0], $this->profits());
            $this->assertArrayNotHasKey($s->id, collect($this->props('/expenses')['drawers'])->keyBy('id')->all(), 'Nothing is missing there any more.');

            $this->send("/expenses/{$e->id}/void", ['reason' => 'Mistake'])->assertSessionHasErrors('money');
            $this->send("/expenses/{$e->id}/void", ['reason' => 'Mistake', 'money' => $money])->assertSessionHasNoErrors();
            $this->assertSame([$cash, $short], [$this->cash()[0], $this->ledger('5910')], $money);
            $this->assertSame([10000.0 - $short, 0.0, 10000.0 - $short], $this->profits(), $money);
            $this->checked();
            if ($money === 'mistake') {                                      // record it again on the same shift, and let the money come back
                $this->ad(['drawer' => (string) $s->id])->assertSessionHasNoErrors();
                $this->send('/expenses/'.Expense::query()->latest('id')->first()->id.'/void', ['reason' => 'Back', 'money' => 'returned'])->assertSessionHasNoErrors();
            }
        }
    }

    public function test_a_bill_of_the_whole_clinic_is_paid_by_the_branch_that_is_chosen(): void
    {
        $this->bill(['vat' => true, 'wht' => true, 'wht_rate' => 1])->assertSessionHasNoErrors();   // 6,000 + 840 - 60
        $b = SupplierBill::query()->sole();
        $this->assertNull($b->branch_id);
        $this->assertSame([[null, ['5320' => 6000.0, '1150' => 840.0, '2000' => -6780.0, '2150' => -60.0]]], $this->entries(SupplierBill::class, $b->id));
        $this->assertSame([10000.0, 0.0, 4000.0], $this->profits());

        $page = $this->props("/bills/{$b->id}");
        $this->assertSame([['Maadi', 9000], ['Heliopolis', 1000]], array_map(fn ($r) => [$r['name'], $r['cash']], $page['pay_branches']));
        $this->assertTrue($page['bill']['shared']);

        $pay = ['paid_from' => 'cash', 'paid_on' => today()->toDateString()];
        $this->send("/bills/{$b->id}/pay", $pay + ['amount' => 1500, 'branch_id' => $this->helio->id])->assertSessionHasErrors('amount');
        $this->send("/bills/{$b->id}/pay", $pay + ['amount' => 780, 'branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([[$this->helio->id, ['2000' => 780.0, '1000' => -780.0]]], $this->entries(SupplierPayment::class, SupplierPayment::query()->sole()->id));
        $this->assertSame([9000.0, 220.0, 8000.0], $this->cash());
        $this->assertSame(6000.0, $b->refresh()->balance());
        $this->checked();

        $this->send("/bills/{$b->id}/cancel", ['reason' => 'Wrong'])->assertSessionHasErrors('reason');
        $this->send('/bill-payments/'.SupplierPayment::query()->sole()->id.'/void', ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->send("/bills/{$b->id}/cancel", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->assertSame([9000.0, 1000.0, 8000.0], $this->cash());
        $this->assertSame([10000.0, 0.0, 10000.0], $this->profits());
        $this->assertSame([0.0, 0.0, 0.0], [$this->ledger('2000'), $this->ledger('1150'), $this->ledger('2150')]);
        $this->checked();
    }

    public function test_a_bill_of_a_branch_is_still_paid_by_that_branch(): void
    {
        $this->bill(['branch_id' => $this->maadi->id])->assertSessionHasNoErrors();
        $b = SupplierBill::query()->sole();
        $this->assertSame([], $this->props("/bills/{$b->id}")['pay_branches']);

        $this->send("/bills/{$b->id}/pay", ['paid_from' => 'cash', 'paid_on' => today()->toDateString(), 'amount' => 500, 'branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([8500.0, 1000.0, 8000.0], $this->cash());
    }

    public function test_a_person_tied_to_a_branch_records_for_it_and_does_not_reach_the_ones_of_the_clinic(): void
    {
        $manager = $this->managerWithEverything();
        $this->ad()->assertSessionHasNoErrors();
        $this->bill()->assertSessionHasNoErrors();
        $e = Expense::query()->sole();
        $b = SupplierBill::query()->sole();

        $page = $this->props('/expenses', $manager);
        $this->assertSame([[], 0], [$page['expenses']['data'], $page['month_total']]);
        $this->assertSame([], $this->props('/bills', $manager)['bills']['data']);
        $this->send("/expenses/{$e->id}/void", ['reason' => 'Mine'], $manager)->assertNotFound();
        $this->send("/bills/{$b->id}/cancel", ['reason' => 'Mine'], $manager)->assertNotFound();
        $this->actingAs($manager)->get("/bills/{$b->id}")->assertNotFound();
        $this->assertSame(['posted', 'posted'], [$e->refresh()->status, $b->refresh()->status]);

        $this->ad(['net' => 100, 'cash_branch_id' => null], $manager)->assertSessionHasNoErrors();
        $this->bill([], $manager)->assertSessionHasNoErrors();
        $this->assertSame([$this->maadi->id, $this->maadi->id], [Expense::query()->latest('id')->first()->branch_id, SupplierBill::query()->latest('id')->first()->branch_id]);
        $this->ad(['net' => 100, 'cash_branch_id' => $this->helio->id], $manager)->assertSessionHasErrors('cash_branch_id');

        $all = $this->props('/expenses')['expenses']['data'];
        $this->assertSame([false, true], array_column($all, 'shared'));
    }

    public function test_a_clinic_with_one_branch_has_no_cost_without_a_branch(): void
    {
        JournalEntry::withoutGlobalScopes()->where('branch_id', $this->helio->id)->toBase()->update(['branch_id' => $this->maadi->id]);
        $this->helio->delete();

        $this->ad(['cash_branch_id' => null])->assertSessionHasNoErrors();
        $this->bill()->assertSessionHasNoErrors();

        $this->assertSame([$this->maadi->id, $this->maadi->id], [Expense::query()->sole()->branch_id, SupplierBill::query()->sole()->branch_id]);
        $this->assertCount(1, $this->entries(Expense::class, Expense::query()->sole()->id));
        $this->assertFalse($this->props('/expenses')['all_branches']);
        $this->assertFalse($this->props('/bills/new')['all_branches']);
    }

    public function test_the_forms_start_without_a_branch_unless_one_is_picked(): void
    {
        $this->assertTrue($this->props('/expenses')['all_branches']);
        $this->assertTrue($this->props('/bills/new')['all_branches']);

        $this->withSession(['branch_id' => $this->helio->id]);
        foreach (['/expenses', '/bills/new'] as $uri) {
            $page = $this->props($uri);
            $this->assertSame([false, $this->helio->id], [$page['all_branches'], $page['branch']], $uri);
        }
    }

    public function test_a_closed_month_refuses_both_entries(): void
    {
        $this->ad()->assertSessionHasNoErrors();
        $e = Expense::query()->sole();
        Carbon::setTestNow('2026-12-05 10:00:00');
        \App\Models\AccountingPeriod::withoutGlobalScopes()->updateOrCreate(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11], ['status' => 'closed']);

        $this->send("/expenses/{$e->id}/void", ['reason' => 'Late'])->assertSessionHasErrors('reason');
        $this->ad(['expense_date' => '2026-11-20', 'net' => 10])->assertSessionHasErrors('expense_date');
        $this->assertSame(['posted', 2], [$e->refresh()->status, count($this->entries(Expense::class, $e->id))]);
        $this->checked();
    }

    // ── equipment the branches share ────────────────────────────────────

    /** A server of 15,000 for both branches, paid from the bank, that wears 1,000 a month from October. */
    private function server(?int $branch = null, array $over = []): FixedAsset
    {
        JournalService::post($this->company->id, '2026-01-01', 'Start', [['account' => '1010', 'debit' => 50000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 50000]]);
        $this->send('/assets', array_merge(['name' => 'Server', 'category' => 'medical', 'branch_id' => $branch, 'purchase_date' => '2026-10-01', 'start_month' => '2026-10', 'cost' => 15000, 'salvage_value' => 0,
            'life_years' => 1.25, 'source' => 'purchase', 'funding' => 'paid', 'paid_from' => 'bank'], $over))->assertSessionHasNoErrors();

        return FixedAsset::query()->latest('id')->firstOrFail();
    }

    public static function sales(): array
    {
        return ['to the bank' => ['bank'], 'to the cash' => ['cash']];
    }

    /** 15,000 less the wear of October (1,000) is 14,000. Sold for 100: a loss of 13,900, and with the wear 14,900 that no branch carries. */
    #[DataProvider('sales')]
    public function test_a_shared_asset_that_is_sold_is_a_loss_of_no_branch(string $to): void
    {
        $a = $this->server();
        [$maadi, $helio, $all] = $this->profits();
        [$cashMaadi, $cashHelio, $bank] = $this->cash();
        $manager = $this->pinned(UserRole::Accountant, $this->helio);

        $this->send("/assets/{$a->id}/dispose", ['method' => 'sold', 'date' => today()->toDateString(), 'proceeds' => 100, 'proceeds_to' => $to], $manager)->assertSessionHasNoErrors();

        $this->assertSame([$maadi, $helio, $all - 14900], $this->profits());
        $this->assertSame($to === 'cash' ? [$cashMaadi, $cashHelio + 100, $bank] : [$cashMaadi, $cashHelio, $bank + 100], $this->cash());
        $this->checked();
    }

    public function test_control_an_asset_of_a_branch_is_a_loss_there(): void
    {
        $a = $this->server($this->helio->id);
        [$maadi, $helio, $all] = $this->profits();
        $this->send("/assets/{$a->id}/dispose", ['method' => 'sold', 'date' => today()->toDateString(), 'proceeds' => 100, 'proceeds_to' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame([$maadi, $helio - 14900, $all - 14900], $this->profits());
        $this->assertCount(1, JournalEntry::query()->where('source_type', FixedAsset::class)->where('memo', 'like', 'Sold%')->get());
    }

    public function test_the_interest_of_a_shared_loan_is_a_cost_of_no_branch_and_a_void_takes_both_back(): void
    {
        $a = $this->server(null, ['funding' => 'loan', 'down_payment' => 3000, 'lender' => 'Bank', 'loan_rows' => [['due_date' => '2026-11-01', 'principal' => 12000, 'interest' => 900]]]);
        $before = [$this->profits(), $this->cash()];
        [$maadi, $helio, $all] = $before[0];
        $row = LoanInstallment::query()->sole();

        foreach ([1, 2] as $time) {                                                // paid, taken back, paid again and taken back again
            $this->send("/loan-installments/{$row->id}/pay", ['paid_from' => 'bank', 'paid_on' => today()->toDateString()])->assertSessionHasNoErrors();
            $this->assertSame([$maadi, $helio, $all - 900], $this->profits());
            $this->assertSame($before[1][2] - 12900, $this->cash()[2]);
            $this->checked();

            $this->send("/loan-installments/{$row->id}/void", ['reason' => 'Paid twice'])->assertSessionHasNoErrors();
            $this->assertSame($before, [$this->profits(), $this->cash()]);
            $this->checked();
        }
    }

    // ── the Excel files ─────────────────────────────────────────────────

    public function test_the_excel_files_say_which_cost_is_shared(): void
    {
        $this->ad()->assertSessionHasNoErrors();
        $this->ad(['branch_id' => $this->helio->id, 'net' => 100])->assertSessionHasNoErrors();
        $this->bill()->assertSessionHasNoErrors();
        $read = function (string $uri): string {
            Cache::flush();
            $file = tempnam(sys_get_temp_dir(), 'xl');
            file_put_contents($file, $this->actingAs($this->owner->fresh())->get($uri)->assertOk()->getContent());
            $zip = new \ZipArchive;
            $zip->open($file);
            $text = $zip->getFromName('xl/worksheets/sheet1.xml').$zip->getFromName('xl/sharedStrings.xml');
            unlink($file);

            return $text;
        };

        $expenses = $read('/expenses?export=xlsx');
        $this->assertStringContainsString('Shared', $expenses);
        $this->assertStringContainsString($this->helio->name, $expenses);
        $this->assertStringContainsString('مشترك', $read('/bills?export=xlsx&lang=ar'));

        $this->helio->newQuery()->whereKeyNot($this->maadi->id)->where('company_id', $this->company->id)->update(['company_id' => $this->makeCompany()->id]);
        $this->assertStringNotContainsString(__('ui.px_f_branch'), $read('/expenses?export=xlsx'), 'one branch: no such column');
    }

    // ── a drawer counted in one month, its expense dated in another ─────

    public static function whose(): array
    {
        return ['of the branch' => [false, 2], 'of the whole clinic' => [true, 3]];
    }

    private function profitOf(string $month): float
    {
        return (float) StatementService::income($this->company->id, "$month-01", Carbon::parse("$month-01")->endOfMonth()->toDateString(), null)['net_profit'];
    }

    /** 6,000 left the drawer, counted on 30 November, and the ad is written on 1 December. November loses nothing and December carries the ad. */
    #[DataProvider('whose')]
    public function test_an_expense_of_december_from_a_drawer_counted_in_november(bool $shared, int $entries): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $s = $this->drawer();
        $before = $this->profitOf('2026-11');
        $this->close($s, 1000);
        $this->assertSame($before - 6000, $this->profitOf('2026-11'));
        Carbon::setTestNow('2026-12-01 12:00:00');

        foreach (['mistake', 'mistake', 'returned'] as $money) {
            $this->ad(['branch_id' => $shared ? null : $this->maadi->id, 'drawer' => (string) $s->id])->assertSessionHasNoErrors();
            $e = Expense::query()->latest('id')->first();
            $this->assertCount($entries, $this->entries(Expense::class, $e->id));
            $this->assertSame([$before, -6000.0, 3000.0, 0.0], [$this->profitOf('2026-11'), $this->profitOf('2026-12'), $this->cash()[0], $this->ledger('5910')]);
            $this->assertArrayNotHasKey($s->id, collect($this->props('/expenses')['drawers'])->keyBy('id')->all(), 'nothing is missing there any more');
            $this->checked();

            $this->send("/expenses/{$e->id}/void", ['reason' => 'Mistake', 'money' => $money])->assertSessionHasNoErrors();
            $this->assertSame($money === 'mistake' ? [$before - 6000, 0.0, 3000.0] : [$before, 0.0, 9000.0], [$this->profitOf('2026-11'), $this->profitOf('2026-12'), $this->cash()[0]], $money);
            $this->checked();
        }
    }

    private function cashOn(string $day): float
    {
        return (float) \Illuminate\Support\Facades\DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.code', '1000')->where('e.branch_id', $this->maadi->id)->where('e.date', '<=', $day)->selectRaw('coalesce(sum(l.debit) - sum(l.credit), 0) as b')->value('b');
    }

    public static function laterVoids(): array
    {
        $answers = ['a mistake' => ['mistake', [3000.0, 3000.0, 3000.0], [-6000.0, 0.0, 0.0]], 'the money came back' => ['returned', [3000.0, 3000.0, 9000.0], [0.0, -6000.0, 6000.0]]];

        return collect($answers)->flatMap(fn (array $a, string $k) => ["$k, of the branch" => [false, ...$a], "$k, of the whole clinic" => [true, ...$a]])->all();
    }

    /** Written on 1 December, voided on 5 January. 3,000 stayed in the safe from the count on, whatever is said about the 6,000 later. */
    #[DataProvider('laterVoids')]
    public function test_voided_on_a_later_day_the_cash_of_the_days_between_is_right(bool $shared, string $money, array $cash, array $profits): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $was = $this->profitOf('2026-11');
        $s   = $this->drawer();
        $this->close($s, 1000);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->ad(['branch_id' => $shared ? null : $this->maadi->id, 'drawer' => (string) $s->id])->assertSessionHasNoErrors();
        Carbon::setTestNow('2027-01-05 12:00:00');
        $this->send('/expenses/'.Expense::query()->sole()->id.'/void', ['reason' => 'Mistake', 'money' => $money])->assertSessionHasNoErrors();

        $this->assertSame($cash, [$this->cashOn('2026-12-01'), $this->cashOn('2026-12-31'), $this->cashOn('2027-01-05')]);
        $this->assertSame($profits, [$this->profitOf('2026-11') - $was, $this->profitOf('2026-12'), $this->profitOf('2027-01')]);
        $this->checked();
    }

    /** The VAT of December is filed: nothing of it moves any more, and January carries all of the correction. Nobody loses the 6,000 twice. */
    public function test_voided_after_the_vat_of_its_month_was_filed_everything_goes_back_today(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $was = $this->profitOf('2026-11');
        $s   = $this->drawer();
        $this->close($s, 1000);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->ad(['branch_id' => $this->maadi->id, 'drawer' => (string) $s->id, 'net' => 5263.16, 'vat' => true])->assertSessionHasNoErrors();
        $e = Expense::query()->sole();
        $this->assertEquals(6000, $e->total);
        Carbon::setTestNow('2027-01-05 12:00:00');
        TaxService::file($this->owner, 2026, 12);

        $this->send("/expenses/{$e->id}/void", ['reason' => 'Mistake', 'money' => 'mistake'])->assertSessionHasNoErrors();
        $this->assertSame([3000.0, 3000.0], [$this->cashOn('2026-12-31'), $this->cashOn('2027-01-05')]);
        $this->assertSame([0.0, -5263.16, -736.84], array_map(fn ($v) => round($v, 2), [$this->profitOf('2026-11') - $was, $this->profitOf('2026-12'), $this->profitOf('2027-01')]));
        $this->assertSame(6000.0, $this->ledger('5910'), 'the drawer is short again');
        $this->checked();
    }

    public function test_the_month_of_the_count_that_is_closed_is_left_as_it_is(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $first = $this->drawer();
        $this->close($first, 1000);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->ad(['branch_id' => $this->maadi->id, 'drawer' => (string) $first->id])->assertSessionHasNoErrors();
        $e = Expense::query()->sole();
        $november = \App\Models\AccountingPeriod::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'status' => 'closed']);

        $this->send("/expenses/{$e->id}/void", ['reason' => 'Mistake', 'money' => 'mistake'])->assertSessionHasErrors(['reason' => __('ui.mv_count_closed', ['month' => '2026-11'])]);
        $this->assertSame('posted', $e->refresh()->status);

        $november->update(['status' => 'open']);
        $this->send("/expenses/{$e->id}/void", ['reason' => 'Mistake', 'money' => 'mistake'])->assertSessionHasNoErrors();
        $november->update(['status' => 'closed']);
        $was = $this->profitOf('2026-11');
        $this->ad(['branch_id' => $this->maadi->id, 'drawer' => (string) $first->id])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->entries(Expense::class, Expense::query()->latest('id')->first()->id));
        $this->assertSame($was, $this->profitOf('2026-11'));
        $this->checked();
    }

    // ── which branch pays the cash of something shared ──────────────────

    public static function boughtWith(): array
    {
        return ['paid at once' => [[], 500.0, 0], 'on credit' => [['funding' => 'credit', 'down_payment' => 200], 200.0, 300], 'a loan' => [['funding' => 'loan', 'down_payment' => 200, 'lender' => 'Bank', 'loan_rows' => [['due_date' => '2026-12-01', 'principal' => 300, 'interest' => 0]]], 200.0, 300]];
    }

    #[DataProvider('boughtWith')]
    public function test_a_shared_asset_is_paid_from_the_cash_of_the_branch_that_was_chosen(array $how, float $paid, float $owed): void
    {
        if (($how['funding'] ?? '') === 'credit') {
            $how += ['supplier_id' => Supplier::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Nile'])->id, 'plan' => [['mode' => 'amount', 'value' => 300, 'due_date' => '2026-12-01']]];
        }
        [$maadi, $helio] = $this->cash();

        $a = $this->server(null, $how + ['cost' => 500, 'paid_from' => 'cash', 'purchase_date' => today()->toDateString(), 'start_month' => '2026-12', 'cash_branch_id' => $this->helio->id]);
        $this->assertNull($a->branch_id);
        $this->assertSame([$maadi, $helio - $paid], array_slice($this->cash(), 0, 2));
        if ($owed) {
            $this->assertSame($this->helio->id, ($a->loan_id ? \App\Models\Loan::query()->sole() : SupplierBill::query()->sole())->branch_id);
        }
        $this->checked();
        $this->assertSame([$this->maadi->id, 2], [$this->props('/assets/create')['cash_branch'], count($this->props('/assets/create')['branch_list'])]);
    }

    public function test_the_cash_of_another_branch_or_clinic_is_refused_for_an_asset(): void
    {
        $asset = ['name' => 'Server', 'category' => 'medical', 'branch_id' => null, 'purchase_date' => today()->toDateString(), 'cost' => 500, 'life_years' => 1, 'source' => 'purchase', 'funding' => 'paid', 'paid_from' => 'cash'];
        $this->send('/assets', $asset + ['cash_branch_id' => 999999])->assertSessionHasErrors('cash_branch_id');
        $this->send('/assets', ['cost' => 5000, 'cash_branch_id' => $this->helio->id] + $asset)->assertSessionHasErrors();          // there is 1,000 there
        $this->send('/assets', ['branch_id' => $this->maadi->id, 'cash_branch_id' => $this->helio->id] + $asset, $this->pinned(UserRole::Accountant))->assertSessionHasErrors('cash_branch_id');
        $this->assertSame(0, FixedAsset::query()->count());
    }

    /** Sold for 100 in cash by the owner: into the drawer of Heliopolis, though he works in none. */
    public function test_the_cash_of_a_shared_asset_that_is_sold_goes_to_the_branch_that_was_chosen(): void
    {
        $a = $this->server();
        [$maadi, $helio] = $this->cash();
        $page = $this->props("/assets/{$a->id}");
        $this->assertSame([[$this->maadi->id, $this->helio->id], $this->maadi->id], [array_column($page['cash_branches'], 'id'), $page['cash_branch']]);
        $sale = ['method' => 'sold', 'date' => today()->toDateString(), 'proceeds' => 100, 'proceeds_to' => 'cash'];
        $this->send("/assets/{$a->id}/dispose", $sale + ['cash_branch_id' => 999999])->assertSessionHasErrors('cash_branch_id');
        $this->send("/assets/{$a->id}/dispose", $sale + ['cash_branch_id' => $this->maadi->id], $this->pinned(UserRole::Accountant, $this->helio))->assertSessionHasErrors('cash_branch_id');

        $this->send("/assets/{$a->id}/dispose", $sale + ['cash_branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([$maadi, $helio + 100], array_slice($this->cash(), 0, 2));
        $this->checked();
    }

    public function test_control_the_cash_of_an_asset_of_a_branch_stays_there(): void
    {
        $a = $this->server($this->maadi->id);
        [$maadi, $helio] = $this->cash();
        $this->assertSame([], $this->props("/assets/{$a->id}")['cash_branches']);
        $this->send("/assets/{$a->id}/dispose", ['method' => 'sold', 'date' => today()->toDateString(), 'proceeds' => 100, 'proceeds_to' => 'cash', 'cash_branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([$maadi + 100, $helio], array_slice($this->cash(), 0, 2));
    }

    /** The loan was taken in Maadi. A repayment of 500 and 50 of interest is paid in cash by Heliopolis, and taken back. */
    public function test_a_repayment_of_a_shared_loan_is_paid_from_the_cash_of_the_branch_that_was_chosen(): void
    {
        $a = $this->server(null, ['funding' => 'loan', 'down_payment' => 14000, 'lender' => 'Bank', 'loan_rows' => [['due_date' => '2026-11-01', 'principal' => 500, 'interest' => 50], ['due_date' => '2026-12-01', 'principal' => 500, 'interest' => 0]]]);
        $row    = LoanInstallment::query()->orderBy('sequence')->first();
        $before = [$this->profits(), $this->cash()];
        [$maadi, $helio, $bank] = $before[1];
        $pay = fn (array $over, ?User $by = null) => $this->send("/loan-installments/{$row->id}/pay", $over + ['paid_from' => 'cash', 'paid_on' => today()->toDateString()], $by);
        $loan = $this->props("/assets/{$a->id}")['funding']['loan'];
        $this->assertSame($this->maadi->id, $loan['cash_branch']);

        $pay(['cash_branch_id' => 999999])->assertSessionHasErrors('cash_branch_id');
        $pay(['cash_branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([$maadi, $helio - 550, $bank], $this->cash());
        $this->assertSame([$before[0][0], $before[0][1], $before[0][2] - 50], $this->profits());
        $this->checked();

        // the money goes back to Heliopolis, so somebody of Maadi does not take it back
        $of = $this->pinned(UserRole::Accountant, $this->maadi);
        $this->assertSame([false, true], array_column($this->props("/assets/{$a->id}", $of)['funding']['loan']['installments'], 'can_void'));
        $this->send("/loan-installments/{$row->id}/void", ['reason' => 'Wrong'], $of)->assertForbidden();
        $this->send("/loan-installments/{$row->id}/void", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->assertSame($before, [$this->profits(), $this->cash()]);

        $pay([])->assertSessionHasNoErrors();                                                      // nobody chose: the branch of the loan, as before
        $this->assertSame([$maadi - 550, $helio, $bank], $this->cash());
        $this->send("/loan-installments/{$row->id}/void", ['reason' => 'Wrong'], $of)->assertSessionHasNoErrors();
        $pay(['paid_from' => 'bank', 'cash_branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([$maadi, $helio, $bank - 550], $this->cash());
        $this->checked();
    }

    /** There is 1,000 in Heliopolis: a repayment of 1,200 is not paid from it. And a loan of one branch is paid by that branch. */
    public function test_the_chosen_branch_must_have_the_cash_and_a_loan_of_a_branch_is_paid_there(): void
    {
        $loan = fn (float $n) => ['funding' => 'loan', 'down_payment' => 15000 - $n, 'lender' => 'Bank', 'loan_rows' => [['due_date' => '2026-11-01', 'principal' => $n, 'interest' => 0]]];
        $pay  = fn () => $this->send('/loan-installments/'.LoanInstallment::query()->latest('id')->first()->id.'/pay', ['paid_from' => 'cash', 'paid_on' => today()->toDateString(), 'cash_branch_id' => $this->helio->id]);
        $this->server(null, $loan(1200));
        [$maadi, $helio] = $this->cash();
        $pay()->assertSessionHasErrors('amount');
        $this->assertSame([$maadi, $helio], array_slice($this->cash(), 0, 2));

        $this->server($this->maadi->id, $loan(100));
        $pay()->assertSessionHasNoErrors();
        $this->assertSame([$maadi - 100, $helio], array_slice($this->cash(), 0, 2));
    }

    /** Heliopolis took the loan and was switched off: the page offers Maadi, the only open branch. */
    public function test_a_shared_loan_of_a_branch_that_was_switched_off_is_paid_by_an_open_one(): void
    {
        $a = $this->server(null, ['funding' => 'loan', 'down_payment' => 500, 'paid_from' => 'cash', 'cash_branch_id' => $this->helio->id, 'lender' => 'Bank', 'loan_rows' => [['due_date' => '2026-11-01', 'principal' => 14500, 'interest' => 0]]]);
        $this->helio->update(['is_active' => false]);
        $loan = $this->props("/assets/{$a->id}")['funding']['loan'];

        $this->assertSame([[$this->maadi->id], $this->maadi->id], [array_column($loan['cash_branches'], 'id'), $loan['cash_branch']]);
    }

    /** What is paid from the bank is not moved to the branch that was sent. */
    public function test_a_repayment_from_the_bank_stays_in_the_branch_of_the_loan(): void
    {
        $this->server(null, ['funding' => 'loan', 'down_payment' => 14500, 'lender' => 'Bank', 'loan_rows' => [['due_date' => '2026-11-01', 'principal' => 500, 'interest' => 0]]]);
        $row = LoanInstallment::query()->sole();
        $this->send("/loan-installments/{$row->id}/pay", ['paid_from' => 'bank', 'paid_on' => today()->toDateString(), 'cash_branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame($this->maadi->id, JournalEntry::query()->findOrFail($row->fresh()->payment_entry_id)->branch_id);
    }

    // ── the supplier of a shared asset ──────────────────────────────────

    /** Bought on credit from Nile: 500, all of it owed. The bill is kept in Maadi. */
    private function onCredit(?int $branch = null): SupplierBill
    {
        $supplier = Supplier::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->company->id, 'name' => 'Nile']);
        $this->server($branch, ['cost' => 500, 'funding' => 'credit', 'down_payment' => 0, 'supplier_id' => $supplier->id, 'plan' => [['mode' => 'amount', 'value' => 500, 'due_date' => '2026-12-01']]]);

        return SupplierBill::query()->latest('id')->firstOrFail();
    }

    private function payOff(SupplierBill $b, array $over = [], ?User $by = null)
    {
        return $this->send("/bills/{$b->id}/pay", $over + ['amount' => 200, 'paid_from' => 'cash', 'paid_on' => today()->toDateString()], $by);
    }

    public function test_an_instalment_of_a_shared_asset_is_paid_from_the_cash_of_the_branch_that_was_chosen(): void
    {
        $b = $this->onCredit();
        $this->assertSame($this->maadi->id, $b->branch_id);
        [$maadi, $helio, $bank] = $was = $this->cash();
        $page = $this->props("/bills/{$b->id}");
        $this->assertSame([[$this->maadi->id, $this->helio->id], $this->maadi->id], [array_column($page['pay_branches'], 'id'), $page['branch']]);

        $this->payOff($b, ['branch_id' => 999999])->assertSessionHasErrors('branch_id');
        $this->payOff($b, ['branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([$maadi, $helio - 200, $bank], $this->cash());
        $this->checked();

        // the money goes back to Heliopolis, so somebody of Maadi does not take it back
        $of = $this->pinned(UserRole::Accountant, $this->maadi);
        $pay = $b->payments()->sole();
        $this->assertSame([false], array_column($this->props("/bills/{$b->id}", $of)['bill']['payments'], 'can_void'));
        $this->send("/bill-payments/{$pay->id}/void", ['reason' => 'Wrong'], $of)->assertForbidden();
        $this->send("/bill-payments/{$pay->id}/void", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->assertSame($was, $this->cash());

        $this->payOff($b)->assertSessionHasNoErrors();                                             // nobody chose: the branch of the bill, as before
        $this->assertSame([$maadi - 200, $helio, $bank], $this->cash());
        $this->payOff($b, ['paid_from' => 'bank', 'branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([$maadi - 200, $helio, $bank - 200], $this->cash());
        $this->assertSame($this->maadi->id, SupplierPayment::query()->latest('id')->first()->branch_id);
        $this->checked();
    }

    public function test_the_bill_of_an_asset_of_one_branch_is_paid_there(): void
    {
        $b = $this->onCredit($this->maadi->id);
        [$maadi, $helio] = $this->cash();
        $this->assertSame([], $this->props("/bills/{$b->id}")['pay_branches']);
        $this->payOff($b, ['branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([$maadi - 200, $helio], array_slice($this->cash(), 0, 2));

        $shared = $this->onCredit();                                                               // shared when it was bought, of Maadi now
        FixedAsset::query()->findOrFail($shared->fixed_asset_id)->update(['branch_id' => $this->maadi->id]);
        $this->assertSame([], $this->props("/bills/{$shared->id}")['pay_branches']);
        $this->payOff($shared, ['branch_id' => $this->helio->id])->assertSessionHasNoErrors();
        $this->assertSame([$maadi - 400, $helio], array_slice($this->cash(), 0, 2));
    }

    /** Heliopolis bought it and was switched off: the page offers Maadi, the only open branch. The same for a bill without a branch. */
    public function test_the_bill_of_a_branch_that_was_switched_off_is_paid_by_an_open_one(): void
    {
        $shared = $this->onCredit();
        $shared->update(['branch_id' => $this->helio->id]);
        $this->bill()->assertSessionHasNoErrors();
        $none = SupplierBill::query()->latest('id')->first();
        $this->helio->update(['is_active' => false]);

        $page = $this->props("/bills/{$shared->id}");
        $this->assertSame([[$this->maadi->id], $this->maadi->id], [array_column($page['pay_branches'], 'id'), $page['branch']]);
        $page = $this->props("/bills/{$none->id}");
        $this->assertSame([[], $this->maadi->id], [$page['pay_branches'], $page['branch']]);

        $this->helio->update(['is_active' => true]);
        $this->maadi->update(['is_active' => false]);
        $page = $this->props("/bills/{$none->id}");
        $this->assertSame([[$this->helio->id], $this->helio->id], [array_column($page['pay_branches'], 'id'), $page['branch']]);
    }
}

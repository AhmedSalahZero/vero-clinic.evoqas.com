<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Services\BooksCheck;
use App\Services\JournalService;
use App\Services\PayablesService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** An expense paid from a cashier's drawer is charged once, whether it is recorded before or after the shift is closed. 4,500 in the safe, 500 in the drawer. */
class DrawerExpensesTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    private User $cashier;

    private User $manager;

    private CashierShift $shift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->company->update(['features' => ['vat' => true]]);
        PayablesService::ensureCategories($this->company->id);
        $this->fund(5000, $this->branch());
        $this->manager = $this->makeUser(UserRole::Owner, $this->company);
        $this->cashier = $this->signIn(UserRole::Cashier);
        $this->shift   = $this->openShift(500);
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

    private function fund(float $amount, int $branch): void
    {
        JournalService::post($this->company->id, '2026-10-01', 'Cash', [['account' => '1000', 'debit' => $amount, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => $amount]], null, $branch);
    }

    private function category(string $code = '5310'): int
    {
        return ExpenseCategory::query()->where('company_id', $this->company->id)->where('account_code', $code)->value('id');
    }

    private function spend(float $net, mixed $drawer = null, array $over = [], ?User $by = null)
    {
        $this->actingAs($by ?? $this->manager);
        Cache::flush();

        return $this->post('/expenses', array_merge(['expense_date' => today()->toDateString(), 'category_id' => $this->category(), 'description' => 'Electricity', 'net' => $net, 'paid_from' => 'cash'],
            $drawer === null ? [] : ['drawer' => (string) $drawer], $over));
    }

    private function close(float $counted): void
    {
        $this->actingAs($this->cashier);
        Cache::flush();
        $this->post("/cashier/shifts/{$this->shift->id}/close", ['counted_cash' => $counted])->assertSessionHasNoErrors();
    }

    private function void(?string $money = null, ?Expense $expense = null)
    {
        $this->actingAs($this->manager);
        Cache::flush();

        return $this->post('/expenses/'.($expense ?? Expense::query()->latest('id')->first())->id.'/void', ['reason' => 'Mistake'] + ($money ? ['money' => $money] : []));
    }

    /** Cash in the books, the shortage account, and all expenses; the auditor's checks stay clean. */
    private function assertBooks(float $cash, float $short, float $expenses, string $why = ''): void
    {
        $this->assertSame([$cash, $short, $expenses], [$this->ledger('1000'), $this->ledger('5910'), $this->ledger('5310')], $why);
        $this->assertSame([], collect(BooksCheck::run($this->company->id)['checks'])->where('ok', false)->values()->all());
    }

    public function test_control_without_an_expense_the_drawer_matches(): void
    {
        $this->close(500);
        $this->assertBooks(5000, 0, 0);
    }

    public function test_an_expense_recorded_while_the_shift_is_open_is_charged_once(): void
    {
        $this->spend(400, $this->shift->id)->assertSessionHasNoErrors();

        $this->assertSame(100.0, PaymentService::totals($this->shift)['expected']);
        $this->assertSame(400.0, PaymentService::totals($this->shift)['expenses']);
        $this->close(100);

        $this->assertEquals(0, $this->shift->refresh()->variance);
        $this->assertBooks(4600, 0, 400);
    }

    public function test_an_expense_recorded_the_next_morning_takes_the_place_of_the_shortage(): void
    {
        $this->close(100);
        $this->assertBooks(4600, 400, 0);
        Carbon::setTestNow('2026-11-03 09:00:00');

        $this->spend(400, $this->shift->id)->assertSessionHasNoErrors();

        $this->assertBooks(4600, 0, 400);
        $this->assertSame($this->shift->id, Expense::query()->value('shift_id'));
    }

    public function test_vat_paid_from_a_closed_drawer(): void
    {
        $this->close(44);
        $this->spend(400, $this->shift->id, ['vat' => true])->assertSessionHasNoErrors();
        $this->assertBooks(4544, 0, 400);
        $this->assertSame(56.0, $this->ledger('1150'));
    }

    public function test_from_the_safe_leaves_the_drawer_alone(): void
    {
        $this->spend(400, 'safe')->assertSessionHasNoErrors();
        $this->close(500);
        $this->assertBooks(4600, 0, 400);
        $this->assertNull(Expense::query()->value('shift_id'));
    }

    public function test_the_place_must_be_chosen_while_a_drawer_is_open(): void
    {
        $this->spend(400)->assertSessionHasErrors('drawer');
        $this->spend(400, 'nonsense')->assertSessionHasErrors('drawer');
        $this->spend(400, 999999)->assertSessionHasErrors('drawer');
        $this->assertSame(0, Expense::query()->count());
    }

    public function test_the_bank_asks_for_no_drawer(): void
    {
        JournalService::post($this->company->id, '2026-10-01', 'Bank', [['account' => '1010', 'debit' => 1000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 1000]], null, $this->branch());
        $this->spend(400, null, ['paid_from' => 'bank'])->assertSessionHasNoErrors();
        $this->spend(100, $this->shift->id, ['paid_from' => 'bank'])->assertSessionHasNoErrors();
        $this->assertSame([null, null], Expense::query()->pluck('shift_id')->all());
        $this->assertSame(500.0, PaymentService::totals($this->shift)['expected']);
    }

    public function test_no_question_when_no_drawer_can_explain_it(): void
    {
        $this->close(495);                                                    // 5 short
        $this->spend(1000)->assertSessionHasNoErrors();
        $this->assertBooks(3995, 5, 1000);
        $this->spend(1000, $this->shift->id)->assertSessionHasErrors('amount');
        $this->spend(10)->assertSessionHasErrors('drawer');                   // 5 is half of 10
    }

    /** @return array<string, array{float, float, float, float}> counted, amount, cash after, 5910 after */
    public static function overages(): array
    {
        return ['5 over' => [105, 400, 4605, -5], '50 over' => [150, 400, 4650, -50], 'a small bill' => [463, 40, 4963, -3]];
    }

    #[DataProvider('overages')]
    public function test_a_drawer_that_was_also_a_little_over(float $counted, float $amount, float $cash, float $short): void
    {
        $this->close($counted);
        $this->spend($amount)->assertSessionHasErrors('drawer');
        $this->spend($amount, $this->shift->id)->assertSessionHasNoErrors();
        $this->assertBooks($cash, $short, $amount);
    }

    public function test_an_open_drawer_pays_no_more_than_it_holds(): void
    {
        $this->spend(500.01, $this->shift->id)->assertSessionHasErrors('amount');
        $this->spend(500, $this->shift->id)->assertSessionHasNoErrors();
        $this->spend(0.01, $this->shift->id)->assertSessionHasErrors('amount');
    }

    public function test_a_refund_is_limited_to_what_is_left_in_the_drawer(): void
    {
        $patient = $this->patient();
        $this->post("/patients/{$patient->id}/advances", ['amount' => 300, 'method' => 'card'])->assertSessionHasNoErrors();
        $this->spend(400, $this->shift->id)->assertSessionHasNoErrors();
        $this->actingAs($this->cashier);
        Cache::flush();

        $this->post("/patients/{$patient->id}/credit-refunds", ['amount' => 300, 'method' => 'cash'])->assertSessionHasErrors('amount');
        $this->post("/patients/{$patient->id}/credit-refunds", ['amount' => 100, 'method' => 'cash'])->assertSessionHasNoErrors();
    }

    public function test_the_date_is_not_before_the_shift_and_not_in_the_future(): void
    {
        $this->spend(100, $this->shift->id, ['expense_date' => '2026-11-01'])->assertSessionHasErrors('expense_date');
        Carbon::setTestNow('2026-11-03 00:30:00');                            // the shift passed midnight
        $this->spend(100, $this->shift->id, ['expense_date' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->spend(100, $this->shift->id, ['expense_date' => '2026-11-04'])->assertSessionHasErrors('expense_date');
    }

    public function test_one_shortage_can_be_explained_in_parts(): void
    {
        $this->spend(100, $this->shift->id)->assertSessionHasNoErrors();
        $this->close(50);                                                     // 350 short
        $this->spend(200, $this->shift->id)->assertSessionHasNoErrors();
        $this->spend(150, $this->shift->id)->assertSessionHasNoErrors();
        $this->assertBooks(4550, 0, 450);
        $this->spend(1, $this->shift->id)->assertSessionHasErrors('drawer');  // nothing left to explain
    }

    // ── voiding ─────────────────────────────────────────────────────────

    public function test_voided_while_the_shift_is_open_puts_the_money_back_in_the_drawer(): void
    {
        $this->spend(400, $this->shift->id);
        $this->void()->assertSessionHasNoErrors();
        $this->assertSame(500.0, PaymentService::totals($this->shift)['expected']);
        $this->close(500);
        $this->assertBooks(5000, 0, 0);
    }

    public function test_typed_400_for_40_and_corrected_after_closing_even_a_month_later(): void
    {
        $this->spend(400, $this->shift->id);
        $this->close(460);
        $this->assertBooks(4960, -360, 400);
        Carbon::setTestNow('2026-12-10 10:00:00');

        $this->void()->assertSessionHasErrors('money');                       // the drawer is closed: what happened to the money?
        $this->void('mistake')->assertSessionHasNoErrors();
        $this->assertBooks(4960, 40, 0, 'What was counted does not change.');
        $this->spend(40, $this->shift->id)->assertSessionHasNoErrors();
        $this->assertBooks(4960, 0, 40);
    }

    public function test_an_expense_that_never_happened_is_voided_after_closing(): void
    {
        $this->spend(400, $this->shift->id);
        $this->close(500);
        $this->void('mistake')->assertSessionHasNoErrors();
        $this->assertBooks(5000, 0, 0);
    }

    public function test_an_expense_on_a_shortage_is_voided_and_the_shortage_is_back(): void
    {
        $this->close(100);
        $this->spend(400, $this->shift->id);
        $this->void('mistake')->assertSessionHasNoErrors();
        $this->assertBooks(4600, 400, 0);
        $this->spend(400, $this->shift->id)->assertSessionHasNoErrors();
        $this->assertBooks(4600, 0, 400);
    }

    #[DataProvider('bothTimes')]
    public function test_the_money_came_back_to_the_safe_after_closing(bool $before): void
    {
        $before ? $this->spend(400, $this->shift->id) : null;
        $this->close(100);
        $before ?: $this->spend(400, $this->shift->id)->assertSessionHasNoErrors();

        $this->void('returned')->assertSessionHasNoErrors();
        $this->assertBooks(5000, 0, 0);
        $this->spend(400)->assertSessionHasNoErrors();                        // no shortage is left to ask about
    }

    public static function bothTimes(): array
    {
        return ['recorded before closing' => [true], 'recorded after closing' => [false]];
    }

    // ── who and where ───────────────────────────────────────────────────

    public function test_a_drawer_of_another_branch_or_clinic_is_refused(): void
    {
        $other = Branch::query()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'H2', 'is_active' => true]);
        $this->fund(1000, $other->id);
        $this->spend(100, $this->shift->id, ['branch_id' => $other->id])->assertSessionHasErrors('drawer');
        $this->spend(100, null, ['branch_id' => $other->id])->assertSessionHasNoErrors();     // no drawer is open there

        $pinned = $this->makeUser(UserRole::BranchManager, $this->company, ['branch_id' => $other->id]);
        $this->spend(100, $this->shift->id, [], $pinned)->assertSessionHasErrors('drawer');
        $this->get('/expenses')->assertInertia(fn (Assert $p) => $p->where('drawers', []));

        $foreign = $this->makeCompany(['currency' => 'EGP']);
        $theirs  = CashierShift::withoutGlobalScopes()->create(['company_id' => $foreign->id, 'branch_id' => null, 'number' => 'SH-X', 'series_ym' => 202611, 'seq' => 1,
            'cashier_id' => $this->makeUser(UserRole::Cashier, $foreign)->id, 'status' => 'open', 'opening_float' => 900, 'opened_at' => now()]);
        $this->spend(100, $theirs->id)->assertSessionHasErrors('drawer');
    }

    public function test_a_cashier_who_was_given_the_screen_uses_only_his_open_drawer_and_cannot_hide_a_shortage(): void
    {
        $with  = ['permissions' => ['cashier', 'expenses']];
        $this->cashier->update($with);
        $second = $this->makeUser(UserRole::Cashier, $this->company, $with);

        $this->actingAs($second)->get('/expenses')->assertInertia(fn (Assert $p) => $p->where('drawers', []));
        $this->spend(100, $this->shift->id, [], $second)->assertSessionHasErrors('drawer');
        $this->spend(100, null, [], $second)->assertSessionHasErrors('drawer');
        $this->spend(100, 'safe', [], $second)->assertSessionHasNoErrors();

        $this->actingAs($this->cashier)->get('/expenses')->assertInertia(fn (Assert $p) => $p->has('drawers', 1)->where('drawers.0.id', $this->shift->id)->where('drawers.0.left', 500));
        $this->spend(50, $this->shift->id, [], $this->cashier)->assertSessionHasNoErrors();
        $this->close(50);                                                     // 400 short
        $this->get('/expenses')->assertInertia(fn (Assert $p) => $p->where('drawers', []));
        $this->spend(400, $this->shift->id, [], $this->cashier)->assertSessionHasErrors('drawer');
        $this->spend(400, 'safe', [], $this->cashier)->assertSessionHasErrors('drawer');
        $this->spend(400, null, [], $this->cashier)->assertSessionHasErrors('drawer');
        $this->assertSame(400.0, $this->ledger('5910'));
        $this->spend(400, $this->shift->id)->assertSessionHasNoErrors();      // the manager may
    }

    public function test_only_a_manager_voids_an_expense_whose_shift_is_closed(): void
    {
        $this->cashier->update(['permissions' => ['cashier', 'expenses']]);
        $void = fn (string $money) => [$this->actingAs($this->cashier), Cache::flush(), $this->post('/expenses/'.Expense::query()->latest('id')->value('id').'/void', ['reason' => 'Mistake', 'money' => $money])][2];

        $this->spend(50, $this->shift->id, [], $this->cashier)->assertSessionHasNoErrors();
        $void('mistake')->assertSessionHasNoErrors();                         // his shift is still open
        $this->close(100);                                                    // 400 short
        $this->spend(400, $this->shift->id)->assertSessionHasNoErrors();

        $void('returned')->assertSessionHasErrors('reason');
        $void('mistake')->assertSessionHasErrors('reason');
        $this->assertBooks(4600, 0, 400);
        $this->void('mistake')->assertSessionHasNoErrors();                   // the manager may
    }

    public function test_an_old_shortage_asks_for_nothing_any_more(): void
    {
        $this->cashier->update(['permissions' => ['cashier', 'expenses']]);
        $this->close(495);                                                    // 5 short, on 2 November
        Carbon::setTestNow('2026-12-02 23:00:00');                            // the 30th day after
        $this->spend(10, 'safe', [], $this->cashier)->assertSessionHasErrors('drawer');
        $this->actingAs($this->manager)->get('/expenses')->assertInertia(fn (Assert $p) => $p->has('drawers', 1));

        Carbon::setTestNow('2026-12-03 08:00:00');
        $this->actingAs($this->manager)->get('/expenses')->assertInertia(fn (Assert $p) => $p->where('drawers', []));
        $this->spend(10, null, [], $this->cashier)->assertSessionHasNoErrors();
        $this->spend(5, $this->shift->id)->assertSessionHasErrors('drawer');
    }

    public function test_an_ordinary_expense_does_not_keep_an_old_shortage_alive(): void
    {
        $this->cashier->update(['permissions' => ['cashier', 'expenses']]);
        $this->spend(50, $this->shift->id)->assertSessionHasNoErrors();
        $this->close(445);                                                    // 5 short
        Carbon::setTestNow('2027-05-20 10:00:00');
        $this->spend(10, 'safe', [], $this->cashier)->assertSessionHasNoErrors();
        $this->spend(10)->assertSessionHasNoErrors();
    }

    public function test_a_colleague_does_not_void_an_expense_of_an_open_drawer(): void
    {
        $with = ['permissions' => ['cashier', 'expenses']];
        $this->cashier->update($with);
        $this->spend(400, $this->shift->id)->assertSessionHasNoErrors();
        $void = fn (User $by) => [$this->actingAs($by), Cache::flush(), $this->post('/expenses/'.Expense::query()->latest('id')->value('id').'/void', ['reason' => 'Mistake'])][2];

        $void($this->makeUser(UserRole::Cashier, $this->company, $with))->assertSessionHasErrors('reason');
        $this->assertSame(100.0, PaymentService::totals($this->shift)['expected']);
        $void($this->cashier)->assertSessionHasNoErrors();                    // his own open drawer
        $this->assertSame(500.0, PaymentService::totals($this->shift)['expected']);
    }

    public function test_the_activity_log_says_what_happened_to_the_money(): void
    {
        $this->spend(400, $this->shift->id);
        $this->close(100);
        $this->void('returned')->assertSessionHasNoErrors();
        $log = \App\Models\AuditLog::withoutGlobalScopes()->where('event', 'expense.voided')->latest('id')->firstOrFail();
        $this->assertEquals(['reason' => 'Mistake', 'shift' => $this->shift->number, 'money' => 'returned'], $log->properties);
    }

    /** @return array<string, array{float, float, float, float}> recorded before closing, counted, recorded after, what the list says is explained */
    public static function explained(): array
    {
        return ['a part' => [0, 100, 300, 300], 'more than the shortage' => [0, 150, 400, 350], 'a drawer that was over' => [400, 460, 40, 0]];
    }

    #[DataProvider('explained')]
    public function test_the_list_explains_no_more_than_the_shortage(float $before, float $counted, float $after, float $explained): void
    {
        $before ? $this->spend($before, $this->shift->id) : null;
        $this->close($counted);
        $before ? $this->void('mistake') : null;
        $this->spend($after, $this->shift->id)->assertSessionHasNoErrors();
        $this->actingAs($this->cashier)->get('/cashier')->assertInertia(fn (Assert $p) => $p->where('previous.0.explained', fn ($v) => (float) $v === $explained));
    }

    public function test_rent_is_paid_from_the_safe_after_a_supplier_took_cash_from_the_drawer(): void
    {
        $this->actingAs($this->manager);
        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Gloves Co']);
        $this->post('/bills', ['supplier_id' => $supplier->id, 'bill_date' => '2026-11-02', 'lines' => [['category_id' => $this->category(), 'description' => 'Gloves', 'amount' => 400]]])->assertSessionHasNoErrors();
        $this->post('/bills/'.SupplierBill::query()->value('id').'/pay', ['amount' => 400, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $this->spend(4500, 'safe')->assertSessionHasNoErrors();
        $this->assertSame(100.0, $this->ledger('1000'));
    }

    // ── what the screens get ────────────────────────────────────────────

    public function test_the_screens_say_which_drawer_paid(): void
    {
        $this->spend(100, $this->shift->id);
        $this->get('/expenses')->assertInertia(fn (Assert $p) => $p->where('expenses.data.0.shift', $this->shift->number)->where('expenses.data.0.drawer_closed', false)
            ->has('drawers', 1)->where('drawers.0', ['id' => $this->shift->id, 'branch_id' => $this->branch(), 'number' => $this->shift->number, 'cashier' => $this->cashier->name, 'open' => true, 'left' => 400, 'opened' => '2026-11-02']));
        $this->actingAs($this->cashier)->get('/cashier')->assertInertia(fn (Assert $p) => $p->where('shift.totals.expenses', 100)->where('shift.totals.expected', 400)->where('shift.totals.by_method.cash', 0));

        $this->close(100);                                                    // 300 short
        $this->spend(200, $this->shift->id);
        $this->get('/expenses')->assertInertia(fn (Assert $p) => $p->where('expenses.data.0.drawer_closed', true)->where('drawers.0.open', false)->where('drawers.0.left', 100));
        $this->get('/cashier')->assertInertia(fn (Assert $p) => $p->where('previous.0.variance', -300)->where('previous.0.explained', 200));
    }
}

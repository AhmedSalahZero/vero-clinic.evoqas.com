<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\MoneyMovement;
use App\Models\User;
use App\Models\YearClosing;
use App\Services\BooksCheck;
use App\Services\CashBalance;
use App\Services\ExpenseDrawer;
use App\Services\JournalService;
use App\Services\MoneyService;
use App\Services\PayablesService;
use App\Services\PaymentService;
use App\Services\StatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/**
 * Cash and bank: money moved between the two, the owner's money, and paying over what payroll held back.
 * On 1 October the clinic holds 30,000 in cash and 50,000 in the bank. Every trial balance here was worked out by hand.
 */
class MoneyMovementsTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    private const START = ['1000' => 30000, '1010' => 50000, '3000' => -80000];

    private User $owner;

    private User $cashier;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->main = Branch::query()->where('company_id', $this->company->id)->value('id');
        $this->entry('2026-10-01', ['1000' => 30000, '3000' => -30000]);
        $this->entry('2026-10-01', ['1010' => 50000, '3000' => -50000]);
        $this->cashier = $this->makeUser(UserRole::Cashier, $this->company);
        $this->owner   = $this->signIn(UserRole::Owner);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    // ── the stage ───────────────────────────────────────────────────────

    /** @param array<int|string, float|int> $lines account => debit, or credit with a minus */
    private function entry(string $date, array $lines, ?int $branch = null): JournalEntry
    {
        return JournalService::post($this->company->id, $date, 'Stage', array_map(fn ($code, $v) => ['account' => (string) $code, 'debit' => max(0, $v), 'credit' => max(0, -$v)], array_keys($lines), $lines), null, $branch ?? $this->main);
    }

    /** Salaries of 10,000: 1,100 insurance and 1,875 more from the clinic, 400 tax, 150 other deductions, 8,350 to the people. */
    private function payroll(string $date): JournalEntry
    {
        return $this->entry($date, ['5200' => 10000, '5210' => 1875, '2200' => -8350, '2210' => -2975, '2220' => -400, '2230' => -150]);
    }

    private function second(float $cash = 0): int
    {
        $id = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Dokki', 'code' => 'DOK'])->id;
        $cash ? $this->entry('2026-10-01', ['1000' => $cash, '3000' => -$cash], $id) : null;

        return $id;
    }

    private function move(string $kind, float $amount, array $over = [], ?User $by = null): MoneyMovement
    {
        $this->actingAs($by ??= $this->owner);

        return MoneyService::record($by, $over + ['kind' => $kind, 'amount' => $amount, 'moved_on' => today()->toDateString(), 'place' => 'bank', 'branch_id' => $this->main]);
    }

    private function void(MoneyMovement $m, ?string $money = null, ?User $by = null): MoneyMovement
    {
        $this->actingAs($by ??= $this->owner);

        return MoneyService::void($m, $by, 'Mistake', $money);
    }

    /** The cashier opens a drawer with 10,000 of the 30,000, so 20,000 stays in the safe. */
    private function drawer(float $float = 10000): CashierShift
    {
        $this->actingAs($this->cashier);

        return $this->openShift($float);
    }

    private function close(CashierShift $shift, float $counted): void
    {
        $this->actingAs($this->owner);
        Cache::flush();
        $this->post("/cashier/shifts/{$shift->id}/close", ['counted_cash' => $counted])->assertSessionHasNoErrors();
    }

    private function spend(float $net, CashierShift $shift)
    {
        PayablesService::ensureCategories($this->company->id);
        $this->actingAs($this->owner);
        Cache::flush();

        return $this->post('/expenses', ['expense_date' => today()->toDateString(), 'category_id' => ExpenseCategory::query()->where('company_id', $this->company->id)->where('account_code', '5310')->value('id'),
            'description' => 'Electricity', 'net' => $net, 'paid_from' => 'cash', 'drawer' => (string) $shift->id]);
    }

    /** Refused on this field, and nothing was saved. */
    private function refused(string $field, callable $work, ?string $text = null): void
    {
        $rows   = fn () => [MoneyMovement::withoutGlobalScopes()->get()->toArray(), DB::table('journal_entries')->count(), DB::table('journal_lines')->count()];
        $before = $rows();
        try {
            $work();
        } catch (ValidationException $e) {
            $this->assertSame([$field], array_keys($e->errors()));
            $text ? $this->assertSame($text, $e->errors()[$field][0]) : null;
            $this->assertSame($before, $rows(), 'Something was saved.');

            return;
        }
        $this->fail("Not refused on {$field}.");
    }

    private function forbidden(callable $work): void
    {
        $before = DB::table('journal_entries')->count();
        try {
            $work();
        } catch (HttpException $e) {
            $this->assertSame([403, $before], [$e->getStatusCode(), DB::table('journal_entries')->count()]);

            return;
        }
        $this->fail('Not forbidden.');
    }

    /** The whole trial balance, account => debits minus credits: these accounts and no other, and both sides are equal. */
    private function assertTrial(array $expected, string $why = ''): void
    {
        $rows = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.company_id', $this->company->id)
            ->groupBy('a.code')->orderBy('a.code')->selectRaw('a.code as code, sum(l.debit) as d, sum(l.credit) as c')->get();
        $now = $rows->mapWithKeys(fn ($r) => [$r->code => round((float) $r->d - (float) $r->c, 2)])->filter(fn ($v) => $v != 0)->all();
        $expected = array_filter(array_map('floatval', $expected));
        ksort($expected);

        $this->assertSame($expected, $now, $why);
        $this->assertSame(round((float) $rows->sum('d'), 2), round((float) $rows->sum('c'), 2), 'Debits and credits.');
        $this->assertSame([], collect(BooksCheck::run($this->company->id)['checks'])->where('ok', false)->values()->all());
        $this->assertTrue(StatementService::balance($this->company->id, today()->toDateString())['balanced']);
    }

    // ── the entries ─────────────────────────────────────────────────────

    /** @return array<string, array{string, string, float, array, array}> kind, place, amount, the lines, what changes in the trial balance */
    public static function kinds(): array
    {
        return [
            'cash to the bank'                => ['to_bank', 'cash', 9500, [['1000', 0.0, 9500.0], ['1010', 9500.0, 0.0]], ['1000' => 20500, '1010' => 59500]],
            'bank to cash'                    => ['to_cash', 'bank', 2000, [['1000', 2000.0, 0.0], ['1010', 0.0, 2000.0]], ['1000' => 32000, '1010' => 48000]],
            'the owner takes cash'            => ['owner_out', 'cash', 1000, [['1000', 0.0, 1000.0], ['3200', 1000.0, 0.0]], ['1000' => 29000, '3200' => 1000]],
            'the owner takes from the bank'   => ['owner_out', 'bank', 1000, [['1010', 0.0, 1000.0], ['3200', 1000.0, 0.0]], ['1010' => 49000, '3200' => 1000]],
            'the owner puts cash in'          => ['owner_in', 'cash', 700.25, [['1000', 700.25, 0.0], ['3100', 0.0, 700.25]], ['1000' => 30700.25, '3100' => -700.25]],
            'the owner puts it in the bank'   => ['owner_in', 'bank', 700.25, [['1010', 700.25, 0.0], ['3100', 0.0, 700.25]], ['1010' => 50700.25, '3100' => -700.25]],
            'insurance from the bank'         => ['insurance', 'bank', 2975, [['1010', 0.0, 2975.0], ['2210', 2975.0, 0.0]], ['1010' => 47025, '2210' => 0]],
            'insurance in cash'               => ['insurance', 'cash', 2975, [['1000', 0.0, 2975.0], ['2210', 2975.0, 0.0]], ['1000' => 27025, '2210' => 0]],
            'the tax on salaries, a part'     => ['salary_tax', 'bank', 150, [['1010', 0.0, 150.0], ['2220', 150.0, 0.0]], ['1010' => 49850, '2220' => -250]],
            'other deductions'                => ['deductions', 'bank', 150, [['1010', 0.0, 150.0], ['2230', 150.0, 0.0]], ['1010' => 49850, '2230' => 0]],
        ];
    }

    #[DataProvider('kinds')]
    public function test_every_kind_posts_its_two_lines_and_cancelling_takes_them_back(string $kind, string $place, float $amount, array $lines, array $change): void
    {
        $this->payroll('2026-10-31');
        $before = ['2200' => -8350, '2210' => -2975, '2220' => -400, '2230' => -150, '5200' => 10000, '5210' => 1875] + self::START;
        $this->assertTrial($before);

        $m = $this->move($kind, $amount, ['place' => $place, 'reference' => 'TT-1', 'note' => 'By hand']);

        $this->assertSame($lines, $this->linesOf($m->journal_entry_id));
        $entry = JournalEntry::query()->findOrFail($m->journal_entry_id);
        $this->assertSame([$this->main, '2026-11-02', MoneyMovement::class, $m->id], [$entry->branch_id, $entry->date->toDateString(), $entry->source_type, $entry->source_id]);
        $this->assertSame(['MV-2026-11-00001', $kind, $place, (string) number_format($amount, 2, '.', ''), 'posted', $this->main, $this->owner->id, 'TT-1', 'By hand', null],
            [$m->number, $m->kind, $m->place, $m->amount, $m->status, $m->branch_id, $m->created_by, $m->reference, $m->note, $m->shift_id]);
        $this->assertTrial($change + $before);

        $this->assertSame(['status' => 'voided', 'voided_by' => $this->owner->id, 'void_reason' => 'Mistake'], $this->void($m)->only(['status', 'voided_by', 'void_reason']));
        $this->assertTrial($before);
    }

    public function test_a_transfer_is_no_line_of_the_cash_flow_and_the_owners_money_is(): void
    {
        $flow = fn () => StatementService::cash($this->company->id, '2026-11-01', '2026-11-30', []);

        $this->move('to_bank', 9500);
        $this->move('to_cash', 300);
        $f = $flow();
        $lines = array_merge($f['operating']['lines'], $f['investing']['lines'], $f['financing']['lines']);
        $this->assertSame([], array_values(array_filter($lines, fn ($l) => (float) $l['amount'] !== 0.0)));
        $this->assertEquals([0, 80000, 80000], [$f['net_change'], $f['opening_cash'], $f['closing_cash']]);

        $this->move('owner_out', 1000);
        $this->move('owner_in', 400);
        $f = $flow();
        $this->assertEquals([-600, -600, true], [$f['financing']['total'], $f['net_change'], $f['reconciles']]);
        $this->assertEquals(0, StatementService::income($this->company->id, '2026-11-01', '2026-11-30', null)['net_profit']);
    }

    public function test_the_numbers_follow_the_month_of_the_movement(): void
    {
        $this->assertSame(['MV-2026-11-00001', 'MV-2026-10-00001', 'MV-2026-11-00002'], [$this->move('to_bank', 1)->number, $this->move('to_bank', 1, ['moved_on' => '2026-10-31'])->number, $this->move('to_bank', 1)->number]);
    }

    // ── what is refused ─────────────────────────────────────────────────

    public function test_cash_of_the_branch_is_the_limit(): void
    {
        $dokki = $this->second(5000);

        $this->refused('amount', fn () => $this->move('to_bank', 30000.01));
        $this->refused('amount', fn () => $this->move('to_bank', 5000.01, ['branch_id' => $dokki]));
        $m = $this->move('to_bank', 5000, ['branch_id' => $dokki]);
        $this->assertSame($dokki, JournalEntry::query()->findOrFail($m->journal_entry_id)->branch_id);
        $this->move('to_bank', 30000);
        $this->assertTrial(['1010' => 85000, '3000' => -85000]);
    }

    public function test_the_bank_is_shared_by_the_branches_and_is_the_limit(): void
    {
        $dokki = $this->second();
        $this->refused('amount', fn () => $this->move('to_cash', 50000.01, ['branch_id' => $dokki]));
        $this->refused('amount', fn () => $this->move('owner_out', 50000.01));
        $this->move('to_cash', 50000, ['branch_id' => $dokki]);
        $this->assertSame([$this->main => 30000.0, $dokki => 50000.0], ExpenseDrawer::safe($this->company->id, [$this->main, $dokki]));
    }

    public function test_an_older_date_may_not_push_a_later_day_below_zero(): void
    {
        $this->move('to_bank', 25000);
        $this->refused('amount', fn () => $this->move('to_bank', 5000.01, ['moved_on' => '2026-10-05']));
        $this->move('to_bank', 5000, ['moved_on' => '2026-10-05']);
        $this->refused('amount', fn () => $this->move('owner_out', 1, ['place' => 'cash', 'moved_on' => '2026-09-30']));   // before the first cash
    }

    public function test_the_future_a_closed_month_and_nothing_are_refused(): void
    {
        $this->refused('moved_on', fn () => $this->move('to_bank', 10, ['moved_on' => '2026-11-03']));
        $this->refused('amount', fn () => $this->move('to_bank', 0));
        $this->refused('amount', fn () => $this->move('to_bank', -10));
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);
        $this->refused('moved_on', fn () => $this->move('to_bank', 10, ['moved_on' => '2026-10-31']));
        $this->move('to_bank', 10);
    }

    // ── what payroll held back ──────────────────────────────────────────

    public function test_no_more_is_paid_over_than_is_owed(): void
    {
        $this->refused('amount', fn () => $this->move('insurance', 1), 'That is more than is owed. At most 0.00 can be paid.');
        $this->payroll('2026-10-31');
        $this->refused('amount', fn () => $this->move('insurance', 2975.01), 'That is more than is owed. At most 2,975.00 can be paid.');
        $this->refused('amount', fn () => $this->move('insurance', 2975, ['moved_on' => '2026-10-30']), 'That is more than is owed. At most 0.00 can be paid.');
        $this->assertSame([2975.0, 400.0, 150.0, 0.0], [MoneyService::owed($this->company->id, '2210'), MoneyService::owed($this->company->id, '2220'), MoneyService::owed($this->company->id, '2230'), MoneyService::owed($this->company->id, '2210', Carbon::parse('2026-10-30'))]);

        $this->move('insurance', 2975, ['moved_on' => '2026-10-31']);
        $this->refused('amount', fn () => $this->move('insurance', 0.01));
        $this->assertSame(0.0, MoneyService::owed($this->company->id, '2210'));
    }

    public function test_what_a_later_day_needs_is_not_paid_over_earlier(): void
    {
        $this->payroll('2026-10-31');
        $this->entry('2026-11-02', ['2210' => 1000, '5210' => -1000]);         // an adjustment
        $this->refused('amount', fn () => $this->move('insurance', 1975.01, ['moved_on' => '2026-11-01']), 'That is more than is owed. At most 1,975.00 can be paid.');
        $this->move('insurance', 1975, ['moved_on' => '2026-11-01']);
    }

    public function test_a_payroll_month_is_taken_back_only_while_its_deductions_are_still_owed(): void
    {
        $month = ['2210' => 2975.0, '2220' => 400.0, '2230' => 150.0];
        $end   = Carbon::parse('2026-12-31');
        $take  = fn () => MoneyService::assertStillOwed($this->company->id, $month, $end, 'reason');
        $text  = 'Not enough is owed on this account to take the month back. Cancel the payment or the adjustment first.';

        Carbon::setTestNow('2027-01-10 10:00:00');
        $december = $this->payroll('2026-12-31');
        $take();
        $paid = $this->move('insurance', 2975);
        $this->refused('reason', $take, $text);

        // cancelled five days later: the payment and its reversal are on two days, and neither of them counts
        Carbon::setTestNow('2027-01-15 10:00:00');
        $this->void($paid);
        $take();
        $again = $this->move('insurance', 2975, ['moved_on' => '2027-01-10']);
        $this->refused('reason', $take, $text);

        // taken back today and made again: what is owed on 31 December is there once
        $this->void($again);
        JournalService::reverse($december, 'Wrong month');
        $this->assertSame(0.0, MoneyService::owed($this->company->id, '2210', $end));
        $this->refused('amount', fn () => $this->move('insurance', 1, ['moved_on' => '2027-01-10']));
        $this->payroll('2026-12-31');
        $this->move('insurance', 2975, ['moved_on' => '2027-01-10']);
        $this->assertTrial(['1010' => 47025, '2200' => -8350, '2220' => -400, '2230' => -150, '5200' => 10000, '5210' => 1875] + self::START);
    }

    public function test_the_insurance_of_the_next_month_does_not_pay_for_the_one_before(): void
    {
        Carbon::setTestNow('2027-02-05 10:00:00');
        $this->payroll('2026-12-31');
        $this->move('insurance', 2975, ['moved_on' => '2027-01-10']);
        $this->payroll('2027-01-31');

        MoneyService::assertStillOwed($this->company->id, ['2210' => 2975.0], Carbon::parse('2027-01-31'), 'reason');
        $this->refused('reason', fn () => MoneyService::assertStillOwed($this->company->id, ['2210' => 2975.0], Carbon::parse('2026-12-31'), 'reason'));
    }

    // ── the drawer ──────────────────────────────────────────────────────

    public function test_cash_taken_from_an_open_drawer_is_not_missing_at_the_count(): void
    {
        $shift = $this->drawer();
        $this->assertSame([$this->main => 20000.0], ExpenseDrawer::safe($this->company->id, [$this->main]));

        $this->move('to_bank', 9500, ['drawer' => (string) $shift->id]);

        $t = PaymentService::totals($shift);
        $this->assertSame([500.0, 9500.0, 9500.0, 0.0], [$t['expected'], $t['moved'], $t['cash_out'], $t['expenses']]);
        $this->assertSame([$this->main => 20000.0], ExpenseDrawer::safe($this->company->id, [$this->main]));
        $this->close($shift, 500);
        $this->assertEquals(0, $shift->refresh()->variance);
        $this->assertTrial(['1000' => 20500, '1010' => 59500] + self::START);
    }

    /** The control of the test above: without the tie the 9,500 leaves the books twice. Recorded again on the shift, it is right. */
    public function test_the_safe_chosen_by_mistake_is_put_right_on_the_closed_shift(): void
    {
        $shift = $this->drawer();
        $wrong = $this->move('to_bank', 9500, ['drawer' => 'safe']);
        $this->assertSame([$this->main => 10500.0], ExpenseDrawer::safe($this->company->id, [$this->main]));
        $this->close($shift, 500);
        $this->assertTrial(['1000' => 11000, '1010' => 59500, '5910' => 9500] + self::START);

        $this->void($wrong);
        $this->move('to_bank', 9500, ['drawer' => (string) $shift->id]);
        $this->assertTrial(['1000' => 20500, '1010' => 59500] + self::START);
    }

    public function test_the_place_must_be_said_and_must_have_held_the_money(): void
    {
        $shift = $this->drawer();
        $from  = ['drawer' => (string) $shift->id];

        $this->refused('drawer', fn () => $this->move('to_bank', 100));
        $this->refused('drawer', fn () => $this->move('owner_out', 100, ['place' => 'cash']));
        $this->refused('drawer', fn () => $this->move('to_bank', 100, ['drawer' => '999999']));
        $this->refused('amount', fn () => $this->move('to_bank', 10000.01, $from));
        $this->refused('moved_on', fn () => $this->move('to_bank', 100, $from + ['moved_on' => '2026-11-01']));
        $this->move('to_bank', 10000, $from);

        // nothing leaves a drawer here, so nothing is asked
        foreach ([['to_cash', 'bank'], ['owner_in', 'cash'], ['owner_out', 'bank']] as [$kind, $place]) {
            $this->assertNull($this->move($kind, 100, ['place' => $place])->shift_id);
        }
    }

    public function test_a_shortage_is_explained_once_by_a_movement_or_by_an_expense(): void
    {
        $shift = $this->drawer();
        $this->close($shift, 500);
        $this->assertTrial(['1000' => 20500, '5910' => 9500] + self::START);

        $m = $this->move('to_bank', 5500, ['drawer' => (string) $shift->id]);
        $this->assertSame([['1010', 5500.0, 0.0], ['5910', 0.0, 5500.0]], $this->linesOf($m->journal_entry_id));
        $this->assertSame([$shift->id => 5500.0], ExpenseDrawer::explained($this->company->id));
        $this->assertSame(4000.0, ExpenseDrawer::choices($this->owner, [$this->main])[0]['left']);

        $this->spend(4000, $shift)->assertSessionHasNoErrors();
        $this->assertSame([$shift->id => 9500.0], ExpenseDrawer::explained($this->company->id));
        $this->assertTrial(['1000' => 20500, '1010' => 55500, '5310' => 4000] + self::START);

        $this->assertSame([], ExpenseDrawer::choices($this->owner, [$this->main]));
        $this->spend(1, $shift)->assertSessionHasErrors('drawer');
        $this->refused('drawer', fn () => $this->move('to_bank', 1, ['drawer' => (string) $shift->id]));
    }

    public function test_a_drawer_that_was_short_of_less_did_not_pay_this(): void
    {
        $shift = $this->drawer();
        $this->close($shift, 9900);                                           // 100 short
        $this->refused('amount', fn () => $this->move('to_bank', 200.01, ['drawer' => (string) $shift->id]));
        $this->move('to_bank', 100, ['drawer' => (string) $shift->id]);
        $this->assertTrial(['1000' => 29900, '1010' => 50100] + self::START);
    }

    public function test_only_the_movements_of_the_shift_count_in_its_drawer(): void
    {
        $shift = $this->drawer();
        $other = $this->makeUser(UserRole::Cashier, $this->company);
        $this->actingAs($other);
        $two = $this->openShift(3000);

        $this->move('to_bank', 1000, ['drawer' => (string) $two->id]);
        $gone = $this->move('to_bank', 700, ['drawer' => (string) $shift->id]);
        $this->void($gone);

        $this->assertSame([0.0, 10000.0, 1000.0, 2000.0], [PaymentService::totals($shift)['moved'], PaymentService::totals($shift)['expected'], PaymentService::totals($two)['moved'], PaymentService::totals($two)['expected']]);
        $this->assertSame([$this->main => 17000.0], ExpenseDrawer::safe($this->company->id, [$this->main]));
    }

    public function test_no_more_is_given_back_than_what_is_left_in_the_drawer(): void
    {
        $shift = $this->drawer();
        $patient = $this->patient();
        Cache::flush();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 300])->assertSessionHasNoErrors();
        $this->move('to_bank', 10200, ['drawer' => (string) $shift->id]);     // 100 is left in it, 20,000 in the safe

        $this->actingAs($this->cashier);
        Cache::flush();
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 100.01])->assertSessionHasErrors('amount');
        Cache::flush();
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 100])->assertSessionHasNoErrors();
    }

    // ── cancelling ──────────────────────────────────────────────────────

    public function test_cancelled_while_the_shift_is_open_the_drawer_holds_it_again(): void
    {
        $shift = $this->drawer();
        $this->void($this->move('to_bank', 9500, ['drawer' => (string) $shift->id]));
        $this->assertSame(10000.0, PaymentService::totals($shift)['expected']);
        $this->close($shift, 10000);
        $this->assertTrial(self::START);
    }

    /** @return array<string, array{bool, string, float, float}> taken before the shift was closed, the answer, cash, short */
    public static function answers(): array
    {
        return [
            'before, typed by mistake'  => [true, 'mistake', 20500, 9500], 'before, came back to the safe' => [true, 'returned', 30000, 0],
            'after, typed by mistake'   => [false, 'mistake', 20500, 9500], 'after, came back to the safe' => [false, 'returned', 30000, 0],
        ];
    }

    #[DataProvider('answers')]
    public function test_cancelled_after_the_shift_is_closed(bool $before, string $answer, float $cash, float $short): void
    {
        $shift = $this->drawer();
        $take  = fn () => $this->move('to_bank', 9500, ['drawer' => (string) $shift->id]);
        $m     = $before ? $take() : null;
        $this->close($shift, 500);
        $m   ??= $take();
        $this->assertTrial(['1000' => 20500, '1010' => 59500] + self::START);

        $this->refused('money', fn () => $this->void($m));
        $this->void($m, $answer);
        $this->assertTrial(['1000' => $cash, '5910' => $short] + self::START);
    }

    public function test_a_shortage_is_asked_about_again_after_its_movement_is_cancelled(): void
    {
        $shift = $this->drawer();
        $this->close($shift, 500);
        $m = $this->move('to_bank', 9500, ['drawer' => (string) $shift->id]);
        Carbon::setTestNow('2026-12-20 10:00:00');                            // more than 30 days after the closing
        $this->void($m, 'mistake');
        $this->assertSame([[$shift->id, 9500.0]], array_map(fn ($c) => [$c['id'], $c['left']], ExpenseDrawer::choices($this->owner, [$this->main])));
    }

    public function test_cancelled_once_and_not_when_its_month_is_closed(): void
    {
        $m = $this->move('to_bank', 100, ['moved_on' => '2026-10-20']);
        $n = $this->move('to_bank', 200, ['moved_on' => '2026-10-20']);
        $this->void($m);
        $this->refused('reason', fn () => $this->void($m), 'This was already voided.');
        $this->assertSame('2026-11-02', JournalEntry::query()->where('reverses_id', $m->journal_entry_id)->firstOrFail()->date->toDateString());

        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);
        $this->refused('reason', fn () => $this->void($n));
        $this->assertSame('posted', $n->refresh()->status);
    }

    /** @return array<string, array{string, string, string, float}> the movement, its place, how the money was used up, how much */
    public static function used(): array
    {
        return [
            'carried to the bank, and the bank is empty'     => ['to_bank', 'cash', 'bank', 50500],
            'drawn from the bank, and the cash is gone'      => ['to_cash', 'bank', 'cash', 30500],
            'put in the bank by the owner, and spent'        => ['owner_in', 'bank', 'bank', 50500],
            'put in cash by the owner, and spent'            => ['owner_in', 'cash', 'cash', 30500],
        ];
    }

    #[DataProvider('used')]
    public function test_money_that_was_spent_is_not_taken_back(string $kind, string $place, string $spentFrom, float $spent): void
    {
        $m = $this->move($kind, 1000, ['place' => $place]);
        $s = $this->move('owner_out', $spent, ['place' => $spentFrom]);       // 500 of the 1,000 is left
        $this->refused('reason', fn () => $this->void($m));
        $this->void($s);
        $this->void($m);
        $this->assertTrial(self::START);
    }

    // ── who ─────────────────────────────────────────────────────────────

    public function test_a_branch_manager_moves_only_between_the_cash_of_his_branch_and_the_bank(): void
    {
        $dokki   = $this->second(5000);
        $manager = $this->makeUser(UserRole::BranchManager, $this->company, ['branch_id' => $dokki]);
        $this->payroll('2026-10-31');
        $here = ['branch_id' => $dokki];

        foreach (['owner_out', 'owner_in', 'insurance', 'salary_tax', 'deductions'] as $kind) {
            $this->forbidden(fn () => $this->move($kind, 10, $here, $manager));
        }
        $this->forbidden(fn () => $this->move('to_bank', 10, [], $manager));   // the main branch
        $own = $this->move('to_bank', 100, $here, $manager);
        $this->move('to_cash', 50, $here, $manager);

        // what the owner recorded: his money in the manager's branch, and a deposit of the other branch
        $taken = $this->move('owner_out', 10, $here + ['place' => 'cash']);
        $main  = $this->move('to_bank', 10);
        $this->forbidden(fn () => $this->void($taken, null, $manager));
        $this->forbidden(fn () => $this->void($main, null, $manager));

        $this->actingAs($manager);
        $this->assertSame(['to_bank', 'to_cash'], MoneyService::visible($manager)->orderBy('id')->pluck('kind')->all());
        $this->assertSame('voided', $this->void($own, null, $manager)->status);

        $accountant = $this->makeUser(UserRole::Accountant, $this->company);
        $this->actingAs($accountant);
        $this->assertSame(4, MoneyService::visible($accountant)->count());
        $this->move('salary_tax', 400, [], $accountant);
    }

    public function test_a_manager_without_a_branch_works_in_all_of_them_with_the_same_two_kinds(): void
    {
        $dokki   = $this->second(5000);
        $manager = $this->makeUser(UserRole::BranchManager, $this->company, ['branch_id' => null]);
        $this->move('to_bank', 10, [], $manager);
        $this->move('to_bank', 10, ['branch_id' => $dokki], $manager);
        $this->forbidden(fn () => $this->move('owner_out', 10, [], $manager));
        $this->assertSame(2, MoneyService::visible($manager)->count());
    }

    /** The owner may give the screen to a cashier: he moves cash of his own open drawer, and does not clear a shortage of his own. */
    public function test_a_cashier_who_has_the_screen_uses_only_his_own_open_drawer(): void
    {
        $shift = $this->drawer();
        $from  = ['drawer' => (string) $shift->id];
        $other = $this->makeUser(UserRole::Cashier, $this->company);

        $m = $this->move('to_bank', 100, $from, $this->cashier);
        $this->refused('drawer', fn () => $this->move('to_bank', 100, $from, $other));
        $this->refused('reason', fn () => $this->void($m, null, $other));
        $this->close($shift, 9000);                                           // 900 short
        $this->refused('drawer', fn () => $this->move('to_bank', 900, $from, $this->cashier));
        $this->refused('reason', fn () => $this->void($m, 'returned', $this->cashier));
    }

    public function test_another_clinic_is_not_seen_and_does_not_count(): void
    {
        $this->payroll('2026-10-31');
        $this->move('to_bank', 100);
        $mine = $this->company;

        $this->company = $this->makeCompany(['currency' => 'EGP']);
        $stranger = $this->signIn(UserRole::Owner);
        $this->assertSame([0, 0.0, []], [MoneyService::visible($stranger)->count(), MoneyService::owed($this->company->id, '2210'), ExpenseDrawer::explained($this->company->id)]);
        $this->assertSame(2975.0, MoneyService::owed($mine->id, '2210'));
    }

    // ── a drawer counted in one month and the money moved in another ────

    public static function months(): array
    {
        return [
            'one month'                         => ['2026-11-28', '2026-11-29', '2026-11-29', 1],
            'recorded the next morning'         => ['2026-11-30', '2026-11-30', '2026-12-01', 2],
            'counted the day after the deposit' => ['2026-11-30', '2026-12-01', '2026-11-30', 2],
        ];
    }

    /** 5,000 in the drawer, 4,000 of it went to the bank and was recorded only after the count. No month wins or loses by it. */
    #[DataProvider('months')]
    public function test_a_deposit_is_no_profit_and_no_loss_of_any_month(string $opened, string $counted, string $moved, int $entries): void
    {
        $profit = fn (string $m, string $end) => (float) StatementService::income($this->company->id, "$m-01", "$m-$end", null)['net_profit'];
        $is     = fn () => [$profit('2026-11', '30'), $profit('2026-12', '31'), $this->balanceOf('1000'), $this->balanceOf('1010')];

        Carbon::setTestNow("$opened 10:00:00");
        $shift = $this->drawer(5000);
        Carbon::setTestNow("$counted 11:00:00");
        $this->close($shift, 1000);
        $short = $is();
        Carbon::setTestNow(max($counted, $moved).' 12:00:00');

        foreach ([1, 2] as $time) {                                                // the shortage may be explained again after a void
            $m = $this->move('to_bank', 4000, ['moved_on' => $moved, 'drawer' => (string) $shift->id]);
            $this->assertSame([0.0, 0.0, 26000.0, 54000.0], $is());
            $this->assertSame($entries, JournalEntry::query()->where('source_type', MoneyMovement::class)->where('source_id', $m->id)->count());
            $this->assertSame([], collect(ExpenseDrawer::choices($this->owner, [$this->main]))->where('id', $shift->id)->all(), 'nothing is missing any more');

            $this->void($m, 'mistake');
            $this->assertSame([$short[2], $short[3]], [$is()[2], $is()[3]]);
            $this->assertSame(4000.0, collect(ExpenseDrawer::choices($this->owner, [$this->main]))->firstWhere('id', $shift->id)['left']);
        }
        $this->void($this->move('to_bank', 4000, ['moved_on' => $moved, 'drawer' => (string) $shift->id]), 'returned');
        $this->assertSame([0.0, 0.0, 30000.0, 50000.0], $is(), 'the money is in the safe again: nobody lost it and nobody won it');
    }

    public function test_a_deposit_voided_as_a_mistake_on_a_later_day_never_left_the_cash(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $shift = $this->drawer(5000);
        $this->close($shift, 1000);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $m = $this->move('to_bank', 4000, ['moved_on' => '2026-12-01', 'drawer' => (string) $shift->id]);
        Carbon::setTestNow('2027-01-05 12:00:00');
        $this->void($m, 'mistake');

        $on = fn (string $code, string $day) => (float) JournalEntry::query()->join('journal_lines as l', 'l.journal_entry_id', '=', 'journal_entries.id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.code', $code)->where('journal_entries.date', '<=', $day)->selectRaw('sum(l.debit) - sum(l.credit) as b')->value('b');
        foreach (['2026-11-30', '2026-12-15', '2027-01-05'] as $day) {
            $this->assertSame([26000.0, 50000.0, 4000.0], [$on('1000', $day), $on('1010', $day), $on('5910', $day)], $day);
        }
    }

    /** A year may be closed while its December is still open. What was reported for it does not move by itself. */
    #[DataProvider('years')]
    public function test_a_movement_of_january_does_not_change_a_closed_year(bool $closed, int $entries): void
    {
        Carbon::setTestNow('2026-12-31 10:00:00');
        $shift = $this->drawer(5000);
        $this->close($shift, 1000);
        Carbon::setTestNow('2027-01-04 12:00:00');
        $year = fn () => (float) StatementService::income($this->company->id, '2026-01-01', '2026-12-31', null)['net_profit'];
        $was  = $year();
        if ($closed) {
            YearClosing::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'year' => 2026, 'profit' => $was, 'status' => 'closed', 'closed_at' => now(), 'closed_by' => $this->owner->id]);
        }

        $m = $this->move('to_bank', 4000, ['moved_on' => '2027-01-04', 'drawer' => (string) $shift->id]);
        $this->assertSame($closed ? $was : $was + 4000, $year());
        $this->assertSame($entries, JournalEntry::query()->where('source_type', MoneyMovement::class)->where('source_id', $m->id)->count());
    }

    public static function years(): array
    {
        return ['the year is open' => [false, 2], 'the year is closed' => [true, 1]];
    }

    public function test_cancelling_says_that_the_month_of_the_count_was_closed_since(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $shift = $this->drawer(5000);
        $this->close($shift, 1000);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $m = $this->move('to_bank', 4000, ['moved_on' => '2026-12-01', 'drawer' => (string) $shift->id]);
        $november = AccountingPeriod::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'status' => 'closed']);

        $this->refused('reason', fn () => $this->void($m, 'mistake'), __('ui.mv_count_closed', ['month' => '2026-11']));
        $this->assertSame('posted', $m->fresh()->status);

        $november->update(['status' => 'open']);
        $this->assertSame('voided', $this->void($m->fresh(), 'mistake')->status);
    }

    public function test_when_the_month_of_the_count_is_closed_the_shortage_is_put_right_on_the_day_of_the_movement(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $shift = $this->drawer(5000);
        $this->close($shift, 1000);
        Carbon::setTestNow('2026-12-01 12:00:00');
        AccountingPeriod::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'status' => 'closed']);

        $m = $this->move('to_bank', 4000, ['moved_on' => '2026-12-01', 'drawer' => (string) $shift->id]);
        $this->assertSame(['2026-12-01'], JournalEntry::query()->where('source_type', MoneyMovement::class)->where('source_id', $m->id)->get()->map(fn ($e) => $e->date->toDateString())->all());
        $this->assertSame([26000.0, 54000.0], [$this->balanceOf('1000'), $this->balanceOf('1010')]);
    }

    private function balanceOf(string $code): float
    {
        return round(CashBalance::ledger($this->company->id, null, $code), 2);
    }
}

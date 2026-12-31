<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\JournalService;
use App\Services\PayablesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 6, step 3 — expenses paid at once: what is posted, who may, and that cash and bank never go below zero. */
class ExpensesTest extends TestCase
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

    /** Puts money in the drawer (cash) or the bank on a given day, from the owners. */
    protected function fund(string $to, float $amount, string $date = '2026-10-01'): void
    {
        JournalService::post($this->company->id, $date, 'Test funds', [
            ['account' => $to === 'cash' ? '1000' : '1010', 'debit' => $amount, 'credit' => 0],
            ['account' => '3000', 'debit' => 0, 'credit' => $amount],
        ], null, $this->branch());
    }

    private function category(string $code = '5300'): int
    {
        return ExpenseCategory::query()->where('company_id', $this->company->id)->where('account_code', $code)->value('id');
    }

    private function spend(array $over = [])
    {
        return $this->post('/expenses', array_merge([
            'expense_date' => '2026-11-02', 'category_id' => $this->category(), 'description' => 'November rent', 'net' => 1000, 'vat' => false, 'paid_from' => 'cash',
        ], $over));
    }

    public function test_an_expense_from_the_drawer_posts_rent_against_cash(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);

        $this->spend()->assertSessionHasNoErrors();

        $e = Expense::query()->firstOrFail();
        $this->assertSame('posted', $e->status);
        $this->assertMatchesRegularExpression('/^EX-2026-11-\d{5}$/', $e->number);
        $this->assertSame([['1000', 0.0, 1000.0], ['5300', 1000.0, 0.0]], $this->linesOf($e->journal_entry_id));
        $this->assertEqualsWithDelta(4000, $this->ledger('1000'), 0.001);
    }

    public function test_vat_is_a_debit_on_the_vat_we_can_claim_and_is_paid_with_the_expense(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 5000);

        $this->spend(['net' => 200, 'vat' => true, 'paid_from' => 'bank', 'category_id' => $this->category('5310')])->assertSessionHasNoErrors();

        $e = Expense::query()->firstOrFail();
        $this->assertEqualsWithDelta(28, (float) $e->vat, 0.001);
        $this->assertEqualsWithDelta(228, (float) $e->total, 0.001);
        $this->assertSame([['1010', 0.0, 228.0], ['1150', 28.0, 0.0], ['5310', 200.0, 0.0]], $this->linesOf($e->journal_entry_id));
    }

    public function test_cash_can_never_go_negative(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 500);

        $this->spend(['net' => 500.01])->assertSessionHasErrors('amount');
        $this->assertSame(0, Expense::query()->count());

        $this->spend(['net' => 500])->assertSessionHasNoErrors();      // exactly what is there is allowed
        $this->assertEqualsWithDelta(0, $this->ledger('1000'), 0.001);
        $this->spend(['net' => 1])->assertSessionHasErrors('amount');
    }

    public function test_the_bank_can_never_go_negative(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 100);

        $this->spend(['net' => 150, 'paid_from' => 'bank'])->assertSessionHasErrors('amount');
        $this->assertEqualsWithDelta(100, $this->ledger('1010'), 0.001);
    }

    public function test_the_vat_counts_toward_what_must_be_available(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 110);

        $this->spend(['net' => 100, 'vat' => true])->assertSessionHasErrors('amount');   // 114 needed
    }

    public function test_a_backdated_expense_may_not_make_a_later_day_negative(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 1000, '2026-10-01');
        $this->spend(['expense_date' => '2026-10-20', 'net' => 900])->assertSessionHasNoErrors();   // leaves 100 from 20 Oct

        // On 5 Oct there are 1000, so 200 looks fine that day — but it would leave 20 Oct at -100.
        $this->spend(['expense_date' => '2026-10-05', 'net' => 200])->assertSessionHasErrors('amount');
        $this->spend(['expense_date' => '2026-10-05', 'net' => 100])->assertSessionHasNoErrors();
    }

    public function test_cash_is_counted_per_branch_drawer_and_bank_for_the_whole_clinic(): void
    {
        $this->signIn(UserRole::Owner);
        $second = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Second', 'code' => 'SEC']);
        $this->fund('cash', 1000);           // the main drawer only

        $this->spend(['net' => 300, 'branch_id' => $second->id])->assertSessionHasErrors('amount');
        $this->spend(['net' => 300, 'branch_id' => $this->branch()])->assertSessionHasNoErrors();
    }

    public function test_the_future_and_closed_months_are_refused(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);

        $this->spend(['expense_date' => '2026-11-03'])->assertSessionHasErrors('expense_date');

        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);
        $this->spend(['expense_date' => '2026-10-15'])->assertSessionHasErrors('expense_date');
        $this->assertSame(0, Expense::query()->count());
    }

    public function test_voiding_reverses_it_today_with_a_reason_and_frees_the_cash(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 1000);
        $this->spend(['expense_date' => '2026-10-20', 'net' => 400])->assertSessionHasNoErrors();
        $e = Expense::query()->firstOrFail();

        $this->post("/expenses/{$e->id}/void", ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->post("/expenses/{$e->id}/void", ['reason' => 'Entered twice'])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('voided', $e->status);
        $this->assertSame('Entered twice', $e->void_reason);
        $this->assertEqualsWithDelta(1000, $this->ledger('1000'), 0.001);
        $this->assertEqualsWithDelta(0, $this->ledger('5300'), 0.001);
        $reversal = \App\Models\JournalEntry::withoutGlobalScopes()->where('reverses_id', $e->journal_entry_id)->firstOrFail();
        $this->assertSame('2026-11-02', $reversal->date->toDateString());      // dated the day of the correction

        $this->post("/expenses/{$e->id}/void", ['reason' => 'Again please'])->assertSessionHasErrors('reason');
    }

    public function test_categories_belong_to_the_owner_and_accountant_and_must_point_to_an_expense_account(): void
    {
        $this->signIn(UserRole::BranchManager);
        $this->post('/expense-categories', ['name' => 'Security', 'account_code' => '5300'])->assertForbidden();

        $this->signIn(UserRole::Accountant);
        $this->post('/expense-categories', ['name' => 'Security', 'account_code' => '5300'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('expense_categories', ['company_id' => $this->company->id, 'name' => 'Security', 'account_code' => '5300']);
        \Illuminate\Support\Facades\Cache::flush();   // the double-click guard would swallow an identical repeat
        $this->post('/expense-categories', ['name' => 'Security', 'account_code' => '5300'])->assertSessionHasErrors('name');
        $this->post('/expense-categories', ['name' => 'Bad', 'account_code' => '1000'])->assertSessionHasErrors('account_code');
    }

    public function test_who_may_open_the_page(): void
    {
        foreach ([UserRole::Owner, UserRole::Accountant, UserRole::BranchManager] as $role) {
            $this->signIn($role);
            $this->get('/expenses')->assertOk();
        }
        foreach ([UserRole::Doctor, UserRole::Receptionist, UserRole::Cashier] as $role) {
            $this->signIn($role);
            $this->get('/expenses')->assertForbidden();
        }
    }

    public function test_a_receipt_can_be_attached_and_downloaded_and_is_private_to_the_clinic(): void
    {
        Storage::fake('local');
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);

        $this->spend(['receipt' => UploadedFile::fake()->image('r.jpg')])->assertSessionHasNoErrors();
        $e = Expense::query()->firstOrFail();
        $this->get("/expenses/{$e->id}/receipt")->assertOk();

        $this->spend(['receipt' => UploadedFile::fake()->create('r.exe', 10)])->assertSessionHasErrors('receipt');

        $other = $this->makeCompany(['currency' => 'EGP']);
        $this->actingAs($this->makeUser(UserRole::Owner, $other));
        $this->get("/expenses/{$e->id}/receipt")->assertNotFound();
    }

    public function test_an_expense_of_another_clinic_cannot_be_voided(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);
        $this->spend()->assertSessionHasNoErrors();
        $e = Expense::query()->firstOrFail();

        $other = $this->makeCompany(['currency' => 'EGP']);
        $this->actingAs($this->makeUser(UserRole::Owner, $other));
        $this->post("/expenses/{$e->id}/void", ['reason' => 'Not yours'])->assertNotFound();
        $this->assertSame('posted', $e->fresh()->status);
    }

    public function test_the_audit_trail_records_it(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);
        $this->spend()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['event' => 'expense.recorded', 'company_id' => $this->company->id]);
    }

    public function test_the_books_check_still_agrees_after_expenses(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);
        $this->spend()->assertSessionHasNoErrors();
        $this->assertTrue(\App\Services\BooksCheck::run($this->company->id)['all_ok']);
    }

    public function test_the_cash_tile_is_of_all_branches_until_one_is_picked(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 4000);
        $this->get('/expenses')->assertInertia(fn ($p) => $p->where('all_branches', false)->where('balances.cash', 4000));       // one branch

        foreach (['DOK' => 9500, 'HEL' => 274.5] as $code => $cash) {
            $id = Branch::factory()->create(['company_id' => $this->company->id, 'name' => $code, 'code' => $code])->id;
            JournalService::post($this->company->id, '2026-10-01', 'Test funds', [['account' => '1000', 'debit' => $cash, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => $cash]], null, $id);
        }
        $this->get('/expenses')->assertInertia(fn ($p) => $p->where('all_branches', true)->where('balances.cash', 13774.5));
        $this->withSession(['branch_id' => $id])->get('/expenses')->assertInertia(fn ($p) => $p->where('all_branches', false)->where('balances.cash', 274.5));

        $this->actingAs($this->makeUser(UserRole::BranchManager, $this->company, ['branch_id' => $this->branch()]));
        $this->withSession(['branch_id' => 0])->get('/expenses')->assertInertia(fn ($p) => $p->where('all_branches', false)->where('balances.cash', 4000));
    }
}

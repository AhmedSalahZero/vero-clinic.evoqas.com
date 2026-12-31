<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\StatementIssue;
use App\Services\JournalService;
use App\Services\StatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 6, step 4 — the three statements agree with the books and with each other, and "Issue statements" keeps the pack as issued. */
class StatementsTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    private int $main;
    private int $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->main   = Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
        $this->second = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Second', 'code' => 'SEC'])->id;
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function post_(string $date, string $dr, string $cr, float $amount, ?int $branch = null, bool $opening = false): void
    {
        JournalService::post($this->company->id, $date, 'Test', [
            ['account' => $dr, 'debit' => $amount, 'credit' => 0], ['account' => $cr, 'debit' => 0, 'credit' => $amount],
        ], null, $branch ?? $this->main, null, 'date', null, null, $opening);
    }

    /** The books of the answer sheet in this test (see the comments for the figures). */
    private function books(): void
    {
        $this->post_('2025-10-10', '1000', '4010', 1000);          // last year's revenue
        $this->post_('2026-01-02', '1010', '3000', 10000);         // the owners put money in
        $this->post_('2026-10-10', '1000', '4010', 5000);          // consultation revenue, main
        $this->post_('2026-10-12', '1100', '4020', 2000, $this->second);   // procedures revenue, second branch (on credit)
        $this->post_('2026-10-13', '4090', '1100', 500, $this->second);    // a discount
        $this->post_('2026-10-15', '5300', '1010', 1000);          // rent paid from the bank
        $this->post_('2026-10-16', '5100', '2010', 300);           // doctors' commission owed
        $this->post_('2026-10-20', '1300', '1010', 4000);          // equipment bought
    }

    private function pack(array $o = []): array
    {
        return StatementService::pack($this->company, $o['from'] ?? '2026-10-01', $o['to'] ?? '2026-10-31', $o['branch'] ?? null, $o['compare'] ?? true);
    }

    public function test_profit_and_loss_for_the_month_matches_the_sheet(): void
    {
        $this->books();
        $i = $this->pack()['income']['current'];

        $this->assertEqualsWithDelta(7000, $i['revenue']['total'], 0.001);
        $this->assertEqualsWithDelta(500, $i['discounts']['total'], 0.001);
        $this->assertEqualsWithDelta(6500, $i['net_revenue'], 0.001);
        $this->assertEqualsWithDelta(300, $i['cost']['total'], 0.001);      // commissions are above gross profit
        $this->assertEqualsWithDelta(6200, $i['gross_profit'], 0.001);
        $this->assertEqualsWithDelta(1000, $i['opex']['total'], 0.001);
        $this->assertEqualsWithDelta(5200, $i['net_profit'], 0.001);
    }

    public function test_one_branch_sees_only_its_own_profit(): void
    {
        $this->books();
        $i = $this->pack(['branch' => $this->main])['income']['current'];

        $this->assertEqualsWithDelta(5000, $i['revenue']['total'], 0.001);
        $this->assertEqualsWithDelta(0, $i['discounts']['total'], 0.001);
        $this->assertEqualsWithDelta(3700, $i['net_profit'], 0.001);

        $s = $this->pack(['branch' => $this->second])['income']['current'];
        $this->assertEqualsWithDelta(1500, $s['net_profit'], 0.001);
        $this->assertEqualsWithDelta(5200, $i['net_profit'] + $s['net_profit'], 0.001);   // branches add up to the clinic
    }

    public function test_the_same_period_last_year_is_beside_it(): void
    {
        $this->books();
        $p = $this->pack();

        $this->assertEqualsWithDelta(1000, $p['income']['prior']['net_profit'], 0.001);
        $line = collect($p['income']['current']['revenue']['lines'])->firstWhere('code', '4010');
        $this->assertEqualsWithDelta(5000, $line['amount'], 0.001);
        $this->assertEqualsWithDelta(1000, $line['prior'], 0.001);
        $this->assertNull($this->pack(['compare' => false])['income']['prior']);
    }

    public function test_what_we_own_and_owe_balances_and_follows_the_sheet(): void
    {
        $this->books();
        $b = $this->pack()['balance']['current'];

        $this->assertEqualsWithDelta(16500, $b['assets'], 0.001);
        $this->assertEqualsWithDelta(300, $b['liabilities'], 0.001);
        $this->assertEqualsWithDelta(5200, $b['current_profit'], 0.001);
        $this->assertEqualsWithDelta(1000, collect($b['equity']['lines'])->firstWhere('code', '3900')['amount'], 0.001);   // last year's profit kept
        $this->assertEqualsWithDelta(16200, $b['equity_total'], 0.001);
        $this->assertTrue($b['balanced']);
    }

    public function test_the_year_end_comparison_is_the_balance_sheet_on_31_december(): void
    {
        $this->books();
        $p = $this->pack();

        $this->assertSame('2025-12-31', $p['balance']['prior_as_of']);
        $this->assertEqualsWithDelta(1000, $p['balance']['prior']['assets'], 0.001);
        $this->assertTrue($p['balance']['prior']['balanced']);
    }

    public function test_cash_flow_ties_to_the_change_in_cash_and_bank(): void
    {
        $this->books();
        $c = $this->pack()['cash'];

        $this->assertEqualsWithDelta(11000, $c['opening_cash'], 0.001);
        $this->assertEqualsWithDelta(11000, $c['closing_cash'], 0.001);
        $this->assertEqualsWithDelta(-4000, $c['investing']['total'], 0.001);
        $this->assertEqualsWithDelta(0, $c['financing']['total'], 0.001);
        $this->assertEqualsWithDelta(0, $c['operating']['total'] + $c['investing']['total'] + $c['financing']['total'] - $c['net_change'], 0.001);
        $this->assertTrue($c['reconciles']);
    }

    public function test_opening_balances_are_the_starting_position_not_a_cash_movement(): void
    {
        $this->books();
        $this->post_('2026-10-05', '1000', '3000', 3000, null, true);     // an opening balance dated inside the month

        $c = $this->pack()['cash'];
        $this->assertEqualsWithDelta(14000, $c['opening_cash'], 0.001);
        $this->assertEqualsWithDelta(0, $c['net_change'], 0.001);
        $this->assertEqualsWithDelta(0, $c['financing']['total'], 0.001);
        $this->assertTrue($c['reconciles']);
    }

    public function test_a_whole_year_agrees_with_the_trial_balance_and_with_itself(): void
    {
        $this->books();
        $p = $this->pack(['from' => '2026-01-01', 'to' => '2026-12-31']);

        $this->assertEqualsWithDelta(5200, $p['income']['current']['net_profit'], 0.001);
        $this->assertTrue($p['balance']['current']['balanced']);
        $this->assertTrue($p['cash']['reconciles']);
        $this->assertEqualsWithDelta($p['cash']['closing_cash'], $this->ledger('1000') + $this->ledger('1010'), 0.001);
        // profit = what the trial balance shows on income and expense accounts
        $pl = collect(['4010', '4020', '4090', '5300', '5100'])->sum(fn ($c) => $this->ledger($c));
        $this->assertEqualsWithDelta(6200, -$pl, 0.001);    // all years: last year's 1,000 plus this year's 5,200
    }

    public function test_a_period_is_a_draft_until_every_month_in_it_is_closed(): void
    {
        $this->books();
        $this->assertFalse($this->pack()['is_final']);

        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);
        $this->assertTrue($this->pack()['is_final']);
        $this->assertFalse($this->pack(['from' => '2026-09-01'])['is_final']);
    }

    public function test_the_page_opens_for_owner_accountant_and_auditor_only(): void
    {
        foreach ([UserRole::Owner, UserRole::Accountant, UserRole::Auditor] as $role) {
            $this->signIn($role);
            $this->get('/statements')->assertOk()->assertInertia(fn ($p) => $p->component('Statements/Index'));
        }
        foreach ([UserRole::Doctor, UserRole::Receptionist, UserRole::Cashier, UserRole::BranchManager] as $role) {
            $this->signIn($role);
            $this->get('/statements')->assertForbidden();
            $this->get('/statements/issue')->assertForbidden();
        }
    }

    public function test_the_page_carries_the_period_the_branch_and_the_comparison_asked_for(): void
    {
        $this->books();
        $this->signIn(UserRole::Owner);

        $this->get("/statements?from=2026-10-01&to=2026-10-31&branch={$this->main}&compare=0&tab=bs")->assertOk()->assertInertia(fn ($p) => $p
            ->where('filters.tab', 'bs')->where('filters.compare', false)
            ->where('pack.income.current.net_profit', fn ($v) => abs($v - 3700) < 0.001)
            ->where('pack.income.prior', null));
    }

    public function test_nonsense_dates_and_a_reversed_range_are_handled_quietly(): void
    {
        $this->signIn(UserRole::Owner);

        $this->get('/statements?from=banana&to=2026-10-31')->assertOk();
        $this->get('/statements?from=2026-10-31&to=2026-10-01')->assertOk()->assertInertia(fn ($p) => $p->where('filters.from', '2026-10-01')->where('filters.to', '2026-10-31'));
        $this->get('/statements?from=1990-01-01&to=2026-10-31')->assertOk();
    }

    public function test_issuing_keeps_a_numbered_pack_stamped_draft_and_in_the_audit_trail(): void
    {
        $this->books();
        $user = $this->signIn(UserRole::Accountant);

        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31', 'compare' => true])->assertSessionHasNoErrors();

        $i = StatementIssue::query()->firstOrFail();
        $this->assertSame('ST-2026-11-00001', $i->number);
        $this->assertTrue($i->is_draft);
        $this->assertSame($user->name, $i->prepared_by);
        $this->assertSame('EGP', $i->currency);
        $this->assertEqualsWithDelta(5200, $i->data['income']['current']['net_profit'], 0.001);
        $this->assertDatabaseHas('audit_logs', ['event' => 'statements.issued', 'company_id' => $this->company->id]);

        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
        $this->assertSame('ST-2026-11-00002', StatementIssue::query()->latest('id')->value('number'));
    }

    public function test_a_closed_period_is_issued_as_final(): void
    {
        $this->books();
        $this->signIn(UserRole::Owner);
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
        $this->assertFalse(StatementIssue::query()->firstOrFail()->is_draft);
    }

    public function test_an_issued_pack_does_not_change_when_the_books_do(): void
    {
        $this->books();
        $this->signIn(UserRole::Owner);
        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
        $i = StatementIssue::query()->firstOrFail();

        $this->post_('2026-10-25', '1000', '4010', 9999);       // more revenue booked after the pack was issued

        $this->get("/statements/issued/{$i->id}")->assertOk()->assertInertia(fn ($p) => $p
            ->component('Statements/Pack')
            ->where('pack.income.current.net_profit', fn ($v) => abs($v - 5200) < 0.001)
            ->where('issue.number', 'ST-2026-11-00001')->where('issue.is_draft', true));
        $this->get('/statements?from=2026-10-01&to=2026-10-31')->assertInertia(fn ($p) => $p->where('pack.income.current.net_profit', fn ($v) => abs($v - 15199) < 0.001));
    }

    public function test_issuing_refuses_the_future_a_reversed_range_and_more_than_five_years(): void
    {
        $this->signIn(UserRole::Owner);

        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-11-03'])->assertSessionHasErrors('to');
        $this->post('/statements/issue', ['from' => '2026-10-31', 'to' => '2026-10-01'])->assertSessionHasErrors('from');
        $this->post('/statements/issue', ['from' => '2018-01-01', 'to' => '2026-10-01'])->assertSessionHasErrors('from');
        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31', 'branch_id' => 999999])->assertSessionHasErrors('branch_id');
        $this->assertSame(0, StatementIssue::query()->count());
    }

    public function test_the_auditor_may_issue_but_a_doctor_may_not(): void
    {
        $this->signIn(UserRole::Auditor);
        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
        $this->signIn(UserRole::Doctor);
        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertForbidden();
        $this->assertSame(1, StatementIssue::query()->count());
    }

    public function test_the_excel_pack_is_a_real_workbook_with_a_cover_and_three_statements(): void
    {
        $this->books();
        $this->signIn(UserRole::Owner);
        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
        $i = StatementIssue::query()->firstOrFail();

        $res = $this->get("/statements/issued/{$i->id}/excel");
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('ST-2026-11-00001.xlsx', $res->headers->get('Content-Disposition'));

        $file = tempnam(sys_get_temp_dir(), 'st');
        file_put_contents($file, $res->getContent());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file));
        foreach (['xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml', 'xl/worksheets/sheet4.xml'] as $part) {
            $this->assertNotFalse($zip->getFromName($part), $part);
        }
        $this->assertStringContainsString('ST-2026-11-00001', $zip->getFromName('xl/worksheets/sheet1.xml'));
        $this->assertStringContainsString('5200', $zip->getFromName('xl/worksheets/sheet2.xml'));
        $zip->close();
        @unlink($file);

        $ar = $this->get("/statements/issued/{$i->id}/excel?lang=ar")->assertOk();
        $this->assertNotEmpty($ar->getContent());
    }

    public function test_another_clinic_cannot_open_or_download_a_pack(): void
    {
        $this->signIn(UserRole::Owner);
        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
        $i = StatementIssue::query()->firstOrFail();

        $other = $this->makeCompany(['currency' => 'EGP']);
        $this->actingAs($this->makeUser(UserRole::Owner, $other));
        $this->get("/statements/issued/{$i->id}")->assertNotFound();
        $this->get("/statements/issued/{$i->id}/excel")->assertNotFound();
    }

    public function test_the_three_menu_entries_all_open_the_statements(): void
    {
        $this->signIn(UserRole::Owner);
        $this->get('/m/is')->assertRedirect('/statements');
        $this->get('/m/bs')->assertRedirect('/statements?tab=bs');
        $this->get('/m/cf')->assertRedirect('/statements?tab=cf');
    }

    public function test_a_period_over_five_years_is_said_and_the_fields_follow_the_days_used(): void
    {
        $this->signIn(UserRole::Owner);
        $this->get('/statements?from=2018-01-01&to=2026-10-31')->assertInertia(fn ($p) => $p->where('too_long', true)->where('filters.from', '2021-10-27')->where('filters.to', '2026-10-31')->where('pack.period.from', '2021-10-27'));
        $this->get('/statements?from=2021-10-27&to=2026-10-31')->assertInertia(fn ($p) => $p->where('too_long', false)->where('filters.from', '2021-10-27'));
    }

    public function test_an_issued_pack_names_the_clinic_in_the_language_of_the_reader(): void
    {
        $this->company->update(['name' => 'Vero Clinic Group', 'name_ar' => 'مجموعة فيرو']);
        $user = $this->signIn(UserRole::Owner);
        $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
        $issue = StatementIssue::query()->firstOrFail();
        $named = function (string $locale, string $name) use ($issue, $user) {
            $user->update(['language' => $locale]);
            $this->get("/statements/issued/{$issue->id}")->assertInertia(fn ($p) => $p->where('issue.company', $name));
            $this->assertStringContainsString($name, $this->text("/statements/issued/{$issue->id}/excel?lang={$locale}"));
        };

        $named('en', 'Vero Clinic Group');
        $named('ar', 'مجموعة فيرو');
        $this->company->update(['name_ar' => null]);
        $named('ar', 'Vero Clinic Group');
    }

    public function test_the_excel_of_one_branch_says_that_costs_without_a_branch_are_left_out(): void
    {
        $this->books();
        $this->signIn(UserRole::Owner);
        foreach ([[$this->second, true], [null, false]] as [$branch, $said]) {
            \Illuminate\Support\Facades\Cache::flush();
            $this->post('/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31', 'branch_id' => $branch])->assertSessionHasNoErrors();
            $issue = StatementIssue::query()->latest('id')->firstOrFail();
            foreach (['en', 'ar'] as $locale) {
                $this->assertSame($said, str_contains($this->text("/statements/issued/{$issue->id}/excel?lang={$locale}"), trans('ui.st_no_branch_note', [], $locale)), $locale);
            }
        }
    }

    private function text(string $url): string
    {
        $file = tempnam(sys_get_temp_dir(), 'st');
        file_put_contents($file, $this->get($url)->assertOk()->getContent());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $text .= $zip->getFromIndex($i);
        }
        unlink($file);

        return $text;
    }

    /** The figure on the page is the closing less the opening of the account behind its link, for the same days and the same branch. */
    public function test_the_figure_pressed_is_the_total_of_the_account_page(): void
    {
        $this->books();
        $this->post_('2026-10-18', '5300', '1000', 250, $this->second);
        $this->signIn(UserRole::Owner);

        foreach (['' => 1250.0, "&branch={$this->main}" => 1000.0, "&branch={$this->second}" => 250.0] as $branch => $rent) {
            $this->get("/statements?from=2026-10-01&to=2026-10-31{$branch}")->assertInertia(fn ($p) => $p->where('pack.income.current.opex.lines', fn ($l) => (float) collect($l)->firstWhere('code', '5300')['amount'] === $rent || (float) collect($l)->firstWhere('code', '5300')['amount'] === -$rent));
            $this->get("/auditor/ledger/5300?from=2026-10-01&to=2026-10-31{$branch}")->assertInertia(fn ($p) => $p->where('opening', 0)->where('closing', fn ($v) => (float) $v === $rent)
                ->where('filters.branch', $branch === '' ? null : (int) substr($branch, 8))->where('branch', $branch === '' ? null : Branch::query()->findOrFail((int) substr($branch, 8))->only(['name', 'name_ar'])));
        }
        $this->assertStringContainsString('Second', $this->text("/auditor/ledger/5300?from=2026-10-01&to=2026-10-31&branch={$this->second}&export=xlsx"));

        // the balance sheet: from 1 January to the day, the closing is the figure
        $this->get('/auditor/ledger/1010?from=2026-01-01&to=2026-10-31')->assertInertia(fn ($p) => $p->where('closing', 5000));
    }

    public function test_the_account_page_refuses_a_branch_that_is_not_the_persons(): void
    {
        $this->books();
        $theirs = Branch::factory()->create(['company_id' => $this->makeCompany()->id])->id;
        $this->signIn(UserRole::Owner);
        $this->get("/auditor/ledger/5300?branch={$theirs}")->assertNotFound();
        $this->get('/auditor/ledger/5300?branch=999999')->assertNotFound();

        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company, ['branch_id' => $this->main]));
        $this->get("/auditor/ledger/5300?branch={$this->second}")->assertForbidden();
        $this->get("/auditor/ledger/5300?branch={$this->main}")->assertOk();
    }
}

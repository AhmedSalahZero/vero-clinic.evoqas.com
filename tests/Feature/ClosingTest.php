<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdjustmentEntry;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\YearClosing;
use App\Services\AdjustmentService;
use App\Services\BooksCheck;
use App\Services\JournalService;
use App\Services\PeriodClosing;
use App\Services\StatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 6, step 6 — closing and reopening months, the owner fallback, the year-end entry, and the adjustment entry. */
class ClosingTest extends TestCase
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

    private function post_(string $date, array $lines): JournalEntry
    {
        return JournalService::post($this->company->id, $date, 'Test', array_map(fn ($l) => ['account' => $l[0], 'debit' => $l[1], 'credit' => $l[2]], $lines), null, Branch::query()->where('company_id', $this->company->id)->value('id'));
    }

    /** 2026: the owner puts in 5,000; 3,000 of consultations are paid into the bank in March; 1,000 of rent is paid in May. Profit 2,000. */
    private function year2026(): void
    {
        $this->post_('2026-01-02', [['1010', 5000, 0], ['3000', 0, 5000]]);
        $this->post_('2026-03-10', [['1010', 3000, 0], ['4010', 0, 3000]]);
        $this->post_('2026-05-05', [['5300', 1000, 0], ['1010', 0, 1000]]);
    }

    private function closeMonths(\App\Models\User $by, int $from, int $to, int $year = 2026): void
    {
        for ($m = $from; $m <= $to; $m++) {
            PeriodClosing::close($by, $year, $m, true);
        }
    }

    // ── who closes ──────────────────────────────────────────────────────

    public function test_until_an_auditor_user_exists_the_owner_closes_and_reopens(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $this->assertFalse(PeriodClosing::hasAuditor($this->company->id));

        PeriodClosing::close($owner, 2026, 10);
        $this->assertTrue(\App\Services\AccountingPeriods::isClosed($this->company->id, '2026-10-15'));

        PeriodClosing::reopen($owner, 2026, 10, 'A bill was missed');
        $this->assertFalse(\App\Services\AccountingPeriods::isClosed($this->company->id, '2026-10-15'));
    }

    public function test_once_an_auditor_exists_only_the_auditor_can(): void
    {
        $owner   = $this->signIn(UserRole::Owner);
        $auditor = $this->makeUser(UserRole::Auditor, $this->company);

        $this->assertFalse(PeriodClosing::canDecide($owner));
        $this->assertTrue(PeriodClosing::canDecide($auditor));
        $this->expectException(ValidationException::class);
        PeriodClosing::close($owner, 2026, 10);
    }

    public function test_a_deactivated_auditor_does_not_count(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $this->makeUser(UserRole::Auditor, $this->company, ['is_active' => false]);

        $this->assertTrue(PeriodClosing::canDecide($owner));
    }

    public function test_the_accountant_can_never_close(): void
    {
        $acc = $this->signIn(UserRole::Accountant);
        $this->assertFalse(PeriodClosing::canDecide($acc));
        $this->post('/month-end/close', ['month' => '2026-10'])->assertSessionHasErrors('month');
        $this->assertFalse(\App\Services\AccountingPeriods::isClosed($this->company->id, '2026-10-15'));
    }

    // ── closing and reopening ───────────────────────────────────────────

    public function test_a_month_that_has_not_ended_cannot_be_closed(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $this->post('/month-end/close', ['month' => '2026-11', 'acknowledge' => true])->assertSessionHasErrors('month');
        $this->post('/month-end/close', ['month' => '2026-12', 'acknowledge' => true])->assertSessionHasErrors('month');
    }

    public function test_a_closed_month_refuses_new_entries_and_says_why(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        PeriodClosing::close($owner, 2026, 10);

        try {
            $this->post_('2026-10-20', [['1010', 10, 0], ['4010', 0, 10]]);
            $this->fail('A closed month accepted an entry.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2026-10', $e->errors()['date'][0]);
        }
    }

    public function test_reopening_needs_a_reason_and_is_written_in_the_audit_log(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        PeriodClosing::close($owner, 2026, 10);

        $this->post('/month-end/reopen', ['month' => '2026-10', 'reason' => 'ab'])->assertSessionHasErrors('reason');
        $this->post('/month-end/reopen', ['month' => '2026-10', 'reason' => 'A bill was missed'])->assertSessionHasNoErrors();

        $log = AuditLog::query()->where('event', 'period.reopened')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('A bill was missed', $log->description);
        $this->assertNotNull(AuditLog::query()->where('event', 'period.closed')->first());
    }

    public function test_an_earlier_month_cannot_be_reopened_while_a_later_one_is_closed(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $this->closeMonths($owner, 8, 10);

        $this->post('/month-end/reopen', ['month' => '2026-09', 'reason' => 'Because'])->assertSessionHasErrors('month');
        $this->post('/month-end/reopen', ['month' => '2026-10', 'reason' => 'Because'])->assertSessionHasNoErrors();
        $this->post('/month-end/reopen', ['month' => '2026-09', 'reason' => 'Because'])->assertSessionHasNoErrors();
    }

    public function test_the_checklist_counts_what_is_still_open_and_closing_with_items_needs_a_tick(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $this->post('/invoices', ['patient_id' => $this->patient()->id])->assertRedirect();   // a draft invoice, dated today (November)

        $nov = collect(PeriodClosing::checklist($this->company->id, 2026, 11))->keyBy('key');
        $this->assertSame(1, $nov['draft_invoices']['count']);
        $this->assertSame(0, collect(PeriodClosing::checklist($this->company->id, 2026, 10))->sum('count'));

        // the draft is dated in November, so close December-less: simulate by moving the clock to December
        Carbon::setTestNow('2026-12-03 10:00:00');
        try {
            PeriodClosing::close($owner, 2026, 11);
            $this->fail('Closing with an open item needed a tick.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('acknowledge', $e->errors());
        }
        PeriodClosing::close($owner, 2026, 11, true);
        $this->assertTrue(\App\Services\AccountingPeriods::isClosed($this->company->id, '2026-11-15'));
    }

    public function test_an_open_shift_is_on_the_checklist(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift(100);

        $nov = collect(PeriodClosing::checklist($this->company->id, 2026, 11))->keyBy('key');
        $this->assertSame(1, $nov['open_shifts']['count']);
    }

    public function test_the_month_end_page_opens_for_the_owner_accountant_and_auditor_but_not_the_cashier(): void
    {
        foreach ([UserRole::Owner, UserRole::Accountant, UserRole::Auditor] as $role) {
            $this->signIn($role);
            $this->get('/month-end')->assertOk()->assertInertia(fn ($p) => $p->component('MonthEnd/Index')->has('months', 12)->has('checklist', 5));
        }
        $this->signIn(UserRole::Cashier);
        $this->get('/month-end')->assertForbidden();
    }

    public function test_the_page_tells_the_owner_whether_they_may_close(): void
    {
        $this->signIn(UserRole::Owner);
        $this->get('/month-end')->assertInertia(fn ($p) => $p->where('can_decide', true)->where('has_auditor', false));
        $this->makeUser(UserRole::Auditor, $this->company);
        $this->get('/month-end')->assertInertia(fn ($p) => $p->where('can_decide', false)->where('has_auditor', true));
    }

    // ── the year-end ────────────────────────────────────────────────────

    private function readyForYearEnd(): \App\Models\User
    {
        $this->year2026();
        Carbon::setTestNow('2027-01-05 10:00:00');
        $owner = $this->signIn(UserRole::Owner);
        $this->closeMonths($owner, 1, 11);

        return $owner;
    }

    public function test_the_year_end_preview_shows_the_entry_without_posting_it(): void
    {
        $this->readyForYearEnd();
        $before = JournalEntry::query()->count();

        $p = PeriodClosing::yearPreview($this->company->id, 2026);
        $this->assertTrue($p['ready']);
        $this->assertEqualsWithDelta(2000, $p['profit'], 0.001);
        $this->assertSame(['3900', '4010', '5300'], collect($p['lines'])->pluck('account')->sort()->values()->all());
        $this->assertSame($before, JournalEntry::query()->count());
    }

    public function test_the_year_end_waits_for_the_months_and_the_end_of_the_year(): void
    {
        $this->year2026();
        $owner = $this->signIn(UserRole::Owner);

        $p = PeriodClosing::yearPreview($this->company->id, 2026);
        $this->assertContains('year_not_ended', $p['blockers']);
        $this->assertContains('months_open', $p['blockers']);
        $this->expectException(ValidationException::class);
        PeriodClosing::closeYear($owner, 2026);
    }

    public function test_closing_the_year_moves_the_profit_to_retained_earnings_in_one_balanced_entry(): void
    {
        $owner = $this->readyForYearEnd();
        $row = PeriodClosing::closeYear($owner, 2026);

        $entry = JournalEntry::query()->findOrFail($row->journal_entry_id);
        $this->assertSame('2026-12-31', $entry->date->toDateString());
        $this->assertTrue($entry->isBalanced());
        $this->assertSame(YearClosing::class, $entry->source_type);
        $this->assertEqualsWithDelta(2000, $this->ledger('3900') * -1, 0.001);
        $this->assertEqualsWithDelta(0, $this->ledger('4010'), 0.001);
        $this->assertEqualsWithDelta(0, $this->ledger('5300'), 0.001);
        $this->assertNotNull(AuditLog::query()->where('event', 'year.closed')->first());
    }

    public function test_a_closed_year_still_shows_its_profit_and_the_statements_still_agree(): void
    {
        $owner = $this->readyForYearEnd();
        PeriodClosing::closeYear($owner, 2026);
        PeriodClosing::close($owner, 2026, 12, true);

        $id = $this->company->id;
        $inc = StatementService::income($id, '2026-01-01', '2026-12-31', null);
        $this->assertEqualsWithDelta(2000, $inc['net_profit'], 0.001, 'the profit and loss of the closed year');
        $this->assertEqualsWithDelta(3000, $inc['revenue']['total'], 0.001);

        $bs = StatementService::balance($id, '2026-12-31');
        $this->assertTrue($bs['balanced']);
        $this->assertEqualsWithDelta(2000, $bs['current_profit'], 0.001, 'on 31 December the year\'s profit is still "profit this year"');

        $next = StatementService::balance($id, '2027-01-05');
        $this->assertTrue($next['balanced']);
        $this->assertEqualsWithDelta(0, $next['current_profit'], 0.001);
        $retained = collect($next['equity']['lines'])->firstWhere('code', '3900');
        $this->assertEqualsWithDelta(2000, $retained['amount'], 0.001, 'from 1 January it sits in retained earnings');

        $cash = StatementService::cash($id, '2026-01-01', '2026-12-31', []);
        $this->assertTrue($cash['reconciles']);
        $this->assertEqualsWithDelta(2000, collect($cash['operating']['lines'])->firstWhere('key', 'profit')['amount'], 0.001);
        $this->assertTrue(BooksCheck::run($id)['all_ok']);
    }

    public function test_the_year_cannot_be_closed_twice_and_december_must_still_be_open(): void
    {
        $owner = $this->readyForYearEnd();
        PeriodClosing::closeYear($owner, 2026);

        $this->assertContains('already_closed', PeriodClosing::yearPreview($this->company->id, 2026)['blockers']);
        $this->expectException(ValidationException::class);
        PeriodClosing::closeYear($owner, 2026);
    }

    public function test_reopening_the_year_undoes_the_entry_and_the_figures_return(): void
    {
        $owner = $this->readyForYearEnd();
        PeriodClosing::closeYear($owner, 2026);
        PeriodClosing::close($owner, 2026, 12, true);

        PeriodClosing::reopenYear($owner, 2026, 'The auditor found an accrual');

        $this->assertFalse(\App\Services\AccountingPeriods::isClosed($this->company->id, '2026-12-15'), 'December is open again');
        $this->assertEqualsWithDelta(3000, -$this->ledger('4010'), 0.001, 'revenue is back');
        $this->assertEqualsWithDelta(0, $this->ledger('3900'), 0.001);
        $this->assertEqualsWithDelta(2000, StatementService::income($this->company->id, '2026-01-01', '2026-12-31', null)['net_profit'], 0.001);
        $this->assertTrue(StatementService::balance($this->company->id, '2026-12-31')['balanced']);
        $this->assertSame('reopened', YearClosing::query()->where('year', 2026)->value('status'));
        $this->assertNotNull(AuditLog::query()->where('event', 'year.reopened')->first());
        PeriodClosing::closeYear($owner, 2026);      // and it can be closed again
        $this->assertEqualsWithDelta(2000, -$this->ledger('3900'), 0.001);
    }

    public function test_december_of_a_closed_year_cannot_be_reopened_alone(): void
    {
        $owner = $this->readyForYearEnd();
        PeriodClosing::closeYear($owner, 2026);
        PeriodClosing::close($owner, 2026, 12, true);

        $this->post('/month-end/reopen', ['month' => '2026-12', 'reason' => 'Because'])->assertSessionHasErrors('month');
    }

    public function test_a_year_with_nothing_in_it_has_nothing_to_close(): void
    {
        $this->signIn(UserRole::Owner);
        Carbon::setTestNow('2027-01-05 10:00:00');

        $this->assertContains('nothing_to_close', PeriodClosing::yearPreview($this->company->id, 2026)['blockers']);
    }

    public function test_the_closing_entry_is_in_the_auditor_area_and_traces_to_its_year(): void
    {
        $owner = $this->readyForYearEnd();
        $row = PeriodClosing::closeYear($owner, 2026);

        $this->get('/auditor/closing')->assertOk()->assertInertia(fn ($p) => $p->component('Auditor/Closing')->has('years', 1)->where('years.0.entry_id', $row->journal_entry_id));
        $this->get("/auditor/journal/{$row->journal_entry_id}")->assertOk()->assertInertia(fn ($p) => $p->where('entry.source.kind', 'year_closing'));
    }

    // ── the adjustment entry ────────────────────────────────────────────

    private function lines(float $amount = 1500): array
    {
        return [['account_code' => '5300', 'debit' => $amount, 'credit' => 0], ['account_code' => '2150', 'debit' => 0, 'credit' => $amount]];
    }

    private function doc(): array
    {
        Storage::fake('local');

        return [UploadedFile::fake()->create('invoice.pdf', 100, 'application/pdf')];
    }

    public function test_the_accountant_writes_an_adjustment_and_a_second_person_approves_it(): void
    {
        $acc = $this->signIn(UserRole::Accountant);
        $adj = AdjustmentService::create($acc, '2026-10-31', 'Accrue October rent', $this->lines(), $this->doc());

        $this->assertSame('AJ-2026-10-00001', $adj->number);
        $this->assertSame('pending', $adj->status);
        $this->assertSame(0, JournalEntry::query()->where('source_type', AdjustmentEntry::class)->count(), 'nothing reaches the books before approval');

        $owner = $this->makeUser(UserRole::Owner, $this->company);
        AdjustmentService::approve($owner, $adj);

        $adj->refresh();
        $this->assertSame('approved', $adj->status);
        $entry = JournalEntry::query()->findOrFail($adj->journal_entry_id);
        $this->assertTrue($entry->isBalanced());
        $this->assertEqualsWithDelta(1500, $this->ledger('5300'), 0.001);
        $this->assertNotNull(AuditLog::query()->where('event', 'adjustment.approved')->first());
    }

    public function test_the_person_who_wrote_it_cannot_approve_it(): void
    {
        $acc = $this->signIn(UserRole::Accountant);
        $adj = AdjustmentService::create($acc, '2026-10-31', 'Accrue rent', $this->lines(), $this->doc());

        $this->post("/auditor/closing/adjustments/{$adj->id}/approve")->assertSessionHasErrors('decision');
        $this->assertSame('pending', $adj->refresh()->status);
    }

    public function test_an_adjustment_needs_a_document_balanced_lines_and_no_cash(): void
    {
        $acc = $this->signIn(UserRole::Accountant);
        $try = function (array $lines, array $files, string $key) use ($acc) {
            try {
                AdjustmentService::create($acc, '2026-10-31', 'Test', $lines, $files);
                $this->fail("Accepted although {$key} was wrong.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        };

        $try($this->lines(), [], 'files');
        $try([['account_code' => '5300', 'debit' => 100, 'credit' => 0], ['account_code' => '2150', 'debit' => 0, 'credit' => 90]], $this->doc(), 'lines');
        $try([['account_code' => '1000', 'debit' => 100, 'credit' => 0], ['account_code' => '2150', 'debit' => 0, 'credit' => 100]], $this->doc(), 'lines');
        $try([['account_code' => '9999', 'debit' => 100, 'credit' => 0], ['account_code' => '2150', 'debit' => 0, 'credit' => 100]], $this->doc(), 'lines');
        $this->assertSame(0, AdjustmentEntry::query()->count());
    }

    public function test_only_the_accountant_or_the_auditor_writes_one(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $this->expectException(ValidationException::class);
        AdjustmentService::create($owner, '2026-10-31', 'Test', $this->lines(), $this->doc());
    }

    public function test_an_adjustment_into_a_closed_month_is_refused(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        PeriodClosing::close($owner, 2026, 10);
        $acc = $this->makeUser(UserRole::Accountant, $this->company);

        $this->expectException(ValidationException::class);
        AdjustmentService::create($acc, '2026-10-31', 'Late', $this->lines(), $this->doc());
    }

    public function test_a_rejected_adjustment_never_reaches_the_books(): void
    {
        $acc = $this->signIn(UserRole::Accountant);
        $adj = AdjustmentService::create($acc, '2026-10-31', 'Accrue rent', $this->lines(), $this->doc());
        $owner = $this->makeUser(UserRole::Owner, $this->company);

        AdjustmentService::reject($owner, $adj, 'Wrong month');

        $this->assertSame('rejected', $adj->refresh()->status);
        $this->assertSame(0, JournalEntry::query()->where('source_type', AdjustmentEntry::class)->count());
        $this->expectException(ValidationException::class);
        AdjustmentService::approve($owner, $adj);
    }

    public function test_the_form_posts_through_the_screen_with_a_document(): void
    {
        Storage::fake('local');
        $this->signIn(UserRole::Accountant);

        $this->post('/auditor/closing', [
            'entry_date' => '2026-10-31', 'memo' => 'Accrue October rent', 'lines' => $this->lines(),
            'files' => [UploadedFile::fake()->create('invoice.pdf', 100, 'application/pdf')],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $adj = AdjustmentEntry::query()->firstOrFail();
        $this->assertCount(1, $adj->attachments);
        Storage::disk('local')->assertExists($adj->attachments->first()->path);
    }

    public function test_the_wrong_kind_or_size_of_document_is_refused(): void
    {
        Storage::fake('local');
        $this->signIn(UserRole::Accountant);
        $base = ['entry_date' => '2026-10-31', 'memo' => 'Accrue rent', 'lines' => $this->lines()];

        $this->post('/auditor/closing', $base + ['files' => [UploadedFile::fake()->create('x.exe', 10)]])->assertSessionHasErrors('files.0');
        $this->post('/auditor/closing', $base + ['files' => [UploadedFile::fake()->create('big.pdf', 11000, 'application/pdf')]])->assertSessionHasErrors('files.0');
        $six = array_map(fn ($i) => UploadedFile::fake()->create("f{$i}.pdf", 10, 'application/pdf'), range(1, 6));
        $this->post('/auditor/closing', $base + ['files' => $six])->assertSessionHasErrors('files');
        $this->assertSame(0, AdjustmentEntry::query()->count());
    }

    public function test_another_clinic_cannot_see_the_adjustment(): void
    {
        $acc = $this->signIn(UserRole::Accountant);
        $adj = AdjustmentService::create($acc, '2026-10-31', 'Accrue rent', $this->lines(), $this->doc());

        $other = $this->makeCompany();
        $this->actingAs($this->makeUser(UserRole::Accountant, $other));
        $this->get("/auditor/closing/adjustments/{$adj->id}")->assertNotFound();
    }

    // ── which month the page opens on ───────────────────────────────────

    private function opensOn(string $query = ''): array
    {
        $p = $this->get('/month-end'.$query)->assertOk()->viewData('page')['props'];

        return [$p['year'], $p['selected']];
    }

    public function test_the_page_opens_on_the_first_open_month_the_organization_has_entries_in(): void
    {
        $this->signIn(UserRole::Owner);
        $this->assertSame([2026, '2026-01'], $this->opensOn(), 'nothing recorded yet: the oldest open month, as before');

        // Another organization that began in March does not count.
        JournalEntry::withoutGlobalScopes()->create(['company_id' => $this->makeCompany()->id, 'date' => '2026-03-01', 'memo' => 'Theirs']);
        $this->assertSame([2026, '2026-01'], $this->opensOn());

        $this->post_('2026-09-05', [['1010', 5000, 0], ['3000', 0, 5000]]);
        $this->assertSame([2026, '2026-09'], $this->opensOn());
        $this->assertSame([2026, '2026-02'], $this->opensOn('?year=2026&month=2026-02'), 'the month asked for wins');
    }

    public function test_in_january_the_page_opens_on_the_year_that_still_has_to_be_closed(): void
    {
        $this->signIn(UserRole::Owner);
        $this->post_('2026-10-05', [['1010', 5000, 0], ['3000', 0, 5000]]);
        Carbon::setTestNow('2027-01-12 10:00:00');

        $this->assertSame([2026, '2026-10'], $this->opensOn());
        $this->assertSame([2025, '2025-12'], $this->opensOn('?month=2025-12'));
        $this->assertSame([2027, '2027-01'], $this->opensOn('?year=2027'));
        $this->assertSame([2026, '2026-10'], $this->opensOn('?year=abc'));
    }
}

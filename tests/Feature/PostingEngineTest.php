<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\AccountingPeriods;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 5, step 2 — the posting engine: balanced entries, numbering, closed months, and reversal instead of editing. */
class PostingEngineTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeCompany();
    }

    private function cashSale(string $date = '2026-11-03', float $amount = 100): JournalEntry
    {
        return JournalService::post($this->company->id, $date, 'A sale', [
            ['account' => '1000', 'debit' => $amount, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => $amount],
        ]);
    }

    private function balance(int $companyId, string $code): float
    {
        return (float) DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_lines.company_id', $companyId)->where('accounts.code', $code)->selectRaw('coalesce(sum(debit) - sum(credit), 0) as b')->value('b');
    }

    public function test_an_entry_is_posted_numbered_and_balanced(): void
    {
        $e = $this->cashSale();

        $this->assertSame('JV-2026-11-00001', $e->number);
        $this->assertSame('2026-11-03', $e->date->toDateString());
        $this->assertCount(2, $e->lines);
        $this->assertSame(100.0, $e->totalDebits());
        $this->assertSame(100.0, $e->totalCredits());
        $this->assertTrue($e->isBalanced());
        $this->assertSame($this->company->id, $e->company_id);
        $this->assertSame(100.0, $this->balance($this->company->id, '1000'));
        $this->assertSame(-100.0, $this->balance($this->company->id, '4010'));
    }

    public function test_the_numbers_run_on_within_a_month_restart_in_the_next_and_are_separate_per_organization(): void
    {
        $this->assertSame('JV-2026-11-00001', $this->cashSale('2026-11-03')->number);
        $this->assertSame('JV-2026-11-00002', $this->cashSale('2026-11-20')->number);
        $this->assertSame('JV-2026-12-00001', $this->cashSale('2026-12-01')->number, 'a new month starts again');
        $this->assertSame('JV-2026-11-00003', $this->cashSale('2026-11-30')->number, 'a late entry for November carries on November');

        $other = $this->makeCompany();
        $first = JournalService::post($other->id, '2026-11-03', 'Elsewhere', [['account' => '1000', 'debit' => 5, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 5]]);
        $this->assertSame('JV-2026-11-00001', $first->number, 'each organization has its own sequence');
    }

    public function test_amounts_are_kept_to_the_cent(): void
    {
        $e = JournalService::post($this->company->id, '2026-11-03', 'Cents', [
            ['account' => '1000', 'debit' => 100.004, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 100.0],
        ]);

        $this->assertSame(100.0, $e->totalDebits());
    }

    public function test_an_entry_that_does_not_balance_or_is_malformed_is_never_posted(): void
    {
        foreach ([
            [['account' => '1000', 'debit' => 100, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 99.99]],
            [['account' => '1000', 'debit' => 100, 'credit' => 0]],
            [['account' => '1000', 'debit' => 100, 'credit' => 100], ['account' => '4010', 'debit' => 0, 'credit' => 0]],
            [['account' => '1000', 'debit' => -5, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => -5]],
        ] as $lines) {
            try {
                JournalService::post($this->company->id, '2026-11-03', 'Bad', $lines);
                $this->fail('this entry must be refused: '.json_encode($lines));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_an_account_that_does_not_exist_is_refused_and_nothing_is_left_behind(): void
    {
        $this->expectException(\RuntimeException::class);

        try {
            JournalService::post($this->company->id, '2026-11-03', 'Ghost', [['account' => '1000', 'debit' => 1, 'credit' => 0], ['account' => '9999', 'debit' => 0, 'credit' => 1]]);
        } finally {
            $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
        }
    }

    public function test_a_closed_month_cannot_be_posted_into(): void
    {
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->assertTrue(AccountingPeriods::isClosed($this->company->id, '2026-10-15'));
        $this->assertFalse(AccountingPeriods::isClosed($this->company->id, '2026-11-01'), 'only that month');
        $this->assertFalse(AccountingPeriods::isClosed($this->makeCompany()->id, '2026-10-15'), 'only that organization');

        $this->expectException(ValidationException::class);
        $this->cashSale('2026-10-31');
    }

    public function test_a_month_marked_open_is_open(): void
    {
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'open']);

        $this->assertFalse(AccountingPeriods::isClosed($this->company->id, '2026-10-15'));
        $this->assertNotNull($this->cashSale('2026-10-15'));
    }

    public function test_a_posted_entry_can_never_be_edited_or_deleted(): void
    {
        $e = $this->cashSale();

        foreach ([
            fn () => $e->update(['memo' => 'changed']),
            fn () => $e->delete(),
            fn () => $e->lines->first()->update(['debit' => 1]),
            fn () => $e->lines->first()->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('a posted entry must refuse to be changed');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('A sale', $e->fresh()->memo);
        $this->assertSame(2, JournalLine::withoutGlobalScopes()->where('journal_entry_id', $e->id)->count());
    }

    public function test_reversing_posts_the_opposite_entry_linked_to_the_original_and_nets_to_nothing(): void
    {
        $e = $this->cashSale('2026-11-03', 250);
        Carbon::setTestNow('2026-11-10 09:00:00');                                                  // the mistake is found a week later

        $r = JournalService::reverse($e, 'Entered by mistake', null);
        Carbon::setTestNow();

        $this->assertSame($e->id, $r->reverses_id);
        $this->assertSame('Entered by mistake', $r->reversal_reason);
        $this->assertSame('2026-11-10', $r->date->toDateString(), 'dated on the day of the correction (decision D-1)');
        $this->assertSame('2026-11-03', $e->fresh()->date->toDateString(), 'the original stays in its own month');
        $this->assertNotSame($e->number, $r->number);
        $this->assertSame(250.0, $r->lines->firstWhere('credit', '>', 0)->credit + 0.0);
        $this->assertTrue($r->isBalanced());
        $this->assertSame(0.0, $this->balance($this->company->id, '1000'));
        $this->assertSame(0.0, $this->balance($this->company->id, '4010'));
        $this->assertTrue($e->fresh()->isReversed());
    }

    public function test_an_entry_can_be_reversed_only_once_and_a_reversal_cannot_be_reversed(): void
    {
        $e = $this->cashSale();
        $r = JournalService::reverse($e, 'First');

        try {
            JournalService::reverse($e, 'Again');
            $this->fail('it was already reversed');
        } catch (\LogicException $x) {
            $this->assertStringContainsString('already been reversed', $x->getMessage());
        }

        $this->expectException(\LogicException::class);
        JournalService::reverse($r, 'Undo the undo');
    }

    public function test_an_entry_in_a_closed_month_cannot_be_reversed(): void
    {
        $e = $this->cashSale('2026-10-15');
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        try {
            JournalService::reverse($e, 'Too late');
            $this->fail('the month is closed');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertFalse($e->fresh()->isReversed());
        $this->assertSame(100.0, $this->balance($this->company->id, '1000'), 'the books did not move');
    }

    public function test_a_reversal_can_be_dated_on_another_day_when_asked(): void
    {
        $e = $this->cashSale('2026-11-03');

        $r = JournalService::reverse($e, 'Next day', null, '2026-11-10');

        $this->assertSame('2026-11-10', $r->date->toDateString());
    }

    public function test_the_billing_accounts_exist_in_every_organizations_chart(): void
    {
        foreach (['1100', '1110', '2100', '4010', '4020', '4030', '4040', '4050', '4060', '4090', '4100', '5910', '5920', '5930'] as $code) {
            $this->assertTrue(\App\Models\Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', $code)->exists(), $code);
        }
    }
}

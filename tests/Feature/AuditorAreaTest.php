<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 6, step 2 — "For the auditor": journal, entry page, ledger and statement, chart, trial balance, books check. */
class AuditorAreaTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    private const PAGES = ['/auditor/journal', '/auditor/ledger', '/auditor/ledger/1000', '/auditor/chart', '/auditor/trial', '/auditor/checks'];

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

    /** An entry with no document behind it. */
    private function manual(string $date = '2026-11-02', float $amount = 100, string $debit = '5900', string $credit = '1000'): JournalEntry
    {
        return JournalService::post($this->company->id, $date, 'Manual entry', [['account' => $debit, 'debit' => $amount, 'credit' => 0], ['account' => $credit, 'debit' => 0, 'credit' => $amount]], null, null, null);
    }

    /** The books of a normal day: an invoice of 750, 200 paid, one line of 300 credited. Left signed in as an accountant. */
    private function aDayOfBilling(): Invoice
    {
        $this->signIn(UserRole::BranchManager);
        $this->openShift(0);
        $invoice = $this->issuedInvoice([[$this->service(450), 1], [$this->service(300, 'proc'), 1]]);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 200])->assertSessionHasNoErrors();
        Cache::flush();
        $this->post("/invoices/{$invoice->id}/credit-notes", ['lines' => [['invoice_line_id' => $invoice->lines()->orderBy('id')->get()[1]->id, 'quantity' => 1]], 'reason' => 'Not done'])->assertSessionHasNoErrors();
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company));

        return $invoice->refresh();
    }

    public function test_the_owner_the_accountant_and_the_auditor_may_open_every_page_and_nobody_else(): void
    {
        foreach ([UserRole::Owner, UserRole::Accountant, UserRole::Auditor] as $role) {
            $this->actingAs($this->makeUser($role, $this->company));
            foreach (self::PAGES as $url) {
                $this->get($url)->assertOk();
            }
        }
        foreach ([UserRole::Receptionist, UserRole::Cashier, UserRole::BranchManager, UserRole::Doctor] as $role) {
            $this->actingAs($this->makeUser($role, $this->company));
            foreach (self::PAGES as $url) {
                $this->get($url)->assertForbidden();
            }
        }
    }

    public function test_the_menu_entries_open_the_built_pages(): void
    {
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company));
        $this->get('/m/journal')->assertRedirect('/auditor/journal');
        $this->get('/m/trial')->assertRedirect('/auditor/trial');
        $this->get('/m/bookscheck')->assertRedirect('/auditor/checks');
    }

    public function test_every_entry_of_a_day_of_billing_is_listed_with_its_source(): void
    {
        $this->aDayOfBilling();

        $this->get('/auditor/journal')->assertInertia(fn (Assert $p) => $p->component('Auditor/Journal')->has('entries.data', 3)
            ->where('entries.data', fn ($rows) => collect($rows)->pluck('kind')->sort()->values()->all() === ['credit_note', 'invoice', 'payment']));
    }

    public function test_the_journal_can_be_filtered_by_source_by_words_and_by_dates(): void
    {
        $this->aDayOfBilling();
        $this->manual('2026-11-01');

        $this->get('/auditor/journal?kind=invoice')->assertInertia(fn (Assert $p) => $p->has('entries.data', 1)->where('entries.data.0.kind', 'invoice'));
        $this->get('/auditor/journal?kind=manual')->assertInertia(fn (Assert $p) => $p->has('entries.data', 1)->where('entries.data.0.kind', 'manual'));
        $this->get('/auditor/journal?q=Manual')->assertInertia(fn (Assert $p) => $p->has('entries.data', 1));
        $this->get('/auditor/journal?from=2026-11-02&to=2026-11-02')->assertInertia(fn (Assert $p) => $p->has('entries.data', 3));
        $this->get('/auditor/journal?from=2026-10-01&to=2026-10-31')->assertInertia(fn (Assert $p) => $p->has('entries.data', 0));
    }

    public function test_the_journal_shows_only_this_clinics_entries(): void
    {
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company));
        $this->manual();

        $other = $this->makeCompany();
        JournalService::post($other->id, '2026-11-02', 'Theirs', [['account' => '5900', 'debit' => 5, 'credit' => 0], ['account' => '1000', 'debit' => 0, 'credit' => 5]]);
        $theirs = JournalEntry::withoutGlobalScopes()->where('company_id', $other->id)->firstOrFail();

        $this->get('/auditor/journal')->assertInertia(fn (Assert $p) => $p->has('entries.data', 1));
        $this->get("/auditor/journal/{$theirs->id}")->assertNotFound();
    }

    public function test_the_entry_page_shows_the_lines_the_document_behind_it_and_the_patient(): void
    {
        $invoice = $this->aDayOfBilling();
        $entry   = JournalEntry::withoutGlobalScopes()->findOrFail($invoice->journal_entry_id);

        $this->get("/auditor/journal/{$entry->id}")->assertInertia(fn (Assert $p) => $p->component('Auditor/Entry')
            ->where('entry.number', $entry->number)->where('entry.balanced', true)->has('entry.lines', 3)
            ->where('entry.source.kind', 'invoice')->where('entry.source.url', "/invoices/{$invoice->id}")->where('entry.source.party.name', $invoice->patient->name)
            ->where('entry.can_reverse', false));
    }

    public function test_the_owner_may_reverse_an_entry_that_has_no_document_and_the_books_return_to_nothing(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));
        $entry = $this->manual();
        $this->assertEqualsWithDelta(100, $this->ledger('5900'), 0.001);

        $this->get("/auditor/journal/{$entry->id}")->assertInertia(fn (Assert $p) => $p->where('entry.can_reverse', true));
        Cache::flush();
        $this->post("/auditor/journal/{$entry->id}/reverse", ['reason' => 'Posted by mistake'])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0, $this->ledger('5900'), 0.001);
        $reversal = JournalEntry::withoutGlobalScopes()->where('reverses_id', $entry->id)->firstOrFail();
        $this->assertSame('2026-11-02', $reversal->date->toDateString(), 'dated the day of the correction');
        $this->assertSame('Posted by mistake', $reversal->reversal_reason);
        $this->assertSame(1, AuditLog::query()->where('event', 'journal.reversed')->count());

        Cache::flush();
        $this->post("/auditor/journal/{$entry->id}/reverse", ['reason' => 'Again'])->assertSessionHasErrors('reason');          // not twice
        $this->get("/auditor/journal/{$entry->id}")->assertInertia(fn (Assert $p) => $p->where('entry.can_reverse', false)->where('entry.reversed_by.number', $reversal->number));
    }

    public function test_an_entry_that_comes_from_a_document_cannot_be_reversed_here(): void
    {
        $invoice = $this->aDayOfBilling();
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));

        Cache::flush();
        $this->post("/auditor/journal/{$invoice->journal_entry_id}/reverse", ['reason' => 'Try'])->assertSessionHasErrors('reason');
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->whereNotNull('reverses_id')->count());
    }

    public function test_only_the_owner_may_reverse_and_a_reason_is_needed(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));
        $entry = $this->manual();

        foreach ([UserRole::Accountant, UserRole::Auditor] as $role) {
            $this->actingAs($this->makeUser($role, $this->company));
            Cache::flush();
            $this->post("/auditor/journal/{$entry->id}/reverse", ['reason' => 'Try'])->assertForbidden();
        }

        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));
        Cache::flush();
        $this->post("/auditor/journal/{$entry->id}/reverse", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->whereNotNull('reverses_id')->count());
    }

    public function test_a_closed_month_refuses_a_reversal(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));
        $entry = $this->manual('2026-10-15');
        \App\Models\AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        Cache::flush();
        $this->post("/auditor/journal/{$entry->id}/reverse", ['reason' => 'Too late'])->assertSessionHasErrors('reason');
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->whereNotNull('reverses_id')->count());
    }

    public function test_the_statement_has_the_right_opening_the_running_balance_and_the_closing(): void
    {
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company));
        $this->manual('2026-10-15', 100);          // before the period
        $this->manual('2026-11-01', 40);
        $this->manual('2026-11-02', 10);

        // the expense account 5900 is debited each time
        $this->get('/auditor/ledger/5900?from=2026-11-01&to=2026-11-30')->assertInertia(fn (Assert $p) => $p->component('Auditor/Statement')
            ->where('opening', 100)->has('rows', 2)->where('rows.0.balance', 140)->where('rows.1.balance', 150)->where('closing', 150)->where('truncated', false));

        // and the cash account 1000 is credited each time
        $this->get('/auditor/ledger/1000?from=2026-11-01&to=2026-11-30')->assertInertia(fn (Assert $p) => $p->where('opening', -100)->where('closing', -150));

        $this->get('/auditor/ledger/9999')->assertNotFound();
    }

    public function test_the_ledger_lists_each_used_account_with_its_opening_movement_and_closing(): void
    {
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company));
        $this->manual('2026-10-15', 100);
        $this->manual('2026-11-01', 40);

        $this->get('/auditor/ledger?from=2026-11-01&to=2026-11-30')->assertInertia(fn (Assert $p) => $p->component('Auditor/Ledger')->has('rows', 2)
            ->where('rows.0.code', '1000')->where('rows.0.opening', -100)->where('rows.0.credit', 40)->where('rows.0.closing', -140)
            ->where('rows.1.code', '5900')->where('rows.1.opening', 100)->where('rows.1.debit', 40)->where('rows.1.closing', 140));
    }

    public function test_a_statement_line_names_the_patient_behind_it(): void
    {
        $invoice = $this->aDayOfBilling();

        $this->get('/auditor/ledger/1100?from=2026-11-01&to=2026-11-30')->assertInertia(fn (Assert $p) => $p->where('rows.0.source.kind', 'invoice')
            ->where('rows.0.source.party.name', $invoice->patient->name)->where('rows.0.source.url', "/invoices/{$invoice->id}"));
    }

    public function test_the_trial_balance_balances_and_respects_the_date(): void
    {
        $this->aDayOfBilling();
        $this->manual('2026-11-02', 60);

        $this->get('/auditor/trial?as_of=2026-11-02')->assertInertia(fn (Assert $p) => $p->component('Auditor/Trial')->where('trial.balanced', true)->where('trial.difference', 0));
        $this->get('/auditor/trial?as_of=2026-10-31')->assertInertia(fn (Assert $p) => $p->where('trial.balanced', true)->has('trial.rows', 0));
    }

    public function test_the_chart_lists_the_standard_accounts_and_marks_the_unused_ones(): void
    {
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company));
        $this->manual();

        $this->get('/auditor/chart')->assertInertia(fn (Assert $p) => $p->component('Auditor/Chart')->has('accounts', 58)
            ->where('accounts', fn ($rows) => collect($rows)->firstWhere('code', '5900')['used'] === true && collect($rows)->firstWhere('code', '4010')['used'] === false));
    }

    public function test_the_books_check_agrees_after_a_normal_day_of_billing(): void
    {
        $this->aDayOfBilling();

        $this->get('/auditor/checks')->assertInertia(fn (Assert $p) => $p->component('Auditor/Checks')->where('report.all_ok', true)
            ->where('report.checks', fn ($c) => collect($c)->every(fn ($x) => $x['ok'] === true) && collect($c)->pluck('key')->all() === ['entries_balanced', 'books_balanced', 'reversals', 'patient_receivables', 'insurer_receivables', 'supplier_payables', 'vat_output', 'vat_input', 'wht_payable', 'patient_credits', 'wht_receivable', 'cash_bank'])
            ->where('report.pending', []));
    }

    public function test_the_books_check_agrees_for_an_insured_invoice_too(): void
    {
        $this->signIn(UserRole::BranchManager);
        $this->openShift(0);
        $this->insuredInvoice($this->insurer(), [[$this->service(1000), 1]]);
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company));

        $this->assertGreaterThan(0, $this->ledger('1110'));
        $this->get('/auditor/checks')->assertInertia(fn (Assert $p) => $p->where('report.all_ok', true));
    }

    public function test_the_books_check_shows_a_difference_in_what_patients_owe(): void
    {
        $this->aDayOfBilling();
        $this->manual('2026-11-02', 70, '1100', '4010');                  // someone moved 70 into receivables with no invoice behind it

        $this->get('/auditor/checks')->assertInertia(fn (Assert $p) => $p->where('report.all_ok', false)
            ->where('report.checks', fn ($c) => collect($c)->firstWhere('key', 'patient_receivables')['ok'] === false
                && abs(collect($c)->firstWhere('key', 'patient_receivables')['difference'] - 70) < 0.001
                && collect($c)->firstWhere('key', 'books_balanced')['ok'] === true));
    }

    public function test_the_books_check_catches_an_entry_whose_debits_and_credits_differ(): void
    {
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company));
        $entry = $this->manual('2026-11-02', 100);
        $line  = DB::table('journal_lines')->where('journal_entry_id', $entry->id)->orderBy('id')->first();
        DB::table('journal_lines')->where('id', $line->id)->update(['debit' => 130]);       // tampered behind the application's back

        $this->get('/auditor/checks')->assertInertia(fn (Assert $p) => $p->where('report.all_ok', false)
            ->where('report.checks', fn ($c) => collect($c)->firstWhere('key', 'entries_balanced')['ok'] === false && collect($c)->firstWhere('key', 'entries_balanced')['count'] === 1
                && collect($c)->firstWhere('key', 'books_balanced')['ok'] === false));
        $this->get('/auditor/trial')->assertInertia(fn (Assert $p) => $p->where('trial.balanced', false)->where('trial.difference', 30));
    }

    public function test_the_books_check_catches_a_reversal_that_is_not_the_opposite_of_its_original(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));
        $entry = $this->manual();
        Cache::flush();
        $this->post("/auditor/journal/{$entry->id}/reverse", ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->get('/auditor/checks')->assertInertia(fn (Assert $p) => $p->where('report.all_ok', true));

        $reversal = JournalEntry::withoutGlobalScopes()->where('reverses_id', $entry->id)->firstOrFail();
        DB::table('journal_lines')->where('journal_entry_id', $reversal->id)->update(['debit' => DB::raw('debit / 2'), 'credit' => DB::raw('credit / 2')]);

        $this->get('/auditor/checks')->assertInertia(fn (Assert $p) => $p->where('report.all_ok', false)
            ->where('report.checks', fn ($c) => collect($c)->firstWhere('key', 'reversals')['ok'] === false));
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Claim;
use App\Models\ClaimInvoice;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OpeningBalance;
use App\Models\Payment;
use App\Services\OpeningBalanceService;
use App\Services\PatientCredit;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 6, step 1 — the guided opening balances: what gets posted, who may, and when it can no longer be redone. */
class OpeningBalanceTest extends TestCase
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

    private function mainBranch(): int
    {
        return Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
    }

    private function save(array $over = [])
    {
        Cache::flush();

        return $this->post('/opening-balances', array_merge([
            'as_of' => '2026-11-01',
            'cash' => [['branch_id' => $this->mainBranch(), 'amount' => 1000]],
            'bank' => 2000, 'stock' => 3000,
            'equipment' => [['name' => 'Chair', 'group' => 'furniture', 'cost' => 10000, 'accumulated' => 4000]],
        ], $over));
    }

    private function clearIt(int $id, array $data)
    {
        Cache::flush();

        return $this->post("/opening-balances/{$id}/clear", $data);
    }

    public function test_the_owner_and_the_accountant_may_open_the_screen_and_nobody_else(): void
    {
        foreach ([UserRole::Owner, UserRole::Accountant] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get('/opening-balances')->assertOk();
        }
        foreach ([UserRole::Receptionist, UserRole::Nurse, UserRole::BranchManager] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get('/opening-balances')->assertForbidden();
        }
    }

    public function test_saving_puts_the_figures_in_the_books_and_the_owners_share_is_worked_out(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save()->assertSessionHasNoErrors()->assertRedirect('/opening-balances');

        $this->assertEqualsWithDelta(1000, $this->ledger('1000'), 0.001);     // cash
        $this->assertEqualsWithDelta(2000, $this->ledger('1010'), 0.001);     // bank
        $this->assertEqualsWithDelta(3000, $this->ledger('1200'), 0.001);     // stock
        $this->assertEqualsWithDelta(10000, $this->ledger('1310'), 0.001);    // equipment at cost
        $this->assertEqualsWithDelta(-4000, $this->ledger('1390'), 0.001);    // written off
        $this->assertEqualsWithDelta(-12000, $this->ledger('3000'), 0.001);   // the owners: 1,000 + 2,000 + 3,000 + 6,000

        $opening = OpeningBalance::query()->firstOrFail();
        $this->assertSame('posted', $opening->status);
        $this->assertEqualsWithDelta(12000, (float) $opening->equity, 0.001);
        $this->assertEqualsWithDelta(0, (float) $opening->liabilities, 0.001);
        $this->assertSame('2026-11-01', $opening->as_of->toDateString());
    }

    public function test_each_branch_cash_box_gets_its_own_entry_so_the_branch_cash_is_right(): void
    {
        $second = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'North', 'code' => 'NTH']);
        $this->signIn(UserRole::Accountant);
        $this->save(['bank' => 0, 'stock' => 0, 'equipment' => [], 'cash' => [['branch_id' => $this->mainBranch(), 'amount' => 700], ['branch_id' => $second->id, 'amount' => 300]]])->assertSessionHasNoErrors();

        $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->where('is_opening_balance', true)->orderBy('branch_id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame([$this->mainBranch(), $second->id], $entries->pluck('branch_id')->all());
        $this->assertEqualsWithDelta(1000, $this->ledger('1000'), 0.001);
    }

    public function test_every_entry_is_marked_as_an_opening_entry_and_is_dated_on_the_starting_date(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save()->assertSessionHasNoErrors();

        $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->get();
        $this->assertNotEmpty($entries);
        foreach ($entries as $e) {
            $this->assertTrue((bool) $e->is_opening_balance);
            $this->assertSame('2026-11-01', $e->date->toDateString());
        }
    }

    public function test_saving_with_nothing_entered_is_refused(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save(['cash' => [], 'bank' => 0, 'stock' => 0, 'equipment' => []])->assertSessionHasErrors('amounts');
        $this->assertSame(0, OpeningBalance::query()->count());
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->count());
    }

    public function test_it_cannot_be_saved_twice_and_a_second_try_adds_nothing(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save()->assertSessionHasNoErrors();
        $count = JournalEntry::withoutGlobalScopes()->count();

        $this->save()->assertSessionHasErrors('as_of');
        $this->assertSame($count, JournalEntry::withoutGlobalScopes()->count());
        $this->assertEqualsWithDelta(1000, $this->ledger('1000'), 0.001);
    }

    public function test_writing_off_more_than_the_cost_is_refused(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save(['equipment' => [['name' => 'Old', 'group' => 'medical', 'cost' => 100, 'accumulated' => 150]]])->assertSessionHasErrors('equipment.0.accumulated');
        $this->assertSame(0, OpeningBalance::query()->count());
    }

    public function test_bad_input_is_refused(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save(['bank' => -5])->assertSessionHasErrors('bank');
        $this->save(['as_of' => 'not a date'])->assertSessionHasErrors('as_of');
        $this->save(['equipment' => [['name' => 'X', 'group' => 'spaceship', 'cost' => 10]]])->assertSessionHasErrors('equipment.0.group');
        $this->save(['cash' => [['branch_id' => 999999, 'amount' => 10]]])->assertSessionHasErrors('cash.0.branch_id');
        $this->assertSame(0, OpeningBalance::query()->count());
    }

    public function test_a_closed_month_refuses_an_opening_dated_in_it(): void
    {
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);
        $this->signIn(UserRole::Owner);

        $this->save(['as_of' => '2026-10-31'])->assertSessionHasErrors();
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->count());
    }

    public function test_clearing_reverses_the_entries_and_lets_the_figures_be_entered_again(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save()->assertSessionHasNoErrors();
        $opening = OpeningBalance::query()->firstOrFail();

        $this->clearIt($opening->id, ['reason' => 'Typed the wrong stock'])->assertSessionHasNoErrors();

        $this->assertSame('cleared', $opening->refresh()->status);
        $this->assertSame('Typed the wrong stock', $opening->clear_reason);
        foreach (['1000', '1010', '1200', '1310', '1390', '3000'] as $code) {
            $this->assertEqualsWithDelta(0, $this->ledger($code), 0.001, "account {$code} is back to nothing");
        }
        $this->assertGreaterThan(0, JournalEntry::withoutGlobalScopes()->whereNotNull('reverses_id')->count());     // nothing was deleted

        $this->save(['stock' => 3500])->assertSessionHasNoErrors();                                                  // and a new one can be saved
        $this->assertEqualsWithDelta(3500, $this->ledger('1200'), 0.001);
        $this->assertSame(2, OpeningBalance::query()->count());
    }

    public function test_clearing_needs_a_reason(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save()->assertSessionHasNoErrors();
        $opening = OpeningBalance::query()->firstOrFail();

        $this->clearIt($opening->id, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->clearIt($opening->id, ['reason' => 'ab'])->assertSessionHasErrors('reason');
        $this->assertSame('posted', $opening->refresh()->status);
    }

    public function test_once_a_real_transaction_is_recorded_the_opening_can_no_longer_be_cleared(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save()->assertSessionHasNoErrors();
        $opening = OpeningBalance::query()->firstOrFail();
        $this->assertNull(OpeningBalanceService::blockedReason($opening));

        $this->openShift(0);
        $invoice = $this->issuedInvoice([[$this->service(450), 1]]);
        $this->assertNotNull($invoice->id);

        $this->assertNotNull(OpeningBalanceService::blockedReason($opening->refresh()));
        $this->clearIt($opening->id, ['reason' => 'Too late now'])->assertSessionHasErrors('clear');
        $this->assertSame('posted', $opening->refresh()->status);
    }

    public function test_the_screen_shows_the_saved_figures_and_whether_they_can_still_be_redone(): void
    {
        $this->signIn(UserRole::Owner);
        $this->get('/opening-balances')->assertInertia(fn ($p) => $p->component('OpeningBalance/Index')->where('opening', null)->has('branch_list', 1));

        $this->save()->assertSessionHasNoErrors();
        $this->get('/opening-balances')->assertInertia(fn ($p) => $p->where('opening.equity', 12000)->where('opening.blocked', null)->has('opening.entries', 2));
    }

    public function test_saving_and_clearing_are_written_in_the_audit_log(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save()->assertSessionHasNoErrors();
        $this->clearIt(OpeningBalance::query()->firstOrFail()->id, ['reason' => 'Redo it'])->assertSessionHasNoErrors();

        $this->assertSame(1, AuditLog::query()->where('event', 'opening.posted')->count());
        $this->assertSame(1, AuditLog::query()->where('event', 'opening.cleared')->count());
    }

    public function test_one_clinic_cannot_clear_the_opening_of_another(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save()->assertSessionHasNoErrors();
        $opening = OpeningBalance::query()->firstOrFail();

        $other = $this->makeCompany();
        $this->actingAs($this->makeUser(UserRole::Owner, $other));
        $this->clearIt($opening->id, ['reason' => 'Not mine'])->assertNotFound();
        $this->assertSame('posted', $opening->refresh()->status);
    }

    // ── patients who owe, patients who paid ahead ───────────────────────

    private function saveWithPatients(array $owing, array $advances = [], array $over = [])
    {
        return $this->save(array_merge(['cash' => [], 'bank' => 0, 'stock' => 0, 'equipment' => [], 'owing' => $owing, 'advances' => $advances], $over));
    }

    public function test_a_patient_who_owes_becomes_an_issued_invoice_that_the_books_show_as_owed(): void
    {
        $this->signIn(UserRole::Owner);
        $salma = $this->patient();
        $this->saveWithPatients([['patient_id' => $salma->id, 'amount' => 500]])->assertSessionHasNoErrors();

        $invoice = Invoice::query()->where('patient_id', $salma->id)->firstOrFail();
        $this->assertTrue($invoice->is_opening);
        $this->assertSame('issued', $invoice->status);
        $this->assertEqualsWithDelta(500, (float) $invoice->total, 0.001);
        $this->assertEqualsWithDelta(500, $invoice->due(), 0.001);
        $this->assertEqualsWithDelta(500, $this->ledger('1100'), 0.001);       // what patients owe
        $this->assertEqualsWithDelta(-500, $this->ledger('3000'), 0.001);      // the owners
    }

    public function test_the_cashier_can_collect_an_opening_invoice_like_any_other(): void
    {
        $this->signIn(UserRole::Owner);
        $salma = $this->patient();
        $this->saveWithPatients([['patient_id' => $salma->id, 'amount' => 500]])->assertSessionHasNoErrors();
        $invoice = Invoice::query()->where('patient_id', $salma->id)->firstOrFail();

        $this->openShift(0);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 200])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(300, $invoice->refresh()->due(), 0.001);
        $this->assertEqualsWithDelta(300, $this->ledger('1100'), 0.001);
        $this->assertEqualsWithDelta(200, $this->ledger('1000'), 0.001);
    }

    public function test_an_opening_invoice_cannot_be_set_back_to_draft_cancelled_or_credited(): void
    {
        $this->signIn(UserRole::Owner);
        $salma = $this->patient();
        $this->saveWithPatients([['patient_id' => $salma->id, 'amount' => 500]])->assertSessionHasNoErrors();
        $invoice = Invoice::query()->where('patient_id', $salma->id)->firstOrFail();
        $this->assertTrue($invoice->hasPayments());

        Cache::flush();
        $this->assertContains($this->post("/invoices/{$invoice->id}/draft")->getStatusCode(), [302, 403, 422]);
        Cache::flush();
        $this->assertContains($this->post("/invoices/{$invoice->id}/cancel", ['reason' => 'Try'])->getStatusCode(), [302, 403, 422]);
        Cache::flush();
        $this->assertContains($this->post("/invoices/{$invoice->id}/credit-notes", ['lines' => [], 'reason' => 'Try'])->getStatusCode(), [302, 403, 422]);

        $this->assertSame('issued', $invoice->refresh()->status);
        $this->assertEqualsWithDelta(500, $this->ledger('1100'), 0.001);
    }

    public function test_a_patient_who_paid_ahead_gets_that_credit_and_the_clinic_owes_it(): void
    {
        $this->signIn(UserRole::Accountant);
        $nour = $this->patient();
        $this->saveWithPatients([], [['patient_id' => $nour->id, 'amount' => 200]])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(200, PatientCredit::balance($nour->id), 0.001);
        $this->assertEqualsWithDelta(-200, $this->ledger('2300'), 0.001);     // the clinic owes it
        $this->assertEqualsWithDelta(200, $this->ledger('3000'), 0.001);      // so the owners' share is below zero
        $opening = OpeningBalance::query()->firstOrFail();
        $this->assertEqualsWithDelta(-200, (float) $opening->equity, 0.001);
        $this->assertEqualsWithDelta(200, (float) $opening->liabilities, 0.001);
    }

    public function test_the_advance_can_be_used_on_the_next_bill(): void
    {
        $this->signIn(UserRole::Owner);
        $nour = $this->patient();
        $this->saveWithPatients([], [['patient_id' => $nour->id, 'amount' => 200]])->assertSessionHasNoErrors();

        $this->openShift(0);
        $invoice = $this->issuedInvoice([[$this->service(150), 1]], [], $nour);
        $this->pay($invoice, ['credit_amount' => 150])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(50, PatientCredit::balance($nour->id), 0.001);
    }

    public function test_clearing_takes_back_the_opening_invoices_and_advances_but_keeps_them_visible(): void
    {
        $this->signIn(UserRole::Owner);
        [$salma, $nour] = [$this->patient(), $this->patient()];
        $this->saveWithPatients([['patient_id' => $salma->id, 'amount' => 500]], [['patient_id' => $nour->id, 'amount' => 200]])->assertSessionHasNoErrors();

        $this->clearIt(OpeningBalance::query()->firstOrFail()->id, ['reason' => 'Wrong list'])->assertSessionHasNoErrors();

        $this->assertSame('cancelled', Invoice::query()->where('patient_id', $salma->id)->firstOrFail()->status);
        $this->assertSame('voided', Payment::query()->where('patient_id', $nour->id)->firstOrFail()->status);
        $this->assertEqualsWithDelta(0, PatientCredit::balance($nour->id), 0.001);
        foreach (['1100', '2300', '3000'] as $code) {
            $this->assertEqualsWithDelta(0, $this->ledger($code), 0.001);
        }
    }

    public function test_a_patient_of_another_clinic_cannot_be_used(): void
    {
        $this->signIn(UserRole::Owner);
        $other  = $this->makeCompany();
        $theirs = \App\Models\Patient::factory()->create(['company_id' => $other->id]);

        $this->saveWithPatients([['patient_id' => $theirs->id, 'amount' => 10]])->assertSessionHasErrors('owing.0.patient_id');
        $this->saveWithPatients([], [['patient_id' => $theirs->id, 'amount' => 10]])->assertSessionHasErrors('advances.0.patient_id');
        $this->assertSame(0, OpeningBalance::query()->count());
    }

    public function test_an_amount_of_zero_for_a_patient_is_refused(): void
    {
        $this->signIn(UserRole::Owner);
        $salma = $this->patient();
        $this->saveWithPatients([['patient_id' => $salma->id, 'amount' => 0]])->assertSessionHasErrors('owing.0.amount');
    }

    /** A clinic that cleared its opening before the fix has a reversal that is not marked: the update marks it, and nothing else. */
    public function test_the_update_marks_old_reversals_of_opening_entries_only(): void
    {
        $this->signIn(UserRole::Owner);
        $lines = [['account' => '1000', 'debit' => 50, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 50]];
        $opening = JournalService::post($this->company->id, '2026-11-01', 'Opening', $lines, opening: true);
        $sale = JournalService::post($this->company->id, '2026-11-01', 'Something else', $lines);
        $backOpening = JournalService::reverse($opening, 'Typed wrong');
        $backSale = JournalService::reverse($sale, 'Typed wrong');
        $flag = fn ($e) => (bool) DB::table('journal_entries')->where('id', $e->id)->value('is_opening_balance');
        $this->assertSame([true, false], [$flag($backOpening), $flag($backSale)], 'a new reversal is marked as it is made');

        DB::table('journal_entries')->where('id', $backOpening->id)->update(['is_opening_balance' => false]);   // as it was before the fix
        (require database_path('migrations/2027_01_11_000001_mark_reversals_of_opening_entries.php'))->up();
        $this->assertSame([true, true, false, false], [$flag($opening), $flag($backOpening), $flag($sale), $flag($backSale)]);
    }

    // ── a claim holds an opening invoice ────────────────────────────────

    /** The insurer owed 900 on day one, and the accountant puts it in a claim. */
    private function claimed(): array
    {
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['insurance' => true])]);
        $this->signIn(UserRole::Owner);
        $insurer = $this->insurer()->insurer;
        $this->save(['cash' => [], 'bank' => 0, 'stock' => 0, 'equipment' => [], 'insurers' => [['insurer_id' => $insurer->id, 'amount' => 900]]])->assertSessionHasNoErrors();
        Cache::flush();
        $this->post('/claims', ['insurer_id' => $insurer->id, 'invoice_ids' => [Invoice::query()->where('is_opening', true)->value('id')]])->assertSessionHasNoErrors();

        return [OpeningBalance::query()->firstOrFail(), Claim::query()->firstOrFail()];
    }

    private function press(string $url, array $data = [], string $verb = 'post')
    {
        Cache::flush();

        return $this->{$verb}($url, $data);
    }

    public function test_an_opening_with_an_invoice_in_a_draft_claim_cannot_be_cleared_until_the_claim_is_deleted(): void
    {
        [$opening, $claim] = $this->claimed();
        $why = __('ui.ob_in_claim', ['number' => $claim->number]);

        $this->clearIt($opening->id, ['reason' => 'Typed wrong'])->assertSessionHasErrors(['clear' => $why]);
        $this->assertSame('posted', $opening->refresh()->status);
        $this->assertSame('issued', Invoice::query()->where('is_opening', true)->value('status'));
        $this->assertEqualsWithDelta(900, $this->ledger('1110'), 0.001);
        $this->get('/opening-balances')->assertInertia(fn ($p) => $p->where('opening.blocked', $why));

        $this->press("/claims/{$claim->id}", [], 'delete')->assertSessionHasNoErrors();
        $this->clearIt($opening->id, ['reason' => 'Typed wrong'])->assertSessionHasNoErrors();
        $this->assertSame('cleared', $opening->refresh()->status);
        $this->assertEqualsWithDelta(0, $this->ledger('1110'), 0.001);
    }

    public function test_an_opening_in_a_sent_claim_cannot_be_cleared_until_the_insurer_refuses_and_the_invoice_is_taken_out(): void
    {
        [$opening, $claim] = $this->claimed();
        $this->press("/claims/{$claim->id}/submit")->assertSessionHasNoErrors();

        $this->clearIt($opening->id, ['reason' => 'Typed wrong'])->assertSessionHasErrors(['clear' => __('ui.ob_in_claim_sent', ['number' => $claim->number])]);
        $this->assertSame('posted', $opening->refresh()->status);

        $line = ClaimInvoice::query()->firstOrFail();
        $this->press("/claims/{$claim->id}/respond", ['answers' => [['claim_invoice_id' => $line->id, 'approved' => 0, 'reason' => 'Not ours']]])->assertSessionHasNoErrors();
        $this->clearIt($opening->id, ['reason' => 'Typed wrong'])->assertSessionHasErrors('clear');                       // refused, but still in the claim
        $this->press("/claims/{$claim->id}/release", ['claim_invoice_id' => $line->id])->assertSessionHasNoErrors();
        $this->clearIt($opening->id, ['reason' => 'Typed wrong'])->assertSessionHasNoErrors();
        $this->assertSame('cleared', $opening->refresh()->status);
    }

    public function test_the_claim_of_another_clinic_does_not_stop_the_clearing(): void
    {
        $this->claimed();
        $other = $this->makeCompany();
        Branch::factory()->create(['company_id' => $other->id]);
        $this->actingAs($this->makeUser(UserRole::Owner, $other));
        $this->company = $other;
        $this->save(['cash' => [], 'equipment' => []])->assertSessionHasNoErrors();
        $theirs = OpeningBalance::query()->firstOrFail();

        $this->clearIt($theirs->id, ['reason' => 'Typed wrong'])->assertSessionHasNoErrors();
        $this->assertSame('cleared', $theirs->refresh()->status);
    }

    // ── cleared on the day it was made ──────────────────────────────────

    public function test_an_opening_cleared_a_month_later_leaves_the_first_month_with_the_right_figures(): void
    {
        $this->signIn(UserRole::Owner);
        $bank = fn (float $amount) => ['as_of' => '2026-10-01', 'cash' => [], 'bank' => $amount, 'stock' => 0, 'equipment' => []];
        $this->save($bank(100000))->assertSessionHasNoErrors();
        $this->clearIt(OpeningBalance::query()->firstOrFail()->id, ['reason' => 'Typed wrong'])->assertSessionHasNoErrors();        // on 2 November
        $this->save($bank(90000))->assertSessionHasNoErrors();

        $on = fn (string $day) => round((float) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.company_id', $this->company->id)->where('a.code', '1010')->where('e.date', '<=', $day)->sum(DB::raw('l.debit - l.credit')), 2);
        $this->assertSame([90000.0, 90000.0, 90000.0], [$on('2026-10-01'), $on('2026-10-31'), $on('2026-11-02')]);

        $back = JournalEntry::withoutGlobalScopes()->whereNotNull('reverses_id')->firstOrFail();
        $this->assertSame('2026-10-01', $back->date->toDateString());
        $this->assertSame([['1010', 0.0, 100000.0], ['3000', 100000.0, 0.0]], $this->linesOf($back->id));
        $this->get('/statements?from=2026-11-01&to=2026-11-02&compare=0')->assertInertia(fn ($p) => $p->where('pack.cash.opening_cash', fn ($v) => abs($v - 90000) < 0.001)->where('pack.cash.closing_cash', fn ($v) => abs($v - 90000) < 0.001));
    }

    public function test_an_opening_of_a_closed_month_cannot_be_cleared(): void
    {
        $this->signIn(UserRole::Owner);
        $this->save(['as_of' => '2026-10-01'])->assertSessionHasNoErrors();
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->clearIt(OpeningBalance::query()->firstOrFail()->id, ['reason' => 'Typed wrong'])->assertSessionHasErrors('clear');
        $this->assertSame('posted', OpeningBalance::query()->value('status'));
        $this->assertEqualsWithDelta(2000, $this->ledger('1010'), 0.001);
    }

    // ── the opening comes before the first record ───────────────────────

    private function sale(string $date): JournalEntry
    {
        return JournalService::post($this->company->id, $date, 'A sale', [['account' => '1000', 'debit' => 300, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 300]], null, $this->mainBranch());
    }

    public function test_an_opening_after_the_first_record_is_refused_and_one_on_its_day_is_accepted(): void
    {
        $this->signIn(UserRole::Owner);
        $this->sale('2026-10-20');

        $this->save(['as_of' => '2026-11-01'])->assertSessionHasErrors(['as_of' => __('ui.ob_books_from', ['date' => '2026-10-20'])]);
        $this->assertSame(0, OpeningBalance::query()->count());
        $this->assertEqualsWithDelta(0, $this->ledger('3000'), 0.001);

        $this->save(['as_of' => '2026-10-20'])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(1300, $this->ledger('1000'), 0.001);
    }

    public function test_a_record_that_was_taken_back_does_not_stop_an_opening(): void
    {
        $this->signIn(UserRole::Owner);
        JournalService::reverse($this->sale('2026-08-15'), 'Typed wrong');

        $this->save(['as_of' => '2026-10-01'])->assertSessionHasNoErrors();
        $this->assertSame(1, OpeningBalance::query()->count());
    }

    public function test_the_records_of_another_clinic_do_not_stop_an_opening(): void
    {
        $this->sale('2026-08-15');
        $this->company = $this->makeCompany();
        Branch::factory()->create(['company_id' => $this->company->id]);
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));

        $this->save(['cash' => []])->assertSessionHasNoErrors();
    }

    public function test_a_patient_line_with_an_amount_and_no_patient_is_refused_and_nothing_is_saved(): void
    {
        $this->signIn(UserRole::Owner);

        $this->saveWithPatients([['patient_id' => $this->patient()->id, 'amount' => 200], ['patient_id' => null, 'amount' => 300]])->assertSessionHasErrors('owing.1.patient_id');
        $this->assertSame([0, 0], [OpeningBalance::query()->count(), Invoice::query()->count()]);
    }
}

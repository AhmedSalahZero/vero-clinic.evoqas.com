<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Patient;
use App\Models\PatientPayer;
use App\Models\Payment;
use App\Services\PatientCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 5, step 3 — credit notes: taking lines back, the entry that mirrors the invoice, and what happens to money already paid. */
class CreditNotesTest extends TestCase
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

    /** @param array<int, array{0: int, 1: int}> $lines [invoice line id, quantity] */
    private function credit(Invoice $invoice, array $lines, array $extra = [])
    {
        Cache::flush();

        return $this->post("/invoices/{$invoice->id}/credit-notes", array_merge([
            'lines' => collect($lines)->map(fn ($l) => ['invoice_line_id' => $l[0], 'quantity' => $l[1]])->all(), 'reason' => 'Not performed',
        ], $extra));
    }

    private function line(Invoice $invoice, int $index = 0): int
    {
        return $invoice->lines()->orderBy('id')->get()[$index]->id;
    }

    public function test_a_credit_note_takes_a_line_back_and_mirrors_the_invoice_entry(): void
    {
        $this->signIn(UserRole::BranchManager);
        $invoice = $this->issuedInvoice([[$this->service(450), 1], [$this->service(300, 'proc'), 1]]);

        $this->credit($invoice, [[$this->line($invoice, 1), 1]])->assertSessionHasNoErrors()->assertRedirect("/invoices/{$invoice->id}");

        $note = CreditNote::firstOrFail();
        $this->assertSame('CN-2026-11-00001', $note->number);
        $this->assertSame($invoice->id, $note->invoice_id);
        $this->assertEquals(300, $note->subtotal);
        $this->assertEquals(0, $note->discount_amount);
        $this->assertEquals(0, $note->vat_amount);
        $this->assertEquals(300, $note->total);
        $this->assertSame('none', $note->settlement);
        $this->assertSame('2026-11-02', $note->credit_date->toDateString());
        $this->assertEquals([['1100', 0.0, 300.0], ['4020', 300.0, 0.0]], $this->linesOf($note->journal_entry_id));

        $invoice->refresh();
        $this->assertEquals(300, $invoice->credited_amount);
        $this->assertEquals(750, $invoice->patient_share, 'the invoice itself is not changed');
        $this->assertSame(450.0, $invoice->due());
        $this->assertSame(450.0, $this->ledger('1100'));
        $this->assertSame(450.0, $this->ledger('4010') * -1);
        $this->assertSame(0.0, $this->ledger('4020'), 'the revenue of the ECG is back to nothing');
        $this->assertDatabaseHas('audit_logs', ['event' => 'credit_note.issued', 'subject_id' => $note->id]);
    }

    public function test_a_line_can_be_credited_in_pieces_but_never_more_than_it_has(): void
    {
        $this->signIn(UserRole::BranchManager);
        $invoice = $this->issuedInvoice([[$this->service(300, 'proc'), 2]]);
        $id = $this->line($invoice);

        $this->credit($invoice, [[$id, 3]])->assertSessionHasErrors('lines.0.quantity');
        $this->credit($invoice, [[$id, 1]])->assertSessionHasNoErrors();
        $this->credit($invoice, [[$id, 2]])->assertSessionHasErrors('lines.0.quantity');       // only one left
        $this->credit($invoice, [[$id, 1]])->assertSessionHasNoErrors();
        $this->credit($invoice, [[$id, 1]])->assertSessionHasErrors('lines.0.quantity');       // all of it is back

        $this->assertSame(['CN-2026-11-00001', 'CN-2026-11-00002'], CreditNote::orderBy('id')->pluck('number')->all());
        $this->assertEquals(600, $invoice->fresh()->credited_amount);
        $this->assertSame(0.0, $invoice->fresh()->due());
        $this->assertSame(0.0, $this->ledger('1100'));

        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->where("billing.credited_quantity.{$id}", 2)->has('billing.credit_notes', 2));
    }

    public function test_a_credit_note_gives_back_its_share_of_the_discount_and_the_vat(): void
    {
        $this->signIn(UserRole::BranchManager);
        $laser = $this->service(1500, 'derm', true);
        $invoice = $this->issuedInvoice([[$laser, 2]], ['discount_type' => 'percent', 'discount_value' => 10, 'discount_reason' => 'Regular patient']);
        $this->assertEquals(3078, $invoice->total, '3,000 less 300, plus 14% of 2,700');
        $id = $this->line($invoice);

        $this->credit($invoice, [[$id, 1]])->assertSessionHasNoErrors();

        $first = CreditNote::firstOrFail();
        $this->assertEquals(1500, $first->subtotal);
        $this->assertEquals(150, $first->discount_amount);
        $this->assertEquals(189, $first->vat_amount);
        $this->assertEquals(1539, $first->total);
        $this->assertEquals([['1100', 0.0, 1539.0], ['2100', 189.0, 0.0], ['4040', 1500.0, 0.0], ['4090', 0.0, 150.0]], $this->linesOf($first->journal_entry_id));

        $this->credit($invoice, [[$id, 1]])->assertSessionHasNoErrors();                         // the rest takes exactly what is left
        $this->assertEquals(3078, $invoice->fresh()->credited_amount);
        $this->assertSame(0.0, $invoice->fresh()->due());
        $this->assertSame(0.0, $this->ledger('1100'));
        $this->assertSame(0.0, $this->ledger('2100'), 'the VAT is back to nothing');
        $this->assertSame(0.0, $this->ledger('4040'));
        $this->assertSame(0.0, $this->ledger('4090'));
    }

    // ── money already paid ─────────────────────────────────────────────

    private function paidInvoice(string $method = 'cash'): Invoice
    {
        $this->signIn(UserRole::BranchManager);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(550), 1], [$this->service(450), 1]]);
        $this->pay($invoice, ['method' => $method, 'amount' => 1000])->assertSessionHasNoErrors();

        return $invoice->refresh();
    }

    public function test_when_the_patient_has_paid_more_than_he_now_owes_the_way_to_settle_it_must_be_chosen(): void
    {
        $invoice = $this->paidInvoice();

        $this->credit($invoice, [[$this->line($invoice, 1), 1]])->assertSessionHasErrors('settlement');
        $this->assertSame(0, CreditNote::count());
        $this->credit($invoice, [[$this->line($invoice, 1), 1]], ['settlement' => 'gift'])->assertSessionHasErrors('settlement');
        $this->assertSame(0, CreditNote::count());
    }

    public function test_the_overpaid_part_can_be_kept_as_the_patients_credit(): void
    {
        $invoice = $this->paidInvoice();

        $this->credit($invoice, [[$this->line($invoice, 1), 1]], ['settlement' => 'credit'])->assertSessionHasNoErrors();

        $note = CreditNote::firstOrFail();
        $this->assertSame('credit', $note->settlement);
        $this->assertEquals(450, $note->refund_amount);
        $this->assertEquals([['1100', 0.0, 450.0], ['1100', 450.0, 0.0], ['2300', 0.0, 450.0], ['4010', 450.0, 0.0]], $this->linesOf($note->journal_entry_id));
        $invoice->refresh();
        $this->assertEquals(550, $invoice->paid_amount);
        $this->assertSame(0.0, $invoice->due());
        $this->assertSame('paid', $invoice->payStatus());
        $this->assertSame(450.0, PatientCredit::balance($invoice->patient_id));
        $this->assertSame(0.0, $this->ledger('1100'));
        $this->assertSame(-450.0, $this->ledger('2300'));
        $this->assertSame(1000.0, $this->ledger('1000'), 'no money left the drawer');
    }

    public function test_the_overpaid_part_can_be_given_back_in_cash_from_the_drawer(): void
    {
        $invoice = $this->paidInvoice();

        $this->credit($invoice, [[$this->line($invoice, 1), 1]], ['settlement' => 'cash'])->assertSessionHasNoErrors();

        $note = CreditNote::firstOrFail();
        $this->assertSame('cash', $note->settlement);
        $refund = Payment::where('type', 'refund')->firstOrFail();
        $this->assertSame('invoice', $refund->source);
        $this->assertSame($note->id, $refund->credit_note_id);
        $this->assertSame('cash', $refund->method);
        $this->assertEquals(450, $refund->amount);
        $this->assertSame('RC-2026-11-00002', $refund->number);
        $this->assertNotNull($refund->shift_id);
        $this->assertEquals([['1000', 0.0, 450.0], ['1100', 450.0, 0.0]], $this->linesOf($refund->journal_entry_id));
        $invoice->refresh();
        $this->assertEquals(550, $invoice->paid_amount);
        $this->assertSame(0.0, $invoice->due());
        $this->assertSame(550.0, $this->ledger('1000'));
        $this->assertSame(0.0, $this->ledger('1100'));
        $this->assertSame(0.0, PatientCredit::balance($invoice->patient_id));
    }

    public function test_the_overpaid_part_can_be_given_back_to_the_bank(): void
    {
        $invoice = $this->paidInvoice('card');

        $this->credit($invoice, [[$this->line($invoice, 1), 1]], ['settlement' => 'bank'])->assertSessionHasNoErrors();

        $refund = Payment::where('type', 'refund')->firstOrFail();
        $this->assertSame('transfer', $refund->method);
        $this->assertEquals([['1010', 0.0, 450.0], ['1100', 450.0, 0.0]], $this->linesOf($refund->journal_entry_id));
        $this->assertSame(550.0, $this->ledger('1010'));
    }

    public function test_cash_cannot_be_given_back_when_the_cash_is_not_there(): void
    {
        $invoice = $this->paidInvoice('card');                                                   // he paid by card: the drawer is empty

        $this->credit($invoice, [[$this->line($invoice, 1), 1]], ['settlement' => 'cash'])->assertSessionHasErrors('settlement');

        $this->assertStringContainsString('Available', session('errors')->first('settlement'));
        $this->assertSame(0, CreditNote::count(), 'nothing was left half done');
        $this->assertSame(0, Payment::where('type', 'refund')->count());
        $this->assertEquals(0, $invoice->fresh()->credited_amount);
        $this->assertSame(0.0, $this->ledger('1100'), 'the books did not move');
    }

    public function test_the_bank_cannot_be_overdrawn_by_a_refund(): void
    {
        $invoice = $this->paidInvoice('cash');                                                   // he paid in cash: the bank account is empty

        $this->credit($invoice, [[$this->line($invoice, 1), 1]], ['settlement' => 'bank'])->assertSessionHasErrors('settlement');

        $this->assertStringContainsString('bank', session('errors')->first('settlement'));
        $this->assertSame(0, CreditNote::count(), 'nothing was left half done');
        $this->assertSame(0, Payment::where('type', 'refund')->count());
        $this->assertSame(0.0, $this->ledger('1010'), 'the bank stays at zero, never below');
    }

    public function test_money_given_back_needs_an_open_shift(): void
    {
        $invoice = $this->paidInvoice();
        $this->signIn(UserRole::Accountant);                                                     // no shift of their own

        $this->credit($invoice, [[$this->line($invoice, 1), 1]], ['settlement' => 'cash'])->assertSessionHasErrors('shift');

        $this->assertSame(0, CreditNote::count());
    }

    // ── who may, and when ──────────────────────────────────────────────

    public function test_the_front_desk_can_credit_up_to_the_limit_and_managers_without_one(): void
    {
        $this->signIn(UserRole::BranchManager);
        $invoice = $this->issuedInvoice([[$this->service(300), 1], [$this->service(600, 'proc'), 1]]);

        $this->signIn(UserRole::Receptionist);
        $this->credit($invoice, [[$this->line($invoice, 1), 1]])->assertSessionHasErrors('lines');   // 600 is above the 500 a receptionist may
        $this->assertSame(0, CreditNote::count());
        $this->credit($invoice, [[$this->line($invoice, 0), 1]])->assertSessionHasNoErrors();        // 300 is fine
        $this->assertSame(1, CreditNote::count());

        $this->signIn(UserRole::Accountant);
        $this->credit($invoice, [[$this->line($invoice, 1), 1]])->assertSessionHasNoErrors();
        $this->assertSame(2, CreditNote::count());
    }

    public function test_the_limit_comes_from_settings(): void
    {
        $this->company->update(['settings' => ['refund_limit_staff' => 1000]]);
        $this->signIn(UserRole::Cashier);
        $invoice = $this->issuedInvoice([[$this->service(900), 1]]);

        $this->credit($invoice, [[$this->line($invoice), 1]])->assertSessionHasNoErrors();
        $this->assertSame(1, CreditNote::count());
    }

    public function test_only_an_issued_invoice_can_be_credited(): void
    {
        $this->signIn(UserRole::BranchManager);
        $s = $this->service(100);
        $this->post('/invoices', ['patient_id' => $this->patient()->id]);
        $draft = Invoice::firstOrFail();
        $this->putJson("/invoices/{$draft->id}", ['lines' => [['service_id' => $s->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0]);

        $this->credit($draft, [[$draft->lines()->firstOrFail()->id, 1]])->assertStatus(422);

        $cancelled = $this->issuedInvoice([[$s, 1]]);
        Cache::flush();
        $this->post("/invoices/{$cancelled->id}/cancel", ['reason' => 'x']);
        $this->credit($cancelled, [[$this->line($cancelled), 1]])->assertStatus(422);
        $this->assertSame(0, CreditNote::count());
    }

    public function test_a_credit_note_needs_a_real_line_a_quantity_and_a_reason(): void
    {
        $this->signIn(UserRole::BranchManager);
        $invoice = $this->issuedInvoice([[$this->service(100), 1]]);
        $other = $this->issuedInvoice([[$this->service(100), 1]]);

        $this->credit($invoice, [])->assertSessionHasErrors('lines');
        $this->credit($invoice, [[$this->line($invoice), 0]])->assertSessionHasErrors('lines.0.quantity');
        $this->credit($invoice, [[$this->line($other), 1]])->assertSessionHasErrors('lines.0.quantity');       // a line of another invoice
        $this->credit($invoice, [[999999, 1]])->assertSessionHasErrors('lines.0.quantity');
        $this->credit($invoice, [[$this->line($invoice), 1]], ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(0, CreditNote::count());
    }

    public function test_a_credit_note_corrects_a_closed_month_from_the_open_one(): void
    {
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->signIn(UserRole::Owner);
        $invoice = $this->issuedInvoice([[$this->service(450), 1]]);
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);
        Carbon::setTestNow('2026-11-02 10:00:00');

        Cache::flush();
        $this->post("/invoices/{$invoice->id}/draft")->assertSessionHasErrors('invoice_date');          // October is closed: it cannot be edited

        $this->credit($invoice, [[$this->line($invoice), 1]])->assertSessionHasNoErrors();               // but it can be corrected from November

        $note = CreditNote::firstOrFail();
        $this->assertSame('2026-11-02', $note->credit_date->toDateString());
        $this->assertSame('2026-11-02', JournalEntry::withoutGlobalScopes()->findOrFail($note->journal_entry_id)->date->toDateString());
        $this->assertSame('2026-10-20', $invoice->fresh()->invoice_date->toDateString());
    }

    public function test_an_invoice_with_a_credit_note_cannot_be_edited_or_cancelled(): void
    {
        $this->signIn(UserRole::Owner);
        $invoice = $this->issuedInvoice([[$this->service(450), 1], [$this->service(100), 1]]);
        $this->credit($invoice, [[$this->line($invoice, 1), 1]]);

        Cache::flush();
        $this->post("/invoices/{$invoice->id}/draft")->assertStatus(422);
        $this->post("/invoices/{$invoice->id}/cancel", ['reason' => 'x'])->assertStatus(422);
        $this->assertSame('issued', $invoice->fresh()->status);
    }

    // ── the pages ──────────────────────────────────────────────────────

    public function test_the_credit_note_page_and_isolation(): void
    {
        $this->signIn(UserRole::BranchManager);
        $invoice = $this->issuedInvoice([[$this->service(450), 1]]);
        $this->credit($invoice, [[$this->line($invoice), 1]], ['reason' => 'Patient declined']);
        $note = CreditNote::firstOrFail();

        $this->get("/credit-notes/{$note->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('CreditNotes/Show')
            ->where('note.number', 'CN-2026-11-00001')->where('note.total', 450)->where('note.reason', 'Patient declined')->has('lines', 1)->where('invoice.number', $invoice->number));

        $other = Company::factory()->create();
        $theirPatient = Patient::factory()->create(['company_id' => $other->id]);
        $theirInvoice = Invoice::create(['company_id' => $other->id, 'patient_id' => $theirPatient->id, 'invoice_date' => '2026-11-02', 'currency' => 'EGP', 'status' => 'issued']);
        $theirNote = CreditNote::create(['company_id' => $other->id, 'number' => 'CN-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'invoice_id' => $theirInvoice->id, 'patient_id' => $theirPatient->id, 'credit_date' => '2026-11-02', 'reason' => 'x']);

        $this->get("/credit-notes/{$theirNote->id}")->assertNotFound();
        $this->post("/invoices/{$theirInvoice->id}/credit-notes", ['lines' => [['invoice_line_id' => 1, 'quantity' => 1]], 'reason' => 'x'])->assertNotFound();
    }
}

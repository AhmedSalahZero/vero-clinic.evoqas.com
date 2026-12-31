<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\CashierShift;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Payment;
use App\Services\PatientCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 5, step 3 — taking money: shifts, payments, advances, credit, exchange differences, voiding, and cash that never goes negative. */
class PaymentsTest extends TestCase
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

    // ── who ────────────────────────────────────────────────────────────

    public function test_the_front_desk_and_managers_may_open_the_cashier_others_may_not(): void
    {
        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Receptionist, UserRole::Cashier] as $role) {
            $this->signIn($role);
            $this->get('/cashier')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Cashier/Index'));
        }
        foreach ([UserRole::Accountant, UserRole::Doctor, UserRole::Nurse] as $role) {
            $this->signIn($role);
            $this->get('/cashier')->assertForbidden();
        }
    }

    public function test_an_accountant_can_see_invoices_but_cannot_take_money(): void
    {
        $this->signIn(UserRole::Cashier);
        $invoice = $this->issuedInvoice([[$this->service(100), 1]]);

        $this->signIn(UserRole::Accountant);
        $this->get("/invoices/{$invoice->id}")->assertOk();
        $this->pay($invoice, ['method' => 'cash', 'amount' => 100])->assertForbidden();
        $this->post('/cashier/shifts', ['opening_float' => 0])->assertForbidden();
    }

    // ── shifts ─────────────────────────────────────────────────────────

    public function test_a_shift_is_opened_with_a_float_and_numbered(): void
    {
        $user = $this->signIn(UserRole::Cashier);

        $shift = $this->openShift(2000);

        $this->assertSame('SH-2026-11-00001', $shift->number);
        $this->assertSame('open', $shift->status);
        $this->assertEquals(2000, $shift->opening_float);
        $this->assertSame($user->id, $shift->cashier_id);
        $this->assertSame('2026-11-02 10:00:00', $shift->opened_at->toDateTimeString());
        $this->assertNotNull($shift->branch_id);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shift.opened', 'subject_id' => $shift->id, 'company_id' => $this->company->id]);

        Cache::flush();
        $this->post('/cashier/shifts', ['opening_float' => 100])->assertSessionHasErrors('shift');     // one open shift per person
        $this->assertSame(1, CashierShift::count());

        $this->signIn(UserRole::Receptionist);
        $this->assertSame('SH-2026-11-00002', $this->openShift(0)->number, 'another person opens their own');
    }

    public function test_the_float_must_be_a_sensible_number(): void
    {
        $this->signIn(UserRole::Cashier);

        $this->post('/cashier/shifts', [])->assertSessionHasErrors('opening_float');
        $this->post('/cashier/shifts', ['opening_float' => -5])->assertSessionHasErrors('opening_float');
        $this->post('/cashier/shifts', ['opening_float' => 'abc'])->assertSessionHasErrors('opening_float');
        $this->assertSame(0, CashierShift::count());
    }

    // ── payments ───────────────────────────────────────────────────────

    public function test_a_cash_payment_gets_a_receipt_and_posts_its_entry(): void
    {
        $this->signIn(UserRole::Cashier);
        $shift = $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(450), 1]]);

        $this->pay($invoice, ['method' => 'cash', 'amount' => 450, 'reference' => 'Counter'])->assertSessionHasNoErrors()->assertRedirect("/invoices/{$invoice->id}");

        $p = Payment::firstOrFail();
        $this->assertSame('RC-2026-11-00001', $p->number);
        $this->assertSame('payment', $p->type);
        $this->assertSame('posted', $p->status);
        $this->assertSame('cash', $p->method);
        $this->assertEquals(450, $p->amount);
        $this->assertEquals(450, $p->cleared);
        $this->assertEquals(0, $p->fx_difference);
        $this->assertSame($shift->id, $p->shift_id);
        $this->assertSame($shift->branch_id, $p->branch_id);
        $this->assertSame($invoice->id, $p->invoice_id);
        $this->assertSame('Counter', $p->reference);
        $this->assertSame('2026-11-02 10:00:00', $p->paid_at->toDateTimeString());
        $this->assertEquals([['1000', 450.0, 0.0], ['1100', 0.0, 450.0]], $this->linesOf($p->journal_entry_id));

        $invoice->refresh();
        $this->assertEquals(450, $invoice->paid_amount);
        $this->assertSame(0.0, $invoice->due());
        $this->assertSame('paid', $invoice->payStatus());
        $this->assertSame(450.0, $this->ledger('1000'));
        $this->assertSame(0.0, $this->ledger('1100'), 'the patient owes nothing now');
        $this->assertDatabaseHas('audit_logs', ['event' => 'payment.received', 'subject_id' => $p->id]);
    }

    public function test_a_part_payment_leaves_a_balance_and_more_than_the_balance_is_refused(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(1000), 1]]);

        $this->pay($invoice, ['method' => 'cash', 'amount' => 400])->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame(600.0, $invoice->due());
        $this->assertSame('partial', $invoice->payStatus());

        $this->pay($invoice, ['method' => 'cash', 'amount' => 700])->assertSessionHasErrors('amount');       // 100 too much
        $this->assertSame(1, Payment::count());
        $this->assertEquals(400, $invoice->fresh()->paid_amount);

        $this->pay($invoice, ['method' => 'cash', 'amount' => 600])->assertSessionHasNoErrors();
        $this->assertSame('paid', $invoice->fresh()->payStatus());
        $this->pay($invoice, ['method' => 'cash', 'amount' => 1])->assertSessionHasErrors('amount');        // nothing is owed any more
        $this->assertSame(['RC-2026-11-00001', 'RC-2026-11-00002'], Payment::orderBy('id')->pluck('number')->all());
    }

    public function test_a_card_payment_goes_to_the_bank_and_not_the_drawer(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(300), 1]]);

        foreach (['card', 'wallet', 'transfer'] as $method) {
            $this->pay($invoice, ['method' => $method, 'amount' => 100, 'reference' => 'TX-'.$method])->assertSessionHasNoErrors();
        }

        $this->assertSame(300.0, $this->ledger('1010'));
        $this->assertSame(0.0, $this->ledger('1000'));
        $this->assertEquals([['1010', 100.0, 0.0], ['1100', 0.0, 100.0]], $this->linesOf(Payment::where('method', 'wallet')->firstOrFail()->journal_entry_id));
    }

    public function test_only_an_issued_invoice_can_be_paid_and_a_shift_is_needed(): void
    {
        $this->signIn(UserRole::Cashier);
        $s = $this->service(100);
        $patient = $this->patient();

        $this->post('/invoices', ['patient_id' => $patient->id]);
        $draft = Invoice::firstOrFail();
        $this->putJson("/invoices/{$draft->id}", ['lines' => [['service_id' => $s->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0]);
        $this->openShift();
        $this->pay($draft, ['method' => 'cash', 'amount' => 100])->assertStatus(422);

        $issued = $this->issuedInvoice([[$s, 1]]);
        $this->signIn(UserRole::Receptionist);                                                // no shift opened by this person
        $this->pay($issued, ['method' => 'cash', 'amount' => 100])->assertSessionHasErrors('shift');
        $this->assertSame(0, Payment::count());
    }

    public function test_the_payment_rules(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(100), 1]]);

        $this->pay($invoice, ['method' => 'cash'])->assertSessionHasErrors('amount');
        $this->pay($invoice, ['method' => 'cash', 'amount' => 0])->assertSessionHasErrors('amount');
        $this->pay($invoice, ['method' => 'cash', 'amount' => -5])->assertSessionHasErrors('amount');
        $this->pay($invoice, ['method' => 'cheque', 'amount' => 50])->assertSessionHasErrors('method');
        $this->pay($invoice, ['amount' => 50])->assertSessionHasErrors('method');
        $this->assertSame(0, Payment::count());
    }

    public function test_a_payment_into_a_closed_month_is_refused(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(100), 1]]);
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'status' => 'closed']);

        $this->pay($invoice, ['method' => 'cash', 'amount' => 100])->assertSessionHasErrors('amount');

        $this->assertSame(0, Payment::count());
        $this->assertEquals(0, $invoice->fresh()->paid_amount);
    }

    // ── foreign currency ───────────────────────────────────────────────

    public function test_a_foreign_payment_at_a_better_rate_makes_an_exchange_gain(): void
    {
        $this->company->update(['settings' => ['extra_currencies' => ['USD']]]);
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(1000), 1]], ['currency' => 'USD', 'exchange_rate' => 50]);
        $this->assertEquals(20, $invoice->total_foreign, 'USD 20 at 50');

        $this->pay($invoice, ['method' => 'cash', 'amount' => 20, 'currency' => 'USD', 'exchange_rate' => 52])->assertSessionHasNoErrors();

        $p = Payment::firstOrFail();
        $this->assertEquals(1040, $p->amount, 'USD 20 at 52 is what he handed over, in the main currency');
        $this->assertEquals(20, $p->amount_foreign);
        $this->assertSame('USD', $p->currency);
        $this->assertEquals(52, $p->exchange_rate);
        $this->assertEquals(1000, $p->cleared, 'it settles the invoice at the invoice rate');
        $this->assertEquals(40, $p->fx_difference);
        $this->assertEquals([['1000', 1040.0, 0.0], ['1100', 0.0, 1000.0], ['4100', 0.0, 40.0]], $this->linesOf($p->journal_entry_id));
        $this->assertSame('paid', $invoice->fresh()->payStatus());
        $this->assertEquals(52, $this->company->fresh()->setting('currency_rates')['USD'], 'the last rate is remembered');
    }

    public function test_a_foreign_payment_at_a_worse_rate_makes_an_exchange_loss_and_leaves_a_balance(): void
    {
        $this->company->update(['settings' => ['extra_currencies' => ['USD']]]);
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(1000), 1]], ['currency' => 'USD', 'exchange_rate' => 50]);

        $this->pay($invoice, ['method' => 'cash', 'amount' => 10, 'currency' => 'USD', 'exchange_rate' => 48])->assertSessionHasNoErrors();

        $p = Payment::firstOrFail();
        $this->assertEquals(480, $p->amount);
        $this->assertEquals(500, $p->cleared);
        $this->assertEquals(-20, $p->fx_difference);
        $this->assertEquals([['1000', 480.0, 0.0], ['1100', 0.0, 500.0], ['5930', 20.0, 0.0]], $this->linesOf($p->journal_entry_id));
        $this->assertSame(500.0, $invoice->fresh()->due());
    }

    public function test_a_currency_that_is_not_switched_on_or_has_no_rate_is_refused(): void
    {
        $this->company->update(['settings' => ['extra_currencies' => ['USD']]]);
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(1000), 1]]);

        $this->pay($invoice, ['method' => 'cash', 'amount' => 10, 'currency' => 'EUR', 'exchange_rate' => 55])->assertSessionHasErrors('currency');
        $this->pay($invoice, ['method' => 'cash', 'amount' => 10, 'currency' => 'USD'])->assertSessionHasErrors('exchange_rate');
        $this->pay($invoice, ['method' => 'cash', 'amount' => 10, 'currency' => 'USD', 'exchange_rate' => 0])->assertSessionHasErrors('exchange_rate');
        $this->assertSame(0, Payment::count());
    }

    // ── advances and credit ────────────────────────────────────────────

    public function test_an_advance_becomes_the_patients_credit(): void
    {
        $this->signIn(UserRole::Receptionist);                                                  // advances are taken from the patient's page, which the front desk has
        $this->openShift();
        $patient = $this->patient();

        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 500])->assertSessionHasNoErrors()->assertRedirect("/patients/{$patient->id}?tab=bill");

        $p = Payment::firstOrFail();
        $this->assertSame('advance', $p->type);
        $this->assertSame('RC-2026-11-00001', $p->number);
        $this->assertEquals([['1000', 500.0, 0.0], ['2300', 0.0, 500.0]], $this->linesOf($p->journal_entry_id));
        $this->assertSame(500.0, PatientCredit::balance($patient->id));
        $this->assertSame(-500.0, $this->ledger('2300'), 'held as a liability, not as revenue');
        $this->assertDatabaseHas('audit_logs', ['event' => 'payment.advance', 'subject_id' => $p->id]);

        $this->get("/patients/{$patient->id}?tab=bill")->assertInertia(fn (Assert $page) => $page->where('credit.balance', 500)->where('credit.can_receive', true)->where('credit.has_shift', true));
    }

    public function test_an_advance_needs_a_shift_and_an_amount(): void
    {
        $this->signIn(UserRole::Cashier);
        $patient = $this->patient();

        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 500])->assertSessionHasErrors('shift');
        $this->openShift();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 0])->assertSessionHasErrors('amount');
        $this->post("/patients/{$patient->id}/advances", ['method' => 'bitcoin', 'amount' => 5])->assertSessionHasErrors('method');
        $this->assertSame(0, Payment::count());
    }

    public function test_credit_is_used_on_an_invoice_without_any_money_moving(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $patient = $this->patient();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 500]);
        $invoice = $this->issuedInvoice([[$this->service(450), 1]], [], $patient);

        $this->signIn(UserRole::Receptionist);                                                // no shift needed to use credit
        $this->pay($invoice, ['credit_amount' => 450])->assertSessionHasNoErrors();

        $p = Payment::where('type', 'credit_applied')->firstOrFail();
        $this->assertSame('credit', $p->method);
        $this->assertNull($p->shift_id);
        $this->assertEquals([['1100', 0.0, 450.0], ['2300', 450.0, 0.0]], $this->linesOf($p->journal_entry_id));
        $this->assertSame('paid', $invoice->fresh()->payStatus());
        $this->assertSame(50.0, PatientCredit::balance($patient->id));
        $this->assertSame(500.0, $this->ledger('1000'), 'no cash moved');
    }

    public function test_credit_and_cash_can_pay_together_and_credit_cannot_be_over_used(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $patient = $this->patient();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 100]);
        $invoice = $this->issuedInvoice([[$this->service(450), 1]], [], $patient);

        $this->pay($invoice, ['credit_amount' => 300])->assertSessionHasErrors('credit_amount');          // he only has 100
        $this->pay($invoice, ['credit_amount' => 100, 'method' => 'cash', 'amount' => 400])->assertSessionHasErrors('amount');   // 400 is more than the 350 left
        $this->assertSame(1, Payment::count(), 'nothing was left half done');

        $this->pay($invoice, ['credit_amount' => 100, 'method' => 'cash', 'amount' => 350])->assertSessionHasNoErrors();
        $this->assertSame('paid', $invoice->fresh()->payStatus());
        $this->assertSame(0.0, PatientCredit::balance($patient->id));

        $small = $this->issuedInvoice([[$this->service(40), 1]], [], $patient);
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 500]);
        $this->pay($small, ['credit_amount' => 100])->assertSessionHasErrors('credit_amount');             // more than he owes
    }

    public function test_credit_can_be_given_back_within_the_limit_and_the_cash_there_is(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $patient = $this->patient();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 1000]);

        Cache::flush();
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 300])->assertSessionHasNoErrors();

        $p = Payment::where('type', 'refund')->firstOrFail();
        $this->assertSame('credit', $p->source);
        $this->assertEquals([['1000', 0.0, 300.0], ['2300', 300.0, 0.0]], $this->linesOf($p->journal_entry_id));
        $this->assertSame(700.0, PatientCredit::balance($patient->id));
        $this->assertSame(700.0, $this->ledger('1000'));

        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 600])->assertSessionHasErrors('amount');   // above the 500 a cashier may give back
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 5000])->assertSessionHasErrors('amount'); // more than his credit
    }

    public function test_cash_cannot_be_paid_out_when_the_ledger_does_not_hold_it(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $patient = $this->patient();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'card', 'amount' => 1000]);   // the credit was paid by card: the cash account is empty

        $r = $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 400]);

        $r->assertSessionHasErrors('amount');
        $this->assertStringContainsString('Available', session('errors')->first('amount'));
        $this->assertSame(1, Payment::count(), 'nothing was paid out');
        $this->assertSame(1000.0, PatientCredit::balance($patient->id));

        Cache::flush();
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'card', 'amount' => 400])->assertSessionHasNoErrors();   // the card payment put 1,000 in the bank, so a bank refund is fine
    }

    public function test_the_float_of_a_shift_is_cash_that_the_books_hold_and_no_other_drawer_has(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->post('/cashier/shifts', ['opening_float' => 500])->assertSessionHasErrors('opening_float');
        $this->openShift(0);
        $this->post("/patients/{$this->patient()->id}/advances", ['method' => 'cash', 'amount' => 800])->assertSessionHasNoErrors();

        $this->signIn(UserRole::Cashier);
        Cache::flush();
        $this->post('/cashier/shifts', ['opening_float' => 100])->assertSessionHasErrors('opening_float');      // the 800 are in the first drawer

        $first = CashierShift::query()->firstOrFail();
        $this->actingAs($first->cashier);
        Cache::flush();
        $this->post("/cashier/shifts/{$first->id}/close", ['counted_cash' => 800])->assertSessionHasNoErrors();
        Cache::flush();
        $this->post('/cashier/shifts', ['opening_float' => 800.01])->assertSessionHasErrors('opening_float');
        $this->assertEquals(800, $this->openShift(800)->opening_float);
    }

    /** 500 collected and 400 of it paid for cleaning: the 100 that are counted are all there, in the books too, and another drawer keeps its own. */
    public function test_an_expense_paid_from_the_drawer_is_not_taken_from_the_books_twice(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift(0);
        $this->post("/patients/{$this->patient()->id}/advances", ['method' => 'cash', 'amount' => 800])->assertSessionHasNoErrors();
        $this->signIn(UserRole::Owner);
        $shift = $this->openShift(0);
        $this->post("/patients/{$this->patient()->id}/advances", ['method' => 'cash', 'amount' => 500])->assertSessionHasNoErrors();
        \App\Services\JournalService::post($this->company->id, today(), 'Cleaning', [['account' => '5900', 'debit' => 400, 'credit' => 0], ['account' => '1000', 'debit' => 0, 'credit' => 400]], null, $shift->branch_id);

        Cache::flush();
        $this->post("/cashier/shifts/{$shift->id}/close", ['counted_cash' => 100])->assertSessionHasNoErrors();

        $this->assertSame(900.0, $this->ledger('1000'));
        $this->assertSame(0.0, $this->ledger('5910'));
        $this->assertEquals(-400, $shift->fresh()->variance);
        $this->assertEquals(100, $this->openShift(100)->opening_float);
    }

    /** Cash left the books without the drawer (an expense paid from it): counting the drawer cannot take out more than is left. */
    public function test_a_shortage_never_takes_the_cash_of_the_books_below_zero(): void
    {
        $this->signIn(UserRole::Owner);
        $shift = $this->openShift(0);
        $this->post("/patients/{$this->patient()->id}/advances", ['method' => 'cash', 'amount' => 500])->assertSessionHasNoErrors();
        \App\Services\JournalService::post($this->company->id, today(), 'Paid from the drawer', [['account' => '5900', 'debit' => 400, 'credit' => 0], ['account' => '1000', 'debit' => 0, 'credit' => 400]], null, $shift->branch_id);

        Cache::flush();
        $this->post("/cashier/shifts/{$shift->id}/close", ['counted_cash' => 0])->assertSessionHasNoErrors();

        $this->assertSame(0.0, $this->ledger('1000'));
        $this->assertSame(100.0, $this->ledger('5910'));
        $this->assertEquals(-500, $shift->fresh()->variance, 'the shift still shows the whole difference');
    }

    public function test_bank_money_cannot_be_paid_out_when_the_bank_does_not_hold_it(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $patient = $this->patient();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 1000]);   // paid in cash: the bank account is empty

        $r = $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'card', 'amount' => 100]);

        $r->assertSessionHasErrors('amount');
        $this->assertStringContainsString('bank', session('errors')->first('amount'));
        $this->assertSame(1, Payment::count(), 'nothing was paid out');

        // 300 reaches the bank: 100 may go out, then 200 (exactly what is left), then not a pound more
        Cache::flush();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'card', 'amount' => 300])->assertSessionHasNoErrors();
        Cache::flush();
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'card', 'amount' => 100])->assertSessionHasNoErrors();
        $this->assertSame(200.0, $this->ledger('1010'));
        Cache::flush();
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'card', 'amount' => 200.01])->assertSessionHasErrors('amount');
        Cache::flush();
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'card', 'amount' => 200])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $this->ledger('1010'), 'the bank was emptied exactly, never below zero');
    }

    public function test_cash_cannot_be_paid_out_when_the_drawer_does_not_hold_it_either(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(1000), 1]]);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 1000]);                               // 1,000 in the first drawer and in the ledger
        $patient = $this->patient();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'card', 'amount' => 500]);

        $this->signIn(UserRole::Receptionist);
        $this->openShift(0);                                                                        // a second person with an empty drawer
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 100])->assertSessionHasErrors('amount');

        $this->actingAs(User::where('role', 'cashier')->firstOrFail());                             // the first drawer has it
        Cache::flush();
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 100])->assertSessionHasNoErrors();
    }

    // ── voiding ────────────────────────────────────────────────────────

    public function test_a_payment_is_voided_while_its_shift_is_open_and_its_entry_is_reversed(): void
    {
        $cashier = $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(450), 1]]);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 450]);
        $p = Payment::firstOrFail();
        Cache::flush();

        $this->post("/payments/{$p->id}/void", [])->assertSessionHasErrors('reason');
        $this->post("/payments/{$p->id}/void", ['reason' => 'Wrong patient'])->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame('voided', $p->status);
        $this->assertSame($cashier->id, $p->voided_by);
        $this->assertSame('Wrong patient', $p->void_reason);
        $this->assertTrue(JournalEntry::withoutGlobalScopes()->findOrFail($p->journal_entry_id)->isReversed());
        $this->assertSame(0.0, $this->ledger('1000'));
        $this->assertSame(450.0, $this->ledger('1100'), 'the patient owes again');
        $invoice->refresh();
        $this->assertEquals(0, $invoice->paid_amount);
        $this->assertSame('unpaid', $invoice->payStatus());
        $this->assertDatabaseHas('audit_logs', ['event' => 'payment.voided', 'subject_id' => $p->id]);

        Cache::flush();
        $this->post("/payments/{$p->id}/void", ['reason' => 'Again'])->assertStatus(422);      // already voided
    }

    public function test_someone_else_cannot_void_unless_a_manager_and_never_after_the_shift_closes(): void
    {
        $this->signIn(UserRole::Cashier);
        $shift = $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(450), 1]]);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 450]);
        $p = Payment::firstOrFail();

        $this->signIn(UserRole::Receptionist);
        Cache::flush();
        $this->post("/payments/{$p->id}/void", ['reason' => 'Not mine'])->assertForbidden();

        $this->signIn(UserRole::BranchManager);
        Cache::flush();
        $this->post("/cashier/shifts/{$shift->id}/close", ['counted_cash' => 450])->assertSessionHasNoErrors();
        Cache::flush();
        $this->post("/payments/{$p->id}/void", ['reason' => 'Too late'])->assertStatus(422);
        $this->assertSame('posted', $p->fresh()->status);
    }

    public function test_an_accountant_may_void_a_payment_of_an_open_shift(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(100), 1]]);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 100]);
        $p = Payment::firstOrFail();

        $this->signIn(UserRole::Accountant);
        Cache::flush();
        $this->post("/payments/{$p->id}/void", ['reason' => 'Duplicate'])->assertSessionHasNoErrors();
        $this->assertSame('voided', $p->fresh()->status);
    }

    public function test_an_advance_that_was_used_cannot_be_voided_and_credit_used_is_not_voidable_at_all(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $patient = $this->patient();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 500]);
        $advance = Payment::where('type', 'advance')->firstOrFail();
        $invoice = $this->issuedInvoice([[$this->service(450), 1]], [], $patient);
        $this->pay($invoice, ['credit_amount' => 450]);
        $used = Payment::where('type', 'credit_applied')->firstOrFail();

        Cache::flush();
        $this->post("/payments/{$advance->id}/void", ['reason' => 'x'])->assertSessionHasErrors('payment');
        $this->post("/payments/{$used->id}/void", ['reason' => 'x'])->assertStatus(422);
        $this->assertSame('posted', $advance->fresh()->status);
    }

    public function test_an_invoice_with_a_payment_cannot_be_edited_or_cancelled_until_the_payment_is_voided(): void
    {
        $this->signIn(UserRole::Owner);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(100), 1]]);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 100]);

        Cache::flush();
        $this->post("/invoices/{$invoice->id}/draft")->assertStatus(422);
        $this->post("/invoices/{$invoice->id}/cancel", ['reason' => 'x'])->assertStatus(422);

        Cache::flush();
        $this->post('/payments/'.Payment::firstOrFail()->id.'/void', ['reason' => 'Mistake']);
        Cache::flush();
        $this->post("/invoices/{$invoice->id}/draft")->assertSessionHasNoErrors();
        $this->assertSame('draft', $invoice->fresh()->status);
    }

    // ── the pages ──────────────────────────────────────────────────────

    public function test_the_receipt_page_shows_what_was_paid_and_what_is_left(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(1000), 1]]);
        $this->pay($invoice, ['method' => 'card', 'amount' => 400]);
        $p = Payment::firstOrFail();

        $this->get("/payments/{$p->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Payments/Receipt')
            ->where('payment.number', 'RC-2026-11-00001')->where('payment.method', 'card')->where('payment.amount', 400)
            ->where('invoice.number', $invoice->number)->where('invoice.due', 600)->where('invoice.paid', 400));
    }

    public function test_the_invoice_page_lists_its_receipts_and_what_may_be_done(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(1000), 1]]);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 400]);

        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p
            ->where('billing.paid', 400)->where('billing.due', 600)->where('billing.pay_status', 'partial')->has('billing.payments', 1)
            ->where('billing.payments.0.can_void', true)->where('billing.can_collect', true)->where('billing.can_credit_note', true)->where('billing.shift.number', 'SH-2026-11-00001'));

        $this->signIn(UserRole::Accountant);
        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->where('billing.can_collect', false)->where('billing.payments.0.can_void', true));
    }

    public function test_the_invoice_list_filters_by_what_was_paid_and_adds_up_what_is_owed(): void
    {
        $this->signIn(UserRole::Cashier);
        $this->openShift();
        $unpaid = $this->issuedInvoice([[$this->service(450), 1]]);
        $partial = $this->issuedInvoice([[$this->service(1000), 1]]);
        $paid = $this->issuedInvoice([[$this->service(450), 1]]);
        $this->pay($partial, ['method' => 'cash', 'amount' => 100]);
        $this->pay($paid, ['method' => 'cash', 'amount' => 450]);

        $this->get('/invoices')->assertInertia(fn (Assert $p) => $p->where('counts.unpaid', 1)->where('counts.partial', 1)->where('counts.paid', 1)->where('counts.issued', 3)->where('tiles.patients', 1350));
        $this->get('/invoices?status=unpaid')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 1)->where('invoices.data.0.id', $unpaid->id)->where('invoices.data.0.due', 450));
        $this->get('/invoices?status=partial')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 1)->where('invoices.data.0.id', $partial->id)->where('invoices.data.0.paid', 100)->where('invoices.data.0.pay_status', 'partial'));
        $this->get('/invoices?status=paid')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 1)->where('invoices.data.0.id', $paid->id));
    }

    public function test_another_organizations_payments_and_shifts_do_not_exist_for_me(): void
    {
        $other = Company::factory()->create();
        $theirPatient = \App\Models\Patient::factory()->create(['company_id' => $other->id]);
        $theirCashier = $this->makeUser(UserRole::Cashier, $other);
        $shift = CashierShift::create(['company_id' => $other->id, 'number' => 'SH-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'cashier_id' => $theirCashier->id, 'status' => 'open', 'opening_float' => 0, 'opened_at' => now()]);
        $payment = Payment::create(['company_id' => $other->id, 'number' => 'RC-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'type' => 'advance', 'patient_id' => $theirPatient->id, 'method' => 'cash', 'currency' => 'EGP', 'amount' => 10, 'paid_at' => now()]);

        $this->signIn(UserRole::Owner);
        $this->get("/payments/{$payment->id}")->assertNotFound();
        $this->post("/cashier/shifts/{$shift->id}/close", ['counted_cash' => 0])->assertNotFound();
        $this->post("/payments/{$payment->id}/void", ['reason' => 'x'])->assertNotFound();
        $this->post("/patients/{$theirPatient->id}/advances", ['method' => 'cash', 'amount' => 5])->assertNotFound();
    }

    public function test_deleting_an_organization_removes_its_shifts_payments_and_credit_notes(): void
    {
        $this->company->update(['name' => 'Doomed']);
        $this->signIn(UserRole::Owner);
        $this->openShift();
        $invoice = $this->issuedInvoice([[$this->service(100), 1]]);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 100]);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$this->company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        foreach (['cashier_shifts', 'payments', 'credit_notes', 'credit_note_lines', 'alerts'] as $table) {
            $this->assertSame(0, \Illuminate\Support\Facades\DB::table($table)->where('company_id', $this->company->id)->count(), $table);
        }
    }

    // ── a bill in another currency is paid in full ─────────────────────

    private function dollars(float $total, ?float $rate = null): Invoice
    {
        $this->company->update(['settings' => ['extra_currencies' => ['USD', 'EUR']]]);
        $this->signIn(UserRole::Cashier);
        CashierShift::query()->where('cashier_id', auth()->id())->exists() || $this->openShift();

        return $this->issuedInvoice([[$this->service($total), 1]], $rate ? ['currency' => 'USD', 'exchange_rate' => $rate] : []);
    }

    public function test_the_amount_printed_on_a_foreign_bill_pays_it_in_full(): void
    {
        $bill = $this->dollars(1000, 48.5);
        $this->assertEquals(20.62, $bill->total_foreign);

        // 20.62 x 48.50 = 1,000.07 in the drawer, the bill is 1,000: the 0.07 is exchange difference
        $this->pay($bill, ['method' => 'cash', 'amount' => 20.62, 'currency' => 'USD', 'exchange_rate' => 48.5])->assertSessionHasNoErrors();
        $p = Payment::firstOrFail();
        $this->assertEquals([1000.07, 1000, 0.07], [$p->amount, $p->cleared, $p->fx_difference]);
        $this->assertEquals([['1000', 1000.07, 0.0], ['1100', 0.0, 1000.0], ['4100', 0.0, 0.07]], $this->linesOf($p->journal_entry_id));
        $this->assertSame('paid', $bill->fresh()->payStatus());
        $this->assertEquals(1000.07, \App\Services\PaymentService::totals(CashierShift::firstOrFail())['expected']);

        // voided, the whole bill is owed again and the books are back to nothing
        Cache::flush();
        $this->post("/payments/{$p->id}/void", ['reason' => 'Wrong bill'])->assertSessionHasNoErrors();
        $this->assertSame(1000.0, $bill->fresh()->due());
        $this->assertEquals([0, 0, 1000], [$this->ledger('1000'), $this->ledger('4100'), $this->ledger('1100')]);
    }

    public function test_paying_in_the_currency_of_the_bill_goes_by_the_rate_of_the_bill_on_a_day_with_another_rate(): void
    {
        $bill = $this->dollars(1000, 48.5);

        // 20.62 x 50 = 1,031 in the drawer, 1,000 off the bill, 31 gained
        $this->pay($bill, ['method' => 'cash', 'amount' => 20.62, 'currency' => 'USD', 'exchange_rate' => 50])->assertSessionHasNoErrors();
        $this->assertEquals([['1000', 1031.0, 0.0], ['1100', 0.0, 1000.0], ['4100', 0.0, 31.0]], $this->linesOf(Payment::latest('id')->first()->journal_entry_id));
        $this->assertSame(0.0, $bill->fresh()->due());

        // 20 x 48.50 = 970: 30 stays open, and 0.62 dollars (30 / 48.50) closes it
        $second = $this->dollars(1000, 48.5);
        $this->pay($second, ['method' => 'cash', 'amount' => 20, 'currency' => 'USD', 'exchange_rate' => 50])->assertSessionHasNoErrors();
        $this->assertSame(30.0, $second->fresh()->due());
        $this->pay($second, ['method' => 'cash', 'amount' => 0.62, 'currency' => 'USD', 'exchange_rate' => 50])->assertSessionHasNoErrors();
        // 0.62 x 50 = 31 in, 30 off the bill, 1 gained
        $this->assertEquals([['1000', 31.0, 0.0], ['1100', 0.0, 30.0], ['4100', 0.0, 1.0]], $this->linesOf(Payment::latest('id')->first()->journal_entry_id));
        $this->assertSame(0.0, $second->fresh()->due());
    }

    public function test_a_bill_in_pounds_is_paid_in_full_with_the_dollars_it_comes_to(): void
    {
        // 1,000 / 48 = 20.83 dollars, which are 999.84: the missing 0.16 is exchange loss
        $bill = $this->dollars(1000);
        $this->pay($bill, ['method' => 'cash', 'amount' => 20.83, 'currency' => 'USD', 'exchange_rate' => 48])->assertSessionHasNoErrors();
        $p = Payment::firstOrFail();
        $this->assertEquals([['1000', 999.84, 0.0], ['1100', 0.0, 1000.0], ['5930', 0.16, 0.0]], $this->linesOf($p->journal_entry_id));
        $this->assertSame(0.0, $bill->fresh()->due());

        // 1,120 / 49.50 = 22.63 dollars, which are 1,120.19
        $second = $this->dollars(1120);
        $this->pay($second, ['method' => 'card', 'amount' => 22.63, 'currency' => 'USD', 'exchange_rate' => 49.5])->assertSessionHasNoErrors();
        $this->assertEquals([['1010', 1120.19, 0.0], ['1100', 0.0, 1120.0], ['4100', 0.0, 0.19]], $this->linesOf(Payment::latest('id')->first()->journal_entry_id));
    }

    public function test_a_real_overpayment_in_dollars_is_still_refused_and_a_part_payment_is_not_rounded(): void
    {
        $bill = $this->dollars(1000, 48.5);
        $this->pay($bill, ['method' => 'cash', 'amount' => 21, 'currency' => 'USD', 'exchange_rate' => 48.5])->assertSessionHasErrors('amount');
        $this->pay($bill, ['method' => 'cash', 'amount' => 20.63, 'currency' => 'USD', 'exchange_rate' => 48.5])->assertSessionHasErrors('amount');
        $this->assertSame(0, Payment::count());

        $this->pay($bill, ['method' => 'cash', 'amount' => 10, 'currency' => 'USD', 'exchange_rate' => 48.5])->assertSessionHasNoErrors();
        $this->assertSame(515.0, $bill->fresh()->due());
    }

    public function test_what_is_left_after_credit_in_the_same_payment_is_paid_in_full_in_dollars(): void
    {
        $bill = $this->dollars(1000, 48.5);
        Cache::flush();
        $this->post("/patients/{$bill->patient_id}/advances", ['method' => 'cash', 'amount' => 250])->assertSessionHasNoErrors();

        // 750 left / 48.50 = 15.46 dollars; 15.46 x 48.50 = 749.81, so 0.19 is exchange loss
        $this->pay($bill, ['method' => 'cash', 'credit_amount' => 250, 'amount' => 15.46, 'currency' => 'USD', 'exchange_rate' => 48.5])->assertSessionHasNoErrors();
        $p = Payment::query()->where('type', 'payment')->firstOrFail();
        $this->assertEquals([['1000', 749.81, 0.0], ['1100', 0.0, 750.0], ['5930', 0.19, 0.0]], $this->linesOf($p->journal_entry_id));
        $this->assertSame(0.0, $bill->fresh()->due());
    }

    // ── voiding from the receipt ───────────────────────────────────────

    private function canVoid(Payment $payment): bool
    {
        $can = null;
        $this->get("/payments/{$payment->id}")->assertOk()->assertInertia(function (Assert $p) use (&$can) {
            $can = $p->toArray()['props']['payment']['can_void'];

            return $p;
        });

        return $can;
    }

    public function test_a_wrong_advance_is_voided_from_its_receipt_while_the_shift_is_open(): void
    {
        $cashier = $this->signIn(UserRole::Cashier);
        $shift = $this->openShift();
        $patient = $this->patient();
        Cache::flush();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 200])->assertSessionHasNoErrors();
        $advance = Payment::firstOrFail();
        $this->assertTrue($this->canVoid($advance));
        $this->assertSame($advance->id, PatientCredit::sources($patient->id)['rows'][0]['id'], 'the credit list leads to the receipt');

        $this->signIn(UserRole::Receptionist);
        $this->assertFalse($this->canVoid($advance), 'not from the shift of somebody else');
        $this->signIn(UserRole::BranchManager);
        $this->assertTrue($this->canVoid($advance), 'a manager may');
        $this->signIn(UserRole::Doctor);
        $this->assertNull(PatientCredit::sources($patient->id)['rows'][0]['id'], 'no link for somebody who cannot open receipts');

        $this->actingAs($cashier);
        Cache::flush();
        $this->from("/payments/{$advance->id}")->post("/payments/{$advance->id}/void", ['reason' => 'Wrong patient'])->assertRedirect("/payments/{$advance->id}")->assertSessionHasNoErrors();
        $this->assertSame('voided', $advance->fresh()->status);
        $this->assertFalse($this->canVoid($advance));
        $this->assertSame(0.0, PatientCredit::balance($patient->id));
        $this->assertEquals([0, 0], [$this->ledger('1000'), $this->ledger('2300')]);

        // after closing, no button
        Cache::flush();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 50])->assertSessionHasNoErrors();
        Cache::flush();
        $this->post("/cashier/shifts/{$shift->id}/close", ['counted_cash' => 50])->assertSessionHasNoErrors();
        $this->assertFalse($this->canVoid(Payment::latest('id')->first()));
    }

    public function test_an_advance_from_the_opening_balances_has_no_void_button(): void
    {
        $this->signIn(UserRole::Owner);
        $patient = $this->patient();
        $opening = Payment::create(['company_id' => $this->company->id, 'number' => 'OB-1-A1', 'series_ym' => 0, 'seq' => 1, 'type' => 'advance', 'status' => 'posted', 'patient_id' => $patient->id, 'method' => 'cash', 'currency' => 'EGP',
            'exchange_rate' => 1, 'amount' => 100, 'cleared' => 100, 'paid_at' => now(), 'is_opening' => true]);

        $this->assertFalse($this->canVoid($opening));
    }
}

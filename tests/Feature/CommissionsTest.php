<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CommissionLine;
use App\Models\CommissionStatement;
use App\Models\DoctorContract;
use App\Models\DoctorPayment;
use App\Models\Invoice;
use App\Models\Service;
use App\Services\CommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesCommissions;
use Tests\TestCase;

/** Phase 8, step 1 — doctors' commissions: pay terms, what is earned on money collected, the entry in the books, paying a doctor. "Now" is Monday 2 Nov 2026. */
class CommissionsTest extends TestCase
{
    use RefreshDatabase, BillsPatients, MakesCommissions;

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

    /** A money value on a screen, compared to the cent (a whole amount may arrive as 400 or 400.0). */
    private function near(float $expected): \Closure
    {
        return fn ($actual) => is_numeric($actual) && abs((float) $actual - $expected) < 0.005;
    }

    // ── the running of it ───────────────────────────────────────────────

    public function test_what_a_doctor_earned_on_a_paid_consultation_is_added_to_his_account_and_the_books(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($doctor, [[$this->service(1000), 1]]);
        $this->collect($invoice, 1000);

        $this->runCommissions()->assertSessionHasNoErrors();

        $s = CommissionStatement::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^CM-2026-11-\d{5}$/', $s->number);
        $this->assertSame($doctor->id, $s->user_id);
        $this->assertEqualsWithDelta(400, $s->total, 0.001);
        $this->assertEqualsWithDelta(1000, $s->base_total, 0.001);
        $this->assertNull($s->period_start);
        $this->assertSame('2026-11-02', $s->period_end->toDateString());

        // the books: the doctors' cost against what we owe them
        $this->assertSame([['2010', 0.0, 400.0], ['5100', 400.0, 0.0]], $this->linesOf($s->journal_entry_id));
        $this->assertEqualsWithDelta(400, CommissionService::balance($doctor->id), 0.001);

        $line = CommissionLine::query()->firstOrFail();
        $this->assertSame($invoice->id, $line->invoice_id);
        $this->assertEqualsWithDelta(1000, $line->base, 0.001);
        $this->assertEqualsWithDelta(400, $line->commission, 0.001);
        $this->assertDatabaseHas('audit_logs', ['event' => 'commission.run']);
    }

    public function test_only_money_really_collected_counts_and_the_rest_is_added_by_the_next_run(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($doctor, [[$this->service(1000), 1]]);

        $this->runCommissions();
        $this->assertSame(0, CommissionStatement::query()->count(), 'nothing collected: nothing earned');

        $this->collect($invoice, 500);
        $this->runCommissions();
        $this->assertEqualsWithDelta(200, CommissionStatement::query()->firstOrFail()->total, 0.001);

        $this->collect($invoice, 500);
        $this->runCommissions();
        $second = CommissionStatement::query()->orderByDesc('id')->firstOrFail();
        $this->assertEqualsWithDelta(200, $second->total, 0.001, 'only what is new');
        $this->assertSame('2026-11-02', $second->period_start->toDateString(), 'run twice on one day: the same day');
        $this->assertEqualsWithDelta(400, CommissionService::balance($doctor->id), 0.001);
        $this->assertEqualsWithDelta(400, (float) CommissionLine::query()->orderByDesc('id')->value('cumulative'), 0.001);
    }

    public function test_running_again_with_nothing_new_makes_no_statement(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($doctor, [[$this->service(1000), 1]]), 1000);

        $this->runCommissions();
        $this->runCommissions()->assertSessionHas('success', __('ui.dc_run_nothing'));

        $this->assertSame(1, CommissionStatement::query()->count());
        $this->assertSame(1, DB::table('journal_entries')->where('company_id', $this->company->id)->where('memo', 'like', 'Commission%')->count());
    }

    public function test_a_discount_comes_off_before_the_percentage(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($doctor, [[$this->service(1000), 1]], ['discount_type' => 'percent', 'discount_value' => 10, 'discount_reason' => 'Loyal patient']);
        $this->collect($invoice, 900);

        $this->runCommissions();

        $this->assertEqualsWithDelta(360, CommissionStatement::query()->firstOrFail()->total, 0.001);
    }

    public function test_lab_and_other_services_the_doctor_does_not_do_are_not_counted_unless_the_contract_says_so(): void
    {
        $doctor = $this->doctor(); $contract = $this->terms($doctor);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($doctor, [[$this->service(500), 1], [$this->service(300, 'lab'), 1]]);
        $this->collect($invoice, 800);

        $this->runCommissions();
        $this->assertEqualsWithDelta(200, CommissionStatement::query()->firstOrFail()->total, 0.001, '40% of the consultation only');

        $contract->update(['categories' => ['cons', 'lab']]);
        $this->runCommissions();
        $this->assertEqualsWithDelta(120, CommissionStatement::query()->orderByDesc('id')->firstOrFail()->total, 0.001, 'the lab part (300 at 40%) is added by the next run');
    }

    public function test_a_fixed_fee_for_a_service_replaces_the_percentage(): void
    {
        $doctor = $this->doctor(); $contract = $this->terms($doctor);
        $this->ownerWithShift();
        $ecg = $this->service(500, 'proc');
        $contract->fees()->create(['company_id' => $this->company->id, 'service_id' => $ecg->id, 'fee' => 150]);
        $invoice = $this->doctorsInvoice($doctor, [[$ecg, 2], [$this->service(500), 1]]);
        $this->collect($invoice, 1500);

        $this->runCommissions();

        // 2 × 150 for the ECG + 40% of the 500 consultation
        $this->assertEqualsWithDelta(500, CommissionStatement::query()->firstOrFail()->total, 0.001);
    }

    public function test_the_insurers_part_counts_only_when_the_insurer_has_paid(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $contract = $this->insurer('MedNet', 20);
        $invoice  = $this->doctorsInvoice($doctor, [[$this->service(1000), 1]], [], $this->insuredPatient($contract));
        $this->assertEqualsWithDelta(200, (float) $invoice->patient_share, 0.001);
        $this->collect($invoice, 200);

        $this->runCommissions();
        $this->assertEqualsWithDelta(80, CommissionStatement::query()->firstOrFail()->total, 0.001, 'only the patient\'s part is collected');

        $invoice->update(['insurer_paid_amount' => 800]);            // the insurer pays its part
        $this->runCommissions();
        $this->assertEqualsWithDelta(320, CommissionStatement::query()->orderByDesc('id')->firstOrFail()->total, 0.001);
        $this->assertEqualsWithDelta(400, CommissionService::balance($doctor->id), 0.001);
    }

    public function test_a_refund_through_a_credit_note_takes_its_share_back_in_the_next_run(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($doctor, [[$this->service(600), 1], [$this->service(400, 'proc'), 1]]);
        $this->collect($invoice, 1000);
        $this->runCommissions();
        $this->assertEqualsWithDelta(400, CommissionService::balance($doctor->id), 0.001);

        $this->again();
        $this->post("/invoices/{$invoice->id}/credit-notes", ['lines' => [['invoice_line_id' => $invoice->lines()->orderBy('id')->get()[1]->id, 'quantity' => 1]], 'reason' => 'Not done', 'settlement' => 'cash'])->assertSessionHasNoErrors();
        $this->runCommissions();

        $second = CommissionStatement::query()->orderByDesc('id')->firstOrFail();
        $this->assertEqualsWithDelta(-160, $second->total, 0.001, 'the 400 service is taken back: 40% of 400');
        $this->assertEqualsWithDelta(240, CommissionService::balance($doctor->id), 0.001);
        $this->assertSame([['2010', 160.0, 0.0], ['5100', 0.0, 160.0]], $this->linesOf($second->journal_entry_id), 'the entry runs the other way');
    }

    /** Paid, counted for the doctor, then the receipt was voided and the invoice corrected on a new one: he earns on one of them. */
    public function test_an_invoice_corrected_on_a_new_one_gives_its_commission_once(): void
    {
        $this->ownerWithShift();
        $doctor = $this->doctor();
        $this->terms($doctor);
        $invoice = $this->doctorsInvoice($doctor, [[$this->service(1000), 1]]);
        $this->collect($invoice, 1000);
        $this->runCommissions();
        $this->assertEqualsWithDelta(400, CommissionService::balance($doctor->id), 0.001);
        $this->again();
        $this->post('/payments/'.\App\Models\Payment::query()->latest('id')->value('id').'/void', ['reason' => 'Wrong invoice'])->assertSessionHasNoErrors();

        \Illuminate\Support\Carbon::setTestNow('2026-12-03 10:00:00');
        $this->again();
        $this->post("/invoices/{$invoice->id}/draft")->assertSessionHasNoErrors();
        $new = \App\Models\Invoice::query()->latest('id')->firstOrFail();
        $this->again();
        $this->post("/invoices/{$new->id}/issue")->assertSessionHasNoErrors();
        $this->collect($new->fresh(), 1000);
        $this->runCommissions();

        $this->assertEqualsWithDelta(400, CommissionService::balance($doctor->id), 0.001);
        $this->assertTrue(\App\Services\BooksCheck::run($this->company->id)['all_ok']);
    }

    public function test_each_doctor_earns_only_on_his_own_invoices_and_a_doctor_without_terms_earns_nothing(): void
    {
        $layla = $this->doctor('Dr. Layla'); $adel = $this->doctor('Dr. Adel'); $nobody = $this->doctor('Dr. Nobody');
        $this->terms($layla); $this->terms($adel, ['percent' => 50]);
        $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($layla, [[$this->service(1000), 1]]), 1000);
        $this->collect($this->doctorsInvoice($adel, [[$this->service(1000), 1]]), 1000);
        $this->collect($this->doctorsInvoice($nobody, [[$this->service(1000), 1]]), 1000);
        $this->collect($this->issuedInvoice([[$this->service(1000), 1]]), 1000);                     // an invoice with no doctor at all

        $this->runCommissions();

        $this->assertSame(2, CommissionStatement::query()->count());
        $this->assertEqualsWithDelta(400, CommissionService::balance($layla->id), 0.001);
        $this->assertEqualsWithDelta(500, CommissionService::balance($adel->id), 0.001);
        $this->assertEqualsWithDelta(0, CommissionService::balance($nobody->id), 0.001);
    }

    public function test_one_doctor_can_be_run_on_his_own(): void
    {
        $layla = $this->doctor('Dr. Layla'); $adel = $this->doctor('Dr. Adel');
        $this->terms($layla); $this->terms($adel);
        $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($layla, [[$this->service(1000), 1]]), 1000);
        $this->collect($this->doctorsInvoice($adel, [[$this->service(1000), 1]]), 1000);

        $this->runCommissions(null, ['doctor_id' => $adel->id]);

        $this->assertSame([$adel->id], CommissionStatement::query()->pluck('user_id')->all());
    }

    public function test_the_terms_in_force_on_the_invoice_date_apply(): void
    {
        $doctor = $this->doctor();
        $this->terms($doctor, ['starts_on' => '2026-11-10']);                // the terms start AFTER the invoice
        $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($doctor, [[$this->service(1000), 1]]), 1000);

        $this->runCommissions();

        $this->assertSame(0, CommissionStatement::query()->count(), 'an invoice before the first terms earns nothing');

        $this->terms($doctor, ['starts_on' => '2026-10-01', 'percent' => 30]);
        $this->runCommissions();
        $this->assertEqualsWithDelta(300, CommissionStatement::query()->firstOrFail()->total, 0.001, 'the terms in force on the invoice date: the October ones');
    }

    public function test_a_closed_month_cannot_be_posted_into(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($doctor, [[$this->service(1000), 1]]), 1000);
        \App\Models\AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'status' => 'closed']);

        $this->runCommissions()->assertSessionHasErrors();

        $this->assertSame(0, CommissionStatement::query()->count(), 'nothing half-made');
    }

    // ── cancelling a statement ──────────────────────────────────────────

    public function test_the_latest_statement_can_be_cancelled_and_run_again(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $owner = $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($doctor, [[$this->service(1000), 1]]), 1000);
        $this->runCommissions();
        $s = CommissionStatement::query()->firstOrFail();

        $this->again();
        $this->post("/commissions/{$s->id}/cancel", ['reason' => 'Wrong terms'])->assertSessionHasNoErrors();

        $s->refresh();
        $this->assertSame('cancelled', $s->status);
        $this->assertSame($owner->id, $s->cancelled_by);
        $this->assertEqualsWithDelta(0, CommissionService::balance($doctor->id), 0.001);
        $this->assertEqualsWithDelta(0, $this->ledger('2010'), 0.001, 'the entry was reversed');
        $this->assertDatabaseHas('audit_logs', ['event' => 'commission.cancelled']);

        $this->runCommissions();
        $this->assertEqualsWithDelta(400, CommissionService::balance($doctor->id), 0.001, 'it is earned again, because the cancelled statement no longer counts');
        $this->assertSame(2, CommissionStatement::query()->count());
    }

    public function test_an_older_statement_or_one_the_doctor_was_already_paid_for_cannot_be_cancelled(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($doctor, [[$this->service(1000), 1]]);
        $this->collect($invoice, 500);
        $this->runCommissions();
        $first = CommissionStatement::query()->firstOrFail();
        $this->collect($invoice, 500);
        $this->runCommissions();
        $second = CommissionStatement::query()->orderByDesc('id')->firstOrFail();

        $this->again();
        $this->post("/commissions/{$first->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->assertSame('accrued', $first->refresh()->status);

        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 350, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->again();
        $this->post("/commissions/{$second->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('reason');        // 50 would be left of the 400 earned; cancelling 200 would leave −150
        $this->assertSame('accrued', $second->refresh()->status);
    }

    // ── paying a doctor ─────────────────────────────────────────────────

    public function test_paying_a_doctor_reduces_what_we_owe_and_posts_to_the_books(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($doctor, [[$this->service(1000), 1]]), 1000);
        $this->runCommissions();

        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 150, 'paid_from' => 'cash', 'paid_on' => '2026-11-02', 'reference' => 'Voucher 7'])->assertSessionHasNoErrors();

        $p = DoctorPayment::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^DP-2026-11-\d{5}$/', $p->number);
        $this->assertSame([['1000', 0.0, 150.0], ['2010', 150.0, 0.0]], $this->linesOf($p->journal_entry_id));
        $this->assertEqualsWithDelta(250, CommissionService::balance($doctor->id), 0.001);
        $this->assertSame('Voucher 7', $p->reference);
        $this->assertDatabaseHas('audit_logs', ['event' => 'commission.paid']);
    }

    public function test_a_doctor_cannot_be_paid_more_than_we_owe_him_nor_more_cash_than_there_is(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($doctor, [[$this->service(1000), 1]]), 1000);
        $this->runCommissions();

        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 400.01, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('amount');
        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 100, 'paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('amount');     // the bank holds nothing
        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 0, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasErrors('amount');
        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 100, 'paid_from' => 'cash', 'paid_on' => '2026-11-09'])->assertSessionHasErrors('paid_on');      // not in the future
        $this->assertSame(0, DoctorPayment::query()->count());

        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 400, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();   // exactly what we owe is fine
        $this->assertEqualsWithDelta(0, CommissionService::balance($doctor->id), 0.001);
    }

    public function test_a_payment_can_be_cancelled_with_a_reason_and_what_we_owe_comes_back(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($doctor, [[$this->service(1000), 1]]), 1000);
        $this->runCommissions();
        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 400, 'paid_from' => 'cash', 'paid_on' => '2026-11-02']);
        $p = DoctorPayment::query()->firstOrFail();

        $this->again();
        $this->post("/doctor-payments/{$p->id}/void", [])->assertSessionHasErrors('reason');
        $this->again();
        $this->post("/doctor-payments/{$p->id}/void", ['reason' => 'Paid the wrong doctor'])->assertSessionHasNoErrors();

        $this->assertSame('voided', $p->refresh()->status);
        $this->assertEqualsWithDelta(400, CommissionService::balance($doctor->id), 0.001);
        $this->again();
        $this->post("/doctor-payments/{$p->id}/void", ['reason' => 'again'])->assertSessionHasErrors('reason');
    }

    // ── pay terms ───────────────────────────────────────────────────────

    public function test_the_owner_saves_how_a_doctor_is_paid_and_a_change_keeps_the_old_terms(): void
    {
        $doctor = $this->doctor();
        $this->signIn(UserRole::Owner);
        $ecg = $this->service(300, 'proc');

        $this->put("/doctors/{$doctor->id}/contract", ['starts_on' => '2026-01-01', 'percent' => 40, 'categories' => ['cons', 'proc'], 'fees' => [['service_id' => $ecg->id, 'fee' => 120]], 'fixed_monthly' => 5000])->assertSessionHasNoErrors();

        $c = DoctorContract::query()->firstOrFail();
        $this->assertEquals(40, $c->percent);
        $this->assertSame(['cons', 'proc'], $c->categories);
        $this->assertEquals(5000, $c->fixed_monthly);
        $this->assertSame([$ecg->id => 120.0], $c->terms()['fees']);

        $this->again();
        $this->put("/doctors/{$doctor->id}/contract", ['starts_on' => '2026-01-01', 'percent' => 45, 'categories' => ['cons'], 'fees' => []])->assertSessionHasNoErrors();
        $this->assertSame(1, DoctorContract::query()->count(), 'the same start date replaces that version');
        $this->assertEquals(45, $c->refresh()->percent);
        $this->assertSame(0, $c->fees()->count());

        $this->again();
        $this->put("/doctors/{$doctor->id}/contract", ['starts_on' => '2026-11-01', 'percent' => 50, 'categories' => ['cons'], 'fees' => []])->assertSessionHasNoErrors();
        $this->assertSame(2, DoctorContract::query()->count());
        $this->assertEquals(45, CommissionService::contractOn($doctor->id, '2026-10-31')->percent);
        $this->assertEquals(50, CommissionService::contractOn($doctor->id, '2026-11-01')->percent);
        $this->assertNull(CommissionService::contractOn($doctor->id, '2025-12-31'));
    }

    public function test_pay_terms_are_checked(): void
    {
        $doctor = $this->doctor();
        $this->signIn(UserRole::Owner);
        $svc = $this->service(300, 'proc');
        $strangerService = Service::factory()->create(['company_id' => $this->makeCompany()->id, 'category' => 'proc']);
        $url = "/doctors/{$doctor->id}/contract";
        $ok  = ['starts_on' => '2026-01-01', 'percent' => 40, 'categories' => ['cons'], 'fees' => []];

        $this->put($url, array_merge($ok, ['percent' => null, 'fees' => [], 'fixed_monthly' => null]))->assertSessionHasErrors('percent');            // nothing chosen
        $this->again();
        $this->put($url, array_merge($ok, ['categories' => []]))->assertSessionHasErrors('categories');                                                 // a percentage for nothing
        $this->again();
        $this->put($url, array_merge($ok, ['percent' => 101]))->assertSessionHasErrors('percent');
        $this->again();
        $this->put($url, array_merge($ok, ['percent' => -1]))->assertSessionHasErrors('percent');
        $this->again();
        $this->put($url, array_merge($ok, ['categories' => ['pharmacy']]))->assertSessionHasErrors('categories.0');
        $this->again();
        $this->put($url, array_merge($ok, ['starts_on' => 'tomorrow-ish']))->assertSessionHasErrors('starts_on');
        $this->again();
        $this->put($url, array_merge($ok, ['fees' => [['service_id' => $strangerService->id, 'fee' => 10]]]))->assertSessionHasErrors('fees.0.service_id');
        $this->again();
        $this->put($url, array_merge($ok, ['fees' => [['service_id' => $svc->id, 'fee' => 10], ['service_id' => $svc->id, 'fee' => 20]]]))->assertSessionHasErrors('fees.0.service_id');   // the same service twice
        $this->again();
        $this->put($url, array_merge($ok, ['fees' => [['service_id' => $svc->id, 'fee' => -5]]]))->assertSessionHasErrors('fees.0.fee');
        $this->assertSame(0, DoctorContract::query()->count());

        $this->again();
        $this->put($url, ['starts_on' => '2026-01-01', 'percent' => null, 'categories' => [], 'fees' => [['service_id' => $svc->id, 'fee' => 100]]])->assertSessionHasNoErrors();   // fixed fees alone are a valid contract
        $this->assertSame(1, DoctorContract::query()->count());
    }

    // ── who may do what ─────────────────────────────────────────────────

    public function test_the_owner_branch_manager_and_accountant_manage_commissions_nobody_else_even_with_the_screen(): void
    {
        $doctor = $this->doctor();

        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Accountant] as $role) {
            $this->again();
            $this->signIn($role);
            $this->get('/doctors')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Doctors/Index')->where('can_manage', true));
            $this->get("/doctors/{$doctor->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Doctors/Show')->where('can_manage', true));
            $this->put("/doctors/{$doctor->id}/contract", ['starts_on' => '2026-01-01', 'percent' => 40, 'categories' => ['cons'], 'fees' => []])->assertSessionHasNoErrors();
        }

        foreach ([UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist, UserRole::Cashier, UserRole::Pharmacist, UserRole::LabTech, UserRole::HrOfficer, UserRole::Auditor] as $role) {
            $this->signIn($role);
            $this->get('/doctors')->assertForbidden();
            $this->get("/doctors/{$doctor->id}")->assertForbidden();
            $this->post('/doctors/run')->assertForbidden();
        }
    }

    public function test_a_person_given_the_screen_may_look_but_not_change_anything(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->signIn(UserRole::Receptionist, ['permissions' => ['doctors']]);

        $this->get('/doctors')->assertOk()->assertInertia(fn (Assert $p) => $p->where('can_manage', false));
        $this->put("/doctors/{$doctor->id}/contract", ['starts_on' => '2026-01-01', 'percent' => 90, 'categories' => ['cons'], 'fees' => []])->assertForbidden();
        $this->post('/doctors/run')->assertForbidden();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 1, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertForbidden();
        $this->assertEquals(40, DoctorContract::query()->firstOrFail()->percent);
    }

    public function test_the_screen_is_closed_when_the_clinic_has_no_commissions_module(): void
    {
        $this->company->update(['features' => array_merge($this->company->features, ['commission' => false])]);
        $this->signIn(UserRole::Owner);

        $this->get('/doctors')->assertForbidden();
    }

    // ── the screens ─────────────────────────────────────────────────────

    public function test_the_overview_shows_every_doctor_with_what_is_earned_paid_owed_and_waiting(): void
    {
        $layla = $this->doctor('Dr. Layla'); $adel = $this->doctor('Dr. Adel');
        $this->terms($layla);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($layla, [[$this->service(1000), 1]]);
        $this->collect($invoice, 500);
        $this->runCommissions();
        $this->collect($invoice, 500);                                                       // 200 more collected, not yet added
        $this->again();
        $this->post("/doctors/{$layla->id}/pay", ['amount' => 50, 'paid_from' => 'cash', 'paid_on' => '2026-11-02']);

        $this->get('/doctors')->assertInertia(fn (Assert $p) => $p->component('Doctors/Index')
            ->has('doctors', 2)
            ->where('tiles.earned_month', $this->near(200))->where('tiles.we_owe', $this->near(150))->where('tiles.waiting', $this->near(200))->where('tiles.top.name', 'Dr. Layla')
            ->where('doctors.0.name', 'Dr. Adel')->where('doctors.0.contract', null)
            ->where('doctors.1.earned', $this->near(200))->where('doctors.1.paid', $this->near(50))->where('doctors.1.balance', $this->near(150))->where('doctors.1.waiting', $this->near(200))->where('doctors.1.contract.percent', $this->near(40))
            ->has('recent', 1));
    }

    public function test_one_doctors_page_shows_what_is_waiting_the_statements_and_the_payments(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($doctor, [[$this->service(1000), 1]]);
        $this->collect($invoice, 1000);

        $this->get("/doctors/{$doctor->id}")->assertInertia(fn (Assert $p) => $p->component('Doctors/Show')
            ->where('pending.total', $this->near(400))->has('pending.rows', 1)->where('pending.rows.0.invoice_id', $invoice->id)->where('pending.rows.0.commission', $this->near(400))
            ->where('balance', $this->near(0))->has('statements', 0)->where('contract.percent', $this->near(40))->where('contract.categories', ['cons', 'proc', 'dent', 'derm']));

        $this->runCommissions();
        $this->get("/doctors/{$doctor->id}")->assertInertia(fn (Assert $p) => $p->where('pending.total', $this->near(0))->has('pending.rows', 0)->has('statements', 1)->where('balance', $this->near(400)));
    }

    public function test_the_statement_page_lists_its_invoices_and_says_whether_it_can_be_cancelled(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($doctor, [[$this->service(1000), 1]]);
        $this->collect($invoice, 1000);
        $this->runCommissions();
        $s = CommissionStatement::query()->firstOrFail();

        $this->get("/commissions/{$s->id}")->assertInertia(fn (Assert $p) => $p->component('Doctors/Statement')
            ->where('s.number', $s->number)->where('s.total', $this->near(400))->has('s.lines', 1)->where('s.lines.0.invoice_id', $invoice->id)->where('s.lines.0.base', $this->near(1000))->where('s.lines.0.commission', $this->near(400))
            ->where('cancel_problem', null)->where('can_manage', true)->has('clinic.name'));

        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 400, 'paid_from' => 'cash', 'paid_on' => '2026-11-02']);
        $this->get("/commissions/{$s->id}")->assertInertia(fn (Assert $p) => $p->where('cancel_problem', __('ui.dc_cancel_paid')));
    }

    // ── other clinics ───────────────────────────────────────────────────

    public function test_another_clinics_doctors_statements_and_payments_do_not_exist_for_us(): void
    {
        $other = $this->makeCompany();
        $theirDoctor = $this->makeUser(UserRole::Doctor, $other);
        $statement = CommissionStatement::withoutGlobalScopes()->create(['company_id' => $other->id, 'user_id' => $theirDoctor->id, 'number' => 'CM-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'period_end' => '2026-11-02', 'total' => 10, 'status' => 'accrued']);
        $payment   = DoctorPayment::withoutGlobalScopes()->create(['company_id' => $other->id, 'user_id' => $theirDoctor->id, 'number' => 'DP-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'amount' => 5, 'paid_from' => 'cash', 'paid_on' => '2026-11-02']);

        $this->signIn(UserRole::Owner);
        $this->get("/doctors/{$theirDoctor->id}")->assertNotFound();
        $this->put("/doctors/{$theirDoctor->id}/contract", ['starts_on' => '2026-01-01', 'percent' => 40, 'categories' => ['cons'], 'fees' => []])->assertNotFound();
        $this->post("/doctors/{$theirDoctor->id}/pay", ['amount' => 1, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertNotFound();
        $this->get("/commissions/{$statement->id}")->assertNotFound();
        $this->post("/commissions/{$statement->id}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->post("/doctor-payments/{$payment->id}/void", ['reason' => 'x'])->assertNotFound();
        $this->get('/doctors')->assertInertia(fn (Assert $p) => $p->has('doctors', 0)->has('recent', 0));
    }

    public function test_only_people_who_treat_patients_have_a_page(): void
    {
        $this->signIn(UserRole::Owner);
        $nurse = $this->makeUser(UserRole::Nurse, $this->company);

        $this->get("/doctors/{$nurse->id}")->assertNotFound();
    }

    // ── the database ────────────────────────────────────────────────────

    public function test_the_new_tables_exist_and_all_belong_to_an_organization(): void
    {
        foreach (['doctor_contracts', 'doctor_contract_fees', 'commission_statements', 'commission_lines', 'doctor_payments'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertTrue(Schema::hasColumn($table, 'company_id'), "{$table} must carry company_id so deleting an organization removes it");
        }
    }

    public function test_the_books_check_still_balances_after_commissions_and_payments(): void
    {
        $doctor = $this->doctor(); $this->terms($doctor);
        $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($doctor, [[$this->service(1000), 1]]), 1000);
        $this->runCommissions();
        $this->again();
        $this->post("/doctors/{$doctor->id}/pay", ['amount' => 100, 'paid_from' => 'cash', 'paid_on' => '2026-11-02']);

        $this->assertEqualsWithDelta(300, -$this->ledger('2010'), 0.001, 'we owe the doctor what he earned less what he was paid');
        $this->assertEqualsWithDelta(400, $this->ledger('5100'), 0.001);
        $this->assertEqualsWithDelta(0, (float) DB::table('journal_lines')->where('company_id', $this->company->id)->selectRaw('sum(debit) - sum(credit) as d')->value('d'), 0.001, 'debits equal credits across the whole book');
    }
}

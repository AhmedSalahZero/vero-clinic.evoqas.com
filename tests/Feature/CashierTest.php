<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Alert;
use App\Models\CashierShift;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Phase 5, step 3 — the drawer: counting, the difference (over/short), and the alert to the managers. */
class CashierTest extends TestCase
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

    /** A cashier with an open shift (float 2,000) who took 450 in cash: 2,450 should be in the drawer. */
    private function aShiftWithCash(): CashierShift
    {
        $this->signIn(UserRole::Cashier);
        $shift = $this->openShift(2000);
        $invoice = $this->issuedInvoice([[$this->service(450), 1]]);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 450]);

        return $shift;
    }

    private function close(CashierShift $shift, array $body)
    {
        Cache::flush();

        return $this->post("/cashier/shifts/{$shift->id}/close", $body);
    }

    public function test_a_drawer_that_matches_closes_with_no_difference_and_no_alert(): void
    {
        $shift = $this->aShiftWithCash();
        $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count();

        $this->close($shift, ['counts' => [['d' => 200, 'n' => 12], ['d' => 50, 'n' => 1]], 'notes' => 'All good'])->assertSessionHasNoErrors();

        $shift->refresh();
        $this->assertSame('closed', $shift->status);
        $this->assertEquals(2450, $shift->expected_cash);
        $this->assertEquals(2450, $shift->counted_cash);
        $this->assertEquals(0, $shift->variance);
        $this->assertSame('2026-11-02 10:00:00', $shift->closed_at->toDateTimeString());
        $this->assertNotNull($shift->closed_by);
        $this->assertEquals([200 => 12, 50 => 1], $shift->counts);        // the order the database keeps them in does not matter
        $this->assertNull($shift->journal_entry_id);
        $this->assertSame('All good', $shift->notes);
        $this->assertSame($entries, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count(), 'no difference, no entry');
        $this->assertSame(0, Alert::count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'shift.closed', 'subject_id' => $shift->id]);
    }

    public function test_a_shortage_is_posted_to_cash_over_short_and_alerts_the_managers(): void
    {
        $shift = $this->aShiftWithCash();

        $this->close($shift, ['counts' => [['d' => 200, 'n' => 12]]])->assertSessionHasNoErrors();      // 2,400 counted, 2,450 expected

        $shift->refresh();
        $this->assertEquals(-50, $shift->variance);
        $this->assertEquals([['1000', 0.0, 50.0], ['5910', 50.0, 0.0]], $this->linesOf($shift->journal_entry_id));
        $this->assertSame(CashierShift::class, JournalEntry::withoutGlobalScopes()->findOrFail($shift->journal_entry_id)->source_type);
        $this->assertSame(50.0, $this->ledger('5910'));
        $this->assertSame(2400.0, $this->ledger('1000'), 'a float of 2,000 and 450 collected less the 50 that is missing');

        $alert = Alert::firstOrFail();
        $this->assertSame('cash_variance', $alert->kind);
        $this->assertSame('danger', $alert->severity);
        $this->assertSame($shift->number, $alert->data['number']);
        $this->assertEquals(-50, $alert->data['variance']);
        $this->assertEquals(2450, $alert->data['expected']);
        $this->assertEquals(2400, $alert->data['counted']);
        $this->assertNull($alert->acknowledged_at);
    }

    public function test_an_overage_is_posted_the_other_way_and_the_alert_is_a_warning(): void
    {
        $shift = $this->aShiftWithCash();

        $this->close($shift, ['counts' => [['d' => 200, 'n' => 12], ['d' => 50, 'n' => 1], ['d' => 20, 'n' => 1]]])->assertSessionHasNoErrors();   // 2,470

        $shift->refresh();
        $this->assertEquals(20, $shift->variance);
        $this->assertEquals([['1000', 20.0, 0.0], ['5910', 0.0, 20.0]], $this->linesOf($shift->journal_entry_id));
        $this->assertSame('warning', Alert::firstOrFail()->severity);
        $this->assertSame(2470.0, $this->ledger('1000'));
    }

    public function test_the_managers_see_the_alert_on_their_dashboard_until_they_note_it(): void
    {
        $shift = $this->aShiftWithCash();
        $this->close($shift, ['counts' => [['d' => 200, 'n' => 12]]]);
        $alert = Alert::firstOrFail();

        $this->signIn(UserRole::Receptionist);
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->has('alerts', 0));
        $this->post("/alerts/{$alert->id}/acknowledge")->assertForbidden();

        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Accountant] as $role) {
            $this->signIn($role);
            $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->has('alerts', 1)->where('alerts.0.severity', 'danger')->where('alerts.0.data.variance', -50)->where('alerts.0.data.cashier', $shift->cashier->name));
        }

        Cache::flush();
        $this->post("/alerts/{$alert->id}/acknowledge")->assertSessionHasNoErrors();

        $alert->refresh();
        $this->assertNotNull($alert->acknowledged_at);
        $this->assertNotNull($alert->acknowledged_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'alert.acknowledged', 'subject_id' => $alert->id]);
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->has('alerts', 0));
    }

    public function test_a_shift_can_be_closed_with_just_the_total_but_something_must_be_counted(): void
    {
        $shift = $this->aShiftWithCash();

        $this->close($shift, [])->assertSessionHasErrors('counts');
        $this->close($shift, ['counts' => [['d' => 200, 'n' => 0]]])->assertSessionHasErrors('counts');
        $this->close($shift, ['counted_cash' => -5])->assertSessionHasErrors('counted_cash');
        $this->assertSame('open', $shift->fresh()->status);

        $this->close($shift, ['counted_cash' => 2450])->assertSessionHasNoErrors();
        $shift->refresh();
        $this->assertSame('closed', $shift->status);
        $this->assertEquals(0, $shift->variance);
        $this->assertNull($shift->counts);
    }

    public function test_only_the_cashier_or_a_manager_may_close_a_shift_and_only_once(): void
    {
        $shift = $this->aShiftWithCash();

        $this->signIn(UserRole::Receptionist);
        $this->close($shift, ['counted_cash' => 2450])->assertForbidden();
        $this->assertSame('open', $shift->fresh()->status);

        $this->signIn(UserRole::BranchManager);
        $this->close($shift, ['counted_cash' => 2450])->assertSessionHasNoErrors();
        $this->assertSame('closed', $shift->fresh()->status);

        $this->close($shift, ['counted_cash' => 2450])->assertStatus(422);
    }

    public function test_after_closing_no_money_can_be_taken_until_a_new_shift_is_opened(): void
    {
        $shift = $this->aShiftWithCash();
        $invoice = $this->issuedInvoice([[$this->service(100), 1]]);
        $this->close($shift, ['counted_cash' => 2450]);

        $this->pay($invoice, ['method' => 'cash', 'amount' => 100])->assertSessionHasErrors('shift');

        $second = $this->openShift(500);
        $this->assertSame('SH-2026-11-00002', $second->number);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 100])->assertSessionHasNoErrors();
        $this->assertSame($second->id, Payment::latest('id')->firstOrFail()->shift_id);
    }

    public function test_the_expected_cash_follows_what_went_through_the_drawer(): void
    {
        $this->signIn(UserRole::Cashier);
        $shift = $this->openShift(1000);
        $patient = $this->patient();
        $a = $this->issuedInvoice([[$this->service(450), 1]]);
        $b = $this->issuedInvoice([[$this->service(300), 1]]);
        $c = $this->issuedInvoice([[$this->service(100), 1]]);
        $this->pay($a, ['method' => 'cash', 'amount' => 450]);
        $this->pay($b, ['method' => 'card', 'amount' => 300]);
        $this->pay($c, ['method' => 'transfer', 'amount' => 100]);
        $this->post("/patients/{$patient->id}/advances", ['method' => 'card', 'amount' => 100]);
        Cache::flush();
        $this->post("/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 50])->assertSessionHasNoErrors();

        $this->get('/cashier')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Cashier/Index')
            ->where('shift.number', $shift->number)->where('shift.totals.by_method.cash', 400)->where('shift.totals.by_method.card', 400)->where('shift.totals.by_method.transfer', 100)
            ->where('shift.totals.cash_in', 450)->where('shift.totals.cash_out', 50)->where('shift.totals.expected', 1400)->has('payments', 5)->where('denominations', [200, 100, 50, 20, 10, 5, 1, 0.5, 0.25]));
    }

    public function test_the_page_lists_previous_shifts_and_managers_see_other_open_shifts(): void
    {
        $first = $this->aShiftWithCash();
        $this->close($first, ['counts' => [['d' => 200, 'n' => 12]]]);                         // short by 50

        $this->signIn(UserRole::Receptionist);
        $this->openShift(100);

        $this->signIn(UserRole::Owner);
        $this->get('/cashier')->assertInertia(fn (Assert $p) => $p->where('shift', null)->has('previous', 1)->where('previous.0.number', $first->number)->where('previous.0.variance', -50)
            ->has('others', 1)->where('is_manager', true));

        $this->signIn(UserRole::Cashier);
        $this->get('/cashier')->assertInertia(fn (Assert $p) => $p->has('others', 0)->where('is_manager', false));
    }

    public function test_a_difference_cannot_be_posted_into_a_closed_month_and_the_shift_stays_open(): void
    {
        $shift = $this->aShiftWithCash();
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'status' => 'closed']);

        $this->close($shift, ['counts' => [['d' => 200, 'n' => 12]]])->assertSessionHasErrors('counted_cash');

        $this->assertSame('open', $shift->fresh()->status);
        $this->assertSame(0, Alert::count());
    }

    public function test_the_notes_and_coins_depend_on_the_main_currency(): void
    {
        $company = $this->makeCompany(['currency' => 'USD']);
        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/cashier')->assertInertia(fn (Assert $p) => $p->where('denominations', [100, 50, 20, 10, 5, 1]));
    }

    public function test_another_organizations_alert_does_not_exist_for_me(): void
    {
        $other = Company::factory()->create();
        $theirs = Alert::create(['company_id' => $other->id, 'kind' => 'cash_variance', 'severity' => 'danger', 'data' => ['number' => 'SH-X', 'variance' => -5, 'cashier' => 'X']]);

        $this->signIn(UserRole::Owner);
        $this->post("/alerts/{$theirs->id}/acknowledge")->assertNotFound();
        $this->assertNull($theirs->fresh()->acknowledged_at);
    }

    // ── cash that left the drawer to the bank or elsewhere ─────────────

    private function moved(?CashierShift $shift, float $amount, string $status = 'posted'): \App\Models\MoneyMovement
    {
        static $n = 0;

        return \App\Models\MoneyMovement::withoutGlobalScopes()->create(['company_id' => $shift?->company_id ?? $this->company->id, 'branch_id' => $shift?->branch_id, 'number' => 'CB-'.(++$n), 'series_ym' => 202611, 'seq' => $n,
            'kind' => 'to_bank', 'moved_on' => '2026-11-02', 'amount' => $amount, 'place' => 'cash', 'shift_id' => $shift?->id, 'status' => $status]);
    }

    public function test_cash_taken_out_of_the_drawer_is_shown_to_the_cashier_and_lowers_what_is_expected(): void
    {
        $shift = $this->aShiftWithCash();
        $this->get('/cashier')->assertInertia(fn (Assert $p) => $p->where('shift.totals.moved', 0)->where('shift.totals.expected', 2450));

        $this->moved($shift, 1950);
        $this->moved($shift, 300, 'voided');
        $this->moved(null, 100);
        $this->get('/cashier')->assertInertia(fn (Assert $p) => $p->where('shift.totals.moved', 1950)->where('shift.totals.expected', 500)->where('shift.totals.cash_out', 1950));
    }

    public function test_a_drawer_whose_cash_went_to_the_bank_closes_without_a_shortage_although_the_safe_holds_cash(): void
    {
        $this->signIn(UserRole::Owner);
        $shift = $this->openShift(10000);
        \App\Services\JournalService::post($this->company->id, today(), 'Safe', [['account' => '1000', 'debit' => 20000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 20000]], null, $shift->branch_id);
        \App\Services\MoneyService::record(auth()->user(), ['kind' => 'to_bank', 'amount' => 9500, 'moved_on' => '2026-11-02', 'drawer' => (string) $shift->id]);

        $this->close($shift, ['counted_cash' => 500])->assertSessionHasNoErrors();
        $this->assertEquals([500, 500, 0], [$shift->fresh()->expected_cash, $shift->fresh()->counted_cash, $shift->fresh()->variance]);
        $this->assertEquals([0, 20500, 9500], [$this->ledger('5910'), $this->ledger('1000'), $this->ledger('1010')]);
        $this->assertSame(0, Alert::count());
    }
}

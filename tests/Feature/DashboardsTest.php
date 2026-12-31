<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\QueueEntry;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Services\JournalService;
use App\Services\StatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesCommissions;
use Tests\TestCase;

/**
 * Phase 9, step 1 — the dashboards. "Now" is Monday 2 Nov 2026, 10:00. The money figures come from the same books as the financial statements,
 * so these tests also check that the two never disagree.
 */
class DashboardsTest extends TestCase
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

    private function dash(): array
    {
        $out = null;
        $this->get('/dashboard')->assertOk()->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props']['dash'] ?? null;

            return $p;
        });

        return $out;
    }

    /**
     * The owner has taken 1,400 (a consultation of 1,000 and a lab test of 400, Dr. Layla) and issued a 600 consultation (Dr. Omar) that is still unpaid.
     *
     * @return array{layla: \App\Models\User, omar: \App\Models\User}
     */
    private function aDay(): array
    {
        $this->ownerWithShift();
        $layla = $this->doctor('Dr. Layla');
        $omar  = $this->doctor('Dr. Omar');

        $one = $this->doctorsInvoice($layla, [[$this->service(1000, 'cons'), 1], [$this->service(400, 'lab'), 1]]);
        $this->collect($one, 1400);
        $this->doctorsInvoice($omar, [[$this->service(600, 'cons'), 1]]);

        return ['layla' => $layla, 'omar' => $omar];
    }

    private function near(float $expected, $got, float $by = 0.01): bool
    {
        return abs($expected - (float) $got) < $by;
    }

    // ── every role ──────────────────────────────────────────────────────

    public function test_every_role_gets_the_dashboard_that_fits_it_and_it_opens_on_an_empty_clinic(): void
    {
        $kinds = [
            'owner' => UserRole::Owner, 'branch' => UserRole::BranchManager, 'doctor' => UserRole::Doctor, 'front' => UserRole::Receptionist, 'accountant' => UserRole::Accountant,
            'nurse' => UserRole::Nurse, 'cashier' => UserRole::Cashier, 'lab' => UserRole::LabTech, 'hr' => UserRole::HrOfficer, 'auditor' => UserRole::Auditor, 'pharmacist' => UserRole::Pharmacist,
        ];

        foreach ($kinds as $kind => $role) {
            $this->signIn($role);
            $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Dashboard')->where('dash.kind', $kind)->has('dash.attention')->where('dash.currency', 'EGP')->where('dash.today', '2026-11-02'));
        }
    }

    // ── the owner ───────────────────────────────────────────────────────

    public function test_the_owner_sees_the_real_figures_of_the_books(): void
    {
        $this->aDay();

        $d = $this->dash();

        $this->assertSame('owner', $d['kind']);
        $this->assertSame('month', $d['period']);
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-02', 'prev_from' => '2026-10-01', 'prev_to' => '2026-10-02'], $d['range']);
        $this->assertTrue($this->near(2000, $d['tiles']['revenue']['value']), 'revenue: 1,000 + 400 + 600');
        $this->assertNull($d['tiles']['revenue']['delta'], 'nothing last month to compare with');
        $this->assertTrue($this->near(2000, $d['tiles']['profit']['value']), 'no costs yet');
        $this->assertTrue($this->near(100, $d['tiles']['profit']['margin'], 0.1));
        $this->assertSame(0, $d['tiles']['visits']['value']);
        $this->assertTrue($this->near(1400, $d['tiles']['cash']['value']), 'what was collected in cash');
        $this->assertTrue($this->near(600, $d['tiles']['receivables']['value']), 'the unpaid consultation');
        $this->assertTrue($this->near(0, $d['tiles']['receivables']['insurers']));
        $this->assertNull($d['tiles']['noshow']['value']);

        $this->assertSame(['4010', '4050'], array_column($d['by_service'], 'code'), 'biggest first');
        $this->assertTrue($this->near(1600, $d['by_service'][0]['amount']));
        $this->assertSame(['Dr. Layla', 'Dr. Omar'], array_column($d['top_doctors'], 'name'));
        $this->assertTrue($this->near(1400, $d['top_doctors'][0]['revenue']));
        $this->assertTrue($this->near(2000, $d['payer_mix']['patient']));
        $this->assertTrue($this->near(0, $d['payer_mix']['insurer']));
        $this->assertSame([], $d['money_goes']);

        $this->assertCount(12, $d['trend']);
        $this->assertSame('2026-11', end($d['trend'])['month']);
        $this->assertTrue($this->near(2000, end($d['trend'])['revenue']));
        $this->assertTrue($this->near(0, $d['trend'][0]['revenue']));
    }

    public function test_what_the_dashboard_says_is_what_the_financial_statements_say(): void
    {
        $this->aDay();

        $d   = $this->dash();
        $inc = StatementService::income($this->company->id, '2026-11-01', '2026-11-02', null);

        $this->assertEqualsWithDelta($inc['net_revenue'], $d['tiles']['revenue']['value'], 0.001);
        $this->assertEqualsWithDelta($inc['net_profit'], $d['tiles']['profit']['value'], 0.001);
        $this->assertEqualsWithDelta($this->ledger('1000') + $this->ledger('1010'), $d['tiles']['cash']['value'], 0.001);
        $this->assertEqualsWithDelta($this->ledger('1100') + $this->ledger('1110'), $d['tiles']['receivables']['value'], 0.001);
    }

    public function test_the_profit_of_one_branch_says_that_costs_without_a_branch_are_left_out(): void
    {
        $main = Branch::query()->where('company_id', $this->company->id)->value('id');
        $post = fn (string $dr, string $cr, float $amount, ?int $branch) => JournalService::post($this->company->id, '2026-11-02', 'Stage', [['account' => $dr, 'debit' => $amount, 'credit' => 0], ['account' => $cr, 'debit' => 0, 'credit' => $amount]], null, $branch);
        $post('1000', '4010', 10000, $main);
        $profit = fn () => $this->dash()['tiles']['profit'];

        // one branch: nothing is left out
        $this->signIn(UserRole::Accountant, ['branch_id' => $main]);
        $this->assertArrayNotHasKey('one_branch', $profit());

        Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Dokki', 'code' => 'DOK']);
        $post('5200', '2200', 6000, null);                                                             // the salary of somebody of no branch
        foreach ([UserRole::Owner, UserRole::Accountant] as $role) {
            $this->signIn($role);
            $this->withSession(['branch_id' => 0]);
            $this->assertEquals(4000, $profit()['value']);
            $this->assertArrayNotHasKey('one_branch', $profit());
            $this->withSession(['branch_id' => $main]);
            $this->assertEquals(10000, $profit()['value']);
            $this->assertTrue($profit()['one_branch'] ?? null, $role->value);
        }
    }

    public function test_a_change_is_worked_out_against_the_same_days_last_month_and_the_trend_shows_both_months(): void
    {
        Carbon::setTestNow('2026-10-02 10:00:00');
        $this->ownerWithShift();
        $layla = $this->doctor('Dr. Layla');
        $this->doctorsInvoice($layla, [[$this->service(500, 'cons'), 1]]);

        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->again();
        $this->doctorsInvoice($layla, [[$this->service(1000, 'cons'), 1]]);

        $d = $this->dash();

        $this->assertTrue($this->near(1000, $d['tiles']['revenue']['value']));
        $this->assertEquals(100.0, $d['tiles']['revenue']['delta'], '1,000 against 500 on the same days of October');
        $this->assertTrue($this->near(500, $d['trend'][10]['revenue']), 'October');
        $this->assertSame('2026-10', $d['trend'][10]['month']);
        $this->assertTrue($this->near(1000, $d['trend'][11]['revenue']), 'November so far');
    }

    public function test_the_year_to_date_covers_the_year_and_a_nonsense_period_falls_back_to_the_month(): void
    {
        Carbon::setTestNow('2026-10-02 10:00:00');
        $this->ownerWithShift();
        $layla = $this->doctor('Dr. Layla');
        $this->doctorsInvoice($layla, [[$this->service(500, 'cons'), 1]]);
        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->again();
        $this->doctorsInvoice($layla, [[$this->service(1000, 'cons'), 1]]);

        $this->get('/dashboard?period=ytd')->assertInertia(fn (Assert $p) => $p->where('dash.period', 'ytd')->where('dash.range.from', '2026-01-01')->where('dash.range.prev_from', '2025-01-01')
            ->where('dash.tiles.revenue.value', fn ($v) => abs($v - 1500) < 0.01)->where('dash.tiles.revenue.delta', null));
        $this->get('/dashboard?period=decade')->assertInertia(fn (Assert $p) => $p->where('dash.period', 'month'));
    }

    public function test_another_clinics_figures_are_never_counted(): void
    {
        $other = $this->makeCompany();
        $branch = (int) Branch::withoutGlobalScopes()->where('company_id', $other->id)->value('id');
        JournalService::post($other->id, '2026-11-01', 'Theirs', [['account' => '1000', 'debit' => 5000, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 5000]], null, $branch);
        $this->signIn(UserRole::Owner);

        $d = $this->dash();

        $this->assertTrue($this->near(0, $d['tiles']['revenue']['value']));
        $this->assertTrue($this->near(0, $d['tiles']['cash']['value']));
        $this->assertSame([], $d['by_service']);
    }

    // ── the branch manager ──────────────────────────────────────────────

    public function test_the_branch_manager_sees_today_in_the_branch(): void
    {
        $people = $this->aDay();
        $layla = $people['layla'];
        $p = fn () => $this->patient();
        Appointment::factory()->at('2026-11-02 09:30')->status('done')->create(['company_id' => $this->company->id, 'doctor_id' => $layla->id, 'patient_id' => $p()->id]);
        Appointment::factory()->at('2026-11-02 10:30')->status('booked')->create(['company_id' => $this->company->id, 'doctor_id' => $layla->id, 'patient_id' => $p()->id]);
        Appointment::factory()->at('2026-11-02 11:00')->status('noshow')->create(['company_id' => $this->company->id, 'doctor_id' => $layla->id, 'patient_id' => $p()->id]);
        Appointment::factory()->at('2026-11-02 12:00')->status('cancelled')->create(['company_id' => $this->company->id, 'doctor_id' => $layla->id, 'patient_id' => $p()->id]);
        QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $p()->id, 'doctor_id' => $layla->id, 'queue_date' => '2026-11-02', 'status' => 'waiting', 'arrived_at' => '2026-11-02 09:40:00']);
        QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $p()->id, 'doctor_id' => $layla->id, 'queue_date' => '2026-11-02', 'status' => 'vitals', 'arrived_at' => '2026-11-02 09:50:00']);
        QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $p()->id, 'doctor_id' => $layla->id, 'queue_date' => '2026-11-02', 'status' => 'billing', 'arrived_at' => '2026-11-02 09:00:00']);
        $this->signIn(UserRole::BranchManager);

        $d = $this->dash();

        $this->assertSame('branch', $d['kind']);
        $this->assertSame(4, $d['tiles']['appointments']['value']);
        $this->assertSame(1, $d['tiles']['appointments']['done']);
        $this->assertSame(1, $d['tiles']['appointments']['noshow']);
        $this->assertSame(2, $d['tiles']['waiting']['value'], 'waiting and in vitals; the one at billing is not in the waiting room');
        $this->assertSame(15, $d['tiles']['waiting']['avg_wait'], '20 and 10 minutes');
        $this->assertTrue($this->near(2000, $d['tiles']['revenue']['value']), 'issued today');
        $this->assertTrue($this->near(1400, $d['tiles']['collected']['value']));
        $this->assertTrue($this->near(1400, $d['tiles']['collected']['by_method']['cash']));
        $this->assertSame(1, $d['tiles']['unpaid']['value']);
        $this->assertTrue($this->near(600, $d['tiles']['unpaid']['amount']));
        $this->assertCount(1, $d['schedule'], 'only what is still to come: the booked one');
        $this->assertSame('10:30', $d['schedule'][0]['time']);

        $u = collect($d['utilization'])->firstWhere('name', 'Dr. Layla');
        $this->assertSame(480, $u['available'], 'a Monday of nine to five');
        $this->assertSame(40, $u['booked'], 'the done and the booked; the no-show and the cancelled free the time');
        $this->assertEquals(8.3, $u['percent']);
    }

    // ── the doctor ──────────────────────────────────────────────────────

    public function test_the_doctor_sees_his_own_day_and_his_own_earnings(): void
    {
        $people = $this->aDay();
        $layla = $people['layla'];
        $this->terms($layla);
        $this->runCommissions();                                                                   // 40% of the consultation he did; the lab test is not his
        $mk = fn ($doctor, $at, $status) => Appointment::factory()->at($at)->status($status)->create(['company_id' => $this->company->id, 'doctor_id' => $doctor->id, 'patient_id' => $this->patient()->id]);
        $mk($layla, '2026-11-02 09:30', 'done');
        $mk($layla, '2026-11-02 10:30', 'booked');
        $mk($layla, '2026-11-02 11:00', 'noshow');
        $mk($layla, '2026-11-02 12:00', 'cancelled');
        $mk($people['omar'], '2026-11-02 10:00', 'booked');
        QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $layla->id, 'queue_date' => '2026-11-02', 'status' => 'billing',
            'arrived_at' => '2026-11-02 08:40:00', 'consult_at' => '2026-11-02 09:00:00', 'billing_at' => '2026-11-02 09:18:00']);
        $this->actingAs($layla);

        $d = $this->dash();

        $this->assertSame('doctor', $d['kind']);
        $this->assertSame(4, $d['tiles']['patients']['value'], 'his own with the one who came without a booking, not the cancelled one');
        $this->assertSame(2, $d['tiles']['patients']['seen']);
        $this->assertSame(18, $d['tiles']['consult']['value']);
        $this->assertSame('10:30', $d['next']['time'], 'the first one still to come');
        $this->assertCount(4, $d['schedule']);
        $this->assertCount(6, $d['earnings']);
        $this->assertSame('2026-11', end($d['earnings'])['month']);
        $this->assertTrue($this->near(400, $d['tiles']['earnings']['value']), '40% of the 1,000 consultation (the lab test is not his)');
        $this->assertTrue($this->near(400, $d['tiles']['earnings']['owed']));
        $this->assertTrue($this->near(0, $d['tiles']['earnings']['waiting']));
        $this->assertTrue($this->near(0, $d['earnings'][0]['amount']));
    }

    public function test_a_doctor_never_sees_another_doctors_patients_or_earnings(): void
    {
        $people = $this->aDay();
        $this->terms($people['layla']);
        $this->runCommissions();
        $mk = Appointment::factory()->at('2026-11-02 10:30')->status('booked')->create(['company_id' => $this->company->id, 'doctor_id' => $people['layla']->id, 'patient_id' => $this->patient()->id]);
        $this->actingAs($people['omar']);

        $d = $this->dash();

        $this->assertSame(0, $d['tiles']['patients']['value']);
        $this->assertNull($d['next']);
        $this->assertSame([], $d['schedule']);
        $this->assertTrue($this->near(0, $d['tiles']['earnings']['value']));
        $this->assertTrue($this->near(0, $d['tiles']['earnings']['owed']));
        $this->assertNotNull($mk->id);
    }

    // ── the front desk ──────────────────────────────────────────────────

    public function test_the_front_desk_sees_the_queue_in_order_and_who_has_waited_too_long(): void
    {
        $layla = $this->doctor('Dr. Layla');
        $row = fn (string $status, string $arrived) => QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $layla->id, 'queue_date' => '2026-11-02', 'status' => $status, 'arrived_at' => $arrived]);
        $row('waiting', '2026-11-02 09:30:00');
        $row('vitals', '2026-11-02 09:55:00');
        $row('inconsult', '2026-11-02 09:00:00');
        $row('billing', '2026-11-02 08:50:00');
        $row('done', '2026-11-02 08:00:00');
        Appointment::factory()->at('2026-11-02 10:30')->status('booked')->create(['company_id' => $this->company->id, 'doctor_id' => $layla->id, 'patient_id' => $this->patient()->id]);
        Appointment::factory()->at('2026-11-02 09:00')->status('booked')->create(['company_id' => $this->company->id, 'doctor_id' => $layla->id, 'patient_id' => $this->patient()->id]);
        $this->signIn(UserRole::Receptionist);

        $d = $this->dash();

        $this->assertSame('front', $d['kind']);
        $this->assertSame(4, $d['tiles']['arrived']['value'], 'the one who is done has gone');
        $this->assertSame(1, $d['tiles']['later']['value'], 'only the booked one that has not yet started');
        $this->assertSame(1, $d['tiles']['to_pay']['value']);
        $this->assertSame(['billing', 'inconsult', 'waiting', 'vitals'], array_column($d['queue'], 'status'), 'in the order they arrived');
        $this->assertSame([null, null, 30, 5], array_column($d['queue'], 'wait'));
        $this->assertSame(20, $d['long_wait']);
        $this->assertSame(['long_wait'], array_column($d['attention'], 'key'), 'the one who waited 30 minutes');
        $this->assertSame(1, $d['attention'][0]['count']);
    }

    /** 140 charged less 40 that can be claimed back: the tile says what the VAT page says. */
    public function test_the_vat_the_accountant_sees_is_what_the_vat_page_says(): void
    {
        $this->signIn(UserRole::Accountant);
        \App\Services\JournalService::post($this->company->id, today(), 'VAT charged and paid', [['account' => '1010', 'debit' => 100, 'credit' => 0], ['account' => '1150', 'debit' => 40, 'credit' => 0], ['account' => '2100', 'debit' => 0, 'credit' => 140]]);

        $this->assertTrue($this->near(100, $this->dash()['tiles']['vat']['value']));
    }

    // ── the accountant ──────────────────────────────────────────────────

    public function test_the_accountant_sees_the_position_of_the_books_and_the_month_end_checklist(): void
    {
        $this->aDay();
        $this->signIn(UserRole::Accountant);

        $d = $this->dash();

        $this->assertSame('accountant', $d['kind']);
        $this->assertSame('2026-10', $d['month']);
        $this->assertTrue($this->near(1400, $d['tiles']['cash']['value']));
        $this->assertTrue($this->near(600, $d['tiles']['receivables']['value']));
        $this->assertTrue($this->near(0, $d['tiles']['payables']['value']));
        $this->assertTrue($this->near(0, $d['tiles']['vat']['value']));
        $this->assertTrue($this->near(2000, $d['tiles']['profit']['value']));

        $keys = array_column($d['checklist'], 'key');
        foreach (['payroll', 'depreciation', 'commissions', 'shifts', 'closed'] as $k) {
            $this->assertContains($k, $keys);
        }
        $done = array_column($d['checklist'], 'done', 'key');
        $this->assertTrue($done['payroll'], 'no staff, nothing to pay');
        $this->assertTrue($done['depreciation'], 'no equipment');
        $this->assertTrue($done['shifts'], 'the shift was opened today');
        $this->assertFalse($done['closed'], 'October has not been closed');

        $this->assertCount(6, $d['cash_trend']);
        $this->assertTrue($this->near(1400, end($d['cash_trend'])['amount']));
        $this->assertTrue($this->near(0, $d['cash_trend'][0]['amount']));
        $this->assertTrue(count($d['recent']) >= 1 && count($d['recent']) <= 5);
        $this->assertGreaterThan(0, collect($d['recent'])->max('amount'));
    }

    // ── needs attention ─────────────────────────────────────────────────

    public function test_needs_attention_lists_what_is_waiting_and_each_role_sees_only_its_own(): void
    {
        Carbon::setTestNow('2026-10-02 10:00:00');
        $this->ownerWithShift();                                                                   // a shift left open since October
        $layla = $this->doctor('Dr. Layla');
        $this->doctorsInvoice($layla, [[$this->service(500, 'cons'), 1]]);                         // unpaid since 2 October
        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->again();

        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'MedSupply']);
        $bill = fn (string $ref, string $due, float $payable, float $paid = 0) => SupplierBill::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'number' => 'BL-2026-11-'.$ref, 'series_ym' => 202611, 'seq' => (int) $ref, 'supplier_id' => $supplier->id, 'bill_date' => '2026-10-20', 'due_date' => $due,
            'net' => $payable, 'payable' => $payable, 'paid_amount' => $paid, 'status' => 'posted',
        ]);
        $bill('00001', '2026-11-05', 300);               // due in 3 days
        $bill('00002', '2026-12-30', 999);               // not for weeks
        $bill('00003', '2026-11-01', 200, 200);          // settled
        $loan = Loan::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'seq' => 1, 'code' => 'LN-0001', 'lender' => 'National Bank', 'principal' => 1500, 'start_date' => '2026-10-01', 'status' => 'active']);
        $inst = fn (int $n, string $due, string $status = 'due') => LoanInstallment::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'loan_id' => $loan->id, 'sequence' => $n, 'due_date' => $due, 'principal' => 500, 'interest' => 20, 'status' => $status]);
        $inst(1, '2026-11-04');                          // due in 2 days
        $inst(2, '2027-01-01');                          // later
        $inst(3, '2026-10-01', 'paid');                  // already paid

        $this->signIn(UserRole::Owner);
        $items = collect($this->dash()['attention'])->keyBy('key');

        $this->assertSame(['unpaid_old', 'bills_due', 'loans_due', 'shift_open_old'], $items->keys()->all());
        $this->assertSame([1, '/invoices'], [$items['unpaid_old']['count'], $items['unpaid_old']['href']]);
        $this->assertTrue($this->near(500, $items['unpaid_old']['amount']));
        $this->assertSame([1, '/bills'], [$items['bills_due']['count'], $items['bills_due']['href']]);
        $this->assertTrue($this->near(300, $items['bills_due']['amount']));
        $this->assertSame([1, '/assets?tab=financing'], [$items['loans_due']['count'], $items['loans_due']['href']]);
        $this->assertTrue($this->near(520, $items['loans_due']['amount']));
        $this->assertSame(['bad', 1, '/cashier'], [$items['shift_open_old']['severity'], $items['shift_open_old']['count'], $items['shift_open_old']['href']]);

        $this->signIn(UserRole::Cashier);
        $this->assertSame(['shift_open_old'], array_column($this->dash()['attention'], 'key'), 'a cashier looks after shifts, not debts');
        $this->signIn(UserRole::Receptionist);
        $this->assertSame([], $this->dash()['attention'], 'the front desk has nothing waiting');
        $this->signIn(UserRole::Accountant);
        $this->assertEqualsCanonicalizing(['unpaid_old', 'bills_due', 'loans_due', 'shift_open_old'], array_column($this->dash()['attention'], 'key'));
        $this->signIn(UserRole::Doctor);
        $this->assertSame([], $this->dash()['attention']);
    }

    public function test_nothing_is_listed_when_nothing_is_waiting(): void
    {
        $this->signIn(UserRole::Owner);

        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('dash.attention', []));
    }

    // ── the other roles, and the platform ───────────────────────────────

    public function test_the_nurse_the_cashier_and_the_lab_see_figures_about_their_own_work(): void
    {
        $layla = $this->doctor('Dr. Layla');
        foreach (['waiting' => '09:40', 'vitals' => '09:50', 'inconsult' => '09:00'] as $status => $at) {
            QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $layla->id, 'queue_date' => '2026-11-02', 'status' => $status, 'arrived_at' => "2026-11-02 {$at}:00"]);
        }

        $this->signIn(UserRole::Nurse);
        $d = $this->dash();
        $this->assertSame([1, 2, 3], [$d['tiles']['vitals']['value'], $d['tiles']['consult']['value'], $d['tiles']['today']['value']], 'waiting for vitals, with the doctor (vitals or consultation), all today');

        $this->signIn(UserRole::Cashier);
        $this->openShift(100);
        $d = $this->dash();
        $this->assertNotNull($d['tiles']['shift']['value']);
        $this->assertTrue($this->near(0, $d['tiles']['took']['value']));

        $this->signIn(UserRole::LabTech);
        $d = $this->dash();
        $this->assertSame(0, $d['tiles']['waiting']['value']);
    }

    public function test_the_platform_owner_still_sees_the_platform_figures(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin, null));

        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Dashboard')->has('platform.organizations')->missing('dash'));
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    // ── what was owed on day one ────────────────────────────────────────

    /** Opening balances typed on the day the clinic starts: a debt of 700 and an advance of 250 are old business, not today's sales or today's takings. */
    public function test_opening_balances_of_today_are_not_todays_sales_or_takings(): void
    {
        $this->signIn(UserRole::Owner);
        $salma = $this->patient();
        $this->again();
        $this->post('/opening-balances', ['as_of' => '2026-11-02', 'cash' => [], 'bank' => 0, 'stock' => 0, 'equipment' => [], 'owing' => [['patient_id' => $salma->id, 'amount' => 700]], 'advances' => [['patient_id' => $salma->id, 'amount' => 250]]])->assertSessionHasNoErrors();
        $this->again();
        $this->assertEquals([0, 0], array_values($this->dash()['payer_mix']), 'who pays, on the page of the owner');

        $this->signIn(UserRole::BranchManager);
        $tiles = $this->dash()['tiles'];
        $this->assertEquals([0, 0], [$tiles['revenue']['value'], $tiles['collected']['value']], 'sold today, collected today');
    }

    public function test_every_installment_that_is_late_is_counted_not_only_the_first(): void
    {
        $this->signIn(UserRole::Owner);
        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'MedSupply']);
        $bill = SupplierBill::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'number' => 'BL-2026-08-00001', 'series_ym' => 202608, 'seq' => 1, 'supplier_id' => $supplier->id, 'bill_date' => '2026-08-01', 'due_date' => '2026-09-01',
            'net' => 1000, 'payable' => 1000, 'paid_amount' => 100, 'status' => 'posted']);
        $n = 0;
        foreach (['2026-09-01' => 300, '2026-10-01' => 300, '2026-12-01' => 400] as $due => $amount) {
            \App\Models\SupplierBillInstallment::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'supplier_bill_id' => $bill->id, 'sequence' => ++$n, 'due_date' => $due, 'amount' => $amount]);
        }
        SupplierBill::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'number' => 'BL-2026-10-00001', 'series_ym' => 202610, 'seq' => 1, 'supplier_id' => $supplier->id, 'bill_date' => '2026-10-01', 'due_date' => null,
            'net' => 50, 'payable' => 50, 'paid_amount' => 0, 'status' => 'posted']);

        // 200 left of September and 300 of October are late, December is not; 50 more on the bill with no due date
        $item = collect($this->dash()['attention'])->keyBy('key')['bills_due'];
        $this->assertEquals([2, 550], [$item['count'], $item['amount']]);

        $this->again();
        $this->get('/bills')->assertInertia(fn (Assert $p) => $p->where('late', fn ($v) => abs($v - 550) < 0.001)->where('bills.data.0.late', true)->where('bills.data.1.late', true));
        $this->assertEqualsWithDelta(550, \App\Services\AgingService::report($this->company->id, 'suppliers')['late'], 0.001, 'as on the aging page');
    }

    public function test_the_doctor_also_sees_who_came_without_a_booking(): void
    {
        $doctor = $this->doctor('Dr. Mona');
        $row = fn (string $status, string $at, array $o = []) => QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $doctor->id, 'queue_date' => '2026-11-02', 'status' => $status, 'arrived_at' => "2026-11-02 {$at}"] + $o);
        $row('done', '08:00:00');
        $row('waiting', '08:30:00');
        $row('left', '08:10:00');
        $booked = Appointment::factory()->at('2026-11-02 08:20', 20)->status('arrived')->create(['company_id' => $this->company->id, 'doctor_id' => $doctor->id, 'patient_id' => $this->patient()->id]);
        $row('waiting', '08:15:00', ['appointment_id' => $booked->id]);

        $this->actingAs($doctor);
        $dash = $this->dash();

        $this->assertSame(['value' => 3, 'seen' => 1], $dash['tiles']['patients']);
        $this->assertSame(['08:00', '08:20', '08:30'], array_column($dash['schedule'], 'time'));
        $this->assertSame('08:20', $dash['next']['time']);
    }
}

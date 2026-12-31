<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Claim;
use App\Models\ClaimInvoice;
use App\Models\Employee;
use App\Models\Investigation;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\QueueEntry;
use App\Models\Visit;
use App\Services\AnalysisService;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesCommissions;
use Tests\TestCase;

/**
 * Phase 9, step 2 — the Reports centre and the analysis reports. "Now" is Monday 2 Nov 2026, 10:00. Money comes from the same books as the statements.
 */
class ReportsTest extends TestCase
{
    use RefreshDatabase, BillsPatients, MakesCommissions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['insurance' => true, 'lab' => true, 'radiology' => true])]);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    /** The report of a tab as the page receives it. */
    private function report(string $tab, string $query = ''): array
    {
        $out = null;
        $this->get("/reports/{$tab}".($query ? '?'.$query : ''))->assertOk()->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];

            return $p;
        });

        return $out['report'];
    }

    private function block(array $report, string $key): array
    {
        return collect($report['blocks'])->firstWhere('key', $key) ?? $this->fail("the report has no block {$key}");
    }

    private function kpi(array $report, string $key): array
    {
        return collect($this->block($report, 'summary')['items'])->firstWhere('key', $key) ?? $this->fail("no figure {$key}");
    }

    private function near(float $expected, $got, float $by = 0.01): bool
    {
        return abs($expected - (float) $got) < $by;
    }

    /** 1,400 taken (consultation 1,000 + lab 400, Dr. Layla) and a 600 consultation (Dr. Omar) still unpaid. */
    private function aDay(): array
    {
        $this->ownerWithShift();
        $layla = $this->doctor('Dr. Layla');
        $omar  = $this->doctor('Dr. Omar');
        $one   = $this->doctorsInvoice($layla, [[$this->service(1000, 'cons'), 1], [$this->service(400, 'lab'), 1]]);
        $this->collect($one, 1400);
        $this->doctorsInvoice($omar, [[$this->service(600, 'cons'), 1]]);

        return ['layla' => $layla, 'omar' => $omar];
    }

    private function visit($patient, $doctor, string $date): Visit
    {
        return Visit::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => $date, 'status' => 'finished']);
    }

    /** The table by branch comes from the books, so its rows add up to the net revenue above it, credit notes and all. */
    public function test_the_revenue_of_the_branches_adds_up_to_the_net_revenue(): void
    {
        $this->aDay();
        $second = Branch::create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        \App\Services\JournalService::post($this->company->id, today(), 'Revenue of the second branch', [['account' => '1100', 'debit' => 300, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 300]], null, $second->id);
        \App\Services\JournalService::post($this->company->id, today(), 'Revenue of no branch', [['account' => '1100', 'debit' => 50, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 50]]);

        $r    = $this->report('revenue', 'from=2026-11-01&to=2026-11-02');
        $rows = collect($this->block($r, 'by_branch')['rows']);

        $this->assertTrue($this->near(2350, $this->kpi($r, 'net_revenue')['value']));
        $this->assertTrue($this->near(2350, $rows->sum('revenue')), 'the branches add up to '.$rows->sum('revenue'));
        $this->assertTrue($this->near(300, $rows->firstWhere('name', 'Heliopolis')['revenue']));
    }

    /** The top bar is on one branch; "All branches" on the report itself shows them all. */
    public function test_all_branches_picked_on_the_report_wins_over_the_top_bar(): void
    {
        $this->aDay();
        $second = Branch::create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        $this->post('/branch', ['branch_id' => $second->id])->assertSessionHasNoErrors();

        $q = 'from=2026-11-01&to=2026-11-02';
        $this->assertTrue($this->near(0, $this->kpi($this->report('revenue', $q), 'net_revenue')['value']), 'control: the top bar still decides when nothing is picked');
        $this->assertTrue($this->near(2000, $this->kpi($this->report('revenue', $q.'&branch=all'), 'net_revenue')['value']));
    }

    // ── the Reports centre ──────────────────────────────────────────────

    public function test_the_reports_centre_lists_only_what_a_person_may_open(): void
    {
        $this->signIn(UserRole::Owner);
        $this->get('/reports')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Reports/Index')->where('groups', function ($g) {
            $keys  = collect($g)->pluck('key')->all();
            $items = collect($g)->flatMap(fn ($x) => collect($x['items'])->pluck('key'))->all();

            return $keys === ['financial', 'clinical', 'insurance', 'lab', 'people']
                && count(array_diff(['is', 'bs', 'cf', 'trial', 'ledger', 'journal', 'aging', 'revenue', 'visits', 'patients', 'doctors', 'cash', 'insurance', 'claims', 'an_lab', 'labscreen', 'radiology', 'people', 'payroll', 'hr'], $items)) === 0;
        }));

        $this->signIn(UserRole::Doctor);
        $this->get('/reports')->assertInertia(fn (Assert $p) => $p->where('groups', function ($g) {
            $items = collect($g)->flatMap(fn ($x) => collect($x['items'])->pluck('key'))->all();

            return in_array('doctors', $items, true) && ! in_array('revenue', $items, true) && ! in_array('is', $items, true) && ! in_array('people', $items, true);
        }));

        $this->signIn(UserRole::BranchManager);
        $this->get('/reports')->assertInertia(fn (Assert $p) => $p->where('groups', function ($g) {
            $items = collect($g)->flatMap(fn ($x) => collect($x['items'])->pluck('key'))->all();

            return in_array('revenue', $items, true) && ! in_array('people', $items, true) && ! in_array('is', $items, true);
        }));

        $this->signIn(UserRole::Accountant);
        $this->get('/reports')->assertInertia(fn (Assert $p) => $p->where('groups.0.key', 'financial'));
    }

    public function test_a_report_of_a_module_the_clinic_has_switched_off_is_not_listed_or_opened(): void
    {
        $this->company->update(['features' => array_merge($this->company->features, ['insurance' => false, 'lab' => false, 'radiology' => false])]);
        $this->signIn(UserRole::Owner);

        $this->get('/reports')->assertInertia(fn (Assert $p) => $p->where('groups', fn ($g) => collect($g)->pluck('key')->intersect(['insurance', 'lab'])->isEmpty()));
        $this->get('/reports/insurance')->assertForbidden();
        $this->get('/reports/lab')->assertForbidden();
        $this->get('/reports/revenue')->assertOk();
    }

    public function test_people_without_the_reports_screen_cannot_open_the_centre_or_any_report(): void
    {
        foreach ([UserRole::Cashier, UserRole::Nurse, UserRole::Receptionist, UserRole::HrOfficer, UserRole::Pharmacist, UserRole::LabTech] as $role) {
            $this->signIn($role);
            $this->get('/reports')->assertForbidden();
            $this->get('/reports/revenue')->assertForbidden();
        }
    }

    public function test_each_role_gets_its_own_reports_and_the_rest_are_forbidden(): void
    {
        $this->signIn(UserRole::BranchManager);
        $this->get('/reports/revenue')->assertOk();
        $this->get('/reports/people')->assertForbidden();                                     // salaries are not for the branch manager

        $this->signIn(UserRole::Doctor);
        $this->get('/reports/doctors')->assertOk();
        $this->get('/reports/revenue')->assertForbidden();
        $this->get('/reports/visits')->assertForbidden();

        $this->signIn(UserRole::Accountant);
        $this->get('/reports/people')->assertOk();
        $this->get('/reports/nonsense')->assertNotFound();
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/reports')->assertRedirect('/login');
        $this->get('/reports/revenue')->assertRedirect('/login');
    }

    // ── every report opens, and every word on it is translated ─────────

    public function test_every_report_opens_on_an_empty_clinic_and_every_word_in_it_exists_in_both_languages(): void
    {
        foreach ([UserRole::Owner, UserRole::Accountant, UserRole::Auditor, UserRole::BranchManager, UserRole::Doctor] as $role) {
            $user = $this->signIn($role);
            $tabs = AnalysisService::tabsFor($user);
            $this->assertNotEmpty($tabs, $role->value);

            foreach ($tabs as $tab) {
                $report = $this->report($tab);
                $this->assertSame($tab, $report['tab']);
                $this->assertNotEmpty($report['blocks'], "{$role->value}/{$tab}");

                foreach ($this->wordsOf($report) as $word) {
                    foreach (['en', 'ar'] as $lang) {
                        $this->assertTrue(Lang::has('ui.'.$word, $lang), "{$tab}: the word {$word} is missing in {$lang}");
                    }
                }
            }
        }
    }

    /** Every wording key a report asks the screen to translate. */
    private function wordsOf(array $report): array
    {
        $w = ['an_tab_'.$report['tab']];

        foreach ($report['blocks'] as $b) {
            $w[] = 'an_b_'.$b['key'];

            foreach ($b['items'] ?? [] as $i) {
                if ($b['type'] === 'kpis') {
                    $w[] = 'an_f_'.$i['key'];
                } elseif (! empty($i['key'])) {
                    $w[] = 'an_i_'.$i['key'];
                }
            }
            foreach ($b['series'] ?? [] as $s) {
                $w[] = 'an_s_'.$s['key'];
            }
            foreach ($b['columns'] ?? [] as $c) {
                $w[] = 'an_c_'.$c['key'];
                foreach ($b['rows'] as $r) {
                    $c['type'] === 'retention' && $w[] = 'an_r_'.$r[$c['key']];
                    $c['type'] === 'kind' && $w[] = 'an_k_'.$r[$c['key']];
                    $c['type'] === 'department' && $w[] = 'em_dep_'.$r[$c['key']];
                }
            }
        }

        return array_values(array_unique($w));
    }

    // ── revenue ─────────────────────────────────────────────────────────

    public function test_the_revenue_report_matches_the_books(): void
    {
        $this->aDay();

        $r = $this->report('revenue');

        $this->assertSame(['from' => '2026-10-30', 'to' => '2026-10-31'], $r['prev']);
        $this->assertTrue($this->near(2000, $this->kpi($r, 'net_revenue')['value']));
        $this->assertSame(2, (int) $this->kpi($r, 'invoices')['value']);
        $this->assertTrue($this->near(1000, $this->kpi($r, 'average_invoice')['value']));
        $this->assertTrue($this->near(0, $this->kpi($r, 'discounts')['value']));
        $this->assertTrue($this->near(0, $this->kpi($r, 'insurance_share')['value']));
        $this->assertNull($this->kpi($r, 'net_revenue')['delta']);

        $lines = $this->block($r, 'by_line')['rows'];
        $this->assertEquals([1600.0, 400.0], array_column($lines, 'amount'));
        $this->assertEquals([80.0, 20.0], array_column($lines, 'share'));

        $doctors = $this->block($r, 'by_doctor')['rows'];
        $this->assertSame(['Dr. Layla', 'Dr. Omar'], array_column($doctors, 'name'));
        $this->assertSame([1, 1], array_column($doctors, 'invoices'));
        $this->assertEquals([1400.0, 600.0], array_column($doctors, 'revenue'));

        $services = $this->block($r, 'by_service')['rows'];
        $this->assertEquals([1000.0, 600.0, 400.0], array_column($services, 'revenue'));

        $payers = collect($this->block($r, 'payers')['items'])->pluck('value', 'key');
        $this->assertTrue($this->near(2000, $payers['patient']) && $this->near(0, $payers['insurer']));

        $trend = $this->block($r, 'revenue_month');
        $this->assertSame(['2026-11'], $trend['labels']);
        $this->assertTrue($this->near(2000, $trend['series'][0]['data'][0]));
        $this->assertTrue($this->near(0, $trend['series'][1]['data'][0]));
    }

    public function test_the_revenue_report_agrees_with_the_income_statement(): void
    {
        $this->aDay();

        $r   = $this->report('revenue', 'from=2026-11-01&to=2026-11-30');
        $inc = \App\Services\StatementService::income($this->company->id, '2026-11-01', '2026-11-30', null);

        $this->assertEqualsWithDelta($inc['net_revenue'], $this->kpi($r, 'net_revenue')['value'], 0.001);
        $this->assertEqualsWithDelta(array_sum(array_column($this->block($r, 'by_line')['rows'], 'amount')), $inc['revenue']['total'], 0.001);
    }

    public function test_a_change_is_worked_out_against_the_stretch_right_before(): void
    {
        Carbon::setTestNow('2026-10-02 10:00:00');
        $this->ownerWithShift();
        $layla = $this->doctor('Dr. Layla');
        $this->doctorsInvoice($layla, [[$this->service(500, 'cons'), 1]]);
        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->again();
        $this->doctorsInvoice($layla, [[$this->service(1000, 'cons'), 1]]);

        $r = $this->report('revenue', 'from=2026-11-01&to=2026-11-30');                       // against 2 to 31 October

        $this->assertSame(['from' => '2026-10-02', 'to' => '2026-10-31'], $r['prev']);
        $k = $this->kpi($r, 'net_revenue');
        $this->assertTrue($this->near(1000, $k['value']) && $this->near(500, $k['prior']));
        $this->assertEquals(100.0, $k['delta']);
        $this->assertEquals(100.0, $this->block($r, 'by_line')['rows'][0]['delta']);
        $this->assertEquals(100.0, $this->block($r, 'by_doctor')['rows'][0]['delta']);
    }

    public function test_another_clinics_figures_are_never_counted(): void
    {
        $other  = $this->makeCompany();
        $branch = (int) Branch::withoutGlobalScopes()->where('company_id', $other->id)->value('id');
        JournalService::post($other->id, '2026-11-01', 'Theirs', [['account' => '1000', 'debit' => 5000, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 5000]], null, $branch);
        $this->signIn(UserRole::Owner);

        $r = $this->report('revenue');

        $this->assertTrue($this->near(0, $this->kpi($r, 'net_revenue')['value']));
        $this->assertSame([], $this->block($r, 'by_line')['rows']);
    }

    // ── visits ──────────────────────────────────────────────────────────

    public function test_the_visits_report_counts_visits_new_and_returning_patients_busy_hours_and_waiting(): void
    {
        $people = $this->aDay();
        $layla = $people['layla'];
        [$a, $b] = [$this->patient(), $this->patient()];
        $this->visit($a, $layla, '2026-10-15');
        $this->visit($a, $layla, '2026-11-01');
        $this->visit($b, $layla, '2026-11-01');
        $arrive = fn (string $at, ?string $vitals = null) => QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $layla->id, 'queue_date' => '2026-11-02', 'status' => 'done', 'arrived_at' => "2026-11-02 {$at}", 'vitals_at' => $vitals ? "2026-11-02 {$vitals}" : null]);
        $arrive('09:05:00', '09:15:00');
        $arrive('09:40:00', '10:00:00');
        $arrive('10:00:00');
        foreach ([['09:30', 'done'], ['10:30', 'done'], ['11:00', 'noshow'], ['12:00', 'cancelled']] as [$at, $status]) {
            Appointment::factory()->at("2026-11-02 {$at}")->status($status)->create(['company_id' => $this->company->id, 'doctor_id' => $layla->id, 'patient_id' => $this->patient()->id]);
        }

        $r = $this->report('visits', 'from=2026-11-01&to=2026-11-30');

        $this->assertSame(2, (int) $this->kpi($r, 'visits')['value']);
        $this->assertSame(1, (int) $this->kpi($r, 'visits')['prior'], 'the visit of 15 October');
        $this->assertEquals(33.3, $this->kpi($r, 'noshow_rate')['value'], '1 of the 3 that were kept or missed');
        $this->assertEquals(15.0, $this->kpi($r, 'avg_wait')['value'], '10 and 20 minutes; the one without a vitals step is left out');

        $perDay = $this->block($r, 'visits_day');
        $this->assertCount(30, $perDay['labels']);
        $this->assertSame(2, $perDay['series'][0]['data'][0], 'both on 1 November');

        $nr = $this->block($r, 'new_returning');
        $this->assertSame(['2026-11'], $nr['labels']);
        $this->assertSame([1], $nr['series'][0]['data'], 'returning: the patient first seen in October');
        $this->assertSame([1], $nr['series'][1]['data'], 'new: first seen in November');

        $heat = $this->block($r, 'peak_hours');
        $this->assertSame([9, 10], $heat['hours']);
        $this->assertSame([2, 1], $heat['data'][0], 'Monday 9:00 twice, 10:00 once');

        $status = collect($this->block($r, 'appointments')['items'])->pluck('value', 'key');
        $this->assertSame([2, 1, 1], [$status['done'], $status['noshow'], $status['cancelled']]);

        $wait = $this->block($r, 'wait_by_doctor')['rows'];
        $this->assertEquals([['Dr. Layla', 3, 15.0]], array_map(fn ($x) => [$x['name'], $x['people'], $x['wait']], $wait));
    }

    public function test_utilization_is_booked_time_against_working_time_and_is_left_out_for_a_long_stretch(): void
    {
        $people = $this->aDay();
        Appointment::factory()->at('2026-11-02 09:30')->status('done')->create(['company_id' => $this->company->id, 'doctor_id' => $people['layla']->id, 'patient_id' => $this->patient()->id]);
        Appointment::factory()->at('2026-11-02 10:30')->status('noshow')->create(['company_id' => $this->company->id, 'doctor_id' => $people['layla']->id, 'patient_id' => $this->patient()->id]);

        $r = $this->report('visits', 'from=2026-11-02&to=2026-11-02');
        $u = collect($this->block($r, 'utilization')['rows'])->firstWhere('name', 'Dr. Layla');
        $this->assertSame([20, 480], [$u['booked'], $u['available']], 'the no-show frees the time; a Monday is nine to five');
        $this->assertEquals(4.2, $u['percent']);

        $long = $this->report('visits', 'from=2026-01-01&to=2026-11-02');
        $this->assertNull(collect($long['blocks'])->firstWhere('key', 'utilization'), 'too long a stretch to work out day by day');
    }

    // ── patients ────────────────────────────────────────────────────────

    public function test_the_patients_report_says_who_they_are_how_they_found_us_and_who_owes(): void
    {
        $people = $this->aDay();
        $google = $this->patient(['gender' => 'F', 'date_of_birth' => '1990-05-01', 'source' => 'google']);
        $kid    = $this->patient(['gender' => 'M', 'date_of_birth' => '2020-03-01', 'source' => 'walkin']);
        $other  = $this->patient(['gender' => 'F', 'date_of_birth' => null, 'source' => null]);
        foreach ([$google, $kid] as $p) {
            $this->visit($p, $people['layla'], '2026-11-01');
        }

        $r = $this->report('patients', 'from=2026-11-01&to=2026-11-30');

        $this->assertSame(2, (int) $this->kpi($r, 'patients_seen')['value']);
        $total = \App\Models\Patient::query()->count();
        $this->assertSame($total, (int) $this->kpi($r, 'patients_total')['value']);
        $this->assertSame($total, (int) $this->kpi($r, 'new_patients')['value'], 'all of them were registered this month');
        $this->assertTrue($this->near(600, $this->kpi($r, 'owed_now')['value']));

        $src = collect($this->block($r, 'sources')['items'])->pluck('value', 'key');
        $this->assertSame([1, 1], [$src['src_google'], $src['src_walkin']]);
        $this->assertSame($total - 2, $src['src_unknown'], 'the rest were not asked');

        $ages = $this->block($r, 'age_groups');
        $by = array_combine($ages['labels'], $ages['series'][0]['data']);
        $this->assertSame([1, 1], [$by['0-12'], $by['26-40']], 'the two who were seen: a child and an adult');

        $gender = collect($this->block($r, 'gender')['items'])->pluck('value', 'key');
        $this->assertSame([1, 1], [$gender['female'], $gender['male']]);

        $owing = $this->block($r, 'top_owing')['rows'];
        $this->assertCount(1, $owing);
        $this->assertTrue($this->near(600, $owing[0]['owed']));
        $this->assertCount(2, $this->block($r, 'top_spenders')['rows']);
    }

    public function test_retention_is_the_share_of_new_patients_who_came_back(): void
    {
        $people = $this->aDay();
        [$a, $b] = [$this->patient(), $this->patient()];
        $this->visit($a, $people['layla'], '2026-10-15');
        $this->visit($a, $people['layla'], '2026-11-01');                    // came back after 17 days
        $this->visit($b, $people['layla'], '2026-11-01');                    // has not

        $r = $this->report('patients', 'from=2026-10-01&to=2026-11-30');
        $rows = collect($this->block($r, 'retention')['rows'])->keyBy('label');

        $this->assertEquals(50.0, $rows['returned_90']['value']);
        $this->assertEquals(50.0, $rows['returned_365']['value']);
        $this->assertSame('percent', $rows['returned_90']['kind']);
        $this->assertEquals(1.5, $rows['visits_per_patient']['value'], '3 visits by 2 patients');
        $this->assertSame(0, $rows['lost']['value']);
    }

    // ── doctors ─────────────────────────────────────────────────────────

    public function test_the_doctors_report_compares_doctors_and_a_doctor_sees_only_himself(): void
    {
        $people = $this->aDay();
        $this->terms($people['layla']);
        $this->runCommissions();
        $this->visit($this->patient(), $people['layla'], '2026-11-02');

        $r = $this->report('doctors');
        $rows = collect($this->block($r, 'doctor_table')['rows'])->keyBy('name');

        $this->assertTrue($this->near(1400, $rows['Dr. Layla']['revenue']));
        $this->assertSame(1, $rows['Dr. Layla']['visits']);
        $this->assertTrue($this->near(1400, $rows['Dr. Layla']['per_visit']));
        $this->assertTrue($this->near(400, $rows['Dr. Layla']['commission']), '40% of the consultation');
        $this->assertTrue($this->near(600, $rows['Dr. Omar']['revenue']));
        $this->assertSame(2, $rows->count());
        $this->assertTrue($this->near(2000, $this->kpi($r, 'revenue')['value']));

        $this->actingAs($people['layla']);
        $mine = $this->report('doctors');
        $this->assertSame(['Dr. Layla'], array_column($this->block($mine, 'doctor_table')['rows'], 'name'));
        $this->assertTrue($this->near(1400, $this->kpi($mine, 'revenue')['value']), 'only his own invoices');
    }

    // ── insurance ───────────────────────────────────────────────────────

    public function test_the_insurance_report_shows_claimed_paid_rejected_and_why(): void
    {
        $this->ownerWithShift();
        $contract = $this->insurer('MedNet');
        $invoice  = $this->insuredInvoice($contract, [[$this->service(1000, 'cons'), 1]]);
        $claim = Claim::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'number' => 'CL-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'insurer_id' => $contract->insurer_id, 'status' => 'settled',
            'submitted_on' => '2026-11-01', 'responded_on' => '2026-11-01', 'claimed_amount' => 1000, 'approved_amount' => 800, 'paid_amount' => 500, 'closed_at' => '2026-11-02 00:00:00']);
        ClaimInvoice::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'claim_id' => $claim->id, 'invoice_id' => $invoice->id, 'claimed' => 1000, 'approved' => 800, 'state' => 'rejected', 'reason' => 'Not covered']);

        $r = $this->report('insurance', 'from=2026-11-01&to=2026-11-30');

        $this->assertTrue($this->near(1000, $this->kpi($r, 'claimed')['value']));
        $this->assertTrue($this->near(500, $this->kpi($r, 'paid')['value']));
        $this->assertTrue($this->near(200, $this->kpi($r, 'rejected')['value']));
        $this->assertEquals(20.0, $this->kpi($r, 'rejection_rate')['value']);
        $this->assertEquals(1.0, $this->kpi($r, 'days_to_collect')['value']);

        $row = $this->block($r, 'by_insurer_claims')['rows'][0];
        $this->assertSame(['MedNet', 1], [$row['name'], $row['claims']]);
        $this->assertTrue($this->near(1000, $row['claimed']) && $this->near(800, $row['approved']) && $this->near(500, $row['paid']) && $this->near(200, $row['rejected']));
        $this->assertEquals(20.0, $row['rate']);
        $this->assertSame([['Not covered', 1]], array_map(fn ($i) => [$i['label'], $i['value']], $this->block($r, 'reject_reasons')['items']));

        $rev = $this->report('revenue');
        $this->assertTrue($this->near(800, $this->block($rev, 'by_insurer')['rows'][0]['share']), 'the insurer’s share of the invoice: 80% of 1,000');
    }

    // ── lab and imaging ─────────────────────────────────────────────────

    public function test_the_lab_report_shows_volume_turnaround_and_outside_cost(): void
    {
        $this->signIn(UserRole::Owner);
        $make = fn (array $over) => Investigation::withoutGlobalScopes()->create(array_merge([
            'company_id' => $this->company->id, 'patient_id' => $this->patient()->id, 'kind' => 'lab', 'name' => 'CBC', 'number' => 'LAB-2026-11-0000'.(Investigation::withoutGlobalScopes()->count() + 1),
            'series_ym' => 202611, 'seq' => Investigation::withoutGlobalScopes()->count() + 1, 'status' => 'requested', 'requested_at' => '2026-11-02 08:00:00',
        ], $over));
        $make(['status' => 'released', 'released_at' => '2026-11-02 11:00:00', 'external' => true, 'external_cost' => 120]);
        $make(['kind' => 'rad', 'name' => 'Chest X-ray']);

        $r = $this->report('lab', 'from=2026-11-01&to=2026-11-30');

        $this->assertSame(2, (int) $this->kpi($r, 'requests')['value']);
        $this->assertSame(1, (int) $this->kpi($r, 'released')['value']);
        $this->assertEquals(3.0, $this->kpi($r, 'turnaround')['value']);
        $this->assertTrue($this->near(120, $this->kpi($r, 'outside_cost')['value']));

        $vol = $this->block($r, 'volume');
        $this->assertSame([[1], [1]], [$vol['series'][0]['data'], $vol['series'][1]['data']]);
        $tests = collect($this->block($r, 'by_test')['rows'])->keyBy('name');
        $this->assertEquals([1, 3.0, 1], [$tests['CBC']['count'], $tests['CBC']['hours'], $tests['CBC']['outside']]);
        $this->assertTrue($this->near(120, $tests['CBC']['cost']));
        $this->assertNull($tests['Chest X-ray']['hours'], 'not released yet');

        $margin = collect($this->block($r, 'lab_margin')['rows'])->keyBy('kind');
        $this->assertTrue($this->near(120, $margin['lab']['cost']) && $this->near(-120, $margin['lab']['margin']));
    }

    // ── cash and shifts ─────────────────────────────────────────────────

    public function test_the_cash_report_shows_collections_by_day_and_method_and_every_shift(): void
    {
        $this->aDay();

        $r = $this->report('cash', 'from=2026-11-01&to=2026-11-30');

        $this->assertTrue($this->near(1400, $this->kpi($r, 'collected')['value']));
        $this->assertSame(1, (int) $this->kpi($r, 'shifts')['value']);
        $this->assertTrue($this->near(0, $this->kpi($r, 'refunds')['value']));

        $day = $this->block($r, 'collected_day');
        $this->assertCount(30, $day['labels']);
        $this->assertTrue($this->near(1400, $day['series'][0]['data'][1]), '2 November');

        $methods = collect($this->block($r, 'methods')['items'])->pluck('value', 'key');
        $this->assertTrue($this->near(1400, $methods['m_cash']) && $this->near(0, $methods['m_card']));

        $shifts = $this->block($r, 'shift_table')['rows'];
        $this->assertCount(1, $shifts);
        $this->assertNull($shifts[0]['closed'], 'still open');
        $this->assertNull($shifts[0]['variance']);

        $long = $this->report('cash', 'from=2026-01-01&to=2026-11-30');
        $this->assertSame('collected_month', collect($long['blocks'])->firstWhere('key', 'collected_month')['key'], 'a long stretch is shown month by month');
    }

    // ── staff cost ──────────────────────────────────────────────────────

    public function test_the_staff_cost_report_puts_payroll_and_commissions_against_revenue(): void
    {
        $people = $this->aDay();
        $e = Employee::create(['company_id' => $this->company->id, 'seq' => 1, 'code' => 'EMP-0001', 'name' => 'Nour', 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-01-01', 'status' => 'active', 'basic_salary' => 5000]);
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'number' => 'PR-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'month' => '2026-11', 'status' => 'posted', 'rules' => []]);
        PayrollLine::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'run_id' => $run->id, 'employee_id' => $e->id, 'department' => 'medical', 'employee_name' => 'Nour', 'employee_code' => 'EMP-0001', 'gross' => 5000, 'employer_insurance' => 500, 'net' => 5000]);
        $this->terms($people['layla']);
        $this->runCommissions();

        $r = $this->report('people', 'from=2026-11-01&to=2026-11-30');

        $this->assertSame(1, (int) $this->kpi($r, 'headcount')['value']);
        $this->assertTrue($this->near(5500, $this->kpi($r, 'payroll_cost')['value']), 'earnings plus the clinic’s insurance share');
        $this->assertTrue($this->near(400, $this->kpi($r, 'commissions')['value']));
        $this->assertEquals(295.0, $this->kpi($r, 'staff_ratio')['value'], '(5,500 + 400) of 2,000 revenue');

        $dept = $this->block($r, 'by_department')['rows'];
        $this->assertSame([['medical', 1]], array_map(fn ($x) => [$x['department'], $x['people']], $dept));
        $this->assertTrue($this->near(5500, $dept[0]['cost']) && $this->near(5000, $dept[0]['gross']));
        $trend = $this->block($r, 'payroll_vs_revenue');
        $this->assertTrue($this->near(5500, $trend['series'][1]['data'][0]));
    }

    // ── the stretch and the branch ──────────────────────────────────────

    public function test_the_stretch_asked_for_is_tidied_never_backwards_and_never_over_five_years(): void
    {
        $this->signIn(UserRole::Owner);

        $this->assertSame(['2026-11-01', '2026-11-02'], [$this->report('revenue', 'from=junk&to=also')['from'], $this->report('revenue', 'from=junk&to=also')['to']]);
        $this->assertSame(['2026-11-02', '2026-11-02'], [$this->report('revenue', 'from=2026-11-02&to=2026-11-02')['from'], $this->report('revenue', 'from=2026-11-02&to=2026-11-02')['to']]);
        $swapped = $this->report('revenue', 'from=2026-11-02&to=2026-10-01');
        $this->assertSame(['2026-10-01', '2026-11-02'], [$swapped['from'], $swapped['to']]);
        $this->assertSame('2026-11-01', $this->report('revenue', 'from=2026-02-31&to=2026-11-02')['from'], 'a day that does not exist falls back to the start of this month');
        $capped = $this->report('visits', 'from=2000-01-01&to=2026-11-02');
        $this->assertSame('2021-11-03', $capped['from']);
    }

    public function test_the_branch_asked_for_must_be_this_clinics_and_a_person_tied_to_a_branch_sees_that_branch(): void
    {
        $other = $this->makeCompany();
        $theirs = (int) Branch::withoutGlobalScopes()->where('company_id', $other->id)->value('id');
        $this->signIn(UserRole::Owner);

        $this->get("/reports/revenue?branch={$theirs}")->assertInertia(fn (Assert $p) => $p->where('filters.branch', ''));

        $mine = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $this->get("/reports/revenue?branch={$mine->id}")->assertInertia(fn (Assert $p) => $p->where('filters.branch', $mine->id)->has('branch_list', 2));

        $this->signIn(UserRole::BranchManager, ['branch_id' => $mine->id]);
        $this->get('/reports/revenue')->assertInertia(fn (Assert $p) => $p->where('filters.branch', $mine->id)->where('branch_list', []));
    }

    // ── Excel ───────────────────────────────────────────────────────────

    public function test_a_report_downloads_as_excel_with_the_figures_and_every_table(): void
    {
        $this->aDay();

        $response = $this->get('/reports/revenue?from=2026-11-01&to=2026-11-30&export=xlsx');

        $response->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('analysis-revenue-2026-11-01-to-2026-11-30.xlsx', $response->headers->get('Content-Disposition'));

        $zip = new \ZipArchive();
        $file = tempnam(sys_get_temp_dir(), 'rep');
        file_put_contents($file, $response->getContent());
        $this->assertTrue($zip->open($file) === true, 'a real workbook');
        $book = $zip->getFromName('xl/workbook.xml');
        foreach (['Report', 'Key figures', 'Revenue by service line', 'Revenue by doctor', 'Best-selling services'] as $sheet) {
            $this->assertStringContainsString($sheet, $book, "a sheet named {$sheet}");
        }
        $strings = '';
        for ($i = 1; $i <= $zip->numFiles - 1; $i++) {
            $name = $zip->getNameIndex($i);
            str_contains($name, 'worksheets/') && $strings .= $zip->getFromIndex($i);
        }
        $this->assertStringContainsString('Dr. Layla', $strings);
        $this->assertStringContainsString('1400', $strings);
        $zip->close();
        @unlink($file);

        $this->assertDatabaseHas('audit_logs', ['event' => 'report.exported']);
    }

    public function test_the_excel_file_is_in_arabic_for_an_arabic_user_and_follows_the_same_access_rules(): void
    {
        $this->aDay();
        $this->signIn(UserRole::Owner, ['language' => 'ar']);

        $response = $this->get('/reports/revenue?export=xlsx');

        $file = tempnam(sys_get_temp_dir(), 'rep');
        file_put_contents($file, $response->getContent());
        $zip = new \ZipArchive();
        $zip->open($file);
        $this->assertStringContainsString('الأرقام الرئيسية', $zip->getFromName('xl/workbook.xml'));
        $zip->close();
        @unlink($file);

        $this->signIn(UserRole::BranchManager);
        $this->get('/reports/people?export=xlsx')->assertForbidden();
        $this->signIn(UserRole::Cashier);
        $this->get('/reports/revenue?export=xlsx')->assertForbidden();
    }

    /** Dr. Layla belongs to the first branch and also treats in Heliopolis: 40% of 1,000 there is 400, 40% of 500 here is 200. */
    public function test_the_commission_of_one_branch_is_what_its_invoices_gave(): void
    {
        $here  = Branch::query()->where('company_id', $this->company->id)->orderBy('id')->firstOrFail();
        $helio = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        $layla = $this->doctor('Dr. Layla');
        $layla->update(['branch_id' => $here->id]);
        $this->terms($layla);
        $this->ownerWithShift();
        foreach ([[$here, 500], [$helio, 1000]] as [$branch, $price]) {
            $invoice = $this->doctorsInvoice($layla, [[$this->service($price), 1]]);
            $this->collect($invoice, $price);
            $invoice->update(['branch_id' => $branch->id]);
        }
        $this->runCommissions()->assertSessionHasNoErrors();

        foreach ([['all', 600], [$here->id, 200], [$helio->id, 400]] as [$branch, $expected]) {
            $this->again();
            $query = "from=2026-11-01&to=2026-11-30&branch={$branch}";
            $this->assertEquals($expected, $this->kpi($this->report('people', $query), 'commissions')['value'], "people, {$branch}");
            $row = collect($this->block($this->report('doctors', $query), 'doctor_table')['rows'])->firstWhere('name', 'Dr. Layla');
            $this->assertEquals($expected, $row['commission'], "doctors, {$branch}");
        }
    }

    /** An invoice of Heliopolis for Dr. Layla of the first branch, with a commission of 400. */
    private function laylaInHeliopolis(string $invoiced): array
    {
        $here  = Branch::query()->where('company_id', $this->company->id)->orderBy('id')->firstOrFail();
        $helio = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        $layla = $this->doctor('Dr. Layla');
        $layla->update(['branch_id' => $here->id]);
        $this->terms($layla);
        $this->ownerWithShift();
        $invoice = $this->doctorsInvoice($layla, [[$this->service(1000), 1]]);
        $this->collect($invoice, 1000);
        $invoice->update(['branch_id' => $helio->id, 'invoice_date' => $invoiced]);
        $this->runCommissions()->assertSessionHasNoErrors();

        return [$helio, $layla];
    }

    private function commissionIn(string $tab): float
    {
        $this->again();

        return (float) $this->kpi($this->report($tab, 'from=2026-11-01&to=2026-11-30'), 'commissions')['value'];
    }

    public function test_a_doctor_reads_all_the_commission_he_earned_in_any_branch(): void
    {
        [, $layla] = $this->laylaInHeliopolis('2026-11-02');
        $this->actingAs($layla->fresh());
        $this->assertSame(400.0, $this->commissionIn('doctors'));
    }

    public function test_the_two_reports_agree_on_the_commission_of_a_branch(): void
    {
        [$helio, $layla] = $this->laylaInHeliopolis('2026-10-20');                                  // invoiced in October, added in November
        $owner = auth()->user();
        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company, ['branch_id' => $helio->id]));
        $this->assertSame([400.0, 400.0], [$this->commissionIn('people'), $this->commissionIn('doctors')]);

        // he stops being a doctor: what he earned stays in both, and his name on the Doctors page
        $layla->update(['role' => 'nurse']);
        $this->actingAs($owner);
        $this->again();
        $this->post("/doctors/{$layla->id}/pay", ['amount' => 400, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->assertSame([400.0, 400.0], [$this->commissionIn('people'), $this->commissionIn('doctors')]);
        $this->again();
        $this->assertSame('Dr. Layla', $this->get('/doctors')->viewData('page')['props']['tiles']['top']['name']);
    }

    /** She works in both branches and belongs to none: 40% of 500 here is 200, 40% of 1,000 in Heliopolis is 400. */
    public function test_a_doctor_without_a_branch_reads_the_branch_that_was_picked(): void
    {
        $here  = Branch::query()->where('company_id', $this->company->id)->orderBy('id')->firstOrFail();
        $helio = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        $layla = $this->doctor('Dr. Layla');
        $layla->update(['branch_id' => null]);
        $this->terms($layla);
        $this->ownerWithShift();
        foreach ([[$here, 500], [$helio, 1000]] as [$branch, $price]) {
            $invoice = $this->doctorsInvoice($layla, [[$this->service($price), 1]]);
            $this->collect($invoice, $price);
            $invoice->update(['branch_id' => $branch->id]);
        }
        $this->runCommissions()->assertSessionHasNoErrors();

        $this->actingAs($layla->fresh());
        foreach (['all' => 600, $here->id => 200, $helio->id => 400] as $branch => $expected) {
            $this->again();
            $this->assertEquals($expected, $this->kpi($this->report('doctors', "from=2026-11-01&to=2026-11-30&branch={$branch}"), 'commissions')['value'], (string) $branch);
        }
    }
}

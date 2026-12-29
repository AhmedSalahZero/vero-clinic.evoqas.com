<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsClinic;
use Tests\TestCase;

/**
 * Every page of a small clinic is opened and its queries are counted. Then the clinic grows to 10,000 patients, with appointments, visits,
 * invoices, payments and journal lines to match, and the same pages are opened again. A page may not need more queries because there are more
 * records, and may not send a whole table to the browser. The pages are read from the routes, so a new one is here by itself.
 *
 * To see the time of every page and its slowest query: SHOW_PAGES=1 vendor/bin/phpunit … --filter Many
 */
class ManyRecordsTest extends TestCase
{
    use BillsPatients, FillsClinic, RefreshDatabase;

    private const PATIENTS = 10000;

    /** More queries than this on one page is too many, whatever the size. */
    private const MOST_QUERIES = 90;

    /** The backup page counts every table once: many queries, but the same number for every clinic. */
    private const ALLOWED = ['/data-export' => 220, '/doctors' => 110, '/doctors?tab=ct' => 110];

    /** What each doctor has waiting is worked out one doctor at a time, five queries each: it follows the number of doctors, never of patients. */
    private const MORE = ['/doctors' => 80, '/doctors?tab=ct' => 80];

    /** A few more are fine: some parts of a page are only asked for when there is something to show. Two or more for each row of a list are not. */
    private const MORE_QUERIES = 12;

    /** The longest list one page may send. */
    private const LONGEST_LIST = 500;

    /** Who owes the clinic, everybody, with a total under it: the list is the report. */
    private const LONG_ON_PURPOSE = ['/aging' => 1100];

    /** The most a page may weigh, in KB (its own data, without the texts). */
    private const HEAVIEST = 600;

    /** Files and addresses that only redirect (and /m/…, the page of a screen that is not built yet, has no records). */
    private const NOT_PAGES = ['home', 'auditor.home', 'verification.verify', 'storage.local', 'GET up', 'login', 'password.request', 'password.reset', 'verification.notice', 'setup.show',
        'auditlog.export', 'platform.activity.export', 'closing.file', 'bills.receipt', 'expenses.receipt', 'data.download', 'employees.documents.download', 'patients.documents.download',
        'investigations.files.download', 'imports.template', 'statements.excel', 'tax.excel'];

    /** The same page with another choice. */
    private const ALSO = [
        'aging.index' => ['tab=insurers', 'tab=suppliers'], 'appointments.index' => ['view=week'], 'assets.index' => ['tab=depreciation', 'tab=financing'], 'attendance.index' => ['tab=leave'], 'claims.index' => ['tab=aging'],
        'doctors.index' => ['tab=ct'], 'packages.index' => ['tab=catalog'], 'patients.show' => ['tab=tl', 'tab=bill'], 'statements.index' => ['tab=bs', 'tab=cf&compare=1'], 'tax.index' => ['tab=wht'],
        'patients.index' => ['search=Sara', 'page=200'], 'invoices.index' => ['search=INV-2026', 'page=200'], 'appointments.patients' => ['q=Sara'], 'billing.patients' => ['q=Sara'], 'patients.duplicates' => ['phone=01001234567&name=Sara'],
        'appointments.availability' => ['doctor_id={doctor}&date=2026-11-03&duration=20'], 'claims.claimable' => ['insurer_id={insurer}'], 'lab.patients' => ['q=Sara'], 'radiology.patients' => ['q=Sara'], 'diagnoses.search' => ['q=in'], 'drugs.search' => ['q=pa'],
    ];

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    public function test_no_page_needs_more_queries_or_sends_more_when_the_clinic_is_big(): void
    {
        $this->fillClinic();
        $small = $this->openAll();
        $this->grow();
        $big = $this->openAll();

        $wrong = [];
        foreach ($big as $url => $page) {
            if ($page['queries'] > (self::ALLOWED[$url] ?? self::MOST_QUERIES) || $page['queries'] > $small[$url]['queries'] + (self::MORE[$url] ?? self::MORE_QUERIES)) {
                $wrong[] = "{$url}: {$small[$url]['queries']} queries in the small clinic, {$page['queries']} in the big one; most often ({$page['often'][1]} times): {$page['often'][0]}";
            }
            if ($page['list'][1] > (self::LONG_ON_PURPOSE[$url] ?? self::LONGEST_LIST)) {
                $wrong[] = "{$url}: sends {$page['list'][1]} rows in \"{$page['list'][0]}\"";
            }
            if ($page['kb'] > self::HEAVIEST) {
                $wrong[] = "{$url}: sends {$page['kb']} KB";
            }
        }

        if (getenv('SHOW_PAGES')) {
            uasort($big, fn ($a, $b) => $b['ms'] <=> $a['ms']);
            foreach ($big as $url => $p) {
                fwrite(STDERR, sprintf("%6d ms (small %4d) %3d queries (small %3d) %5d KB  longest list %d %s  %s\n        slowest %d ms: %s\n", $p['ms'], $small[$url]['ms'], $p['queries'], $small[$url]['queries'], $p['kb'], $p['list'][1], $p['list'][0], $url, $p['slow'][1], mb_substr($p['slow'][0], 0, 400)));
            }
        }
        $this->assertSame([], $wrong);
    }

    // ── opening the pages ───────────────────────────────────────────────

    /** @return array<string, array> by address */
    private function openAll(): array
    {
        DB::connection()->getEventDispatcher()->forget(\Illuminate\Database\Events\QueryExecuted::class);
        $out = $closed = $seen = [];
        $slow = ['', 0.0];
        DB::listen(function ($q) use (&$seen, &$slow) {
            $seen[$q->sql] = ($seen[$q->sql] ?? 0) + 1;
            $slow = $q->time > $slow[1] ? [$q->sql.' '.json_encode($q->bindings), $q->time] : $slow;
        });
        foreach ($this->addresses() as [$who, $url]) {
            Cache::flush();
            $this->app->forgetScopedInstances();
            $who  = $who->fresh();
            $seen = [];
            $slow = ['', 0.0];
            $start = hrtime(true);
            $r = $this->actingAs($who)->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request())]);
            $ms = (hrtime(true) - $start) / 1e6;
            if ($r->getStatusCode() !== 200) {
                $closed[] = "{$url}: {$r->getStatusCode()} ".($r->exception?->getMessage() ?? $r->headers->get('Location'));

                continue;
            }

            $data = json_decode($r->getContent(), true);
            $data = is_array($data) ? array_diff_key($data['props'] ?? $data, array_flip(['ui', 'auth_t', 'nav', 'csrf_token'])) : [];
            arsort($seen);
            $out[$url] = ['queries' => array_sum($seen), 'often' => [mb_substr((string) array_key_first($seen), 0, 160), reset($seen) ?: 0], 'ms' => $ms, 'slow' => $slow, 'kb' => (int) round(strlen(json_encode($data)) / 1024), 'list' => $this->longest($data)];
        }
        $this->assertSame([], $closed, 'These pages did not open.');

        return $out;
    }

    /** The longest list anywhere in the data of a page: [where, how many]. */
    private function longest(array $data, string $at = ''): array
    {
        $best = array_is_list($data) ? [$at, count($data)] : ['', 0];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $inside = $this->longest($value, $at === '' ? (string) $key : $at.'.'.(is_int($key) ? '*' : $key));
                $best = $inside[1] > $best[1] ? $inside : $best;
            }
        }

        return $best;
    }

    /** Every page, read from the routes: [who, address]. */
    private function addresses(): array
    {
        $c = $this->c;
        $records = [
            'user' => $c['doctor'], 'patient' => $c['patient'], 'visit' => $c['visit'], 'asset' => $c['loanAsset'], 'run' => $c['payrollPaid'], 'employee' => $c['employee'], 'doctor' => $c['doctor'], 'statement' => $c['commission'],
            'investigation' => $c['released'], 'patientPackage' => $c['package'], 'claim' => $c['claimAnswered'], 'invoice' => $c['due'], 'payment' => $c['payment'], 'creditNote' => $c['creditNote'], 'insurer' => $c['insurer'],
            'contract' => $c['contract'], 'service' => $c['cons'], 'bill' => $c['bill'], 'supplier' => $c['supplier'], 'issue' => $c['issue'], 'entry' => $c['manualEntry'], 'adjustment' => $c['adjustment'], 'company' => $c['fresh'],
        ];
        $words = ['code' => ['1010'], 'type' => ['patients', 'services', 'opening'], 'tab' => ['revenue', 'visits', 'patients', 'doctors', 'insurance', 'lab', 'cash', 'people']];

        $out = [];
        $unknown = [];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName() ?? 'GET '.$route->uri();
            if (! in_array('GET', $route->methods(), true) || str_starts_with($route->uri(), 'm/') || in_array($name, self::NOT_PAGES, true)) {
                continue;
            }
            $who  = str_starts_with($name, 'platform.') ? $c['super'] : ($name === 'closing.create' ? $c[UserRole::Accountant->value] : $c['owner']);
            $urls = ['/'.ltrim($route->uri(), '/')];
            foreach ($route->parameterNames() as $p) {
                $values = isset($records[$p]) ? [$records[$p]->id] : ($words[$p] ?? null);
                if ($values === null) {
                    $unknown[] = "{$name}: {{$p}}";
                    continue 2;
                }
                $urls = array_merge(...array_map(fn ($v) => array_map(fn ($u) => str_replace(['{'.$p.'}', '{'.$p.'?}'], (string) $v, $u), $urls), $values));
            }
            $also = array_map(fn ($q) => $urls[0].'?'.strtr($q, ['{doctor}' => $c['doctor']->id, '{insurer}' => $c['insurer']->id]), self::ALSO[$name] ?? []);
            $answersOnly = in_array($name, ['appointments.availability', 'appointments.patients', 'billing.patients', 'claims.claimable', 'lab.patients', 'radiology.patients', 'patients.duplicates', 'diagnoses.search', 'drugs.search'], true);
            foreach (array_merge($answersOnly ? [] : $urls, $also) as $url) {
                $out[] = [$who, $url];
            }
        }
        foreach ([UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist, UserRole::Cashier, UserRole::Accountant, UserRole::BranchManager, UserRole::Auditor] as $role) {
            $out[] = [$c[$role->value], '/dashboard?as='.$role->value];
        }
        $this->assertSame([], $unknown, 'A page with a new kind of record: add one to $records.');

        return $out;
    }

    // ── growing ─────────────────────────────────────────────────────────

    /** The clinic after two years: copies of its own records, with numbers of their own and dates over the time behind. */
    private function grow(): void
    {
        $day  = fn (string $n) => "date_sub('2026-11-01', interval ({$n} mod 700) day)";
        $time = fn (string $n) => "addtime(cast({$day($n)} as datetime), sec_to_time(32400 + ({$n} mod 25) * 1200))";
        $of   = fn (array $range, string $n = 's.seq') => "({$range[0]} + ({$n} mod {$range[1]}))";
        $c    = $this->company->id;

        $patients = $this->copy('patients', self::PATIENTS, ['name' => "concat(t.name, ' ', s.seq)", 'phone' => "concat('0111', lpad(s.seq, 7, '0'))", 'phone_normal' => "concat('111', lpad(s.seq, 7, '0'))", 'national_id' => 'null', 'created_at' => $time('s.seq')]);
        $this->copy('patient_payers', self::PATIENTS, ['patient_id' => $of($patients), 'payer_type' => "'cash'", 'insurer_id' => 'null', 'starts_on' => "'2024-11-01'"]);
        $doctors = $this->copy('users', 12, ['role' => "'doctor'"], "role = 'doctor'");
        $this->copy('doctor_profiles', 12, ['user_id' => $of($doctors)]);
        $this->copy('doctor_contracts', 12, ['user_id' => $of($doctors)]);
        $this->copy('users', 40, [], "role not in ('doctor', 'owner', 'super_admin')");
        $services = $this->copy('services', 150);

        // days of the clinic
        $this->copy('appointments', 15000, ['patient_id' => $of($patients), 'doctor_id' => $of($doctors), 'starts_at' => $time('s.seq'), 'ends_at' => 'addtime('.$time('s.seq').", '00:20:00')", 'status' => "'done'"]);
        $this->copy('appointments', 120, ['patient_id' => $of($patients), 'doctor_id' => $of($doctors), 'starts_at' => "addtime('2026-11-02 09:00:00', sec_to_time((s.seq mod 24) * 1200))", 'ends_at' => "addtime('2026-11-02 09:20:00', sec_to_time((s.seq mod 24) * 1200))", 'status' => "'booked'"]);
        $this->copy('queue_entries', 60, ['patient_id' => $of($patients), 'doctor_id' => $of($doctors), 'appointment_id' => 'null']);
        $visits = $this->copy('visits', 12000, ['patient_id' => $of($patients), 'doctor_id' => $of($doctors), 'visit_date' => $day('s.seq'), 'queue_entry_id' => 'null', 'appointment_id' => 'null', 'created_at' => $time('s.seq')]);
        $this->copy('visit_diagnoses', 12000, ['visit_id' => $of($visits)]);
        $this->copy('visit_services', 12000, ['visit_id' => $of($visits)]);
        $this->copy('investigations', 4000, ['patient_id' => $of($patients), 'visit_id' => $of($visits), 'visit_order_id' => 'null', 'requested_at' => $time('s.seq'), 'created_at' => $time('s.seq')]);
        $this->copy('waiting_entries', 60, ['patient_id' => $of($patients)]);

        // money of patients: one drawer had 300 receipts today
        $shifts   = $this->copy('cashier_shifts', 1200, ['status' => "'closed'", 'opened_at' => $time('s.seq'), 'closed_at' => $time('s.seq')]);
        $invoices = $this->copy('invoices', 15000, ['patient_id' => $of($patients), 'visit_id' => 'null', 'doctor_id' => $of($doctors), 'invoice_date' => $day('s.seq'), 'issued_at' => $time('s.seq'), 'journal_entry_id' => 'null', 'created_at' => $time('s.seq'), 'paid_amount' => 'if(s.seq mod 10 = 0, 0, t.patient_share)', 'credited_amount' => '0', 'insurer_credited_amount' => '0', 'insurer_written_off_amount' => '0', 'insurer_paid_amount' => 'if(s.seq mod 10 = 0, 0, t.insurer_share)'], "status = 'issued' and is_opening = 0");
        $this->copy('invoice_lines', 25000, ['invoice_id' => $of($invoices), 'service_id' => $of($services)], 'package_id is null');
        $this->copy('payments', 15000, ['patient_id' => $of($patients), 'invoice_id' => $of($invoices), 'shift_id' => "if(s.seq <= 300, {$this->c['shift']->id}, {$of($shifts)})", 'paid_at' => "if(s.seq <= 300, '2026-11-02 09:30:00', {$time('s.seq')})", 'journal_entry_id' => 'null'], "type = 'payment'");
        $this->copy('credit_notes', 300, ['patient_id' => $of($patients), 'invoice_id' => $of($invoices), 'credit_date' => $day('s.seq'), 'journal_entry_id' => 'null']);
        $packages = $this->copy('patient_packages', 1500, ['patient_id' => $of($patients), 'invoice_id' => $of($invoices), 'invoice_line_id' => 'null', 'sold_on' => $day('s.seq')]);
        $this->copy('package_sessions', 4000, ['patient_package_id' => $of($packages), 'performed_on' => $day('s.seq'), 'journal_entry_id' => 'null']);
        $insurers = $this->copy('insurers', 40);
        $this->copy('insurer_contracts', 40, ['insurer_id' => $of($insurers)]);
        $claims = $this->copy('claims', 600, ['insurer_id' => $of($insurers), 'submitted_on' => $day('s.seq')]);
        DB::update("update invoices set insurer_id = {$insurers[0]} + (id mod {$insurers[1]}) where company_id = {$c} and insurer_id is not null and id >= {$invoices[0]}");
        $this->copy('claim_invoices', 3000, ['claim_id' => $of($claims), 'invoice_id' => $of($invoices)]);
        $this->copy('claim_payments', 500, ['claim_id' => $of($claims), 'received_on' => $day('s.seq'), 'journal_entry_id' => 'null']);

        // spending, staff, assets
        $suppliers = $this->copy('suppliers', 200);
        $this->copy('expenses', 2500, ['expense_date' => $day('s.seq'), 'journal_entry_id' => 'null']);
        $bills = $this->copy('supplier_bills', 2000, ['paid_amount' => 'if(s.seq mod 10 = 0, 0, t.payable)', 'fixed_asset_id' => 'if(s.seq <= 40, t.fixed_asset_id, null)', 'supplier_id' => $of($suppliers), 'bill_date' => $day('s.seq'), 'due_date' => $day('s.seq'), 'journal_entry_id' => 'null']);
        $this->copy('supplier_bill_lines', 4000, ['supplier_bill_id' => $of($bills)]);
        $this->copy('supplier_payments', 1500, ['supplier_bill_id' => $of($bills), 'paid_on' => $day('s.seq'), 'journal_entry_id' => 'null']);
        $employees = $this->copy('employees', 120, ['user_id' => 'null'], "status = 'active'");
        $this->copy('attendance_marks', 3000, ['employee_id' => $of($employees), 'work_date' => "date_sub('2026-11-01', interval (s.seq div {$employees[1]}) day)"]);
        $this->copy('leave_requests', 400, ['employee_id' => $of($employees)]);
        $runs = $this->copy('payroll_runs', 22, ['month' => "date_format(date_sub('2026-07-01', interval s.seq month), '%Y-%m')"], "status = 'posted'");
        $this->copy('payroll_lines', 22 * 120, ['run_id' => $of($runs), 'employee_id' => "({$employees[0]} + s.seq div {$runs[1]} mod {$employees[1]})"]);
        $this->copy('commission_statements', 500, ['user_id' => $of($doctors), 'journal_entry_id' => 'null']);
        $this->copy('doctor_payments', 300, ['user_id' => $of($doctors), 'paid_on' => $day('s.seq'), 'journal_entry_id' => 'null']);
        $assets = $this->copy('fixed_assets', 150, ['purchase_entry_id' => 'null', 'disposal_entry_id' => 'null', 'loan_id' => 'null', 'supplier_bill_id' => 'null']);
        $loans = $this->copy('loans', 30, ['asset_id' => $of($assets)]);
        $this->copy('loan_installments', 360, ['loan_id' => $of($loans), 'payment_entry_id' => 'null']);
        $this->copy('alerts', 300);
        $this->copy('audit_logs', 20000, ['created_at' => $time('s.seq')]);

        // the books: 30,000 entries and their lines
        $entries = $this->copy('journal_entries', 30000, ['source_type' => "'App\\\\Models\\\\Invoice'", 'source_id' => $of($invoices), 'date' => $day('s.seq'), 'reverses_id' => 'null', 'reversal_reason' => 't.id', 'created_at' => $time('s.seq')], 'reverses_id is null and is_opening_balance = 0 and date > "2026-01-02"');
        DB::insert("insert into journal_lines (company_id, journal_entry_id, account_id, debit, credit, created_at, updated_at) select l.company_id, e.id, l.account_id, l.debit, l.credit, l.created_at, l.updated_at
            from journal_entries e join journal_lines l on l.journal_entry_id = cast(e.reversal_reason as unsigned) where e.id >= {$entries[0]} and e.company_id = {$c}");
        DB::update("update journal_entries set reversal_reason = null where id >= {$entries[0]} and company_id = {$c}");
        DB::statement('analyze table patients, invoices, payments, journal_entries, journal_lines, appointments, visits, audit_logs');
        $this->assertGreaterThan(self::PATIENTS, DB::table('patients')->where('company_id', $c)->count());
        $this->assertGreaterThan(60000, DB::table('journal_lines')->where('company_id', $c)->count());
    }

    /**
     * So many copies of the rows a table has, each with its own number; $set gives other columns their value (t is the row, s.seq counts from 1).
     *
     * @return array{0: int, 1: int} the first new id and how many there are
     */
    private function copy(string $table, int $many, array $set = [], string $where = '1 = 1'): array
    {
        $from = DB::table($table)->where('company_id', $this->company->id)->whereRaw($where)->orderBy('id')->limit(20)->pluck('id')->all();
        $this->assertNotSame([], $from, "Nothing to copy in {$table}.");
        $keys = collect(Schema::getIndexes($table))->where('unique', true)->pluck('columns')->flatten()->unique()->all();

        $names = $values = [];
        foreach (Schema::getColumns($table) as $col) {
            $name = $col['name'];
            if ($name === 'id') {
                continue;
            }
            preg_match('/\((\d+)\)/', $col['type'], $length);
            $names[]  = "`{$name}`";
            $values[] = $set[$name] ?? match (true) {
                ! in_array($name, $keys, true) => "t.`{$name}`",
                in_array($name, ['seq', 'number_seq'], true) || ($name === 'number' && str_contains($col['type'], 'int')) => $table === 'package_sessions' ? '100 + s.seq' : '100000 + s.seq + (select max(id) from (select max(id) id from `'.$table.'`) x)',
                in_array($name, ['number', 'code', 'email', 'name'], true) => "concat(left(t.`{$name}`, ".((int) $length[1] - 8)."), lpad(s.seq + ".(int) DB::table($table)->max('id').", 7, 'x'))",
                default => "t.`{$name}`",
            };
        }
        $list = implode(',', $from);
        $n = count($from);
        DB::insert("insert into `{$table}` (".implode(',', $names).') select '.implode(',', $values)." from seq_1_to_{$many} s join (select *, row_number() over (order by id) - 1 as place from `{$table}` where id in ({$list})) t on t.place = s.seq mod {$n} order by s.seq");
        $first = (int) DB::getPdo()->lastInsertId();
        $this->assertSame($many, DB::table($table)->where('id', '>=', $first)->count(), $table);

        return [$first, $many];
    }
}

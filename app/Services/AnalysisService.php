<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Claim;
use App\Models\ClaimInvoice;
use App\Models\Employee;
use App\Models\Insurer;
use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\QueueEntry;
use App\Models\User;
use App\Models\Visit;
use App\Support\AnalysisMath;
use App\Support\Branches;
use App\Support\DashboardMath;
use Illuminate\Support\Facades\DB;

/**
 * The analysis reports behind the Reports centre. Each report (a "tab") is a list of BLOCKS — a row of figures, a chart or a table — so the page can draw any of them
 * the same way and the Excel file can carry every table. All the money comes from the same books as the financial statements; everything else from the day's work.
 *
 * Every figure of money, count and time is for a stretch (from – to), a branch (or all) and — beside it — the stretch of the same length right before.
 *
 *  block types: kpis · trend · bars · donut · hbars · table · heat
 *  A table column has a key (its heading is the wording "an_c_<key>"), a type (text · name · money · number · percent · date · minutes · hours) and rows are plain arrays.
 */
class AnalysisService
{
    public const TABS = ['revenue', 'visits', 'patients', 'doctors', 'insurance', 'lab', 'cash', 'people'];

    private const FULL = ['owner', 'accountant', 'auditor'];

    /** Which reports this person may open. */
    public static function tabsFor(User $user): array
    {
        $role = $user->role;
        $company = $user->company;

        if ($role === 'doctor') {
            return ['doctors'];
        }

        $tabs = match (true) {
            in_array($role, self::FULL, true)  => self::TABS,
            $role === 'branch_manager'         => array_values(array_diff(self::TABS, ['people'])),
            default                            => [],
        };

        return array_values(array_filter($tabs, fn ($t) => match ($t) {
            'insurance' => $company->hasFeature('insurance'),
            'lab'       => $company->hasFeature('lab') || $company->hasFeature('radiology'),
            default     => true,
        }));
    }

    /** @return array{tab: string, from: string, to: string, prev: array{from: string, to: string}, blocks: array<int, array<string, mixed>>} */
    public static function build(User $user, string $tab, string $from, string $to, int $branch = 0): array
    {
        $c = [
            'cid' => $user->company_id, 'from' => $from, 'to' => $to, 'prev' => AnalysisMath::previousRange($from, $to), 'branch' => $branch ?: null,
            'today' => today()->toDateString(), 'only' => $user->role === 'doctor' ? $user->id : null, 'user' => $user,
        ];

        $blocks = match ($tab) {
            'revenue'   => self::revenue($c),
            'visits'    => self::visits($c),
            'patients'  => self::patients($c),
            'doctors'   => self::doctors($c),
            'insurance' => self::insurance($c),
            'lab'       => self::lab($c),
            'cash'      => self::cash($c),
            'people'    => self::people($c),
            default     => [],
        };

        return ['tab' => $tab, 'from' => $from, 'to' => $to, 'prev' => $c['prev'], 'blocks' => $blocks]
            + ($tab === 'people' && $branch && Branch::query()->count() > 1 ? ['one_branch' => true] : []);     // it leaves out the staff of no branch, and says so
    }

    // ── revenue ─────────────────────────────────────────────────────────

    private static function revenue(array $c): array
    {
        $cur  = StatementService::income($c['cid'], $c['from'], $c['to'], $c['branch']);
        $prev = StatementService::income($c['cid'], $c['prev']['from'], $c['prev']['to'], $c['branch']);
        $s    = self::invoiceStats($c, $c['from'], $c['to']);
        $sp   = self::invoiceStats($c, $c['prev']['from'], $c['prev']['to']);

        $blocks = [self::kpis('summary', [
            self::kpi('net_revenue', $cur['net_revenue'], $prev['net_revenue'], 'money'),
            self::kpi('invoices', $s['count'], $sp['count'], 'number'),
            self::kpi('average_invoice', $s['count'] ? $s['net'] / $s['count'] : 0, $sp['count'] ? $sp['net'] / $sp['count'] : 0, 'money'),
            self::kpi('discounts', $s['discount'], $sp['discount'], 'money'),
            self::kpi('insurance_share', AnalysisMath::percent($s['insurer'], $s['insurer'] + $s['patient']), AnalysisMath::percent($sp['insurer'], $sp['insurer'] + $sp['patient']), 'percent'),
        ])];

        // revenue by month, this year against the same months a year earlier
        $months = array_slice(AnalysisMath::monthsIn($c['from'], $c['to']), -24);
        $now = $before = [];
        foreach ($months as $m) {
            $last = min(date('Y-m-t', strtotime($m.'-01')), $c['to']);
            $now[]    = StatementService::income($c['cid'], max($m.'-01', $c['from']), $last, $c['branch'])['net_revenue'];
            $before[] = StatementService::income($c['cid'], date('Y-m-d', strtotime(max($m.'-01', $c['from']).' -1 year')), date('Y-m-d', strtotime($last.' -1 year')), $c['branch'])['net_revenue'];
        }
        $blocks[] = ['type' => 'trend', 'key' => 'revenue_month', 'kind' => 'money', 'labels' => $months, 'series' => [['key' => 'this_period', 'data' => $now], ['key' => 'last_year', 'data' => $before]]];

        // by service line (the revenue accounts), beside the previous period
        $names = self::accountNames($c['cid']);
        $before = collect($prev['revenue']['lines'])->pluck('amount', 'code');
        $total  = (float) $cur['revenue']['total'];
        $rows   = collect($cur['revenue']['lines'])->map(fn ($l) => [
            'name' => $names[$l['code']]['name'] ?? $l['code'], 'name_ar' => $names[$l['code']]['name_ar'] ?? null, 'amount' => (float) $l['amount'], 'prior' => (float) ($before[$l['code']] ?? 0),
            'delta' => DashboardMath::delta((float) $l['amount'], (float) ($before[$l['code']] ?? 0)), 'share' => AnalysisMath::percent((float) $l['amount'], $total),
        ])->sortByDesc('amount')->values()->all();
        $blocks[] = self::table('by_line', [['name', 'name'], ['amount', 'money'], ['prior', 'money'], ['delta', 'percent'], ['share', 'percent']], $rows);

        if (! $c['only']) {
            $blocks[] = self::donut('payers', 'money', [['key' => 'patient', 'value' => $s['patient']], ['key' => 'insurer', 'value' => $s['insurer']]]);
        }

        // by doctor
        $now = self::doctorRevenue($c, $c['from'], $c['to']);
        $old = self::doctorRevenue($c, $c['prev']['from'], $c['prev']['to']);
        $rows = collect($now)->map(fn ($d, $id) => $d + ['average' => $d['invoices'] ? round($d['revenue'] / $d['invoices'], 2) : 0, 'prior' => $old[$id]['revenue'] ?? 0.0, 'delta' => DashboardMath::delta($d['revenue'], $old[$id]['revenue'] ?? 0.0)])
            ->sortByDesc('revenue')->values()->all();
        $blocks[] = self::table('by_doctor', [['name', 'name'], ['invoices', 'number'], ['revenue', 'money'], ['average', 'money'], ['prior', 'money'], ['delta', 'percent']], $rows);

        // by service (what is sold most)
        $rows = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')->where('i.company_id', $c['cid'])->where('i.status', 'issued')->whereBetween('i.invoice_date', [$c['from'], $c['to']])
            ->when($c['branch'], fn ($q) => $q->where('i.branch_id', $c['branch']))->when($c['only'], fn ($q) => $q->where('i.doctor_id', $c['only']))
            ->groupBy('l.name', 'l.name_ar')->selectRaw('l.name as name, l.name_ar as name_ar, coalesce(sum(l.quantity), 0) as qty, coalesce(sum(l.amount - coalesce(l.discount, 0)), 0) as revenue')
            ->orderByDesc('revenue')->orderBy('name')->limit(15)->get()->map(fn ($r) => ['name' => $r->name, 'name_ar' => $r->name_ar, 'qty' => (float) $r->qty, 'revenue' => round((float) $r->revenue, 2)])->all();
        $blocks[] = self::table('by_service', [['name', 'name'], ['qty', 'number'], ['revenue', 'money']], $rows);

        // by branch
        if (! $c['branch'] && ! $c['only'] && Branch::query()->count() > 1) {
            $counts = self::invoiceQuery($c, $c['from'], $c['to'])->groupBy('branch_id')->selectRaw('branch_id as b, count(*) as n')->pluck('n', 'b');
            $rows   = Branch::query()->get(['id', 'name', 'name_ar'])->map(fn (Branch $b) => ['name' => $b->name, 'name_ar' => $b->name_ar, 'invoices' => (int) ($counts[$b->id] ?? 0),
                'revenue' => StatementService::income($c['cid'], $c['from'], $c['to'], $b->id)['net_revenue']])->filter(fn ($r) => $r['invoices'] || abs($r['revenue']) > 0.004)->sortByDesc('revenue')->values();
            $rest = round($cur['net_revenue'] - $rows->sum('revenue'), 2);
            $rows = $rows->when(abs($rest) > 0.004, fn ($r) => $r->push(['name' => '—', 'name_ar' => null, 'invoices' => 0, 'revenue' => $rest]))->all();
            $blocks[] = self::table('by_branch', [['name', 'name'], ['invoices', 'number'], ['revenue', 'money']], $rows);
        }

        // by insurer
        if ($c['user']->company->hasFeature('insurance') && ! $c['only']) {
            $rows = DB::table('invoices as i')->join('insurers as n', 'n.id', '=', 'i.insurer_id')->where('i.company_id', $c['cid'])->where('i.status', 'issued')->where('i.is_opening', false)->whereBetween('i.invoice_date', [$c['from'], $c['to']])
                ->when($c['branch'], fn ($q) => $q->where('i.branch_id', $c['branch']))->groupBy('i.insurer_id', 'n.name', 'n.name_ar')
                ->selectRaw('n.name as name, n.name_ar as name_ar, count(*) as invoices, coalesce(sum(i.insurer_share), 0) as share')->orderByDesc('share')->orderBy('name')->get()
                ->map(fn ($r) => ['name' => $r->name, 'name_ar' => $r->name_ar, 'invoices' => (int) $r->invoices, 'share' => round((float) $r->share, 2)])->all();
            $blocks[] = self::table('by_insurer', [['name', 'name'], ['invoices', 'number'], ['share', 'money']], $rows);
        }

        return $blocks;
    }

    // ── visits and appointments ─────────────────────────────────────────

    private static function visits(array $c): array
    {
        $count = fn (string $f, string $t) => self::visitQuery($c, $f, $t)->count();
        $new   = fn (string $f, string $t) => Patient::query()->whereBetween('created_at', [$f.' 00:00:00', $t.' 23:59:59'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->count();
        [$ns, $all]   = self::noShow($c, $c['from'], $c['to']);
        [$nsP, $allP] = self::noShow($c, $c['prev']['from'], $c['prev']['to']);

        $blocks = [self::kpis('summary', [
            self::kpi('visits', $count($c['from'], $c['to']), $count($c['prev']['from'], $c['prev']['to']), 'number'),
            self::kpi('new_patients', $new($c['from'], $c['to']), $new($c['prev']['from'], $c['prev']['to']), 'number'),
            self::kpi('noshow_rate', AnalysisMath::percent($ns, $all), AnalysisMath::percent($nsP, $allP), 'percent', true),
            self::kpi('avg_wait', self::waitAverage($c, $c['from'], $c['to']), self::waitAverage($c, $c['prev']['from'], $c['prev']['to']), 'minutes', true),
        ])];

        // visits over time: by day for a short stretch, otherwise by month
        $byDay = AnalysisMath::days($c['from'], $c['to']) <= 62;
        $rows  = self::visitQuery($c, $c['from'], $c['to'])->selectRaw($byDay ? 'visit_date as k, count(*) as n' : "substr(visit_date, 1, 7) as k, count(*) as n")->groupBy('k')->pluck('n', 'k')->all();
        $keys  = $byDay ? self::daysIn($c['from'], $c['to']) : AnalysisMath::monthsIn($c['from'], $c['to']);
        $blocks[] = ['type' => 'bars', 'key' => $byDay ? 'visits_day' : 'visits_month', 'kind' => 'number', 'labels' => $keys, 'stacked' => false, 'series' => [['key' => 'visits', 'data' => array_map(fn ($k) => (int) ($rows[$k] ?? 0), $keys)]]];

        // new and returning patients, by month
        $first = DB::table('visits')->where('company_id', $c['cid'])->where('status', 'finished')->when(Branches::pinned(), fn ($q, $b) => $q->where('branch_id', $b))->groupBy('patient_id')->selectRaw('patient_id, min(visit_date) as first_date');
        $pairs = self::visitQuery($c, $c['from'], $c['to'])->joinSub($first, 'f', 'f.patient_id', '=', 'visits.patient_id')->selectRaw('substr(visits.visit_date, 1, 7) as m, visits.patient_id as p, substr(f.first_date, 1, 7) as fm')->distinct()->get();
        $months = AnalysisMath::monthsIn($c['from'], $c['to']);
        $new = $ret = [];
        foreach ($months as $m) {
            $in = $pairs->where('m', $m);
            $new[] = $in->where('fm', $m)->count();
            $ret[] = $in->filter(fn ($r) => $r->fm < $m)->count();
        }
        $blocks[] = ['type' => 'bars', 'key' => 'new_returning', 'kind' => 'number', 'labels' => $months, 'stacked' => true, 'series' => [['key' => 'returning', 'data' => $ret], ['key' => 'new', 'data' => $new]]];

        // the busiest hours: when people arrive
        $times = QueueEntry::query()->whereBetween('queue_date', [$c['from'], $c['to']])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->when($c['only'], fn ($q) => $q->where('doctor_id', $c['only']))
            ->whereNotNull('arrived_at')->pluck('arrived_at')->map(fn ($t) => $t->format('Y-m-d H:i:s'))->all();
        $grid  = AnalysisMath::heat($times);
        $used  = array_keys(array_filter(range(0, 23), fn ($h) => array_sum(array_column($grid, $h)) > 0));
        $lo    = $used ? min($used) : 8;
        $hi    = $used ? max($used) : 18;
        $blocks[] = ['type' => 'heat', 'key' => 'peak_hours', 'hours' => range($lo, $hi), 'data' => array_map(fn ($row) => array_slice($row, $lo, $hi - $lo + 1), $grid)];

        // what became of the appointments
        $status = Appointment::query()->whereBetween('starts_at', [$c['from'].' 00:00:00', $c['to'].' 23:59:59'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))
            ->when($c['only'], fn ($q) => $q->where('doctor_id', $c['only']))->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $blocks[] = self::donut('appointments', 'number', collect(Appointment::STATUSES)->map(fn ($s) => ['key' => $s, 'value' => (int) ($status[$s] ?? 0)])->all());

        // how long people wait, by doctor
        $waits = QueueEntry::query()->with('doctor:id,name')->whereBetween('queue_date', [$c['from'], $c['to']])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->when($c['only'], fn ($q) => $q->where('doctor_id', $c['only']))
            ->whereNotNull('arrived_at')->get()->groupBy('doctor_id');
        $rows = $waits->map(function ($g) {
            $avg = AnalysisMath::averageMinutes($g->map(fn ($q) => [$q->arrived_at?->toDateTimeString(), ($q->vitals_at ?? $q->consult_at)?->toDateTimeString()])->all());

            return ['name' => $g->first()->doctor?->name ?? '—', 'name_ar' => null, 'people' => $g->count(), 'wait' => $avg];
        })->sortBy('name')->values()->all();
        $blocks[] = self::table('wait_by_doctor', [['name', 'name'], ['people', 'number'], ['wait', 'minutes']], $rows);

        // how much of the working time is booked (for a stretch of up to three months)
        if (AnalysisMath::days($c['from'], $c['to']) <= 93) {
            $blocks[] = self::table('utilization', [['name', 'name'], ['booked', 'minutes'], ['available', 'minutes'], ['percent', 'percent']], self::utilization($c));
        }

        return $blocks;
    }

    // ── patients ────────────────────────────────────────────────────────

    private static function patients(array $c): array
    {
        $new  = fn (string $f, string $t) => Patient::query()->whereBetween('created_at', [$f.' 00:00:00', $t.' 23:59:59'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->count();
        $seen = fn (string $f, string $t) => self::visitQuery($c, $f, $t)->distinct()->count('patient_id');
        $owed = self::owed($c);

        $blocks = [self::kpis('summary', [
            self::kpi('patients_total', Patient::query()->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->count(), null, 'number'),
            self::kpi('new_patients', $new($c['from'], $c['to']), $new($c['prev']['from'], $c['prev']['to']), 'number'),
            self::kpi('patients_seen', $seen($c['from'], $c['to']), $seen($c['prev']['from'], $c['prev']['to']), 'number'),
            self::kpi('owed_now', array_sum(array_column($owed, 'owed')), null, 'money', true),
        ])];

        // new patients by month
        $months = array_slice(AnalysisMath::monthsIn($c['from'], $c['to']), -24);
        $made = Patient::query()->whereBetween('created_at', [$c['from'].' 00:00:00', $c['to'].' 23:59:59'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->pluck('created_at')->map(fn ($d) => $d->format('Y-m'))->countBy();
        $blocks[] = ['type' => 'bars', 'key' => 'new_by_month', 'kind' => 'number', 'labels' => $months, 'stacked' => false, 'series' => [['key' => 'new', 'data' => array_map(fn ($m) => (int) ($made[$m] ?? 0), $months)]]];

        // how they found us
        $src = Patient::query()->whereBetween('created_at', [$c['from'].' 00:00:00', $c['to'].' 23:59:59'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->selectRaw('source, count(*) as n')->groupBy('source')->pluck('n', 'source');
        $items = collect(Patient::SOURCES)->map(fn ($s) => ['key' => 'src_'.$s, 'value' => (int) ($src[$s] ?? 0)])->push(['key' => 'src_unknown', 'value' => (int) ($src[''] ?? 0)])->all();
        $blocks[] = self::donut('sources', 'number', $items);

        // who they are: the patients seen in the stretch
        $people = Patient::query()->whereIn('id', self::visitQuery($c, $c['from'], $c['to'])->select('patient_id'))->get(['id', 'gender', 'date_of_birth']);
        $ages = $people->countBy(fn ($p) => AnalysisMath::ageGroup($p->date_of_birth?->toDateString(), $c['today']) ?? 'unknown');
        $blocks[] = ['type' => 'bars', 'key' => 'age_groups', 'kind' => 'number', 'labels' => array_merge(AnalysisMath::AGE_GROUPS, ['unknown']), 'stacked' => false, 'translate' => true,
            'series' => [['key' => 'patients', 'data' => array_map(fn ($g) => (int) ($ages[$g] ?? 0), array_merge(AnalysisMath::AGE_GROUPS, ['unknown']))]]];
        $blocks[] = self::donut('gender', 'number', [['key' => 'female', 'value' => $people->where('gender', 'F')->count()], ['key' => 'male', 'value' => $people->where('gender', 'M')->count()]]);

        // do they come back
        $blocks[] = self::table('retention', [['label', 'retention'], ['value', 'mixed']], self::retentionRows($c));

        // who spends the most, and who owes the most
        $rows = DB::table('invoices as i')->join('patients as p', 'p.id', '=', 'i.patient_id')->where('i.company_id', $c['cid'])->where('i.status', 'issued')->where('i.is_opening', false)->whereBetween('i.invoice_date', [$c['from'], $c['to']])
            ->when($c['branch'], fn ($q) => $q->where('i.branch_id', $c['branch']))->groupBy('i.patient_id', 'p.name', 'p.name_ar', 'p.code')
            ->selectRaw('p.name as name, p.name_ar as name_ar, p.code as code, count(*) as invoices, coalesce(sum(coalesce(i.subtotal, 0) - coalesce(i.discount_amount, 0)), 0) as spend')->orderByDesc('spend')->orderBy('name')->limit(10)->get()
            ->map(fn ($r) => ['name' => $r->name, 'name_ar' => $r->name_ar, 'code' => $r->code, 'invoices' => (int) $r->invoices, 'spend' => round((float) $r->spend, 2)])->all();
        $blocks[] = self::table('top_spenders', [['name', 'name'], ['code', 'text'], ['invoices', 'number'], ['spend', 'money']], $rows);
        $blocks[] = self::table('top_owing', [['name', 'name'], ['code', 'text'], ['invoices', 'number'], ['owed', 'money']], array_slice($owed, 0, 10));

        return $blocks;
    }

    // ── doctors ─────────────────────────────────────────────────────────

    private static function doctors(array $c): array
    {
        $rev    = self::doctorRevenue($c, $c['from'], $c['to']);
        $visits = self::visitQuery($c, $c['from'], $c['to'])->selectRaw('doctor_id, count(*) as n')->groupBy('doctor_id')->pluck('n', 'doctor_id');
        $appts  = Appointment::query()->whereBetween('starts_at', [$c['from'].' 00:00:00', $c['to'].' 23:59:59'])->whereIn('status', ['done', 'noshow'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))
            ->when($c['only'], fn ($q) => $q->where('doctor_id', $c['only']))->selectRaw('doctor_id, status, count(*) as n')->groupBy('doctor_id', 'status')->get()->groupBy('doctor_id');
        $earned = CommissionService::earnedBetween($c['from'], $c['to'], $c['only'] && Branches::pinned() ? null : $c['branch']);      // a doctor tied to a branch cannot choose another, so he reads all he earned
        $util   = collect(AnalysisMath::days($c['from'], $c['to']) <= 93 ? self::utilization($c) : [])->keyBy('id');

        $rows = [];
        foreach (self::doctorsOf($c, $earned->filter()->keys()->all()) as $d) {
            $r = $rev[$d->id]['revenue'] ?? 0.0;
            $v = (int) ($visits[$d->id] ?? 0);
            $a = ($appts[$d->id] ?? collect())->pluck('n', 'status');
            $rows[] = [
                'id' => $d->id, 'name' => $d->name, 'name_ar' => null, 'visits' => $v, 'revenue' => $r, 'per_visit' => $v ? round($r / $v, 2) : 0.0,
                'noshow' => AnalysisMath::percent((float) ($a['noshow'] ?? 0), (float) (($a['done'] ?? 0) + ($a['noshow'] ?? 0))), 'utilization' => $util->get($d->id)['percent'] ?? null, 'commission' => round((float) ($earned[$d->id] ?? 0), 2),
            ];
        }
        $rows = collect($rows)->sortByDesc('revenue')->values()->all();

        return [
            self::kpis('summary', [
                self::kpi('revenue', array_sum(array_column($rows, 'revenue')), array_sum(array_column(self::doctorRevenue($c, $c['prev']['from'], $c['prev']['to']), 'revenue')), 'money'),
                self::kpi('visits', array_sum(array_column($rows, 'visits')), self::visitQuery($c, $c['prev']['from'], $c['prev']['to'])->count(), 'number'),
                self::kpi('commissions', array_sum(array_column($rows, 'commission')), null, 'money'),
            ]),
            self::table('doctor_table', [['name', 'name'], ['visits', 'number'], ['revenue', 'money'], ['per_visit', 'money'], ['noshow', 'percent'], ['utilization', 'percent'], ['commission', 'money']], $rows),
            ['type' => 'hbars', 'key' => 'doctor_revenue', 'kind' => 'money', 'items' => array_map(fn ($r) => ['label' => $r['name'], 'value' => $r['revenue']], $rows)],
        ];
    }

    // ── insurance ───────────────────────────────────────────────────────

    private static function insurance(array $c): array
    {
        $claims = fn (string $f, string $t) => Claim::query()->inMyBranch()->whereNotNull('submitted_on')->whereBetween('submitted_on', [$f, $t])->whereNotIn('status', ['draft', 'cancelled']);
        $sum    = function (string $f, string $t) use ($claims) {
            $r = $claims($f, $t)->selectRaw("coalesce(sum(claimed_amount), 0) as claimed, coalesce(sum(paid_amount), 0) as paid, coalesce(sum(case when responded_on is not null then claimed_amount - coalesce(approved_amount, 0) else 0 end), 0) as rejected, coalesce(sum(case when responded_on is not null then claimed_amount else 0 end), 0) as answered")->first();

            return ['claimed' => (float) $r->claimed, 'paid' => (float) $r->paid, 'rejected' => (float) $r->rejected, 'answered' => (float) $r->answered];
        };
        $now = $sum($c['from'], $c['to']);
        $old = $sum($c['prev']['from'], $c['prev']['to']);

        $days = fn (string $f, string $t) => AnalysisMath::averageMinutes($claims($f, $t)->whereNotNull('closed_at')->get(['submitted_on', 'closed_at'])->map(fn ($x) => [$x->submitted_on?->toDateString().' 00:00:00', $x->closed_at?->toDateTimeString()])->all());
        $d    = $days($c['from'], $c['to']);
        $dp   = $days($c['prev']['from'], $c['prev']['to']);

        $blocks = [self::kpis('summary', [
            self::kpi('claimed', $now['claimed'], $old['claimed'], 'money'),
            self::kpi('paid', $now['paid'], $old['paid'], 'money'),
            self::kpi('rejected', $now['rejected'], $old['rejected'], 'money', true),
            self::kpi('rejection_rate', AnalysisMath::percent($now['rejected'], $now['answered']), AnalysisMath::percent($old['rejected'], $old['answered']), 'percent', true),
            self::kpi('days_to_collect', $d === null ? null : round($d / 1440, 1), $dp === null ? null : round($dp / 1440, 1), 'days', true),
        ])];

        $names = Insurer::query()->get(['id', 'name', 'name_ar'])->keyBy('id');
        $rows = $claims($c['from'], $c['to'])->selectRaw('insurer_id, count(*) as n, coalesce(sum(claimed_amount), 0) as claimed, coalesce(sum(coalesce(approved_amount, 0)), 0) as approved, coalesce(sum(paid_amount), 0) as paid, coalesce(sum(case when responded_on is not null then claimed_amount - coalesce(approved_amount, 0) else 0 end), 0) as rejected, coalesce(sum(case when responded_on is not null then claimed_amount else 0 end), 0) as answered')
            ->groupBy('insurer_id')->get()->map(fn ($r) => [
                'name' => $names[$r->insurer_id]->name ?? '—', 'name_ar' => $names[$r->insurer_id]->name_ar ?? null, 'claims' => (int) $r->n, 'claimed' => round((float) $r->claimed, 2), 'approved' => round((float) $r->approved, 2),
                'paid' => round((float) $r->paid, 2), 'rejected' => round((float) $r->rejected, 2), 'rate' => AnalysisMath::percent((float) $r->rejected, (float) $r->answered),
            ])->sortByDesc('claimed')->values()->all();
        $blocks[] = self::table('by_insurer_claims', [['name', 'name'], ['claims', 'number'], ['claimed', 'money'], ['approved', 'money'], ['paid', 'money'], ['rejected', 'money'], ['rate', 'percent']], $rows);
        $blocks[] = ['type' => 'bars', 'key' => 'claims_by_insurer', 'kind' => 'money', 'labels' => array_map(fn ($r) => $r['name'], $rows), 'stacked' => false, 'free_labels' => true,
            'series' => [['key' => 'claimed', 'data' => array_column($rows, 'claimed')], ['key' => 'paid', 'data' => array_column($rows, 'paid')], ['key' => 'rejected', 'data' => array_column($rows, 'rejected')]]];

        // why claims are rejected
        $why = ClaimInvoice::query()->whereIn('claim_id', $claims($c['from'], $c['to'])->select('id'))->where('state', 'rejected')->selectRaw('reason, count(*) as n')->groupBy('reason')->orderByDesc('n')->orderBy('reason')->limit(8)->get()
            ->map(fn ($r) => ['label' => $r->reason ?: null, 'key' => $r->reason ? null : 'no_reason', 'value' => (int) $r->n])->all();
        $blocks[] = ['type' => 'donut', 'key' => 'reject_reasons', 'kind' => 'number', 'items' => $why];

        return $blocks;
    }

    // ── laboratory and radiology ────────────────────────────────────────

    private static function lab(array $c): array
    {
        $q = fn (string $f, string $t) => Investigation::query()->whereBetween('requested_at', [$f.' 00:00:00', $t.' 23:59:59'])->when($c['branch'], fn ($x) => $x->where('branch_id', $c['branch']));
        $hours = fn (string $f, string $t) => ($m = AnalysisMath::averageMinutes($q($f, $t)->whereNotNull('released_at')->get(['requested_at', 'released_at'])->map(fn ($i) => [$i->requested_at?->toDateTimeString(), $i->released_at?->toDateTimeString()])->all())) === null ? null : round($m / 60, 1);
        $cost  = fn (string $f, string $t) => round((float) $q($f, $t)->where('external', true)->sum('external_cost'), 2);

        $blocks = [self::kpis('summary', [
            self::kpi('requests', $q($c['from'], $c['to'])->count(), $q($c['prev']['from'], $c['prev']['to'])->count(), 'number'),
            self::kpi('released', $q($c['from'], $c['to'])->whereNotNull('released_at')->count(), $q($c['prev']['from'], $c['prev']['to'])->whereNotNull('released_at')->count(), 'number'),
            self::kpi('turnaround', $hours($c['from'], $c['to']), $hours($c['prev']['from'], $c['prev']['to']), 'hours', true),
            self::kpi('outside_cost', $cost($c['from'], $c['to']), $cost($c['prev']['from'], $c['prev']['to']), 'money', true),
        ])];

        $months = array_slice(AnalysisMath::monthsIn($c['from'], $c['to']), -24);
        $by = $q($c['from'], $c['to'])->get(['kind', 'requested_at'])->groupBy(fn ($i) => $i->requested_at->format('Y-m'));
        $blocks[] = ['type' => 'bars', 'key' => 'volume', 'kind' => 'number', 'labels' => $months, 'stacked' => true,
            'series' => [['key' => 'lab', 'data' => array_map(fn ($m) => ($by[$m] ?? collect())->where('kind', 'lab')->count(), $months)], ['key' => 'rad', 'data' => array_map(fn ($m) => ($by[$m] ?? collect())->where('kind', 'rad')->count(), $months)]]];

        $rows = $q($c['from'], $c['to'])->get()->groupBy(fn ($i) => $i->kind.'|'.$i->name)->map(function ($g) {
            $m = AnalysisMath::averageMinutes($g->whereNotNull('released_at')->map(fn ($i) => [$i->requested_at?->toDateTimeString(), $i->released_at?->toDateTimeString()])->all());

            return ['name' => $g->first()->name, 'name_ar' => $g->first()->name_ar, 'kind' => $g->first()->kind, 'count' => $g->count(), 'hours' => $m === null ? null : round($m / 60, 1), 'outside' => $g->where('external', true)->count(), 'cost' => round((float) $g->sum('external_cost'), 2)];
        })->sortByDesc('count')->values()->take(20)->all();
        $blocks[] = self::table('by_test', [['name', 'name'], ['kind', 'kind'], ['count', 'number'], ['hours', 'hours'], ['outside', 'number'], ['cost', 'money']], $rows);

        // what they earn against what the outside work costs
        $earn = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')->where('i.company_id', $c['cid'])->where('i.status', 'issued')->whereBetween('i.invoice_date', [$c['from'], $c['to']])
            ->when($c['branch'], fn ($x) => $x->where('i.branch_id', $c['branch']))->whereIn('l.category', ['lab', 'rad'])->groupBy('l.category')->selectRaw('l.category as k, coalesce(sum(l.amount - coalesce(l.discount, 0)), 0) as revenue')->pluck('revenue', 'k');
        $out = $q($c['from'], $c['to'])->where('external', true)->selectRaw('kind, coalesce(sum(external_cost), 0) as cost')->groupBy('kind')->pluck('cost', 'kind');
        $rows = array_map(fn ($k) => ['kind' => $k, 'revenue' => round((float) ($earn[$k] ?? 0), 2), 'cost' => round((float) ($out[$k] ?? 0), 2), 'margin' => round((float) ($earn[$k] ?? 0) - (float) ($out[$k] ?? 0), 2)], ['lab', 'rad']);
        $blocks[] = self::table('lab_margin', [['kind', 'kind'], ['revenue', 'money'], ['cost', 'money'], ['margin', 'money']], $rows);

        return $blocks;
    }

    // ── cash and shifts ─────────────────────────────────────────────────

    private static function cash(array $c): array
    {
        $pay = fn (string $f, string $t) => Payment::query()->where('status', 'posted')->where('is_opening', false)->whereBetween('paid_at', [$f.' 00:00:00', $t.' 23:59:59'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']));
        $took = fn (string $f, string $t) => round((float) $pay($f, $t)->whereIn('type', ['payment', 'advance'])->sum('amount'), 2);
        $shifts = CashierShift::query()->with('cashier:id,name')->whereBetween('opened_at', [$c['from'].' 00:00:00', $c['to'].' 23:59:59'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->orderBy('opened_at')->get();

        $blocks = [self::kpis('summary', [
            self::kpi('collected', $took($c['from'], $c['to']), $took($c['prev']['from'], $c['prev']['to']), 'money'),
            self::kpi('refunds', round((float) $pay($c['from'], $c['to'])->where('type', 'refund')->sum('amount'), 2), round((float) $pay($c['prev']['from'], $c['prev']['to'])->where('type', 'refund')->sum('amount'), 2), 'money', true),
            self::kpi('shifts', $shifts->count(), CashierShift::query()->whereBetween('opened_at', [$c['prev']['from'].' 00:00:00', $c['prev']['to'].' 23:59:59'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->count(), 'number'),
            self::kpi('variance', round((float) $shifts->sum('variance'), 2), null, 'money'),
        ])];

        $byDay = AnalysisMath::days($c['from'], $c['to']) <= 62;
        $rows  = $pay($c['from'], $c['to'])->whereIn('type', ['payment', 'advance'])->get(['paid_at', 'amount'])->groupBy(fn ($p) => $p->paid_at->format($byDay ? 'Y-m-d' : 'Y-m'))->map(fn ($g) => round((float) $g->sum('amount'), 2));
        $keys  = $byDay ? self::daysIn($c['from'], $c['to']) : AnalysisMath::monthsIn($c['from'], $c['to']);
        $blocks[] = ['type' => 'bars', 'key' => $byDay ? 'collected_day' : 'collected_month', 'kind' => 'money', 'labels' => $keys, 'stacked' => false, 'series' => [['key' => 'collected', 'data' => array_map(fn ($k) => (float) ($rows[$k] ?? 0), $keys)]]];

        $m = $pay($c['from'], $c['to'])->whereIn('type', ['payment', 'advance'])->selectRaw('method, coalesce(sum(amount), 0) as t')->groupBy('method')->pluck('t', 'method');
        $blocks[] = self::donut('methods', 'money', array_map(fn ($k) => ['key' => 'm_'.$k, 'value' => round((float) ($m[$k] ?? 0), 2)], Payment::METHODS));

        $blocks[] = self::table('shift_table', [['number', 'text'], ['cashier', 'text'], ['opened', 'text'], ['closed', 'text'], ['expected', 'money'], ['counted', 'money'], ['variance', 'money']], $shifts->map(fn ($s) => [
            'number' => $s->number, 'cashier' => $s->cashier?->name ?? '—', 'opened' => $s->opened_at?->format('Y-m-d H:i'), 'closed' => $s->closed_at?->format('Y-m-d H:i'),
            'expected' => $s->expected_cash === null ? null : (float) $s->expected_cash, 'counted' => $s->counted_cash === null ? null : (float) $s->counted_cash, 'variance' => $s->variance === null ? null : (float) $s->variance,
        ])->all());

        return $blocks;
    }

    // ── people ──────────────────────────────────────────────────────────

    private static function people(array $c): array
    {
        $fromM = substr($c['from'], 0, 7);
        $toM   = substr($c['to'], 0, 7);
        $runs  = PayrollRun::query()->where('status', 'posted')->whereBetween('month', [$fromM, $toM])->get();
        $lines = DB::table('payroll_lines')->whereIn('run_id', $runs->pluck('id'))->where('excluded', false)->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']));
        $cost  = round((float) (clone $lines)->selectRaw('coalesce(sum(gross + employer_insurance), 0) as t')->value('t'), 2);
        $rev   = StatementService::income($c['cid'], $c['from'], $c['to'], $c['branch'])['net_revenue'];
        $comm  = round(CommissionService::earnedBetween($c['from'], $c['to'], $c['branch'] ?: null)->sum(), 2);

        $blocks = [self::kpis('summary', [
            self::kpi('headcount', Employee::query()->where('status', 'active')->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->count(), null, 'number'),
            self::kpi('payroll_cost', $cost, null, 'money'),
            self::kpi('commissions', $comm, null, 'money'),
            self::kpi('staff_ratio', AnalysisMath::percent($cost + $comm, (float) $rev), null, 'percent', true),
        ])];

        $months = array_slice(AnalysisMath::monthsIn($c['from'], $c['to']), -24);
        $byMonth = DB::table('payroll_lines as l')->join('payroll_runs as r', 'r.id', '=', 'l.run_id')->where('r.company_id', $c['cid'])->where('r.status', 'posted')->where('l.excluded', false)->whereBetween('r.month', [$fromM, $toM])
            ->when($c['branch'], fn ($q) => $q->where('l.branch_id', $c['branch']))->groupBy('r.month')->selectRaw('r.month as m, coalesce(sum(l.gross + l.employer_insurance), 0) as t')->pluck('t', 'm');
        $revs = array_map(fn ($m) => StatementService::income($c['cid'], max($m.'-01', $c['from']), min(date('Y-m-t', strtotime($m.'-01')), $c['to']), $c['branch'])['net_revenue'], $months);
        $blocks[] = ['type' => 'trend', 'key' => 'payroll_vs_revenue', 'kind' => 'money', 'labels' => $months, 'series' => [['key' => 'revenue', 'data' => $revs], ['key' => 'payroll', 'data' => array_map(fn ($m) => round((float) ($byMonth[$m] ?? 0), 2), $months)]]];

        $rows = (clone $lines)->groupBy('department')->selectRaw('department, count(distinct employee_id) as people, coalesce(sum(gross), 0) as gross, coalesce(sum(gross + employer_insurance), 0) as cost')->orderByDesc('cost')->orderBy('department')->get()
            ->map(fn ($r) => ['department' => $r->department, 'people' => (int) $r->people, 'gross' => round((float) $r->gross, 2), 'cost' => round((float) $r->cost, 2)])->all();
        $blocks[] = self::table('by_department', [['department', 'department'], ['people', 'number'], ['gross', 'money'], ['cost', 'money']], $rows);

        return $blocks;
    }

    // ── Excel: every table of a report, and its figures ─────────────────

    /**
     * The sheets of the Excel file: the figures first, then one sheet per table.
     *
     * @param  \Closure(string, array=): string  $t  wording in the language of the export
     */
    public static function sheets(array $report, \Closure $t, bool $arabic): array
    {
        $sheets = [];
        $word   = fn (array $col) => $t('an_c_'.$col['key']);
        $cell   = function ($v, string $type, array $row = []) use ($t, $arabic) {
            return match ($type) {
                'retention' => $t('an_r_'.$v),
                'mixed'   => $v === null ? '' : [round((float) $v, 1), 'n'],
                'money'   => [round((float) $v, 2), 'n'],
                'number'  => $v === null ? '' : [round((float) $v, 2), 'n'],
                'percent' => $v === null ? '' : [round((float) $v, 1), 'n'],
                'minutes', 'hours', 'days' => $v === null ? '' : [round((float) $v, 1), 'n'],
                'kind'    => $t('an_k_'.$v),
                'department' => $t('em_dep_'.$v),
                default   => (string) $v,
            };
        };

        foreach ($report['blocks'] as $b) {
            if ($b['type'] === 'kpis') {
                $rows = [[[$t('an_c_figure'), 'h'], [$t('an_c_now'), 'h'], [$t('an_c_before'), 'h'], [$t('an_c_change'), 'h']]];
                foreach ($b['items'] as $i) {
                    $rows[] = [$t('an_f_'.$i['key']), $i['value'] === null ? '' : [round((float) $i['value'], 2), 'n'], $i['prior'] === null ? '' : [round((float) $i['prior'], 2), 'n'], $i['delta'] === null ? '' : [$i['delta'], 'n']];
                }
                $sheets[] = ['name' => $t('an_b_summary'), 'rows' => $rows, 'widths' => [32, 16, 16, 12], 'rtl' => $arabic];
            } elseif ($b['type'] === 'table') {
                $rows = [array_map(fn ($c) => [$word($c), 'h'], $b['columns'])];
                foreach ($b['rows'] as $r) {
                    $rows[] = array_map(function ($c) use ($r, $cell, $arabic) {
                        if ($c['type'] === 'name') {
                            return (string) ($arabic && ! empty($r['name_ar']) ? $r['name_ar'] : ($r['name'] ?? ''));
                        }

                        return $cell($r[$c['key']] ?? null, $c['type'], $r);
                    }, $b['columns']);
                }
                $sheets[] = ['name' => $t('an_b_'.$b['key']), 'rows' => $rows, 'widths' => array_fill(0, count($b['columns']), 20), 'rtl' => $arabic];
            }
        }

        return $sheets;
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function kpis(string $key, array $items): array
    {
        return ['type' => 'kpis', 'key' => $key, 'items' => $items];
    }

    private static function kpi(string $key, $value, $prior, string $kind, bool $lessIsBetter = false): array
    {
        $v = $value === null ? null : round((float) $value, 2);
        $p = $prior === null ? null : round((float) $prior, 2);

        return ['key' => $key, 'value' => $v, 'prior' => $p, 'delta' => ($v === null || $p === null) ? null : DashboardMath::delta($v, $p), 'kind' => $kind, 'less_is_better' => $lessIsBetter];
    }

    private static function table(string $key, array $columns, array $rows): array
    {
        return ['type' => 'table', 'key' => $key, 'columns' => array_map(fn ($c) => ['key' => $c[0], 'type' => $c[1]], $columns), 'rows' => array_values($rows)];
    }

    private static function donut(string $key, string $kind, array $items): array
    {
        return ['type' => 'donut', 'key' => $key, 'kind' => $kind, 'items' => $items];
    }

    private static function accountNames(int $companyId): array
    {
        return \App\Models\Account::withoutGlobalScopes()->where('company_id', $companyId)->get(['code', 'name', 'name_ar'])->keyBy('code')->map(fn ($a) => ['name' => $a->name, 'name_ar' => $a->name_ar])->all();
    }

    /** Each day of a stretch, as 'Y-m-d'. */
    private static function daysIn(string $from, string $to): array
    {
        $out = [];
        for ($d = new \DateTimeImmutable($from); $d <= new \DateTimeImmutable($to); $d = $d->modify('+1 day')) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    /** The sales of a stretch. What was owed on day one (is_opening) was sold before the system: it is not a sale here, in any figure of these reports. */
    private static function invoiceQuery(array $c, string $from, string $to)
    {
        return Invoice::query()->where('status', 'issued')->where('is_opening', false)->whereBetween('invoice_date', [$from, $to])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->when($c['only'], fn ($q) => $q->where('doctor_id', $c['only']));
    }

    private static function invoiceStats(array $c, string $from, string $to): array
    {
        $r = self::invoiceQuery($c, $from, $to)->selectRaw('count(*) as n, coalesce(sum(coalesce(subtotal, 0) - coalesce(discount_amount, 0)), 0) as net, coalesce(sum(coalesce(discount_amount, 0)), 0) as disc, coalesce(sum(patient_share), 0) as pat, coalesce(sum(insurer_share), 0) as ins')->first();

        return ['count' => (int) $r->n, 'net' => (float) $r->net, 'discount' => (float) $r->disc, 'patient' => (float) $r->pat, 'insurer' => (float) $r->ins];
    }

    /** @return array<int, array{id: int, name: string, name_ar: ?string, invoices: int, revenue: float}> keyed by doctor */
    private static function doctorRevenue(array $c, string $from, string $to): array
    {
        $out = [];
        $rows = DB::table('invoices as i')->join('users as u', 'u.id', '=', 'i.doctor_id')->where('i.company_id', $c['cid'])->where('i.status', 'issued')->whereBetween('i.invoice_date', [$from, $to])
            ->when($c['branch'], fn ($q) => $q->where('i.branch_id', $c['branch']))->when($c['only'], fn ($q) => $q->where('i.doctor_id', $c['only']))->groupBy('i.doctor_id', 'u.name')
            ->selectRaw('i.doctor_id as id, u.name as name, count(*) as invoices, coalesce(sum(coalesce(i.subtotal, 0) - coalesce(i.discount_amount, 0)), 0) as revenue')->get();

        foreach ($rows as $r) {
            $out[(int) $r->id] = ['id' => (int) $r->id, 'name' => $r->name, 'name_ar' => null, 'invoices' => (int) $r->invoices, 'revenue' => round((float) $r->revenue, 2)];
        }

        return $out;
    }

    private static function visitQuery(array $c, string $from, string $to)
    {
        return Visit::query()->where('status', 'finished')->whereBetween('visit_date', [$from, $to])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->when($c['only'], fn ($q) => $q->where('doctor_id', $c['only']));
    }

    /** @return array{0: int, 1: int} no-shows, and (kept + no-shows) */
    private static function noShow(array $c, string $from, string $to): array
    {
        $r = Appointment::query()->whereBetween('starts_at', [$from.' 00:00:00', $to.' 23:59:59'])->whereIn('status', ['done', 'noshow'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))
            ->when($c['only'], fn ($q) => $q->where('doctor_id', $c['only']))->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [(int) ($r['noshow'] ?? 0), (int) (($r['done'] ?? 0) + ($r['noshow'] ?? 0))];
    }

    /** Average minutes from arriving to being taken in (vitals, or the consultation when there is no vitals step). */
    private static function waitAverage(array $c, string $from, string $to): ?float
    {
        return AnalysisMath::averageMinutes(QueueEntry::query()->whereBetween('queue_date', [$from, $to])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->when($c['only'], fn ($q) => $q->where('doctor_id', $c['only']))
            ->whereNotNull('arrived_at')->get(['arrived_at', 'vitals_at', 'consult_at'])->map(fn ($q) => [$q->arrived_at?->toDateTimeString(), ($q->vitals_at ?? $q->consult_at)?->toDateTimeString()])->all());
    }

    /**
     * The people who see patients. For a pinned person: the ones of their branch, and anyone else who invoiced, saw or was booked for
     * somebody there in this stretch, so the total still holds all the revenue of the branch.
     *
     * @param  array<int, int>  $also  and these, who earned something and may not be doctors any more
     */
    private static function doctorsOf(array $c, array $also = [])
    {
        $doctors = CommissionService::everEarned()->where(fn ($q) => $q->practicing()->orWhereIn('id', $also))->with('doctorProfile.leaves')->when($c['only'], fn ($q) => $q->whereKey($c['only']));

        if ($branch = Branches::pinned()) {
            $here = Invoice::query()->where('branch_id', $branch)->where('status', 'issued')->whereBetween('invoice_date', [$c['from'], $c['to']])->whereNotNull('doctor_id')->distinct()->pluck('doctor_id')
                ->concat(Visit::query()->where('branch_id', $branch)->whereBetween('visit_date', [$c['from'], $c['to']])->distinct()->pluck('doctor_id'))
                ->concat(Appointment::query()->where('branch_id', $branch)->whereBetween('starts_at', [$c['from'].' 00:00:00', $c['to'].' 23:59:59'])->distinct()->pluck('doctor_id'))->concat($also)->unique()->all();
            $doctors->where(fn ($q) => $q->where('branch_id', $branch)->orWhereIn('id', $here));
        }

        return $doctors->get();
    }

    /** Booked minutes against working minutes, per person who sees patients, over the stretch. */
    private static function utilization(array $c): array
    {
        $rows = [];
        $booked = Appointment::query()->whereBetween('starts_at', [$c['from'].' 00:00:00', $c['to'].' 23:59:59'])->whereNotIn('status', ['cancelled', 'noshow'])->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))
            ->selectRaw('doctor_id, coalesce(sum(duration_minutes), 0) as m')->groupBy('doctor_id')->pluck('m', 'doctor_id');

        foreach (self::doctorsOf($c) as $d) {
            $available = 0;
            for ($day = new \DateTimeImmutable($c['from']); $day <= new \DateTimeImmutable($c['to']); $day = $day->modify('+1 day')) {
                $available += DashboardMath::stretchMinutes(AppointmentBooking::windowsFor($d, \Illuminate\Support\Carbon::parse($day->format('Y-m-d'))));
            }
            $b = (int) ($booked[$d->id] ?? 0);
            $rows[] = ['id' => $d->id, 'name' => $d->name, 'name_ar' => null, 'booked' => $b, 'available' => $available, 'percent' => DashboardMath::utilization($b, $available)];
        }

        return $rows;
    }

    /** What patients owe on issued invoices today, the biggest first. */
    private static function owed(array $c): array
    {
        return DB::table('invoices as i')->join('patients as p', 'p.id', '=', 'i.patient_id')->where('i.company_id', $c['cid'])->where('i.status', 'issued')->whereRaw('(i.patient_share - i.paid_amount - i.credited_amount) > 0.004')
            // a pinned person collects the opening debts too (no branch), as in the invoice list
            ->when($c['branch'], fn ($q) => $q->where(fn ($w) => $w->where('i.branch_id', $c['branch'])->when(Branches::pinned(), fn ($o) => $o->orWhereNull('i.branch_id'))))->groupBy('i.patient_id', 'p.name', 'p.name_ar', 'p.code')
            ->selectRaw('p.name as name, p.name_ar as name_ar, p.code as code, count(*) as invoices, coalesce(sum(i.patient_share - i.paid_amount - i.credited_amount), 0) as owed')->orderByDesc('owed')->orderBy('name')->get()
            ->map(fn ($r) => ['name' => $r->name, 'name_ar' => $r->name_ar, 'code' => $r->code, 'invoices' => (int) $r->invoices, 'owed' => round((float) $r->owed, 2)])->all();
    }

    /** Do patients come back: of those whose first visit is in the stretch, the share who returned within 90 days and 12 months; plus the ones not seen for a year. */
    private static function retentionRows(array $c): array
    {
        $first = DB::table('visits')->where('company_id', $c['cid'])->where('status', 'finished')->when($c['branch'], fn ($q) => $q->where('branch_id', $c['branch']))->groupBy('patient_id')
            ->havingRaw('min(visit_date) between ? and ?', [$c['from'], $c['to']])->selectRaw('patient_id, min(visit_date) as first_date')->get()->pluck('first_date', 'patient_id');

        $pairs = [];
        if ($first->isNotEmpty()) {
            $all = DB::table('visits')->where('company_id', $c['cid'])->where('status', 'finished')->whereIn('patient_id', $first->keys())->when(Branches::pinned(), fn ($q, $b) => $q->where('branch_id', $b))->orderBy('visit_date')->get(['patient_id', 'visit_date'])->groupBy('patient_id');
            foreach ($first as $pid => $date) {
                $next = $all[$pid]->first(fn ($v) => $v->visit_date > $date);
                $pairs[$pid] = [$date, $next?->visit_date];
            }
        }

        $lost = DB::table('visits')->where('company_id', $c['cid'])->where('status', 'finished')->when(Branches::pinned(), fn ($q, $b) => $q->where('branch_id', $b))->groupBy('patient_id')->havingRaw('max(visit_date) < ?', [date('Y-m-d', strtotime($c['today'].' -365 days'))])->selectRaw('patient_id')->get()->count();
        $v = self::visitQuery($c, $c['from'], $c['to']);
        $per = (clone $v)->distinct()->count('patient_id');

        return [
            ['label' => 'returned_90', 'kind' => 'percent', 'value' => AnalysisMath::retention($pairs, 90)],
            ['label' => 'returned_365', 'kind' => 'percent', 'value' => AnalysisMath::retention($pairs, 365)],
            ['label' => 'visits_per_patient', 'kind' => 'number', 'value' => $per ? round((clone $v)->count() / $per, 1) : null],
            ['label' => 'lost', 'kind' => 'number', 'value' => $lost],
        ];
    }
}

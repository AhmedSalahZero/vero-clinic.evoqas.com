<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Claim;
use App\Models\CommissionStatement;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\QueueEntry;
use App\Models\User;
use App\Models\Visit;
use App\Support\Branches;
use App\Support\DashboardMath;
use App\Support\DepreciationMath;
use App\Support\QueueFlow;
use Illuminate\Support\Facades\DB;

/**
 * What each person sees when they sign in — real figures, nothing invented, each for the branch the person has chosen (or all branches).
 *
 *  · The OWNER sees the business: revenue, profit, visits, cash, what is owed to us, the trend, who and what earns, and what needs attention.
 *  · The BRANCH MANAGER sees today in the branch; the DOCTOR his own day and earnings; the FRONT DESK the queue and who has to pay;
 *    the ACCOUNTANT the position of the books and the month-end checklist.
 *  · The other roles see a short page about their own work.
 *
 * The figures of money come from the same place as the financial statements (the general ledger), so a dashboard can never disagree with them.
 */
class DashboardService
{
    private const ACTIVE_QUEUE = ['waiting', 'vitals', 'inconsult', 'billing'];

    /** @return array<string, mixed>|null */
    public static function build(User $user, string $period = 'month'): ?array
    {
        $period = $period === 'ytd' ? 'ytd' : 'month';

        $data = match ($user->role) {
            'owner'          => self::owner($user, $period),
            'branch_manager' => self::branch($user),
            'doctor'         => self::doctor($user),
            'receptionist'   => self::front($user),
            'accountant'     => self::accountant($user),
            'nurse'          => self::nurse(),
            'cashier'        => self::cashier($user),
            'lab_tech'       => self::lab(),
            'hr_officer'     => self::hr(),
            'auditor'        => self::auditor($user),
            'pharmacist'     => ['kind' => 'pharmacist'],
            default          => null,
        };

        return $data === null ? null : $data + ['attention' => AttentionService::items($user), 'today' => today()->toDateString(), 'currency' => $user->company->currency];
    }

    // ── the owner ───────────────────────────────────────────────────────

    private static function owner(User $user, string $period): array
    {
        $cid    = $user->company_id;
        $branch = Branches::current();
        $r      = DashboardMath::ranges($period, today()->toDateString());
        $cur    = StatementService::income($cid, $r['from'], $r['to'], $branch);
        $prev   = StatementService::income($cid, $r['prev_from'], $r['prev_to'], $branch);
        $names  = self::names($cid);

        $visits     = self::visits($r['from'], $r['to'], $branch);
        $visitsPrev = self::visits($r['prev_from'], $r['prev_to'], $branch);
        [$ns, $nsAll]         = self::noShow($r['from'], $r['to'], $branch);
        [$nsPrev, $nsAllPrev] = self::noShow($r['prev_from'], $r['prev_to'], $branch);

        $trend = [];
        foreach (DashboardMath::months(12, today()->format('Y-m')) as $m) {
            $inc     = StatementService::income($cid, $m.'-01', min(date('Y-m-t', strtotime($m.'-01')), today()->toDateString()), $branch);
            $trend[] = ['month' => $m, 'revenue' => $inc['net_revenue'], 'profit' => $inc['net_profit']];
        }

        $payers = Invoice::query()->where('status', 'issued')->where('is_opening', false)->whereBetween('invoice_date', [$r['from'], $r['to']])->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->selectRaw('coalesce(sum(patient_share), 0) as patient, coalesce(sum(insurer_share), 0) as insurer')->first();

        return [
            'kind' => 'owner', 'period' => $period, 'range' => $r,
            'tiles' => [
                'revenue'     => ['value' => $cur['net_revenue'], 'delta' => DashboardMath::delta($cur['net_revenue'], $prev['net_revenue'])],
                'profit'      => ['value' => $cur['net_profit'], 'margin' => $cur['net_margin'], 'delta' => DashboardMath::delta($cur['net_profit'], $prev['net_profit'])] + self::oneBranch($branch),
                'visits'      => ['value' => $visits, 'delta' => DashboardMath::delta($visits, $visitsPrev)],
                'cash'        => ['value' => round(CashBalance::ledger($cid, $branch, '1000') + CashBalance::ledger($cid, null, '1010'), 2)],
                'receivables' => ['value' => round(BooksCheck::ledger($cid, '1100') + BooksCheck::ledger($cid, '1110'), 2), 'insurers' => round(BooksCheck::ledger($cid, '1110'), 2)],
                'noshow'      => ['value' => DashboardMath::rate($ns, $nsAll), 'before' => DashboardMath::rate($nsPrev, $nsAllPrev)],
            ],
            'trend'        => $trend,
            'by_service'   => self::lines($cur['revenue']['lines'], $names),
            'top_doctors'  => self::topDoctors($r['from'], $r['to'], $branch),
            'payer_mix'    => ['patient' => round((float) $payers->patient, 2), 'insurer' => round((float) $payers->insurer, 2)],
            'money_goes'   => self::moneyGoes(array_merge($cur['cost']['lines'], $cur['opex']['lines'])),
        ];
    }

    /** The profit of one branch leaves out what the whole clinic costs: the tile says so. */
    private static function oneBranch(int $branch): array
    {
        return $branch && Branch::query()->count() > 1 ? ['one_branch' => true] : [];
    }

    // ── the branch manager: today ───────────────────────────────────────

    private static function branch(User $user): array
    {
        $branch = Branches::current();
        $today  = today();

        $appointments = self::appointmentsOf($today, $branch);
        $counts       = $appointments->countBy('status');

        $waiting  = QueueEntry::query()->today()->whereIn('status', ['waiting', 'vitals'])->when($branch, fn ($q) => $q->where('branch_id', $branch))->get();
        $waits    = $waiting->map(fn ($q) => DashboardMath::waitMinutes($q->arrived_at?->toDateTimeString(), now()->toDateTimeString()));
        $invoices = Invoice::query()->where('status', 'issued')->where('is_opening', false)->whereDate('invoice_date', $today)->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->selectRaw('coalesce(sum(coalesce(subtotal, 0) - coalesce(discount_amount, 0)), 0) as revenue')->first();
        $paid     = Payment::query()->where('status', 'posted')->where('is_opening', false)->whereIn('type', ['payment', 'advance'])->whereDate('paid_at', $today)->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->selectRaw('method, coalesce(sum(amount), 0) as total')->groupBy('method')->pluck('total', 'method');

        $doctors = [];
        foreach (self::doctorsOf($branch) as $d) {
            $available = DashboardMath::stretchMinutes(AppointmentBooking::windowsFor($d, $today));
            $booked    = (int) $appointments->where('doctor_id', $d->id)->whereNotIn('status', ['cancelled', 'noshow'])->sum('duration_minutes');
            if ($available > 0 || $booked > 0) {
                $doctors[] = ['id' => $d->id, 'name' => $d->name, 'booked' => $booked, 'available' => $available, 'percent' => DashboardMath::utilization($booked, $available)];
            }
        }

        return [
            'kind' => 'branch',
            'tiles' => [
                'appointments' => ['value' => $appointments->count(), 'done' => (int) ($counts['done'] ?? 0), 'noshow' => (int) ($counts['noshow'] ?? 0)],
                'waiting'      => ['value' => $waiting->count(), 'avg_wait' => $waits->isEmpty() ? 0 : (int) round($waits->avg())],
                'revenue'      => ['value' => round((float) $invoices->revenue, 2)],
                'collected'    => ['value' => round((float) $paid->sum(), 2), 'by_method' => $paid->map(fn ($v) => round((float) $v, 2))->all()],
                'unpaid'       => self::unpaid($branch),
            ],
            'schedule'     => self::scheduleRows($appointments->whereIn('status', ['booked', 'arrived', 'inconsult'])->take(10)),
            'utilization'  => $doctors,
        ];
    }

    // ── the doctor: my day and my earnings ──────────────────────────────

    private static function doctor(User $user): array
    {
        $today = today();
        $mine  = self::appointmentsOf($today, null)->where('doctor_id', $user->id)->whereNotIn('status', ['cancelled']);
        // who came without a booking is in the queue only: the hour is the arrival, the status is the one a booking would have
        $walkins = QueueEntry::query()->today()->where('doctor_id', $user->id)->whereNull('appointment_id')->where('status', '!=', 'left')->with(['patient:id,name,name_ar,code', 'service:id,name,name_ar'])->get();
        $rows    = collect(self::scheduleRows($mine))->concat($walkins->map(fn ($q) => [
            'id' => 'q'.$q->id, 'time' => $q->arrived_at->format('H:i'), 'minutes' => null, 'status' => QueueFlow::appointmentStatus($q->status),
            'patient' => ['name' => $q->patient?->name, 'name_ar' => $q->patient?->name_ar, 'code' => $q->patient?->code], 'doctor' => $user->name,
            'service' => $q->service ? ['name' => $q->service->name, 'name_ar' => $q->service->name_ar] : null,
        ]))->sortBy('time')->values();
        $next    = $rows->firstWhere('status', 'inconsult') ?? $rows->firstWhere('status', 'arrived') ?? $rows->firstWhere('status', 'booked');

        $consults = QueueEntry::query()->today()->where('doctor_id', $user->id)->whereNotNull('consult_at')->whereNotNull('billing_at')->get()
            ->map(fn ($q) => max(0, intdiv($q->billing_at->getTimestamp() - $q->consult_at->getTimestamp(), 60)));

        $released = Investigation::query()->where('ordered_by', $user->id)->whereNotNull('released_at')->where('released_at', '>=', now()->subDays(7))->get();

        $months   = DashboardMath::months(6, $today->format('Y-m'));
        $earnings = [];
        foreach ($months as $m) {
            $earnings[] = ['month' => $m, 'amount' => round((float) CommissionStatement::query()->where('user_id', $user->id)->where('status', 'accrued')
                ->whereBetween('period_end', [$m.'-01', date('Y-m-t', strtotime($m.'-01'))])->sum('total'), 2)];
        }

        return [
            'kind' => 'doctor',
            'tiles' => [
                'patients' => ['value' => $rows->count(), 'seen' => $rows->where('status', 'done')->count()],
                'consult'  => ['value' => $consults->isEmpty() ? null : (int) round($consults->avg())],
                'results'  => ['value' => $released->count(), 'lab' => $released->where('kind', 'lab')->count(), 'imaging' => $released->where('kind', 'rad')->count()],
                'earnings' => ['value' => end($earnings)['amount'], 'owed' => CommissionService::balance($user->id), 'waiting' => CommissionService::pending($user)['total']],
            ],
            'next'     => $next,
            'schedule' => $rows->all(),
            'earnings' => $earnings,
        ];
    }

    // ── the front desk ──────────────────────────────────────────────────

    private static function front(User $user): array
    {
        $branch = Branches::current();
        $queue  = QueueEntry::query()->today()->whereIn('status', self::ACTIVE_QUEUE)->when($branch, fn ($q) => $q->where('branch_id', $branch))->with(['patient:id,name,name_ar,code', 'doctor:id,name'])->orderBy('arrived_at')->get();

        return [
            'kind' => 'front',
            'tiles' => [
                'arrived' => ['value' => $queue->count()],
                'later'   => ['value' => Appointment::query()->where('status', 'booked')->where('starts_at', '>', now())->whereDate('starts_at', today())->when($branch, fn ($q) => $q->where('branch_id', $branch))->count()],
                'to_pay'  => ['value' => $queue->where('status', 'billing')->count()],
                'unpaid'  => self::unpaid($branch),
            ],
            'queue' => $queue->take(10)->map(fn ($q) => [
                'id' => $q->id, 'arrived' => $q->arrived_at?->format('H:i'), 'patient' => ['name' => $q->patient?->name, 'name_ar' => $q->patient?->name_ar, 'code' => $q->patient?->code],
                'doctor' => $q->doctor?->name, 'status' => $q->status, 'wait' => in_array($q->status, ['waiting', 'vitals'], true) ? DashboardMath::waitMinutes($q->arrived_at?->toDateTimeString(), now()->toDateTimeString()) : null,
            ])->values()->all(),
            'long_wait' => QueueFlow::LONG_WAIT,
        ];
    }

    // ── the accountant ──────────────────────────────────────────────────

    private static function accountant(User $user): array
    {
        $cid      = $user->company_id;
        $branch   = Branches::current();
        $today    = today();
        $previous = $today->copy()->subMonthNoOverflow()->startOfMonth();
        $ytd      = StatementService::income($cid, $today->copy()->startOfYear()->toDateString(), $today->toDateString(), $branch);

        $cash = [];
        foreach (DashboardMath::months(6, $today->format('Y-m')) as $m) {
            $end    = min(date('Y-m-t', strtotime($m.'-01')), $today->toDateString());
            $cash[] = ['month' => $m, 'amount' => round((float) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('l.company_id', $cid)->whereIn('a.code', ['1000', '1010'])->where('e.date', '<=', $end)->selectRaw('coalesce(sum(l.debit) - sum(l.credit), 0) as b')->value('b'), 2)];
        }

        $commissionsDone = CommissionService::everEarned()->get()->every(fn (User $d) => CommissionService::pending($d)['total'] < 0.005);
        $checklist = [
            ['key' => 'payroll', 'done' => PayrollRun::query()->where('month', $previous->format('Y-m'))->where('status', 'posted')->exists() || PayrollService::candidates($previous->format('Y-m'))->isEmpty()],
            ['key' => 'depreciation', 'done' => AssetService::preview(DepreciationMath::previousMonth($today->format('Y-m')))['rows'] === []],
            ['key' => 'commissions', 'done' => $commissionsDone],
            ['key' => 'shifts', 'done' => ! CashierShift::query()->where('status', 'open')->where('opened_at', '<', $today->copy()->startOfDay())->exists()],
        ];
        if ($user->company->hasFeature('insurance')) {
            $checklist[] = ['key' => 'claims', 'done' => ! Claim::query()->where('status', 'rejected')->exists()];
        }
        $checklist[] = ['key' => 'closed', 'done' => AccountingPeriods::isClosed($cid, $previous)];

        return [
            'kind' => 'accountant', 'month' => $previous->format('Y-m'),
            'tiles' => [
                'cash'        => ['value' => round(CashBalance::ledger($cid, $branch, '1000') + CashBalance::ledger($cid, null, '1010'), 2)],
                'receivables' => ['value' => round(BooksCheck::ledger($cid, '1100') + BooksCheck::ledger($cid, '1110'), 2), 'insurers' => round(BooksCheck::ledger($cid, '1110'), 2)],
                'payables'    => ['value' => round(-BooksCheck::ledger($cid, '2000'), 2)],
                'vat'         => ['value' => TaxService::vatPosition($cid, today()->toDateString())],
                'profit'      => ['value' => $ytd['net_profit']] + self::oneBranch($branch),
            ],
            'checklist' => $checklist,
            'cash_trend' => $cash,
            'recent'    => JournalEntry::query()->with('lines')->orderByDesc('id')->limit(5)->get()->map(fn ($e) => [
                'id' => $e->id, 'number' => $e->number, 'memo' => $e->memo, 'date' => $e->date->toDateString(), 'amount' => round((float) $e->lines->sum('debit'), 2),
            ])->values()->all(),
        ];
    }

    // ── the other roles: a short page about their own work ──────────────

    private static function nurse(): array
    {
        $q = QueueEntry::query()->today()->when(Branches::current(), fn ($b, $id) => $b->where('branch_id', $id));

        return ['kind' => 'nurse', 'tiles' => [
            'vitals'    => ['value' => (clone $q)->where('status', 'waiting')->count()],
            'consult'   => ['value' => (clone $q)->whereIn('status', ['vitals', 'inconsult'])->count()],
            'today'     => ['value' => (clone $q)->count()],
        ]];
    }

    private static function cashier(User $user): array
    {
        $shift = CashierShift::query()->where('cashier_id', $user->id)->where('status', 'open')->first();
        $took  = $shift ? (float) Payment::query()->where('shift_id', $shift->id)->where('status', 'posted')->whereIn('type', ['payment', 'advance'])->sum('amount') : 0.0;

        return ['kind' => 'cashier', 'tiles' => [
            'shift'   => ['value' => $shift?->number, 'since' => $shift?->opened_at?->format('H:i')],
            'took'    => ['value' => round($took, 2)],
            'to_pay'  => ['value' => QueueEntry::query()->inMyBranch()->today()->where('status', 'billing')->count()],
            'unpaid'  => self::unpaid(Branches::current()),
        ]];
    }

    private static function lab(): array
    {
        $b = Branches::current();
        $q = Investigation::query()->when($b, fn ($x) => $x->where('branch_id', $b));

        return ['kind' => 'lab', 'tiles' => [
            'waiting'  => ['value' => (clone $q)->whereNull('released_at')->count(), 'lab' => (clone $q)->whereNull('released_at')->where('kind', 'lab')->count(), 'imaging' => (clone $q)->whereNull('released_at')->where('kind', 'rad')->count()],
            'released' => ['value' => (clone $q)->whereDate('released_at', today())->count()],
            'outside'  => ['value' => (clone $q)->whereNull('released_at')->where('external', true)->count()],
        ]];
    }

    private static function hr(): array
    {
        $payroll = PayrollRun::query()->where('month', today()->copy()->subMonthNoOverflow()->format('Y-m'))->where('status', '!=', 'cancelled')->first();

        return ['kind' => 'hr', 'tiles' => [
            // the same people as the staff list: somebody without a branch is not in the list of a branch
            'people'    => ['value' => Employee::query()->when(Branches::pinned(), fn ($q, $b) => $q->where('branch_id', $b))->where('status', 'active')->count()],
            'leave'     => ['value' => LeaveRequest::query()->inMyBranch()->where('status', 'pending')->count()],
            'documents' => ['value' => EmployeeDocument::query()->whereIn('employee_id', Employee::query()->active()->when(Branches::pinned(), fn ($q, $b) => $q->where('branch_id', $b))->select('id'))->whereNotNull('expires_on')->whereDate('expires_on', '<=', today()->addDays(30))->count()],
            'payroll'   => ['value' => $payroll?->status, 'month' => today()->copy()->subMonthNoOverflow()->format('Y-m')],
        ]];
    }

    private static function auditor(User $user): array
    {
        $checks = BooksCheck::run($user->company_id);
        $list   = $checks['checks'] ?? $checks;
        $bad    = collect($list)->filter(fn ($c) => is_array($c) && array_key_exists('ok', $c) && ! $c['ok'])->count();

        return ['kind' => 'auditor', 'tiles' => ['checks' => ['value' => $bad, 'total' => collect($list)->filter(fn ($c) => is_array($c) && array_key_exists('ok', $c))->count()]]];
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function names(int $companyId): array
    {
        return Account::withoutGlobalScopes()->where('company_id', $companyId)->get(['code', 'name', 'name_ar'])->keyBy('code')->map(fn ($a) => ['name' => $a->name, 'name_ar' => $a->name_ar])->all();
    }

    /** @return array<int, array{code: string, name: ?string, name_ar: ?string, amount: float}> biggest first */
    private static function lines(array $lines, array $names): array
    {
        $rows = array_map(fn ($l) => ['code' => $l['code'], 'name' => $names[$l['code']]['name'] ?? $l['code'], 'name_ar' => $names[$l['code']]['name_ar'] ?? null, 'amount' => (float) $l['amount']], $lines);

        return DashboardMath::top($rows, 12, 'amount');
    }

    /** Where the money goes: the costs of the period grouped the way an owner thinks of them. */
    private static function moneyGoes(array $lines): array
    {
        $groups = ['commissions' => ['5100'], 'salaries' => ['5200', '5210'], 'rent' => ['5300'], 'goods' => ['5000', '5010'], 'outside_lab' => ['5020'], 'depreciation' => ['5400']];
        $known  = array_merge(...array_values($groups));
        $out    = [];

        foreach ($groups as $key => $codes) {
            $sum = array_sum(array_map(fn ($l) => in_array($l['code'], $codes, true) ? (float) $l['amount'] : 0, $lines));
            $sum > 0.004 && $out[] = ['key' => $key, 'amount' => round($sum, 2)];
        }
        $other = array_sum(array_map(fn ($l) => in_array($l['code'], $known, true) ? 0 : (float) $l['amount'], $lines));
        $other > 0.004 && $out[] = ['key' => 'other', 'amount' => round($other, 2)];

        return DashboardMath::top($out, 12, 'amount');
    }

    private static function visits(string $from, string $to, ?int $branch): int
    {
        return Visit::query()->where('status', 'finished')->whereBetween('visit_date', [$from, $to])->when($branch, fn ($q) => $q->where('branch_id', $branch))->count();
    }

    /** @return array{0: int, 1: int} no-shows and (kept + no-shows) in the stretch */
    private static function noShow(string $from, string $to, ?int $branch): array
    {
        $c = Appointment::query()->whereBetween('starts_at', [$from.' 00:00:00', $to.' 23:59:59'])->whereIn('status', ['done', 'noshow'])->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [(int) ($c['noshow'] ?? 0), (int) (($c['done'] ?? 0) + ($c['noshow'] ?? 0))];
    }

    private static function topDoctors(string $from, string $to, ?int $branch): array
    {
        return DB::table('invoices as i')->join('users as u', 'u.id', '=', 'i.doctor_id')->where('i.company_id', auth()->user()->company_id)->where('i.status', 'issued')
            ->whereBetween('i.invoice_date', [$from, $to])->when($branch, fn ($q) => $q->where('i.branch_id', $branch))->groupBy('i.doctor_id', 'u.name')
            ->selectRaw('i.doctor_id as id, u.name as name, coalesce(sum(coalesce(i.subtotal, 0) - coalesce(i.discount_amount, 0)), 0) as revenue, count(*) as invoices')->orderByDesc('revenue')->limit(6)->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'revenue' => round((float) $r->revenue, 2), 'invoices' => (int) $r->invoices])->all();
    }

    /** What patients still owe on issued invoices. @return array{value: int, amount: float} */
    private static function unpaid(?int $branch): array
    {
        $r = Invoice::query()->where('status', 'issued')->whereRaw('(patient_share - paid_amount - credited_amount) > 0.004')
            ->when(Branches::pinned() !== null, fn ($q) => $q->inMyBranch(), fn ($q) => $q->when($branch, fn ($w) => $w->where('branch_id', $branch)))   // the same rows as the invoice list
            ->selectRaw('count(*) as c, coalesce(sum(patient_share - paid_amount - credited_amount), 0) as s')->first();

        return ['value' => (int) $r->c, 'amount' => round((float) $r->s, 2)];
    }

    private static function appointmentsOf(\Illuminate\Support\Carbon $day, ?int $branch)
    {
        return Appointment::query()->whereDate('starts_at', $day)->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->with(['patient:id,name,name_ar,code', 'doctor:id,name', 'service:id,name,name_ar'])->orderBy('starts_at')->get();
    }

    private static function scheduleRows($appointments): array
    {
        return $appointments->map(fn ($a) => [
            'id' => $a->id, 'time' => $a->starts_at->format('H:i'), 'minutes' => $a->duration_minutes, 'status' => $a->status,
            'patient' => ['name' => $a->patient?->name, 'name_ar' => $a->patient?->name_ar, 'code' => $a->patient?->code], 'doctor' => $a->doctor?->name,
            'service' => $a->service ? ['name' => $a->service->name, 'name_ar' => $a->service->name_ar] : null,
        ])->values()->all();
    }

    /** People who see patients in the branch (doctors, and owners or managers who do too). */
    private static function doctorsOf(?int $branch)
    {
        return User::query()->where('is_active', true)->where(fn ($q) => $q->where('role', 'doctor')->orWhere('sees_patients', true))
            ->when($branch, fn ($q) => $q->where(fn ($w) => $w->whereNull('branch_id')->orWhere('branch_id', $branch)))->with('doctorProfile.leaves')->orderBy('name')->get();
    }
}

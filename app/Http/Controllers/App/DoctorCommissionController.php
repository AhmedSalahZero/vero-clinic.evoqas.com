<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\CommissionLine;
use App\Models\CommissionStatement;
use App\Models\DoctorContract;
use App\Models\DoctorPayment;
use App\Models\Employee;
use App\Models\Service;
use App\Models\User;
use App\Rules\Day;
use App\Services\Audit;
use App\Services\CommissionService;
use App\Services\PayablesService;
use App\Support\Branches;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Doctors & commissions: how each doctor is paid (contracts), what each has earned on the money collected, what we owe him,
 * and paying him. Everything is plain: "earned", "paid", "we owe".
 */
class DoctorCommissionController extends Controller
{
    // ── the overview ────────────────────────────────────────────────────

    public function index(Request $request): Response
    {
        $tab = $request->query('tab') === 'ct' ? 'ct' : 'st';

        $people    = CommissionService::listed();
        $ids       = $people->pluck('id');
        $contracts = DoctorContract::query()->whereIn('user_id', $ids)->with('fees')->orderByDesc('starts_on')->get()->groupBy('user_id');
        $earned    = CommissionStatement::query()->whereIn('user_id', $ids)->where('status', 'accrued')->selectRaw('user_id, sum(total) as t')->groupBy('user_id')->pluck('t', 'user_id');
        $paid      = DoctorPayment::query()->whereIn('user_id', $ids)->where('status', 'posted')->selectRaw('user_id, sum(amount) as t')->groupBy('user_id')->pluck('t', 'user_id');

        $doctors = $people->map(function (User $d) use ($contracts, $earned, $paid) {
            $mine     = $contracts->get($d->id, collect());
            $contract = $mine->first(fn (DoctorContract $c) => $c->starts_on->toDateString() <= today()->toDateString());
            $got      = round((float) $earned->get($d->id, 0), 2);
            $given    = round((float) $paid->get($d->id, 0), 2);

            return [
                'id' => $d->id, 'name' => $d->name, 'specialty' => $d->doctorProfile?->specialty, 'specialty_ar' => $d->doctorProfile?->specialty_ar, 'is_active' => (bool) $d->is_active,
                'contract' => $contract ? $this->contractRow($contract) : null,
                'earned' => $got, 'paid' => $given, 'balance' => round($got - $given, 2),
                'waiting' => $mine->isNotEmpty() ? CommissionService::pending($d)['total'] : 0.0,
            ];
        })->values();

        $month = CommissionStatement::query()->inMyBranch()->where('status', 'accrued')->whereBetween('period_end', [today()->startOfMonth()->toDateString(), today()->endOfMonth()->toDateString()]);
        $top   = (clone $month)->selectRaw('user_id, sum(total) as t')->groupBy('user_id')->orderByDesc('t')->first();

        return Inertia::render('Doctors/Index', [
            'tab'     => $tab,
            'doctors' => $doctors,
            'tiles'   => [
                'earned_month' => round((float) (clone $month)->sum('total'), 2),
                'we_owe'       => round((float) $doctors->sum(fn ($d) => max(0, $d['balance'])), 2),
                'waiting'      => round((float) $doctors->sum('waiting'), 2),
                'top'          => $top ? ['name' => User::query()->whereKey($top->user_id)->value('name') ?? '', 'amount' => round((float) $top->t, 2)] : null,
            ],
            'recent'  => CommissionStatement::query()->inMyBranch()->with('doctor:id,name')->orderByDesc('id')->limit(15)->get()->map(fn (CommissionStatement $s) => $this->statementRow($s))->values(),
            'currency' => auth()->user()->company->currency,
            'can_manage' => $this->manager(),
        ]);
    }

    /** One doctor: the terms, what is waiting, the statements, the payments. */
    public function show(User $doctor): Response
    {
        $this->mustBeDoctor($doctor);
        $user     = auth()->user();
        $contract = CommissionService::contractOn($doctor->id, today());
        [$branches, $payer] = PayablesService::cashBranches($user);
        [$receivers, $receiver] = PayablesService::cashBranches($user, $doctor->branch_id);

        return Inertia::render('Doctors/Show', [
            'doctor'   => ['id' => $doctor->id, 'name' => $doctor->name, 'specialty' => $doctor->doctorProfile?->specialty, 'specialty_ar' => $doctor->doctorProfile?->specialty_ar],
            'contract' => $contract ? $this->contractRow($contract, true) : null,
            'history'  => DoctorContract::query()->where('user_id', $doctor->id)->orderByDesc('starts_on')->get()->map(fn (DoctorContract $c) => $this->contractRow($c))->values(),
            'pending'  => CommissionService::pending($doctor),
            'statements' => CommissionStatement::query()->where('user_id', $doctor->id)->orderByDesc('id')->limit(40)->get()->map(fn (CommissionStatement $s) => $this->statementRow($s))->values(),
            'payments' => DoctorPayment::query()->where('user_id', $doctor->id)->orderByDesc('id')->limit(40)->get()->map(fn (DoctorPayment $p) => [
                'id' => $p->id, 'number' => $p->number, 'amount' => $p->amount, 'paid_from' => $p->paid_from, 'paid_on' => $p->paid_on->toDateString(), 'reference' => $p->reference,
                'status' => $p->status, 'void_reason' => $p->void_reason, 'can_void' => Branches::allows($p->branch_id),
            ])->values(),
            'balance'  => CommissionService::balance($doctor->id),
            'services' => Service::query()->where('is_active', true)->orderBy('seq')->get(['id', 'code', 'name', 'name_ar', 'category', 'price'])->all(),
            'categories' => Service::CATEGORIES,
            'default_categories' => DoctorContract::DEFAULT_CATEGORIES,
            'today'    => today()->toDateString(),
            'cash_branches' => $doctor->branch_id ? [] : $branches,                                  // a doctor without a branch is paid from the cash of one: which
            'cash_branch' => $payer,
            'receive_branches' => $receivers,                                                        // what he gives back can come into the cash of any branch
            'receive_branch' => $receiver,
            'currency' => $user->company->currency,
            'can_manage' => $this->manager(),
            'can_terms' => $this->manager() && $this->hasTerms($doctor),
            'can_payroll' => $payroll = in_array($user->role, CommissionService::SALARY_EDITORS, true),
            'payroll'  => $payroll ? $this->staffFile($doctor) : null,
        ]);
    }

    // ── contracts ───────────────────────────────────────────────────────

    public function saveContract(Request $request, User $doctor): RedirectResponse
    {
        $this->mustManage();
        $this->mustBeDoctor($doctor);
        abort_unless($this->hasTerms($doctor), 404);
        $companyId = auth()->user()->company_id;

        $data = $request->validate([
            'starts_on'        => ['required', 'date', new Day],
            'percent'          => ['nullable', 'numeric', 'between:0,100'],
            'categories'       => ['present', 'array'],
            'categories.*'     => ['string', Rule::in(Service::CATEGORIES)],
            'fixed_monthly'    => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'in_payroll'       => ['nullable', 'boolean'],
            'notes'            => ['nullable', 'string', 'max:255'],
            'fees'             => ['present', 'array', 'max:60'],
            'fees.*.service_id' => ['required', 'integer', 'distinct', Rule::exists('services', 'id')->where('company_id', $companyId)],
            'fees.*.fee'       => ['required', 'numeric', 'min:0', 'max:99999999'],
        ]);

        if (($data['percent'] ?? null) === null && ! $data['fees'] && ($data['fixed_monthly'] ?? null) === null) {
            throw ValidationException::withMessages(['percent' => __('ui.dc_terms_needed')]);
        }
        if (($data['percent'] ?? null) !== null && ! $data['categories']) {
            throw ValidationException::withMessages(['categories' => __('ui.dc_categories_needed')]);
        }

        $contract = CommissionService::saveContract($doctor, auth()->user(), [
            'starts_on' => $data['starts_on'], 'percent' => isset($data['percent']) ? (float) $data['percent'] : null, 'categories' => $data['categories'],
            'fixed_monthly' => isset($data['fixed_monthly']) ? (float) $data['fixed_monthly'] : null, 'notes' => $data['notes'] ?? null, 'fees' => $data['fees'],
            'in_payroll' => isset($data['in_payroll']) ? (bool) $data['in_payroll'] : null,
        ]);

        Audit::record('commission.contract_saved', "Saved the pay terms of {$doctor->name} from {$contract->starts_on->toDateString()}", $contract, ['percent' => $contract->percent, 'fixed' => $contract->fixed_monthly, 'in_payroll' => $contract->in_payroll]);

        return back()->with('success', __('ui.dc_contract_saved'));
    }

    // ── running, cancelling, paying ─────────────────────────────────────

    /** Add to every doctor's account what he has newly earned (or only one doctor's). */
    public function run(Request $request): RedirectResponse
    {
        $this->mustManage();
        $data = $request->validate(['doctor_id' => ['nullable', 'integer']]);

        $made = CommissionService::run(auth()->user(), $data['doctor_id'] ?? null);

        foreach ($made as $s) {
            Audit::record('commission.run', "Commission {$s->number}", $s, ['total' => $s->total]);
        }

        return back()->with('success', $made ? __('ui.dc_run_done', ['n' => count($made)]) : __('ui.dc_run_nothing'));
    }

    public function statement(CommissionStatement $statement): Response
    {
        $statement->load(['doctor:id,name', 'lines.invoice:id,number,branch_id,patient_id', 'lines.patient:id,code,name,name_ar']);
        $company = auth()->user()->company;

        return Inertia::render('Doctors/Statement', [
            's' => [
                'id' => $statement->id, 'number' => $statement->number, 'status' => $statement->status, 'period_start' => $statement->period_start?->toDateString(), 'period_end' => $statement->period_end->toDateString(),
                'base_total' => $statement->base_total, 'total' => $statement->total, 'cancel_reason' => $statement->cancel_reason,
                'doctor' => ['id' => $statement->user_id, 'name' => $statement->doctor?->name],
                'lines' => $statement->lines->map(fn (CommissionLine $l) => [
                    'id' => $l->id, 'invoice_id' => $l->invoice_id, 'can_open' => Branches::allows($l->invoice?->branch_id), 'number' => $l->invoice?->number, 'date' => $l->invoice_date->toDateString(),
                    'patient' => ['id' => $l->patient_id, 'code' => $l->patient?->code, 'name' => $l->patient?->name, 'name_ar' => $l->patient?->name_ar],
                    'base' => $l->base, 'commission' => $l->commission,
                ])->values(),
            ],
            'cancel_problem' => CommissionService::cancelProblem($statement),
            'clinic'  => ['name' => $company->name, 'name_ar' => $company->name_ar, 'phone' => $company->phone],
            'currency' => $company->currency,
            'can_manage' => $this->manager(),
            'can_cancel' => Branches::allows($statement->branch_id),
            'can_invoices' => \App\Support\Navigation::allows(auth()->user(), 'invoices'),
        ]);
    }

    public function cancel(Request $request, CommissionStatement $statement): RedirectResponse
    {
        $this->mustManage();
        Branches::assertAllows($statement->branch_id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        CommissionService::cancel($statement, auth()->user(), $data['reason']);
        Audit::record('commission.cancelled', "Cancelled {$statement->number}", $statement, ['reason' => $data['reason']]);

        return back()->with('success', __('ui.dc_cancelled'));
    }

    public function pay(Request $request, User $doctor): RedirectResponse
    {
        $this->mustManage();
        $this->mustBeDoctor($doctor);

        $data = $request->validate([
            'amount'    => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'paid_from' => ['required', Rule::in(['cash', 'bank'])],
            'paid_on'   => ['required', 'date', new Day(Day::MONEY)],
            'reference' => ['nullable', 'string', 'max:255'],
            'cash_branch_id' => ['nullable', 'integer', ...Branches::rule($doctor->company_id)],
        ]);

        $payment = CommissionService::pay($doctor, auth()->user(), $data);
        Audit::record('commission.paid', "Paid {$doctor->name} {$payment->amount}", $payment, ['number' => $payment->number, 'amount' => $payment->amount]);

        return back()->with('success', __('ui.dc_paid', ['number' => $payment->number]));
    }

    /** Record money the doctor gave back. */
    public function receive(Request $request, User $doctor): RedirectResponse
    {
        $this->mustManage();
        $this->mustBeDoctor($doctor);

        $data = $request->validate([
            'amount'      => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'received_in' => ['required', Rule::in(['cash', 'bank'])],
            'received_on' => ['required', 'date', new Day(Day::MONEY)],
            'reference'   => ['nullable', 'string', 'max:255'],
            'cash_branch_id' => ['nullable', 'integer', ...Branches::rule($doctor->company_id)],
        ]);

        $payment = CommissionService::receiveBack($doctor, auth()->user(), $data);
        Audit::record('commission.received', "Received ".-$payment->amount." from {$doctor->name}", $payment, ['number' => $payment->number, 'amount' => -$payment->amount]);

        return back()->with('success', __('ui.dc_received', ['number' => $payment->number]));
    }

    public function voidPayment(Request $request, DoctorPayment $payment): RedirectResponse
    {
        $this->mustManage();
        Branches::assertAllows($payment->branch_id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        CommissionService::voidPayment($payment, auth()->user(), $data['reason']);
        Audit::record('commission.payment_voided', "Voided {$payment->number}", $payment, ['reason' => $data['reason']]);

        return back()->with('success', __('ui.dc_payment_voided'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function manager(): bool
    {
        return in_array(auth()->user()->role, CommissionService::MANAGERS, true);
    }

    private function mustManage(): void
    {
        abort_unless($this->manager(), 403, __('errors.forbidden'));
    }

    /** Whose terms can still be changed. Somebody who is only owed from before is paid, and gets no new terms. */
    private function hasTerms(User $doctor): bool
    {
        return $doctor->isPracticing() || CommissionService::stillInSalary($doctor);
    }

    /** The page of somebody who earned commission stays open after he is paid, so that a wrong payment can be voided. */
    private function mustBeDoctor(User $doctor): void
    {
        abort_unless($doctor->company_id === auth()->user()->company_id && ($this->hasTerms($doctor)
            || CommissionStatement::query()->where('user_id', $doctor->id)->exists() || CommissionService::unsettled($doctor)), 404);
        abort_unless(Branches::pinned() === null || $doctor->branch_id === Branches::pinned(), 404);
    }

    /** What Payroll already pays this doctor every month next to his salary. */
    private function staffFile(User $doctor): array
    {
        $file = Employee::query()->where('user_id', $doctor->id)->first();

        return [
            'linked'     => $file !== null,
            'allowances' => $file ? $file->payItems()->where('kind', 'allowance')->get()->map(fn ($i) => ['name' => $i->name, 'name_ar' => $i->name_ar, 'amount' => $i->amount])->values()->all() : [],
        ];
    }

    private function contractRow(DoctorContract $c, bool $withFees = false): array
    {
        $fees = $c->fees;

        return [
            'id' => $c->id, 'starts_on' => $c->starts_on->toDateString(), 'percent' => $c->percent, 'categories' => (array) $c->categories, 'fixed_monthly' => $c->fixed_monthly, 'in_payroll' => (bool) $c->in_payroll,
            'notes' => $c->notes, 'fees_count' => $fees->count(),
            'fees' => $withFees ? $fees->map(fn ($f) => ['service_id' => $f->service_id, 'fee' => $f->fee])->values()->all() : [],
        ];
    }

    private function statementRow(CommissionStatement $s): array
    {
        return [
            'id' => $s->id, 'number' => $s->number, 'status' => $s->status, 'period_end' => $s->period_end->toDateString(), 'period_start' => $s->period_start?->toDateString(),
            'total' => $s->total, 'doctor' => ['id' => $s->user_id, 'name' => $s->doctor?->name],
        ];
    }
}

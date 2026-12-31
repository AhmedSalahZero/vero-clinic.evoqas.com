<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Rules\Day;
use App\Services\Audit;
use App\Services\PayablesService;
use App\Services\PayrollService;
use App\Support\Branches;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Payroll: prepare the month, review and adjust, put it in the books, pay the salaries, print the payslips.
 * Preparing: owner, HR officer, accountant. Posting, paying, cancelling and the pay rules: owner and accountant.
 */
class PayrollController extends Controller
{
    public function index(): Response
    {
        $user    = auth()->user();
        $company = $user->company;
        $first   = today()->day <= 10 ? today()->subMonthNoOverflow()->format('Y-m') : today()->format('Y-m');

        return Inertia::render('Payroll/Index', [
            'runs'     => PayrollRun::query()->orderByDesc('month')->orderByDesc('id')->limit(36)->withSum('lines', 'paid_amount')->withCount(['lines as people_count' => fn ($q) => $q->where('excluded', false)])->get()->map(fn (PayrollRun $r) => $this->runRow($r))->values(),
            'rules'    => PayrollService::rules($company),
            'suggest'  => $first,
            'this_month' => today()->format('Y-m'),
            'currency' => $company->currency,
            'can_prepare' => $this->mayPrepare(),
            'can_rules'   => in_array($user->role, PayrollService::RULE_EDITORS, true),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->must(PayrollService::PREPARERS);
        $data = $request->validate(['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);

        $run = PayrollService::prepare(auth()->user(), $data['month']);
        Audit::record('payroll.prepared', "Prepared payroll {$run->number} for {$run->month}", $run, ['month' => $run->month]);

        return redirect()->route('payroll.show', $run)->with('success', __('ui.pr_prepared', ['number' => $run->number]));
    }

    public function rules(Request $request): RedirectResponse
    {
        $this->must(PayrollService::RULE_EDITORS);
        $data = $request->validate([
            'employee_percent'    => ['required', 'numeric', 'between:0,50'],
            'employer_percent'    => ['required', 'numeric', 'between:0,50'],
            'divisor'             => ['required', 'numeric', 'between:20,31'],
            'hours_per_day'       => ['required', 'numeric', 'between:1,24'],
            'overtime_multiplier' => ['required', 'numeric', 'between:1,5'],
            'deduct_late'         => ['nullable', 'boolean'],
        ]);
        $data['deduct_late'] = (bool) ($data['deduct_late'] ?? false);

        PayrollService::saveRules(auth()->user()->company, $data);
        Audit::record('payroll.rules', 'Changed the payroll rules', null, $data);

        return back()->with('success', __('ui.pr_rules_saved'));
    }

    public function show(PayrollRun $run): Response
    {
        $user  = auth()->user();
        $lines = $run->lines()->get();
        $live  = $lines->where('excluded', false);
        [$open, $payer] = PayablesService::cashBranches($user);

        return Inertia::render('Payroll/Show', [
            'run'   => $this->runRow($run->loadSum('lines', 'paid_amount')->loadCount(['lines as people_count' => fn ($q) => $q->where('excluded', false)])) + ['rules' => $run->rules, 'entry_count' => count((array) $run->entry_ids), 'cancel_reason' => $run->cancel_reason, 'posted_at' => $run->posted_at?->format('Y-m-d H:i'), 'entry_date' => PayrollService::entryDate($run)],
            'lines' => $lines->map(fn (PayrollLine $l) => $this->lineRow($l))->values(),
            'departments' => $live->groupBy('department')->map(fn ($g, $d) => ['department' => $d, 'people' => $g->count(), 'gross' => round($g->sum('gross'), 2), 'net' => round($g->sum('net'), 2), 'cost' => round($g->sum('gross') + $g->sum('employer_insurance'), 2)])->values(),
            'payments' => $run->payments()->get()->map(fn (PayrollPayment $p) => [
                'id' => $p->id, 'number' => $p->number, 'amount' => $p->amount, 'paid_from' => $p->paid_from, 'paid_on' => $p->paid_on->toDateString(), 'reference' => $p->reference, 'status' => $p->status,
            ])->values(),
            'today' => today()->toDateString(),
            'currency' => $user->company->currency,
            // somebody without a branch is paid from the cash of one: which
            'cash_branches' => $live->contains(fn (PayrollLine $l) => $l->branch_id === null && $l->remaining() > 0.004) ? $open : [],
            'cash_branch' => $payer,
            'can_prepare' => $this->mayPrepare(),
            'can_post' => in_array($user->role, PayrollService::POSTERS, true),
        ]);
    }

    public function updateLine(Request $request, PayrollRun $run, PayrollLine $line): RedirectResponse
    {
        $this->must(PayrollService::PREPARERS);
        abort_unless($line->run_id === $run->id, 404);

        $data = $request->validate([
            'bonus'           => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'other_deduction' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'income_tax'      => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'note'            => ['nullable', 'string', 'max:255'],
            'excluded'        => ['nullable', 'boolean'],
        ]);

        $adj = [];
        foreach (['bonus', 'other_deduction'] as $k) {
            if (array_key_exists($k, $data)) {
                $adj[$k] = (float) ($data[$k] ?? 0);
            }
        }
        if ($request->has('income_tax')) {
            $adj['income_tax'] = $data['income_tax'] === null ? null : (float) $data['income_tax'];
        }
        if (array_key_exists('note', $data)) {
            $adj['note'] = $data['note'];
        }
        if (array_key_exists('excluded', $data)) {
            $adj['excluded'] = (bool) $data['excluded'];
        }

        PayrollService::updateLine($run, $line, $adj);
        Audit::record('payroll.line_changed', "Changed {$line->employee_code} in payroll {$run->number}", $run, ['employee' => $line->employee_code] + $adj);

        return back()->with('success', __('ui.pr_line_saved'));
    }

    public function recalculate(PayrollRun $run): RedirectResponse
    {
        $this->must(PayrollService::PREPARERS);

        PayrollService::recalculate($run);
        Audit::record('payroll.recalculated', "Recalculated payroll {$run->number}", $run);

        return back()->with('success', __('ui.pr_recalculated'));
    }

    public function post(PayrollRun $run): RedirectResponse
    {
        $this->must(PayrollService::POSTERS);

        $run = PayrollService::post($run, auth()->user());
        Audit::record('payroll.posted', "Posted payroll {$run->number}", $run, ['net' => $run->net, 'gross' => $run->gross, 'entries' => count((array) $run->entry_ids)]);

        return back()->with('success', __('ui.pr_posted'));
    }

    public function cancel(Request $request, PayrollRun $run): RedirectResponse
    {
        $this->must(PayrollService::POSTERS);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        PayrollService::cancel($run, auth()->user(), $data['reason']);
        Audit::record('payroll.cancelled', "Cancelled payroll {$run->number}", $run, ['reason' => $data['reason']]);

        return back()->with('success', __('ui.pr_cancelled'));
    }

    public function pay(Request $request, PayrollRun $run): RedirectResponse
    {
        $this->must(PayrollService::POSTERS);
        $data = $request->validate([
            'paid_from' => ['required', Rule::in(['cash', 'bank'])],
            'paid_on'   => ['required', 'date', new Day(Day::MONEY)],
            'reference' => ['nullable', 'string', 'max:255'],
            'cash_branch_id' => ['nullable', 'integer', ...Branches::rule($run->company_id)],
            'line_ids'  => ['nullable', 'array'],
            'line_ids.*' => ['integer', Rule::exists('payroll_lines', 'id')->where('run_id', $run->id)],
        ]);

        $payments = PayrollService::pay($run, auth()->user(), $data, $data['line_ids'] ?? null);
        foreach ($payments as $p) {
            Audit::record('payroll.paid', "Salaries paid {$p->number}", $p, ['amount' => $p->amount, 'from' => $p->paid_from]);
        }

        return back()->with('success', __('ui.pr_paid', ['n' => count($payments), 'total' => number_format(collect($payments)->sum('amount'), 2)]));
    }

    public function voidPayment(Request $request, PayrollPayment $payment): RedirectResponse
    {
        $this->must(PayrollService::POSTERS);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        PayrollService::voidPayment($payment, auth()->user(), $data['reason']);
        Audit::record('payroll.payment_voided', "Voided {$payment->number}", $payment, ['reason' => $data['reason']]);

        return back()->with('success', __('ui.pr_payment_voided'));
    }

    /** The payslips of a posted month: all of them, or one person's (?line=). */
    public function slips(Request $request, PayrollRun $run): Response
    {
        $this->must(PayrollService::PREPARERS);
        abort_if($run->isDraft() || $run->status === 'cancelled', 404);

        $company = auth()->user()->company;
        $lines   = $run->lines()->where('excluded', false)->when($request->query('line'), fn ($q, $id) => $q->whereKey((int) $id))->get();
        abort_if($lines->isEmpty(), 404);

        return Inertia::render('Payroll/Slips', [
            'run'    => ['id' => $run->id, 'number' => $run->number, 'month' => $run->month],
            'slips'  => $lines->map(fn (PayrollLine $l) => $this->lineRow($l) + ['items' => $l->items ?? ['allowances' => [], 'deductions' => []]])->values(),
            'clinic' => ['name' => $company->name, 'name_ar' => $company->name_ar, 'phone' => $company->phone],
            'currency' => $company->currency,
        ]);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function mayPrepare(): bool
    {
        return in_array(auth()->user()->role, PayrollService::PREPARERS, true);
    }

    private function must(array $roles): void
    {
        abort_unless(in_array(auth()->user()->role, $roles, true), 403, __('errors.forbidden'));
    }

    private function runRow(PayrollRun $r): array
    {
        return [
            'id' => $r->id, 'number' => $r->number, 'month' => $r->month, 'status' => $r->status, 'gross' => $r->gross, 'employee_insurance' => $r->employee_insurance, 'employer_insurance' => $r->employer_insurance,
            'income_tax' => $r->income_tax, 'other_deductions' => $r->other_deductions, 'net' => $r->net, 'employer_cost' => $r->employer_cost,
            'paid' => round((float) $r->lines_sum_paid_amount, 2), 'people' => (int) $r->people_count,
        ];
    }

    private function lineRow(PayrollLine $l): array
    {
        return [
            'id' => $l->id, 'employee_id' => $l->employee_id, 'code' => $l->employee_code, 'name' => $l->employee_name, 'name_ar' => $l->employee_name_ar, 'job_title' => $l->job_title, 'job_title_ar' => $l->job_title_ar,
            'department' => $l->department, 'excluded' => $l->excluded, 'employed_days' => $l->employed_days, 'month_days' => $l->month_days,
            'basic' => $l->basic, 'allowances' => $l->allowances, 'overtime_pay' => $l->overtime_pay, 'bonus' => $l->bonus, 'absence_deduction' => $l->absence_deduction, 'late_deduction' => $l->late_deduction,
            'gross' => $l->gross, 'employee_insurance' => $l->employee_insurance, 'employer_insurance' => $l->employer_insurance, 'income_tax' => $l->income_tax, 'tax_edited' => $l->tax_edited,
            'fixed_deductions' => $l->fixed_deductions, 'other_deduction' => $l->other_deduction, 'net' => $l->net, 'absent_days' => $l->absent_days, 'unpaid_days' => $l->unpaid_days,
            'late_minutes' => $l->late_minutes, 'overtime_hours' => $l->overtime_hours, 'note' => $l->note, 'paid_amount' => $l->paid_amount, 'remaining' => $l->remaining(),
        ];
    }
}

<?php

namespace App\Services;

use App\Models\Company;
use App\Models\DoctorContract;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollPaymentLine;
use App\Models\PayrollRun;
use App\Models\User;
use App\Support\LeaveMath;
use App\Support\Numbering;
use App\Support\OneAtATime;
use App\Support\PayrollMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payroll, in three plain steps: PREPARE the month (everyone's pay worked out from the salary file and the attendance), REVIEW and adjust
 * (a bonus, a deduction, the tax, someone left out), then POST — which puts one entry per branch in the books — and PAY.
 *
 *  · A posted run is never edited. A mistake is cancelled (the entries are reversed) as long as no salary has been paid, and prepared again.
 *  · The rates (insurance percentages, days in a month, overtime, late time) are the clinic's own and are kept on each run as they were.
 *  · A person without a branch is a cost of the whole clinic, of no single branch.
 *  · Salaries are paid per branch, out of that branch's cash or the bank; never more than the person is owed, never more cash than there is.
 */
class PayrollService
{
    /** Who prepares and adjusts a month. */
    public const PREPARERS = ['owner', 'hr_officer', 'accountant'];

    /** Who puts it in the books, pays, cancels. */
    public const POSTERS = ['owner', 'accountant'];

    /** Who sets the insurance percentages and the pay rules. */
    public const RULE_EDITORS = ['owner', 'accountant'];

    // ── the clinic's pay rules (kept in its settings) ───────────────────

    public static function rules(Company $company): array
    {
        return [
            'employee_percent'    => (float) $company->setting('payroll_insurance_employee', 0),
            'employer_percent'    => (float) $company->setting('payroll_insurance_employer', 0),
            'divisor'             => (float) $company->setting('payroll_day_divisor', 30),
            'hours_per_day'       => (float) $company->setting('payroll_hours_per_day', 8),
            'overtime_multiplier' => (float) $company->setting('payroll_overtime_multiplier', 1.5),
            'deduct_late'         => (bool) $company->setting('payroll_deduct_late', false),
        ];
    }

    public static function saveRules(Company $company, array $d): void
    {
        $company->update(['settings' => array_replace($company->settings ?? [], [
            'payroll_insurance_employee' => (float) $d['employee_percent'], 'payroll_insurance_employer' => (float) $d['employer_percent'], 'payroll_day_divisor' => (float) $d['divisor'],
            'payroll_hours_per_day' => (float) $d['hours_per_day'], 'payroll_overtime_multiplier' => (float) $d['overtime_multiplier'], 'payroll_deduct_late' => (bool) $d['deduct_late'],
        ])]);
    }

    // ── preparing ───────────────────────────────────────────────────────

    /** Everyone who was with the clinic at some time in the month. */
    public static function candidates(string $month)
    {
        $first = Carbon::parse($month.'-01')->toDateString();
        $last  = Carbon::parse($month.'-01')->endOfMonth()->toDateString();

        return Employee::query()->with('payItems')->whereDate('join_date', '<=', $last)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $first))->orderBy('name')->get()
            ->filter(fn (Employee $e) => $e->stretches($first, $last) !== [])->values();
    }

    public static function prepare(User $by, string $month): PayrollRun
    {
        $first = Carbon::parse($month.'-01')->startOfDay();

        if ($first->greaterThan(today())) {
            throw ValidationException::withMessages(['month' => __('ui.pr_future_month')]);
        }

        return DB::transaction(function () use ($by, $month, $first) {
            $company = Company::query()->whereKey($by->company_id)->lockForUpdate()->firstOrFail();

            if ($made = PayrollRun::query()->where('month', $month)->where('status', '!=', 'cancelled')->first()) {
                throw ValidationException::withMessages(['month' => __($made->isDraft() ? 'ui.pr_month_draft' : 'ui.pr_month_exists', ['month' => $month])]);
            }

            $people = self::candidates($month);
            if ($people->isEmpty()) {
                throw ValidationException::withMessages(['month' => __('ui.pr_nobody')]);
            }

            $rules = self::rules($company);
            $run   = PayrollRun::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'month' => $month, 'status' => 'draft', 'rules' => $rules, 'created_by' => $by->id,
            ] + self::nextNumber(PayrollRun::class, 'PR', $company->id, $first));

            foreach ($people as $e) {
                PayrollLine::withoutGlobalScopes()->create(['company_id' => $company->id, 'run_id' => $run->id] + self::lineFor($e, $month, $rules, $company));
            }

            return self::refreshTotals($run);
        });
    }

    /** Work everything out again from the salary file and the attendance. What a person typed (bonus, deduction, tax, note, left out) is kept. Draft only. */
    public static function recalculate(PayrollRun $run): PayrollRun
    {
        return OneAtATime::run($run->company_id, function () use ($run) {
            $run     = PayrollRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            self::assertDraft($run);
            $company = Company::query()->findOrFail($run->company_id);
            $rules   = self::rules($company);
            $run->update(['rules' => $rules]);

            $people = self::candidates($run->month);
            $have   = PayrollLine::query()->where('run_id', $run->id)->get()->keyBy('employee_id');

            foreach ($people as $e) {
                $old  = $have->get($e->id);
                $adj  = $old ? ['bonus' => $old->bonus, 'other_deduction' => $old->other_deduction, 'income_tax' => $old->tax_edited ? $old->income_tax : null, 'note' => $old->note, 'excluded' => $old->excluded] : [];
                $attr = self::lineFor($e, $run->month, $rules, $company, $adj);

                $old ? $old->update($attr) : PayrollLine::withoutGlobalScopes()->create(['company_id' => $run->company_id, 'run_id' => $run->id] + $attr);
            }

            PayrollLine::query()->where('run_id', $run->id)->whereNotIn('employee_id', $people->pluck('id'))->delete();

            return self::refreshTotals($run);
        });
    }

    /**
     * Change one person's month: a bonus, a deduction for this month, the tax (null = his usual), a note, or leave him out. Draft only.
     *
     * @param  array{bonus?: float, other_deduction?: float, income_tax?: ?float, note?: ?string, excluded?: bool}  $d
     */
    public static function updateLine(PayrollRun $run, PayrollLine $line, array $d): PayrollLine
    {
        return OneAtATime::run($run->company_id, function () use ($run, $line, $d) {
            $run  = PayrollRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $line = PayrollLine::withoutGlobalScopes()->whereKey($line->id)->firstOrFail();
            self::assertDraft($run);

            $company = Company::query()->findOrFail($run->company_id);
            $adj = [
                'bonus' => $d['bonus'] ?? $line->bonus, 'other_deduction' => $d['other_deduction'] ?? $line->other_deduction,
                'income_tax' => array_key_exists('income_tax', $d) ? $d['income_tax'] : ($line->tax_edited ? $line->income_tax : null),
                'note' => array_key_exists('note', $d) ? $d['note'] : $line->note, 'excluded' => $d['excluded'] ?? $line->excluded,
            ];

            $line->update(self::lineFor(Employee::query()->with('payItems')->findOrFail($line->employee_id), $run->month, $run->rules, $company, $adj));
            self::refreshTotals($run);

            return $line->refresh();
        });
    }

    /** All the figures of one person for the month. */
    public static function lineFor(Employee $e, string $month, array $rules, Company $company, array $adj = []): array
    {
        $first = Carbon::parse($month.'-01')->startOfDay();
        $last  = $first->copy()->endOfMonth()->startOfDay();
        $here  = $e->stretches($first->toDateString(), $last->toDateString());

        $employed = (int) collect($here)->sum(fn ($s) => Carbon::parse($s['from'])->diffInDays(Carbon::parse($s['to'])) + 1);
        $att      = AttendanceService::month($company, [$e], $month)[0]['totals'];
        $unpaid   = (int) collect($here)->sum(fn ($s) => self::unpaidLeaveDays($e, Carbon::parse($s['from']), Carbon::parse($s['to']), $company));
        $monthly  = self::monthlyAmount($e, $here, (int) $first->daysInMonth);

        $allow = $e->payItems->where('kind', 'allowance');
        $deduct = $e->payItems->where('kind', 'deduction');
        $tax   = array_key_exists('income_tax', $adj) && $adj['income_tax'] !== null ? (float) $adj['income_tax'] : (float) $e->monthly_income_tax;
        $excluded = (bool) ($adj['excluded'] ?? false);

        $math = PayrollMath::line([
            'basic' => (float) $e->basic_salary, 'allowances' => (float) $allow->sum('amount'), 'monthly' => $monthly, 'fixed_deductions' => (float) $deduct->sum('amount'),
            'insured' => (bool) $e->insured, 'insurance_base' => $e->insurance_salary !== null ? (float) $e->insurance_salary : null,
            'employee_percent' => $rules['employee_percent'], 'employer_percent' => $rules['employer_percent'], 'income_tax' => $tax,
            'bonus' => (float) ($adj['bonus'] ?? 0), 'other_deduction' => (float) ($adj['other_deduction'] ?? 0),
            'absent_days' => (float) $att['absent'], 'unpaid_days' => (float) $unpaid, 'late_minutes' => (int) $att['late_minutes'], 'overtime_hours' => (float) $att['overtime_hours'],
            'employed_days' => $employed, 'month_days' => (int) $first->daysInMonth, 'divisor' => $rules['divisor'], 'hours_per_day' => $rules['hours_per_day'],
            'overtime_multiplier' => $rules['overtime_multiplier'], 'deduct_late' => $rules['deduct_late'],
        ]);

        $money = ['basic', 'allowances', 'overtime_pay', 'bonus', 'absence_deduction', 'late_deduction', 'gross', 'employee_insurance', 'employer_insurance', 'income_tax', 'fixed_deductions', 'other_deduction', 'net'];

        return [
            'employee_id' => $e->id, 'branch_id' => $e->branch_id, 'department' => $e->department, 'employee_name' => $e->name, 'employee_name_ar' => $e->name_ar, 'employee_code' => $e->code,
            'job_title' => $e->job_title, 'job_title_ar' => $e->job_title_ar, 'excluded' => $excluded, 'employed_days' => $employed, 'month_days' => (int) $first->daysInMonth,
            'absent_days' => (float) $att['absent'], 'unpaid_days' => (float) $unpaid, 'late_minutes' => (int) $att['late_minutes'], 'overtime_hours' => (float) $att['overtime_hours'],
            'tax_edited' => array_key_exists('income_tax', $adj) && $adj['income_tax'] !== null, 'note' => $adj['note'] ?? null,
            'items' => [
                'allowances' => $allow->map(fn ($i) => ['name' => $i->name, 'name_ar' => $i->name_ar, 'amount' => $i->amount])->values()
                    ->when($monthly > 0, fn ($c) => $c->push(['name' => __('ui.pr_monthly_amount', [], 'en'), 'name_ar' => __('ui.pr_monthly_amount', [], 'ar'), 'amount' => $monthly, 'earned' => true]))->all(),
                'deductions' => $deduct->map(fn ($i) => ['name' => $i->name, 'name_ar' => $i->name_ar, 'amount' => $i->amount])->values()->all(),
            ],
        ] + ($excluded ? array_fill_keys($money, 0.0) : array_intersect_key($math, array_flip($money)));
    }

    /** A doctor's fixed monthly amount, when his terms add it to the salary: the terms in force on each day he was with the clinic count for that day. */
    private static function monthlyAmount(Employee $e, array $here, int $monthDays): float
    {
        if (! $e->user_id || ! $here) {
            return 0.0;
        }

        $terms = DoctorContract::query()->where('user_id', $e->user_id)->whereDate('starts_on', '<=', end($here)['to'])->orderByDesc('starts_on')->get();
        $days  = [];
        foreach ($here as $s) {
            for ($d = $s['from']; $d <= $s['to']; $d = Carbon::parse($d)->addDay()->toDateString()) {
                $id = $terms->first(fn (DoctorContract $c) => $c->starts_on->toDateString() <= $d)?->id;
                $days[$id] = ($days[$id] ?? 0) + 1;
            }
        }

        return round($terms->where('in_payroll', true)->sum(fn (DoctorContract $c) => round((float) $c->fixed_monthly * ($days[$c->id] ?? 0) / $monthDays, 2)), 2);
    }

    /** Approved unpaid leave, in working days, between two days. */
    private static function unpaidLeaveDays(Employee $e, Carbon $first, Carbon $last, Company $company): int
    {
        $p = LeaveService::policy($company);

        return (int) LeaveRequest::query()->where('employee_id', $e->id)->where('type', 'unpaid')->where('status', 'approved')
            ->whereDate('starts_on', '<=', $last->toDateString())->whereDate('ends_on', '>=', $first->toDateString())->get()
            ->sum(fn (LeaveRequest $l) => LeaveMath::workingDays(max($l->starts_on->toDateString(), $first->toDateString()), min($l->ends_on->toDateString(), $last->toDateString()), $p['weekly_off'], LeaveService::holidayDates($p)));
    }

    public static function refreshTotals(PayrollRun $run): PayrollRun
    {
        $lines = PayrollLine::query()->where('run_id', $run->id)->where('excluded', false)->get();

        $run->update([
            'gross' => round($lines->sum('gross'), 2), 'employee_insurance' => round($lines->sum('employee_insurance'), 2), 'employer_insurance' => round($lines->sum('employer_insurance'), 2),
            'income_tax' => round($lines->sum('income_tax'), 2), 'other_deductions' => round($lines->sum('fixed_deductions') + $lines->sum('other_deduction'), 2),
            'net' => round($lines->sum('net'), 2), 'employer_cost' => round($lines->sum('gross') + $lines->sum('employer_insurance'), 2),
        ]);

        return $run->refresh();
    }

    // ── putting it in the books ─────────────────────────────────────────

    public static function post(PayrollRun $run, User $by): PayrollRun
    {
        return DB::transaction(function () use ($run, $by) {
            Company::query()->whereKey($run->company_id)->lockForUpdate()->first();
            $run = PayrollRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            self::assertDraft($run);

            $first = Carbon::parse($run->month.'-01');
            if ($first->greaterThan(today())) {
                throw ValidationException::withMessages(['month' => __('ui.pr_future_month')]);
            }

            $lines = PayrollLine::withoutGlobalScopes()->where('run_id', $run->id)->where('excluded', false)->get();
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['lines' => __('ui.pr_nobody_to_pay')]);
            }

            $negative = $lines->filter(fn ($l) => $l->net < 0);
            if ($negative->isNotEmpty()) {
                throw ValidationException::withMessages(['lines' => __('ui.pr_negative', ['names' => $negative->pluck('employee_name')->implode(', ')])]);
            }

            $date    = $first->copy()->endOfMonth()->startOfDay()->min(today());
            $entries = [];

            // a person without a branch is a cost of the whole clinic: an entry without a branch
            foreach ($lines->groupBy(fn ($l) => $l->branch_id ?: 0) as $branchId => $group) {
                $t = [
                    'gross' => round($group->sum('gross'), 2), 'employer_insurance' => round($group->sum('employer_insurance'), 2), 'employee_insurance' => round($group->sum('employee_insurance'), 2),
                    'income_tax' => round($group->sum('income_tax'), 2), 'deductions' => round($group->sum('fixed_deductions') + $group->sum('other_deduction'), 2), 'net' => round($group->sum('net'), 2),
                ];
                $entryLines = \App\Support\PayrollMath::entryLines($t);

                if ($entryLines) {
                    $entries[] = JournalService::post($run->company_id, $date, "Payroll {$run->number} — {$run->month}", $entryLines, $run, (int) $branchId ?: null, $by->id, 'month')->id;
                }
            }

            $run->update(['status' => 'posted', 'entry_ids' => $entries, 'posted_at' => now(), 'posted_by' => $by->id]);

            return $run->refresh();
        });
    }

    /**
     * Take a month back. One being prepared has nothing in the books. One in the books is reversed, only while no salary has been paid.
     * The month can be made again and goes back to its own date, so what is taken back is dated like the entry it reverses, not today.
     */
    public static function cancel(PayrollRun $run, User $by, string $reason): PayrollRun
    {
        return DB::transaction(function () use ($run, $by, $reason) {
            Company::query()->whereKey($run->company_id)->lockForUpdate()->first();
            $run = PayrollRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($run->status === 'cancelled') {
                throw ValidationException::withMessages(['reason' => __('ui.pr_already_cancelled')]);
            }
            if (PayrollPayment::withoutGlobalScopes()->where('run_id', $run->id)->where('status', 'posted')->exists()) {
                throw ValidationException::withMessages(['reason' => __('ui.pr_cancel_paid')]);
            }

            $entries = JournalEntry::withoutGlobalScopes()->whereKey((array) $run->entry_ids)->orderBy('id')->get();
            if ($entries->isNotEmpty()) {
                $owed = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->whereIn('l.journal_entry_id', $entries->pluck('id'))
                    ->whereIn('a.code', MoneyService::OWED)->groupBy('a.code')->selectRaw('a.code, sum(l.credit) as t')->pluck('t', 'code')->map(fn ($t) => (float) $t)->all();
                MoneyService::assertStillOwed($run->company_id, $owed, $entries->min('date'), 'reason');
            }
            foreach ($entries as $entry) {
                JournalService::reverse($entry, "Payroll {$run->number} cancelled: {$reason}", $by->id, $entry->date, 'reason');
            }

            $run->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => mb_substr($reason, 0, 255)]);

            return $run->refresh();
        });
    }

    // ── paying ──────────────────────────────────────────────────────────

    /**
     * Pay what is still owed — to everyone, or to the people in $lineIds — out of cash or the bank. One payment per branch.
     *
     * @param  array{paid_from: string, paid_on: string, reference?: ?string}  $d
     * @param  array<int, int>|null  $lineIds
     * @return array<int, PayrollPayment>
     */
    public static function pay(PayrollRun $run, User $by, array $d, ?array $lineIds = null): array
    {
        $date = Carbon::parse($d['paid_on'])->startOfDay();
        if ($date->greaterThan(today())) {
            throw ValidationException::withMessages(['paid_on' => __('ui.px_future_date')]);
        }

        return DB::transaction(function () use ($run, $by, $d, $date, $lineIds) {
            Company::query()->whereKey($run->company_id)->lockForUpdate()->first();
            $run = PayrollRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($run->status !== 'posted') {
                throw ValidationException::withMessages(['lines' => __('ui.pr_not_posted')]);
            }
            $posted = self::entryDate($run);
            if ($posted && $date->toDateString() < $posted) {
                throw ValidationException::withMessages(['paid_on' => __('ui.pr_paid_before', ['date' => $posted])]);
            }

            $lines = PayrollLine::withoutGlobalScopes()->where('run_id', $run->id)->where('excluded', false)->when($lineIds !== null, fn ($q) => $q->whereIn('id', $lineIds))->get()
                ->filter(fn (PayrollLine $l) => $l->remaining() > 0.004);

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['lines' => __('ui.pr_nothing_to_pay')]);
            }

            $default  = PayablesService::branchFor($by, $d['paid_from'] === 'cash' ? ($d['cash_branch_id'] ?? null) : null);       // pays those who work in no branch
            $payments = [];

            foreach ($lines->groupBy(fn ($l) => $l->branch_id ?: $default) as $branchId => $group) {
                $amount = round($group->sum(fn (PayrollLine $l) => $l->remaining()), 2);
                PayablesService::assertCanPay($run->company_id, $d['paid_from'], (int) $branchId, $amount, $date, 'amount');

                $payment = PayrollPayment::withoutGlobalScopes()->create([
                    'company_id' => $run->company_id, 'branch_id' => (int) $branchId, 'run_id' => $run->id, 'amount' => $amount, 'paid_from' => $d['paid_from'], 'paid_on' => $date->toDateString(),
                    'reference' => $d['reference'] ?? null, 'status' => 'posted', 'created_by' => $by->id,
                ] + self::nextNumber(PayrollPayment::class, 'SP', $run->company_id, $date));

                foreach ($group as $line) {
                    $part = $line->remaining();
                    PayrollPaymentLine::withoutGlobalScopes()->create(['company_id' => $run->company_id, 'payment_id' => $payment->id, 'line_id' => $line->id, 'amount' => $part]);
                    $line->update(['paid_amount' => round($line->paid_amount + $part, 2)]);
                }

                $entry = JournalService::post($run->company_id, $date, "Salaries paid {$payment->number} — {$run->month}", [
                    ['account' => '2200', 'debit' => $amount, 'credit' => 0],
                    ['account' => $d['paid_from'] === 'cash' ? '1000' : '1010', 'debit' => 0, 'credit' => $amount],
                ], $payment, (int) $branchId, $by->id, 'paid_on');
                $payment->update(['journal_entry_id' => $entry->id]);

                $payments[] = $payment->refresh();
            }

            return $payments;
        });
    }

    public static function voidPayment(PayrollPayment $payment, User $by, string $reason): PayrollPayment
    {
        return DB::transaction(function () use ($payment, $by, $reason) {
            Company::query()->whereKey($payment->company_id)->lockForUpdate()->first();
            $payment = PayrollPayment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== 'posted') {
                throw ValidationException::withMessages(['reason' => __('ui.px_already_voided')]);
            }

            JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($payment->journal_entry_id), "Salary payment {$payment->number} voided: {$reason}", $by->id, null, 'reason');

            foreach (PayrollPaymentLine::withoutGlobalScopes()->where('payment_id', $payment->id)->get() as $pl) {
                $line = PayrollLine::withoutGlobalScopes()->find($pl->line_id);
                $line?->update(['paid_amount' => round(max(0, $line->paid_amount - $pl->amount), 2)]);
            }

            $payment->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr($reason, 0, 255)]);

            return $payment->refresh();
        });
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The day the month went in the books, the first one a salary can be paid on. */
    public static function entryDate(PayrollRun $run): ?string
    {
        $date = $run->entry_ids ? JournalEntry::withoutGlobalScopes()->whereKey((array) $run->entry_ids)->min('date') : null;

        return $date ? Carbon::parse($date)->toDateString() : null;
    }

    /**
     * The attendance or the leave of a person changed: what to say when a payroll of those days was already made.
     *
     * @param  bool  $missed  also a payroll that was made without him, though he worked in its month
     * @return array<int, string>
     */
    public static function alreadyMade(Employee $e, string $from, string $to, bool $missed = false): array
    {
        $worked = fn (PayrollRun $r) => $e->stretches($r->month.'-01', Carbon::parse($r->month.'-01')->endOfMonth()->toDateString()) !== [];

        return PayrollRun::query()->where('status', '!=', 'cancelled')->whereBetween('month', [substr($from, 0, 7), substr($to, 0, 7)])
            ->with(['lines' => fn ($q) => $q->where('employee_id', $e->id)])->orderBy('month')->get()
            ->filter(fn (PayrollRun $r) => $r->lines->isEmpty() ? $missed && $worked($r) : $r->lines->contains('excluded', false))->values()
            ->map(fn (PayrollRun $r) => __($r->isDraft() ? 'ui.pr_month_in_draft' : 'ui.pr_month_in_books', ['month' => $r->month]))->all();
    }

    private static function assertDraft(PayrollRun $run): void
    {
        if (! $run->isDraft()) {
            throw ValidationException::withMessages(['status' => __('ui.pr_not_draft')]);
        }
    }

    private static function nextNumber(string $model, string $prefix, int $companyId, Carbon $date): array
    {
        $ym  = Numbering::ym($date->year, $date->month);
        $seq = ((int) $model::withoutGlobalScopes()->where('company_id', $companyId)->where('series_ym', $ym)->max('seq')) + 1;

        return ['number' => Numbering::format($prefix, $date->year, $date->month, $seq), 'series_ym' => $ym, 'seq' => $seq];
    }
}

<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CommissionLine;
use App\Models\CommissionStatement;
use App\Models\Company;
use App\Models\CreditNoteLine;
use App\Models\DoctorContract;
use App\Models\DoctorPayment;
use App\Models\Employee;
use App\Models\EmployeePayItem;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Branches;
use App\Support\CommissionMath;
use App\Support\Numbering;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the clinic owes its doctors.
 *
 *  · "Run commissions" works out, for each doctor, what he has earned on the money collected so far and adds to his account only
 *    what is NEW since the last run (a refund or a credit note since then comes off). It makes one statement per doctor and one
 *    entry in the books: doctors' commissions (cost) against doctors' commissions payable (what we owe).
 *  · Paying a doctor reduces what we owe him. It can never be more than what we owe, and never more cash or bank than there is.
 *  · A statement is never edited. A mistake is cancelled (the entry is reversed) — only the latest statement of a doctor, and only
 *    while what we owe him still covers it — and run again.
 *  · The contract that applies to an invoice is the one in force on the INVOICE date.
 */
class CommissionService
{
    /** Who may run commissions, pay doctors, change contracts and cancel. */
    public const MANAGERS = ['owner', 'branch_manager', 'accountant'];

    /** Who may put the fixed monthly amount in the salary, and change terms that do. */
    public const SALARY_EDITORS = ['owner', 'accountant'];

    public static function contractOn(int $userId, Carbon|string $date): ?DoctorContract
    {
        return DoctorContract::query()->where('user_id', $userId)->whereDate('starts_on', '<=', Carbon::parse($date)->toDateString())->orderByDesc('starts_on')->first();
    }

    /** The doctors of this clinic (people who treat patients). */
    public static function doctors()
    {
        return User::query()->practicing()->where('company_id', auth()->user()->company_id)->orderBy('name');
    }

    /** Those, and whoever has pay terms from the time he was one: he may still be owed. */
    public static function everEarned()
    {
        return User::query()->where('company_id', auth()->user()->company_id)->where(fn ($q) => $q->practicing()->orWhereIn('id', DoctorContract::query()->select('user_id')))->orderBy('name');
    }

    /**
     * The doctors whose commission this person sees, runs and pays. Commission is worked out once for all the branches, so a doctor
     * who works in more than one (not pinned) is for the owner and the accountant: the first manager to run it would pay all of it from their till.
     */
    public static function doctorsOfMyBranch()
    {
        return self::everEarned()->when(Branches::pinned(), fn ($q, $branch) => $q->where('branch_id', $branch));
    }

    /** Whoever stopped treating patients while his terms still add a monthly amount to his salary: his page stays open until somebody ends it. */
    public static function stillInSalary(User $user): bool
    {
        return Employee::query()->active()->where('user_id', $user->id)->exists() && self::monthlyInSalary($user->id);
    }

    /** Whoever stopped treating patients while the clinic owes him commission or he owes some back, added already or not. */
    public static function unsettled(User $user): bool
    {
        return abs(self::balance($user->id)) > 0.004 || abs(self::pending($user)['total']) > 0.004;
    }

    /** The people of the Doctors page: the doctors, and those still in salary or whose account is not settled. */
    public static function listed(): Collection
    {
        return self::doctorsOfMyBranch()->with('doctorProfile:id,user_id,specialty,specialty_ar')->get()
            ->filter(fn (User $u) => $u->isPracticing() || self::stillInSalary($u) || self::unsettled($u))->values();
    }

    // ── what is waiting to be added ─────────────────────────────────────

    /**
     * What this doctor has earned and not yet had added to his account, invoice by invoice.
     *
     * @return array{rows: array<int, array<string, mixed>>, total: float, base_total: float}
     */
    public static function pending(User $doctor): array
    {
        $accrued = CommissionLine::query()->join('commission_statements as s', 's.id', '=', 'commission_lines.statement_id')
            ->where('s.user_id', $doctor->id)->where('s.status', 'accrued')
            ->orderBy('s.id')->get(['commission_lines.invoice_id', 'commission_lines.commission', 'commission_lines.base'])
            ->groupBy('invoice_id')->map(fn ($g) => ['commission' => round((float) $g->sum('commission'), 2), 'base' => (float) $g->last()->base]);

        // a cancelled invoice that commission was already given for earns nothing: what was given is taken back
        $invoices = Invoice::query()->where('doctor_id', $doctor->id)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('status', 'issued')->whereRaw('(paid_amount + insurer_paid_amount) > 0'))->orWhere(fn ($w) => $w->whereIn('status', ['issued', 'cancelled'])->whereIn('id', $accrued->keys())))
            ->orderBy('invoice_date')->orderBy('id')->get();

        if ($invoices->isEmpty()) {
            return ['rows' => [], 'total' => 0.0, 'base_total' => 0.0];
        }

        $lines  = InvoiceLine::query()->whereIn('invoice_id', $invoices->pluck('id'))->get()->groupBy('invoice_id');
        $credit = CreditNoteLine::query()->whereIn('invoice_line_id', $lines->flatten()->pluck('id'))
            ->selectRaw('invoice_line_id, sum(amount) as a, sum(discount) as d, sum(quantity) as q')->groupBy('invoice_line_id')->get()->keyBy('invoice_line_id');

        $rows = [];
        $contracts = DoctorContract::query()->where('user_id', $doctor->id)->with('fees')->orderByDesc('starts_on')->get();

        foreach ($invoices as $invoice) {
            $contract = $contracts->first(fn (DoctorContract $c) => $c->starts_on->toDateString() <= $invoice->invoice_date->toDateString());
            if (! $contract && $invoice->status === 'issued') {
                continue;
            }

            $calc = $invoice->status === 'cancelled' ? ['commission' => 0.0, 'counted' => 0.0] : CommissionMath::invoice(
                $lines->get($invoice->id, collect())->map(fn (InvoiceLine $l) => [
                    'service_id' => $l->service_id, 'category' => (string) $l->category, 'amount' => (float) $l->amount, 'discount' => (float) $l->discount, 'quantity' => (int) $l->quantity,
                    'credit_amount' => (float) ($credit[$l->id]->a ?? 0), 'credit_discount' => (float) ($credit[$l->id]->d ?? 0), 'credit_quantity' => (int) ($credit[$l->id]->q ?? 0),
                ])->all(),
                $contract->terms(),
                CommissionMath::collected((float) $invoice->paid_amount, (float) $invoice->insurer_paid_amount),
                CommissionMath::effectiveTotal((float) $invoice->patient_share, (float) $invoice->insurer_share, (float) $invoice->credited_amount, (float) $invoice->insurer_credited_amount),
            );

            $before = $accrued->get($invoice->id, ['commission' => 0.0, 'base' => 0.0]);
            $delta  = round($calc['commission'] - $before['commission'], 2);
            $baseChange = round($calc['counted'] - $before['base'], 2);

            // nothing new to earn: an invoice is listed once, also one whose old line kept no fees collected
            if (abs($delta) < 0.005 && ($accrued->has($invoice->id) || $calc['counted'] < 0.005)) {
                continue;
            }

            $rows[] = [
                'invoice_id' => $invoice->id, 'number' => $invoice->number, 'patient_id' => $invoice->patient_id, 'invoice_date' => $invoice->invoice_date->toDateString(),
                'base' => $calc['counted'], 'base_change' => $baseChange, 'cumulative' => $calc['commission'], 'commission' => $delta,
            ];
        }

        return ['rows' => $rows, 'total' => round(array_sum(array_column($rows, 'commission')), 2), 'base_total' => round(array_sum(array_column($rows, 'base_change')), 2)];
    }

    // ── running commissions ─────────────────────────────────────────────

    /**
     * Add to each doctor's account what he has newly earned. A doctor with nothing new gets no statement.
     *
     * @return array<int, CommissionStatement>
     */
    public static function run(User $by, ?int $onlyDoctorId = null): array
    {
        $made = [];

        foreach (self::doctorsOfMyBranch()->when($onlyDoctorId, fn ($q) => $q->whereKey($onlyDoctorId))->get() as $doctor) {
            if (! DoctorContract::query()->where('user_id', $doctor->id)->exists()) {
                continue;
            }

            $statement = self::runFor($doctor, $by);
            if ($statement) {
                $made[] = $statement;
            }
        }

        return $made;
    }

    private static function runFor(User $doctor, User $by): ?CommissionStatement
    {
        return DB::transaction(function () use ($doctor, $by) {
            Company::query()->whereKey($doctor->company_id)->lockForUpdate()->first();

            $pending = self::pending($doctor);
            if (! $pending['rows']) {
                return null;
            }

            $today = today();
            $last  = CommissionStatement::query()->where('user_id', $doctor->id)->where('status', 'accrued')->orderByDesc('id')->first();

            // the day after the previous run — or today, when it is run twice in one day
            $start = $last ? $last->period_end->copy()->addDay() : null;
            if ($start && $start->greaterThan($today)) {
                $start = $today->copy();
            }

            // a doctor of no branch is a cost of no branch
            $branch    = $doctor->branch_id ?: (AssetService::canBeShared($doctor->company_id) ? null : PayablesService::branchFor($by));
            $statement = CommissionStatement::withoutGlobalScopes()->create([
                'company_id' => $doctor->company_id, 'branch_id' => $branch, 'user_id' => $doctor->id,
                'period_start' => $start?->toDateString(), 'period_end' => $today->toDateString(),
                'base_total' => $pending['base_total'], 'total' => $pending['total'], 'status' => 'accrued', 'created_by' => $by->id,
            ] + self::nextNumber(CommissionStatement::class, 'CM', $doctor->company_id, $today));

            foreach ($pending['rows'] as $r) {
                CommissionLine::withoutGlobalScopes()->create([
                    'company_id' => $doctor->company_id, 'statement_id' => $statement->id, 'invoice_id' => $r['invoice_id'], 'patient_id' => $r['patient_id'], 'invoice_date' => $r['invoice_date'],
                    'base' => $r['base'], 'cumulative' => $r['cumulative'], 'commission' => $r['commission'],
                ]);
            }

            if (abs($pending['total']) >= 0.005) {
                $amount = abs($pending['total']);
                $entry  = JournalService::post($doctor->company_id, $today, "Commission {$statement->number} — {$doctor->name}", [
                    ['account' => $pending['total'] > 0 ? '5100' : '2010', 'debit' => $amount, 'credit' => 0],
                    ['account' => $pending['total'] > 0 ? '2010' : '5100', 'debit' => 0, 'credit' => $amount],
                ], $statement, $statement->branch_id, $by->id, 'date');
                $statement->update(['journal_entry_id' => $entry->id]);
            }

            return $statement->refresh();
        });
    }

    /** Can this statement be cancelled? Only the doctor's latest one, and only while what we owe him still covers it. */
    public static function cancelProblem(CommissionStatement $statement): ?string
    {
        if ($statement->status !== 'accrued') {
            return __('ui.dc_already_cancelled');
        }

        $later = CommissionStatement::query()->where('user_id', $statement->user_id)->where('status', 'accrued')->where('id', '>', $statement->id)->exists();
        if ($later) {
            return __('ui.dc_cancel_latest_only');
        }

        if (self::balance($statement->user_id) - (float) $statement->total < -0.004) {
            return __('ui.dc_cancel_paid');
        }

        return null;
    }

    public static function cancel(CommissionStatement $statement, User $by, string $reason): CommissionStatement
    {
        return DB::transaction(function () use ($statement, $by, $reason) {
            Company::query()->whereKey($statement->company_id)->lockForUpdate()->first();
            $statement = CommissionStatement::withoutGlobalScopes()->whereKey($statement->id)->lockForUpdate()->firstOrFail();

            if ($problem = self::cancelProblem($statement)) {
                throw ValidationException::withMessages(['reason' => $problem]);
            }

            if ($statement->journal_entry_id) {
                JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($statement->journal_entry_id), "Commission {$statement->number} cancelled: {$reason}", $by->id, null, 'reason');
            }

            $statement->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => mb_substr($reason, 0, 255)]);

            return $statement->refresh();
        });
    }

    // ── what we owe, and paying it ──────────────────────────────────────

    /** Earned (statements not cancelled) less paid (payments not voided). */
    public static function balance(int $doctorId): float
    {
        $earned = (float) CommissionStatement::query()->where('user_id', $doctorId)->where('status', 'accrued')->sum('total');
        $paid   = (float) DoctorPayment::query()->where('user_id', $doctorId)->where('status', 'posted')->sum('amount');

        return round($earned - $paid, 2);
    }

    /** @param array{amount: float, paid_from: string, paid_on: string, reference?: ?string, cash_branch_id?: ?int} $d  cash_branch_id: of a doctor without a branch, whose cash pays */
    public static function pay(User $doctor, User $by, array $d): DoctorPayment
    {
        $date   = Carbon::parse($d['paid_on'])->startOfDay();
        $amount = round((float) $d['amount'], 2);

        if ($date->greaterThan(today())) {
            throw ValidationException::withMessages(['paid_on' => __('ui.px_future_date')]);
        }

        return DB::transaction(function () use ($doctor, $by, $d, $date, $amount) {
            Company::query()->whereKey($doctor->company_id)->lockForUpdate()->first();

            $owed = self::balance($doctor->id);
            if ($amount <= 0 || $amount > $owed + 0.004) {
                throw ValidationException::withMessages(['amount' => __('ui.dc_pay_too_much', ['owed' => number_format(max(0, $owed), 2)])]);
            }

            $branch = $doctor->branch_id ?: PayablesService::branchFor($by, $d['paid_from'] === 'cash' ? ($d['cash_branch_id'] ?? null) : null);
            PayablesService::assertCanPay($doctor->company_id, $d['paid_from'], $branch, $amount, $date, 'amount');

            $payment = DoctorPayment::withoutGlobalScopes()->create([
                'company_id' => $doctor->company_id, 'branch_id' => $branch, 'user_id' => $doctor->id, 'amount' => $amount, 'paid_from' => $d['paid_from'], 'paid_on' => $date->toDateString(),
                'reference' => $d['reference'] ?? null, 'status' => 'posted', 'created_by' => $by->id,
            ] + self::nextNumber(DoctorPayment::class, 'DP', $doctor->company_id, $date));

            $entry = JournalService::post($doctor->company_id, $date, "Paid to {$doctor->name} — {$payment->number}", [
                ['account' => '2010', 'debit' => $amount, 'credit' => 0],
                ['account' => $d['paid_from'] === 'cash' ? '1000' : '1010', 'debit' => 0, 'credit' => $amount],
            ], $payment, $branch, $by->id, 'paid_on');
            $payment->update(['journal_entry_id' => $entry->id]);

            return $payment->refresh();
        });
    }

    /**
     * Money a doctor gives back, because a refund took off more than he had left. It is kept as a payment below zero, so what he was paid stays one sum.
     *
     * @param array{amount: float, received_in: string, received_on: string, reference?: ?string, cash_branch_id?: ?int} $d  cash_branch_id: whose cash it goes into
     */
    public static function receiveBack(User $doctor, User $by, array $d): DoctorPayment
    {
        $date   = Carbon::parse($d['received_on'])->startOfDay();
        $amount = round((float) $d['amount'], 2);
        $cash   = $d['received_in'] === 'cash';

        if ($date->greaterThan(today())) {
            throw ValidationException::withMessages(['received_on' => __('ui.px_future_date')]);
        }

        return DB::transaction(function () use ($doctor, $by, $d, $date, $amount, $cash) {
            Company::query()->whereKey($doctor->company_id)->lockForUpdate()->first();

            $owes = -self::balance($doctor->id);
            if ($amount <= 0 || $amount > $owes + 0.004) {
                throw ValidationException::withMessages(['amount' => __('ui.dc_receive_too_much', ['owed' => number_format(max(0, $owes), 2)])]);
            }
            AccountingPeriods::assertOpen($doctor->company_id, $date, 'received_on');

            $branch  = ($cash ? ($d['cash_branch_id'] ?? null) : null) ?: PayablesService::cashBranches($by, $doctor->branch_id)[1];
            $payment = DoctorPayment::withoutGlobalScopes()->create([
                'company_id' => $doctor->company_id, 'branch_id' => $branch, 'user_id' => $doctor->id, 'amount' => -$amount, 'paid_from' => $d['received_in'], 'paid_on' => $date->toDateString(),
                'reference' => $d['reference'] ?? null, 'status' => 'posted', 'created_by' => $by->id,
            ] + self::nextNumber(DoctorPayment::class, 'DP', $doctor->company_id, $date));

            $entry = JournalService::post($doctor->company_id, $date, "Received from {$doctor->name} — {$payment->number}", [
                ['account' => $cash ? '1000' : '1010', 'debit' => $amount, 'credit' => 0],
                ['account' => '2010', 'debit' => 0, 'credit' => $amount],
            ], $payment, $branch, $by->id, 'received_on');
            $payment->update(['journal_entry_id' => $entry->id]);

            return $payment->refresh();
        });
    }

    public static function voidPayment(DoctorPayment $payment, User $by, string $reason): DoctorPayment
    {
        return DB::transaction(function () use ($payment, $by, $reason) {
            Company::query()->whereKey($payment->company_id)->lockForUpdate()->first();
            $payment = DoctorPayment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== 'posted') {
                throw ValidationException::withMessages(['reason' => __('ui.px_already_voided')]);
            }
            if ($payment->amount < 0) {     // what he gave back goes out again, so it must still be there today
                PayablesService::assertCanPay($payment->company_id, $payment->paid_from, $payment->branch_id, -$payment->amount, today(), 'reason');
            }

            JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($payment->journal_entry_id), "Payment {$payment->number} voided: {$reason}", $by->id, null, 'reason');
            $payment->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr($reason, 0, 255)]);

            return $payment->refresh();
        });
    }

    /**
     * What was added to the doctors' accounts between two dates, by doctor. Of one branch: what came from the invoices of that branch, wherever the doctor belongs.
     *
     * @return Collection<int, float> by user id
     */
    public static function earnedBetween(string $from, string $to, ?int $branch): Collection
    {
        $statements = CommissionStatement::query()->where('commission_statements.status', 'accrued')->whereBetween('period_end', [$from, $to])->groupBy('user_id');

        return ($branch
            ? $statements->join('commission_lines as l', 'l.statement_id', '=', 'commission_statements.id')->join('invoices as i', 'i.id', '=', 'l.invoice_id')->where('i.branch_id', $branch)->selectRaw('user_id, sum(l.commission) as t')
            : $statements->selectRaw('user_id, sum(total) as t'))->pluck('t', 'user_id')->map(fn ($v) => round((float) $v, 2));
    }

    // ── contracts ───────────────────────────────────────────────────────

    /**
     * Save how a doctor is paid from a date. The same start date replaces that contract; another date adds a new one and keeps the old.
     *
     * @param  array{starts_on: string, percent: ?float, categories: array<int, string>, fixed_monthly: ?float, notes?: ?string, fees: array<int, array{service_id: int, fee: float}>, in_payroll?: ?bool}  $d  without in_payroll the tick of the terms in force stays
     */
    public static function saveContract(User $doctor, User $by, array $d): DoctorContract
    {
        return DB::transaction(function () use ($doctor, $by, $d) {
            $ticked  = (bool) self::contractOn($doctor->id, $d['starts_on'])?->in_payroll;
            $payroll = (float) $d['fixed_monthly'] > 0 && ($d['in_payroll'] ?? $ticked);
            if (($ticked || $payroll) && ! in_array($by->role, self::SALARY_EDITORS, true)) {
                throw ValidationException::withMessages(['in_payroll' => __('ui.dc_in_payroll_who')]);
            }
            if ($payroll) {
                self::assertPayrollCanPay($doctor, (float) $d['fixed_monthly']);
            }

            $contract = DoctorContract::query()->where('user_id', $doctor->id)->whereDate('starts_on', $d['starts_on'])->first()
                ?? new DoctorContract(['company_id' => $doctor->company_id, 'user_id' => $doctor->id, 'created_by' => $by->id]);

            $contract->fill([
                'starts_on' => $d['starts_on'], 'percent' => $d['percent'], 'categories' => array_values(array_unique($d['categories'])),
                'fixed_monthly' => $d['fixed_monthly'], 'in_payroll' => $payroll, 'notes' => $d['notes'] ?? null,
            ])->save();

            $contract->fees()->delete();
            foreach ($d['fees'] as $f) {
                $contract->fees()->create(['company_id' => $doctor->company_id, 'service_id' => $f['service_id'], 'fee' => round((float) $f['fee'], 2)]);
            }

            return $contract->refresh();
        });
    }

    /** The amount reaches him through his staff file, and only once. */
    private static function assertPayrollCanPay(User $doctor, float $amount): void
    {
        $file = Employee::query()->where('user_id', $doctor->id)->first();
        if (! $file) {
            throw ValidationException::withMessages(['in_payroll' => __('ui.dc_in_payroll_no_file')]);
        }
        if ($same = self::allowanceLikeMonthly($file, [$amount])) {
            throw ValidationException::withMessages(['in_payroll' => __('ui.dc_in_payroll_twice', ['name' => $same->name, 'amount' => number_format((float) $same->amount, 2)])]);
        }
    }

    /** An allowance of the staff file with the monthly amount of any of the doctor's terms: most likely the same money typed by hand. */
    private static function allowanceLikeMonthly(Employee $file, array $amounts = []): ?EmployeePayItem
    {
        $amounts = DoctorContract::query()->where('user_id', $file->user_id)->where('fixed_monthly', '>', 0)->pluck('fixed_monthly')->concat($amounts);

        return $file->payItems()->where('kind', 'allowance')->get()->first(fn (EmployeePayItem $i) => $amounts->contains(fn ($a) => abs((float) $a - (float) $i->amount) < 0.005));
    }

    /** The allowance that pays a doctor again what his terms already add to his salary, now or from a later date. */
    public static function paidTwice(Employee $file): ?EmployeePayItem
    {
        return $file->user_id && self::monthlyInSalary($file->user_id) ? self::allowanceLikeMonthly($file) : null;
    }

    /** Do his terms add the monthly amount to his salary, now or from a later date? */
    public static function monthlyInSalary(int $userId): bool
    {
        return self::contractOn($userId, today())?->in_payroll
            || DoctorContract::query()->where('user_id', $userId)->where('in_payroll', true)->whereDate('starts_on', '>', today()->toDateString())->exists();
    }

    // ── numbering ───────────────────────────────────────────────────────

    private static function nextNumber(string $model, string $prefix, int $companyId, Carbon $date): array
    {
        $ym  = Numbering::ym($date->year, $date->month);
        $seq = ((int) $model::withoutGlobalScopes()->where('company_id', $companyId)->where('series_ym', $ym)->max('seq')) + 1;

        return ['number' => Numbering::format($prefix, $date->year, $date->month, $seq), 'series_ym' => $ym, 'seq' => $seq];
    }
}

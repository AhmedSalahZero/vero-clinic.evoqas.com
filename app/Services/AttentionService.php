<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Invoice;
use App\Models\Investigation;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\PayrollRun;
use App\Models\QueueEntry;
use App\Models\SupplierBill;
use App\Models\User;
use App\Support\Branches;
use App\Support\DepreciationMath;
use App\Support\QueueFlow;
use Illuminate\Support\Carbon;

/**
 * "Needs attention": the few things that are waiting for someone, each with a number and where to go. Only what the person's role looks after,
 * only what is really waiting, and nothing is listed with a count of zero.
 *
 * Each item: key (its wording on screen), severity (warn | bad), count, amount (money, or null) and the address it opens.
 */
class AttentionService
{
    /** Who looks after what. */
    private const WHO = [
        'unpaid_old'        => ['owner', 'accountant', 'branch_manager'],
        'claims_rejected'   => ['owner', 'accountant'],
        'bills_due'         => ['owner', 'accountant'],
        'loans_due'         => ['owner', 'accountant'],
        'depreciation_due'  => ['owner', 'accountant'],
        'payroll_missing'   => ['owner', 'accountant', 'hr_officer'],
        'month_not_closed'  => ['owner', 'accountant', 'auditor'],
        'shift_open_old'    => ['owner', 'branch_manager', 'accountant', 'cashier'],
        'leave_waiting'     => ['owner', 'branch_manager', 'hr_officer'],
        'documents_expiring' => ['owner', 'hr_officer'],
        'results_waiting'   => ['owner', 'branch_manager', 'lab_tech'],
        'long_wait'         => ['owner', 'branch_manager', 'receptionist', 'nurse'],
    ];

    /** @return array<int, array{key: string, severity: string, count: int, amount: ?float, href: string}> */
    public static function items(User $user): array
    {
        $company = $user->company;
        $branch  = Branches::current();
        $role    = $user->role;
        $today   = today();
        $out     = [];
        $add     = function (string $key, string $severity, int $count, ?float $amount, string $href) use (&$out) {
            if ($count > 0) {
                $out[] = ['key' => $key, 'severity' => $severity, 'count' => $count, 'amount' => $amount === null ? null : round($amount, 2), 'href' => $href];
            }
        };
        $mine = fn (string $key) => in_array($role, self::WHO[$key], true);

        if ($mine('unpaid_old')) {
            $r = Invoice::query()->where('status', 'issued')->whereDate('invoice_date', '<=', $today->copy()->subDays(30))->whereRaw('(patient_share - paid_amount - credited_amount) > 0.004')
                ->when(Branches::pinned() !== null, fn ($q) => $q->inMyBranch(), fn ($q) => $q->when($branch, fn ($w) => $w->where('branch_id', $branch)))->selectRaw('count(*) as c, coalesce(sum(patient_share - paid_amount - credited_amount), 0) as s')->first();
            $add('unpaid_old', 'warn', (int) $r->c, (float) $r->s, '/invoices');
        }

        if ($mine('claims_rejected') && $company->hasFeature('insurance')) {
            $add('claims_rejected', 'bad', Claim::query()->inMyBranch()->where('status', 'rejected')->count(), null, '/claims');
        }

        if ($mine('bills_due')) {
            [$n, $sum] = [0, 0.0];
            $limit = $today->copy()->addDays(7)->toDateString();

            foreach (SupplierBill::query()->inMyBranch()->where('status', 'posted')->whereRaw('payable - paid_amount > 0.004')->with('installments')->get() as $b) {
                if (($amount = $b->dueBy($limit)) > 0.004) {
                    $n++;
                    $sum += $amount;
                }
            }
            $add('bills_due', 'warn', $n, $sum, '/bills');
        }

        if ($mine('loans_due')) {
            $due = LoanInstallment::query()->inMyBranch()->where('status', 'due')->whereDate('due_date', '<=', $today->copy()->addDays(7))->whereIn('loan_id', Loan::query()->where('status', 'active')->pluck('id'))->get();
            $add('loans_due', 'warn', $due->count(), (float) $due->sum(fn ($i) => $i->total()), '/assets?tab=financing');
        }

        if ($mine('depreciation_due') && Branches::pinned() === null) {   // one entry for every branch: not for a pinned person
            $p = AssetService::preview(DepreciationMath::previousMonth($today->format('Y-m')));
            $add('depreciation_due', 'warn', count($p['rows']), $p['total'], '/assets?tab=depreciation');
        }

        $previous = $today->copy()->subMonthNoOverflow()->startOfMonth();

        if ($mine('payroll_missing') && $today->day >= 5 && Employee::query()->exists()
            && ! PayrollRun::query()->where('month', $previous->format('Y-m'))->where('status', '!=', 'cancelled')->exists() && PayrollService::candidates($previous->format('Y-m'))->isNotEmpty()) {
            $add('payroll_missing', 'warn', 1, null, '/payroll');
        }

        if ($mine('month_not_closed') && $today->day >= 10 && ! AccountingPeriods::isClosed($company->id, $previous)
            && JournalEntry::query()->whereBetween('date', [$previous->toDateString(), $previous->copy()->endOfMonth()->toDateString()])->exists()) {
            $add('month_not_closed', 'warn', 1, null, '/month-end');
        }

        if ($mine('shift_open_old')) {
            $add('shift_open_old', 'bad', CashierShift::query()->where('status', 'open')->where('opened_at', '<', $today->copy()->startOfDay())->inCurrentBranch()->count(), null, '/cashier');
        }

        if ($mine('leave_waiting')) {
            $add('leave_waiting', 'warn', LeaveRequest::query()->inMyBranch()->where('status', 'pending')->count(), null, '/attendance');
        }

        if ($mine('documents_expiring')) {
            $add('documents_expiring', 'warn', EmployeeDocument::query()->whereIn('employee_id', Employee::query()->active()->when(Branches::pinned(), fn ($q, $b) => $q->where('branch_id', $b))->select('id'))->whereNotNull('expires_on')->whereDate('expires_on', '<=', $today->copy()->addDays(30))->count(), null, '/employees');
        }

        if ($mine('results_waiting') && ($company->hasFeature('lab') || $company->hasFeature('radiology'))) {
            $add('results_waiting', 'warn', Investigation::query()->whereNull('released_at')->when($branch, fn ($q) => $q->where('branch_id', $branch))->count(), null, $company->hasFeature('lab') ? '/lab' : '/radiology');
        }

        if ($mine('long_wait')) {
            $add('long_wait', 'bad', QueueEntry::query()->today()->whereIn('status', ['waiting', 'vitals'])->where('arrived_at', '<=', now()->subMinutes(QueueFlow::LONG_WAIT))
                ->when($branch, fn ($q) => $q->where('branch_id', $branch))->count(), null, '/queue');
        }

        return $out;
    }
}

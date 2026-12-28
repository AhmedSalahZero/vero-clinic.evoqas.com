<?php

namespace App\Services;

use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\User;
use App\Support\FundingMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A bank loan that paid for an asset, and its repayments. Opening the loan is part of buying the asset (its entry is the asset's own entry).
 * Each repayment is paid on its own: the principal comes off what is owed to the bank, the interest is a cost, against cash or the bank.
 */
class LoanService
{
    /** @param array<int, array{due_date: string, principal: float, interest: float}> $rows */
    public static function open(User $by, FixedAsset $asset, string $lender, float $principal, array $rows): Loan
    {
        [$seq, $code] = Loan::nextNumber($asset->company_id);

        $loan = Loan::withoutGlobalScopes()->create([
            'company_id' => $asset->company_id, 'branch_id' => $asset->branch_id, 'seq' => $seq, 'code' => $code, 'lender' => trim($lender), 'principal' => round($principal, 2),
            'start_date' => $asset->purchase_date->toDateString(), 'status' => 'active', 'asset_id' => $asset->id, 'notes' => "{$asset->code} {$asset->name}", 'created_by' => $by->id,
        ]);

        foreach (array_values($rows) as $i => $r) {
            LoanInstallment::withoutGlobalScopes()->create(['company_id' => $asset->company_id, 'loan_id' => $loan->id, 'sequence' => $i + 1, 'due_date' => $r['due_date'], 'principal' => $r['principal'], 'interest' => $r['interest'], 'status' => 'due']);
        }

        return $loan;
    }

    /** @param array{paid_from: string, paid_on: string} $d */
    public static function pay(LoanInstallment $installment, User $by, array $d): LoanInstallment
    {
        $date = Carbon::parse($d['paid_on'])->startOfDay();
        if ($date->greaterThan(today())) {
            throw ValidationException::withMessages(['paid_on' => __('ui.px_future_date')]);
        }

        return DB::transaction(function () use ($installment, $by, $d, $date) {
            Company::query()->whereKey($installment->company_id)->lockForUpdate()->first();
            $installment = LoanInstallment::withoutGlobalScopes()->whereKey($installment->id)->lockForUpdate()->firstOrFail();
            $loan = Loan::withoutGlobalScopes()->findOrFail($installment->loan_id);

            if ($installment->status !== 'due' || $loan->status !== 'active') {
                throw ValidationException::withMessages(['status' => __('ui.fa_loan_not_due')]);
            }

            PayablesService::assertCanPay($installment->company_id, $d['paid_from'], $loan->branch_id, $installment->total(), $date, 'amount');

            $entry = JournalService::post($installment->company_id, $date, "Loan {$loan->code} repayment {$installment->sequence} — {$loan->lender}", FundingMath::loanPaymentLines($installment->principal, $installment->interest, $d['paid_from']),
                $loan, $loan->branch_id, $by->id, 'paid_on');

            $installment->update(['status' => 'paid', 'paid_on' => $date->toDateString(), 'paid_from' => $d['paid_from'], 'payment_entry_id' => $entry->id, 'paid_by' => $by->id]);

            if (! LoanInstallment::withoutGlobalScopes()->where('loan_id', $loan->id)->where('status', 'due')->exists()) {
                $loan->update(['status' => 'closed']);
            }

            return $installment->refresh();
        });
    }

    /** Take a repayment back: its entry is reversed and it is due again. */
    public static function void(LoanInstallment $installment, User $by, string $reason): LoanInstallment
    {
        return DB::transaction(function () use ($installment, $by, $reason) {
            Company::query()->whereKey($installment->company_id)->lockForUpdate()->first();
            $installment = LoanInstallment::withoutGlobalScopes()->whereKey($installment->id)->lockForUpdate()->firstOrFail();

            if ($installment->status !== 'paid') {
                throw ValidationException::withMessages(['reason' => __('ui.fa_loan_not_paid')]);
            }

            $loan = Loan::withoutGlobalScopes()->findOrFail($installment->loan_id);
            JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($installment->payment_entry_id), "Loan {$loan->code} repayment {$installment->sequence} voided: {$reason}", $by->id, null, 'reason');

            $installment->update(['status' => 'due', 'paid_on' => null, 'paid_from' => null, 'payment_entry_id' => null, 'paid_by' => null]);
            $loan->update(['status' => 'active']);

            return $installment->refresh();
        });
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Cash and bank never go negative" (decision D-7): nothing can be paid out unless the account it is paid from holds at least that amount.
 *  - Cash: two measures must both allow it — the ledger balance of the cash account (1000) for the branch, and what should be
 *    physically in the cashier's drawer.
 *  - Bank (card, wallet, transfer): the ledger balance of the bank account (1010) for the whole organization — the bank is shared
 *    by the branches. There is no overdraft.
 * The same rule guards every payment out in the later phases (suppliers, expenses, doctors' settlements, owner withdrawals).
 */
class CashBalance
{
    /** Debits minus credits on the cash account (or another account, by code) for a branch — or for the whole organization when no branch is given. */
    public static function ledger(int $companyId, ?int $branchId, string $account = '1000'): float
    {
        return (float) DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.company_id', $companyId)->where('a.code', $account)
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId))
            ->selectRaw('coalesce(sum(l.debit) - sum(l.credit), 0) as balance')->value('balance');
    }

    /** @throws ValidationException when the bank balance is not enough */
    public static function assertBankEnough(float $amount, float $ledger, string $field = 'amount'): void
    {
        if ($amount > $ledger + 0.004) {
            throw ValidationException::withMessages([$field => __('ui.bl_bank_not_enough', ['available' => number_format(max(0, $ledger), 2)])]);
        }
    }

    /** @throws ValidationException when the cash is not enough */
    public static function assertEnough(float $amount, float $ledger, ?float $drawer, string $field = 'amount'): void
    {
        $available = $drawer === null ? $ledger : min($ledger, $drawer);

        if ($amount > $available + 0.004) {
            throw ValidationException::withMessages([$field => __('ui.bl_cash_not_enough', ['available' => number_format(max(0, $available), 2)])]);
        }
    }
}

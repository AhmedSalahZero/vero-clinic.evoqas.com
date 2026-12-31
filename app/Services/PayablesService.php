<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\Branches;
use App\Support\NegativeGuard;
use App\Support\Numbering;
use App\Support\PayablesMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money going out: expenses paid at once, supplier bills, and payments to suppliers.
 *  · Every one posts its entry through the one posting gate and is never edited: a mistake is voided / cancelled, which reverses the entry
 *    (dated the day of the correction, D-1) and keeps everything visible.
 *  · Cash and bank never go negative (D-7): a payment must fit in the balance of the account it is paid from ON ITS DATE and must not push
 *    any later day below zero. The drawer is that branch's cash; the bank is shared by the branches.
 *  · A cost of the whole clinic has no branch, but cash always leaves a real one, and an entry has one branch. So such an expense paid in cash
 *    posts two entries: the cost without a branch against suppliers (2000), and suppliers against the cash of the branch that paid.
 */
class PayablesService
{
    /** The categories every clinic starts with: name, Arabic name, expense account. */
    public const DEFAULT_CATEGORIES = [
        ['Rent', 'الإيجار', '5300'], ['Utilities', 'المرافق', '5310'], ['Marketing', 'التسويق', '5320'], ['Repairs & maintenance', 'الصيانة', '5330'],
        ['Cleaning & supplies', 'النظافة والمستلزمات', '5340'], ['Professional fees', 'أتعاب مهنية', '5350'], ['Bank & card fees', 'عمولات بنكية وبطاقات', '5360'],
        ['Outsourced lab & imaging', 'تحاليل وأشعة خارجية', '5020'], ['Miscellaneous', 'متنوعة', '5900'],
    ];

    public static function ensureCategories(int $companyId): void
    {
        if (ExpenseCategory::withoutGlobalScopes()->where('company_id', $companyId)->exists()) {
            return;
        }

        foreach (self::DEFAULT_CATEGORIES as [$en, $ar, $code]) {
            ExpenseCategory::withoutGlobalScopes()->create(['company_id' => $companyId, 'name' => $en, 'name_ar' => $ar, 'account_code' => $code]);
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The branch a document belongs to: the one the person works in, else the first. */
    public static function branchFor(User $by, ?int $asked = null): ?int
    {
        $branch = $asked ?: (Branches::current() ?: ($by->branch_id ?: null));

        return $branch ?: (Branch::query()->orderBy('id')->value('id'));
    }

    /**
     * Cash that pays for something of no branch, or comes in for it, is of a branch the person chooses: those to choose from, and the one that does it
     * unless another is chosen (a branch that is switched off does not). None to choose from when there is one only.
     *
     * @return array{0: Collection<int, Branch>, 1: ?int}
     */
    public static function cashBranches(User $by, ?int $first = null): array
    {
        $open  = Branches::choices();
        $payer = $first ?: self::branchFor($by);
        $known = $open->contains('id', $payer);

        return [$open->count() > 1 || ! $known ? $open : new Collection, $known ? $payer : $open->first()?->id];
    }

    /** Was the cost sent for the whole clinic, with no branch? Only with more than one branch, and not by a person tied to one. */
    private static function forWholeClinic(User $by, array $d): bool
    {
        return array_key_exists('branch_id', $d) && empty($d['branch_id']) && ! $by->branch_id && Branch::withoutGlobalScopes()->where('company_id', $by->company_id)->count() > 1;
    }

    public static function vatRate(Company $company): float
    {
        return $company->hasFeature('vat') ? (float) $company->setting('vat_rate') : 0.0;
    }

    private static function nextNumber(string $model, string $prefix, int $companyId, Carbon $date): array
    {
        $ym  = Numbering::ym($date->year, $date->month);
        $seq = ((int) $model::withoutGlobalScopes()->where('company_id', $companyId)->where('series_ym', $ym)->max('seq')) + 1;

        return ['number' => Numbering::format($prefix, $date->year, $date->month, $seq), 'series_ym' => $ym, 'seq' => $seq];
    }

    private static function assertNotFuture(Carbon $date, string $field): void
    {
        if ($date->greaterThan(Carbon::today())) {
            throw ValidationException::withMessages([$field => __('ui.px_future_date')]);
        }
    }

    /**
     * Can this much be paid from the drawer of a branch (cash) or from the bank, on this date?
     *
     * @throws ValidationException
     */
    public static function assertCanPay(int $companyId, string $from, ?int $branchId, float $amount, Carbon $date, string $field = 'amount'): void
    {
        $code  = $from === 'cash' ? '1000' : '1010';
        $lines = fn () => DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.company_id', $companyId)->where('a.code', $code)->when($from === 'cash' && $branchId, fn ($q) => $q->where('e.branch_id', $branchId));

        $balance = (float) $lines()->where('e.date', '<=', $date->toDateString())->selectRaw('coalesce(sum(l.debit) - sum(l.credit), 0) as b')->value('b');
        $later   = $lines()->where('e.date', '>', $date->toDateString())->groupBy('e.date')->orderBy('e.date')->selectRaw('e.date as d, sum(l.debit) - sum(l.credit) as n')->get()
            ->map(fn ($r) => ['date' => Carbon::parse($r->d)->toDateString(), 'net' => (float) $r->n])->all();

        $problem = NegativeGuard::problem($balance, $amount, $date->toDateString(), $later);
        if (! $problem) {
            return;
        }

        $available = number_format($problem['available'], 2);
        $message   = $problem['date'] === $date->toDateString()
            ? ($from === 'cash' ? __('ui.bl_cash_not_enough', ['available' => $available]) : __('ui.bl_bank_not_enough', ['available' => $available]))
            : __('ui.px_makes_negative', ['date' => $problem['date'], 'available' => $available]);

        throw ValidationException::withMessages([$field => $message]);
    }

    private static function category(int $companyId, int $id): ExpenseCategory
    {
        $c = ExpenseCategory::withoutGlobalScopes()->where('company_id', $companyId)->where('is_active', true)->find($id);
        if (! $c) {
            throw ValidationException::withMessages(['category_id' => __('ui.px_category_needed')]);
        }

        return $c;
    }

    // ── expenses ────────────────────────────────────────────────────────

    /** @param array{expense_date: string, category_id: int, description: string, net: float, vat?: bool, paid_from: string, drawer?: ?string, branch_id?: ?int, cash_branch_id?: ?int, receipt_path?: ?string, receipt_name?: ?string} $d the drawer: "safe" or the id of a shift. A null branch_id: the whole clinic, and cash_branch_id is the branch whose cash paid */
    public static function recordExpense(User $by, array $d): Expense
    {
        $company = Company::query()->findOrFail($by->company_id);
        $date    = Carbon::parse($d['expense_date'])->startOfDay();
        self::assertNotFuture($date, 'expense_date');

        $net = round((float) $d['net'], 2);
        $vat = ! empty($d['vat']) ? round($net * self::vatRate($company) / 100, 2) : 0.0;
        $from = $d['paid_from'];

        return DB::transaction(function () use ($by, $d, $company, $date, $net, $vat, $from) {
            Company::query()->whereKey($company->id)->lockForUpdate()->first();

            $category = self::category($company->id, (int) $d['category_id']);
            $shared   = self::forWholeClinic($by, $d);
            $branch   = self::branchFor($by, $d[$shared ? 'cash_branch_id' : 'branch_id'] ?? null);     // the branch whose money pays

            AccountingPeriods::assertOpen($company->id, $date, 'expense_date');
            $shift = $from === 'cash' ? ExpenseDrawer::pick($by, $branch, $d['drawer'] ?? null, round($net + $vat, 2), $date) : null;
            $gone  = $shift && ! $shift->isOpen();                                 // the count of the drawer took it out of cash already
            if (! $gone) {
                self::assertCanPay($company->id, $from, $branch, round($net + $vat, 2), $date, 'amount');
            }

            $expense = Expense::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'branch_id' => $shared ? null : $branch, 'expense_date' => $date->toDateString(), 'category_id' => $category->id, 'description' => $d['description'],
                'net' => $net, 'vat' => $vat, 'total' => round($net + $vat, 2), 'paid_from' => $from, 'shift_id' => $shift?->id, 'status' => 'posted', 'created_by' => $by->id,
                'receipt_path' => $d['receipt_path'] ?? null, 'receipt_name' => $d['receipt_name'] ?? null,
            ] + self::nextNumber(Expense::class, 'EX', $company->id, $date));

            $memo = "Expense {$expense->number} — {$category->name}: {$d['description']}";
            $total = round($net + $vat, 2);
            $count = $gone ? ExpenseDrawer::countedApart($shift, $date) : null;         // another month than the count: the shortage is put right on that day, by an entry of its own
            $place = $gone && ! $count ? 'shortage' : $from;
            $post  = fn (Carbon $on, string $text, array $lines, ?int $where) => JournalService::post($company->id, $on, $text, $lines, $expense, $where, $by->id, 'amount');
            if ($shared && $from === 'cash') {
                $post($date, $memo, PayablesMath::billLines([$category->account_code => $net], $vat, 0, $total), null);
                $entry = $post($date, "Payment of expense {$expense->number}", PayablesMath::paymentLines($total, $place), $branch);
            } else {
                $entry = $post($date, $memo, PayablesMath::expenseLines($category->account_code, $net, $vat, $place), $shared ? null : $branch);
            }
            if ($count) {
                $entry = $post($count, "Cash over/short — shift {$shift->number}, explained by {$expense->number}", [['account' => '1000', 'debit' => $total, 'credit' => 0], ['account' => '5910', 'debit' => 0, 'credit' => $total]], $branch);
            }
            $expense->update(['journal_entry_id' => $entry->id]);

            return $expense->refresh();
        });
    }

    /** @param ?string $money what happened to the money (ExpenseDrawer), asked when the shift that paid is closed */
    public static function voidExpense(Expense $expense, User $by, string $reason, ?string $money = null): Expense
    {
        return DB::transaction(function () use ($expense, $by, $reason, $money) {
            Company::query()->whereKey($expense->company_id)->lockForUpdate()->first();
            $expense = Expense::withoutGlobalScopes()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($expense->status !== 'posted') {
                throw ValidationException::withMessages(['reason' => __('ui.px_already_voided')]);
            }

            $shift = $expense->shift_id ? CashierShift::withoutGlobalScopes()->find($expense->shift_id) : null;
            if ($shift && ! ExpenseDrawer::isManager($by) && (! $shift->isOpen() || $shift->cashier_id !== $by->id)) {
                throw ValidationException::withMessages(['reason' => __('ui.px_void_manager')]);
            }
            if ($shift && ! $shift->isOpen() && $money === null) {
                throw ValidationException::withMessages(['money' => __('ui.px_void_money_needed')]);
            }

            // the cost of the whole clinic and the shortage of a drawer may each be an entry of its own; the last one is the entry that moved the money
            $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $expense->company_id)->where('source_type', Expense::class)->where('source_id', $expense->id)
                ->whereNull('reverses_id')->with('lines.account:id,code')->orderBy('id')->get();
            [$back, $count] = ExpenseDrawer::takeBack($entries, $shift, $expense->journal_entry_id, $money);
            foreach ($back as [$entry, $day]) {
                JournalService::reverse($entry, "Expense {$expense->number} voided: {$reason}", $by->id, $day, 'reason');
            }
            if ($shift && ! $shift->isOpen()) {
                ExpenseDrawer::settleVoid($shift, $expense->journal_entry_id, (float) $expense->total, "expense {$expense->number}", $entries->firstWhere('id', $expense->journal_entry_id)->branch_id, $by, $money, $count);
            }
            $expense->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr($reason, 0, 255)]);

            return $expense->refresh();
        });
    }

    // ── supplier bills ──────────────────────────────────────────────────

    /**
     * @param array{supplier_id: int, supplier_ref?: ?string, bill_date: string, due_date?: ?string, lines: array<int, array{category_id: int, description: string, amount: float}>, vat?: bool, wht?: bool, wht_rate?: ?float, notes?: ?string, branch_id?: ?int, receipt_path?: ?string, receipt_name?: ?string} $d a null branch_id: the whole clinic
     */
    public static function recordBill(User $by, array $d): SupplierBill
    {
        $company = Company::query()->findOrFail($by->company_id);
        $date    = Carbon::parse($d['bill_date'])->startOfDay();
        self::assertNotFuture($date, 'bill_date');
        OpeningBalanceService::assertNotBefore($company->id, $date, 'bill_date');

        return DB::transaction(function () use ($by, $d, $company, $date) {
            Company::query()->whereKey($company->id)->lockForUpdate()->first();

            $supplier = Supplier::withoutGlobalScopes()->where('company_id', $company->id)->where('is_active', true)->find((int) $d['supplier_id']);
            if (! $supplier) {
                throw ValidationException::withMessages(['supplier_id' => __('ui.px_supplier_needed')]);
            }

            $byAccount = [];
            $lines     = [];
            foreach ($d['lines'] as $i => $l) {
                $cat = self::category($company->id, (int) $l['category_id']);
                $amount = round((float) $l['amount'], 2);
                $byAccount[$cat->account_code] = round(($byAccount[$cat->account_code] ?? 0) + $amount, 2);
                $lines[] = ['category_id' => $cat->id, 'description' => $l['description'], 'amount' => $amount];
            }

            $vatRate = ! empty($d['vat']) ? self::vatRate($company) : 0.0;
            $whtRate = ! empty($d['wht']) && $company->hasFeature('wht') ? (float) ($d['wht_rate'] ?? $company->setting('wht_purchases')) : 0.0;
            $m       = PayablesMath::bill(array_column($lines, 'amount'), $vatRate, $whtRate);

            if ($m['net'] <= 0 || $m['payable'] <= 0) {
                throw ValidationException::withMessages(['lines' => __('ui.px_bill_empty')]);
            }
            if (! empty($d['due_date']) && Carbon::parse($d['due_date'])->lessThan($date)) {
                throw ValidationException::withMessages(['due_date' => __('ui.px_due_before')]);
            }

            AccountingPeriods::assertOpen($company->id, $date, 'bill_date');
            $branch = self::forWholeClinic($by, $d) ? null : self::branchFor($by, $d['branch_id'] ?? null);

            $bill = SupplierBill::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'branch_id' => $branch, 'supplier_id' => $supplier->id, 'supplier_ref' => $d['supplier_ref'] ?? null, 'bill_date' => $date->toDateString(),
                'due_date' => $d['due_date'] ?? null, 'net' => $m['net'], 'vat_rate' => $vatRate, 'vat' => $m['vat'], 'wht_rate' => $whtRate, 'wht' => $m['wht'], 'payable' => $m['payable'],
                'paid_amount' => 0, 'status' => 'posted', 'notes' => $d['notes'] ?? null, 'created_by' => $by->id,
                'receipt_path' => $d['receipt_path'] ?? null, 'receipt_name' => $d['receipt_name'] ?? null,
            ] + self::nextNumber(SupplierBill::class, 'BL', $company->id, $date));

            foreach ($lines as $l) {
                $bill->lines()->create($l + ['company_id' => $company->id]);
            }

            $entry = JournalService::post($company->id, $date, "Bill {$bill->number} — {$supplier->name}", PayablesMath::billLines($byAccount, $m['vat'], $m['wht'], $m['payable']), $bill, $branch, $by->id, 'bill_date');
            $bill->update(['journal_entry_id' => $entry->id]);

            return $bill->refresh();
        });
    }

    /**
     * The bill for an asset bought on credit. The asset's own entry (cost against what is owed) is already posted, so this only records the bill —
     * what the supplier is owed and the payment plan — and points it at that entry. It is paid like any bill.
     *
     * @param  array<int, array{due_date: string, amount: float}>  $plan
     */
    public static function recordAssetBill(User $by, \App\Models\FixedAsset $asset, int $supplierId, float $amount, array $plan, int $entryId, ?int $branchId = null): SupplierBill
    {
        $date = Carbon::parse($asset->purchase_date)->startOfDay();

        $bill = SupplierBill::withoutGlobalScopes()->create([
            'company_id' => $asset->company_id, 'branch_id' => $asset->branch_id ?: ($branchId ?? self::branchFor($by)), 'supplier_id' => $supplierId, 'bill_date' => $date->toDateString(), 'due_date' => $plan[0]['due_date'] ?? null,
            'net' => round($amount, 2), 'vat_rate' => 0, 'vat' => 0, 'wht_rate' => 0, 'wht' => 0, 'payable' => round($amount, 2), 'paid_amount' => 0, 'status' => 'posted',
            'fixed_asset_id' => $asset->id, 'notes' => "{$asset->code} {$asset->name}", 'journal_entry_id' => $entryId, 'created_by' => $by->id,
        ] + self::nextNumber(SupplierBill::class, 'BL', $asset->company_id, $date));

        foreach (array_values($plan) as $i => $row) {
            \App\Models\SupplierBillInstallment::withoutGlobalScopes()->create(['company_id' => $asset->company_id, 'supplier_bill_id' => $bill->id, 'sequence' => $i + 1, 'due_date' => $row['due_date'], 'amount' => $row['amount']]);
        }

        return $bill->refresh();
    }

    public static function cancelBill(SupplierBill $bill, User $by, string $reason): SupplierBill
    {
        return DB::transaction(function () use ($bill, $by, $reason) {
            Company::query()->whereKey($bill->company_id)->lockForUpdate()->first();
            $bill = SupplierBill::withoutGlobalScopes()->whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if ($bill->status !== 'posted') {
                throw ValidationException::withMessages(['reason' => __('ui.px_already_cancelled')]);
            }
            if ($bill->fixed_asset_id) {
                throw ValidationException::withMessages(['reason' => __('ui.fa_bill_is_asset')]);           // it bought an asset: remove the asset instead
            }
            if ($bill->is_opening) {
                throw ValidationException::withMessages(['reason' => __('ui.ob_bill_protected')]);       // part of the opening balance: clear the opening instead
            }
            if ((float) $bill->paid_amount > 0.004 || SupplierPayment::withoutGlobalScopes()->where('supplier_bill_id', $bill->id)->where('status', 'posted')->exists()) {
                throw ValidationException::withMessages(['reason' => __('ui.px_has_payments')]);
            }

            JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($bill->journal_entry_id), "Bill {$bill->number} cancelled: {$reason}", $by->id, null, 'reason');
            $bill->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => mb_substr($reason, 0, 255)]);

            return $bill->refresh();
        });
    }

    // ── paying a supplier ───────────────────────────────────────────────

    /** Bought for an asset the branches share: the bill is kept in one branch, and its cash can come from any of them. */
    public static function isOfSharedAsset(SupplierBill $bill): bool
    {
        return $bill->fixed_asset_id && FixedAsset::withoutGlobalScopes()->whereKey($bill->fixed_asset_id)->whereNull('branch_id')->exists() && AssetService::canBeShared($bill->company_id);
    }

    /** @param array{amount: float, paid_from: string, paid_on: string, reference?: ?string, branch_id?: ?int} $d */
    public static function payBill(SupplierBill $bill, User $by, array $d): SupplierPayment
    {
        $date = Carbon::parse($d['paid_on'])->startOfDay();
        self::assertNotFuture($date, 'paid_on');

        return DB::transaction(function () use ($bill, $by, $d, $date) {
            Company::query()->whereKey($bill->company_id)->lockForUpdate()->first();
            $bill = SupplierBill::withoutGlobalScopes()->whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if ($bill->status !== 'posted') {
                throw ValidationException::withMessages(['amount' => __('ui.px_already_cancelled')]);
            }

            $amount = round((float) $d['amount'], 2);
            $left   = $bill->balance();

            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => __('ui.bl_amount_needed')]);
            }
            if ($amount > $left + 0.004) {
                throw ValidationException::withMessages(['amount' => __('ui.px_more_than_owed', ['owed' => number_format($left, 2)])]);
            }
            if ($date->lessThan($bill->bill_date)) {
                throw ValidationException::withMessages(['paid_on' => __('ui.px_paid_before_bill')]);
            }

            AccountingPeriods::assertOpen($bill->company_id, $date, 'paid_on');
            // a bill is paid by the branch it belongs to, one of the whole clinic or of a shared asset by the branch that is chosen
            $chosen = $d['branch_id'] ?? null;
            $branch = $d['paid_from'] === 'cash' && $chosen && self::isOfSharedAsset($bill) ? (int) $chosen : ($bill->branch_id ?: self::branchFor($by, $chosen));
            self::assertCanPay($bill->company_id, $d['paid_from'], $branch, $amount, $date, 'amount');

            $payment = SupplierPayment::withoutGlobalScopes()->create([
                'company_id' => $bill->company_id, 'branch_id' => $branch, 'supplier_bill_id' => $bill->id, 'paid_on' => $date->toDateString(), 'amount' => $amount,
                'paid_from' => $d['paid_from'], 'reference' => $d['reference'] ?? null, 'status' => 'posted', 'created_by' => $by->id,
            ] + self::nextNumber(SupplierPayment::class, 'PY', $bill->company_id, $date));

            $entry = JournalService::post($bill->company_id, $date, "Payment {$payment->number} — bill {$bill->number}", PayablesMath::paymentLines($amount, $d['paid_from']), $payment, $branch, $by->id, 'paid_on');
            $payment->update(['journal_entry_id' => $entry->id]);
            $bill->update(['paid_amount' => round((float) $bill->paid_amount + $amount, 2)]);

            return $payment->refresh();
        });
    }

    public static function voidPayment(SupplierPayment $payment, User $by, string $reason): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $by, $reason) {
            Company::query()->whereKey($payment->company_id)->lockForUpdate()->first();
            $payment = SupplierPayment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== 'posted') {
                throw ValidationException::withMessages(['reason' => __('ui.px_already_voided')]);
            }

            JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($payment->journal_entry_id), "Payment {$payment->number} voided: {$reason}", $by->id, null, 'reason');

            $bill = SupplierBill::withoutGlobalScopes()->whereKey($payment->supplier_bill_id)->lockForUpdate()->firstOrFail();
            $bill->update(['paid_amount' => round(max(0, (float) $bill->paid_amount - (float) $payment->amount), 2)]);
            $payment->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr($reason, 0, 255)]);

            return $payment->refresh();
        });
    }
}

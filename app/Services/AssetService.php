<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\DepreciationLine;
use App\Models\DepreciationRun;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\DepreciationMath;
use App\Support\FundingMath;
use App\Support\Numbering;
use App\Support\PayablesMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fixed assets: the register, monthly depreciation, selling and scrapping.
 *
 *  · BUYING (source "purchase") puts the cost in the books against cash, the bank or the owner's own money. An asset the clinic already owned
 *    (source "opening") is only registered — its cost and wear are already in the opening balances.
 *  · DEPRECIATION is run up to a month and catches up every month not yet charged. One run, one entry per branch: the cost (depreciation expense)
 *    against the wear (accumulated depreciation). Only the latest run can be cancelled.
 *  · SELLING or SCRAPPING first charges depreciation up to the month before, then removes the cost and the wear and records the gain or loss.
 *  · Depreciation is in FULL months: it starts the month AFTER the purchase (unless another month is chosen) and stops the month before a sale.
 *  · With more than one branch an asset may belong to none: the branches share it. Its depreciation then has no branch, but the money that buys it,
 *    and the money it is sold for, always moves in a real branch.
 *  · A purchase is paid NOW, ON CREDIT from a supplier (a supplier bill with a payment plan) or through a BANK LOAN (a repayment schedule).
 */
class AssetService
{
    // ── registering ─────────────────────────────────────────────────────

    /**
     * @param  array{name: string, name_ar?: ?string, category: string, serial_no?: ?string, notes?: ?string, branch_id?: ?int, purchase_date: string, cost: float,
     *         salvage_value?: float, source: string, opening_accumulated?: float, life_months: int, start_month: string, funding?: string, down_payment?: float, paid_from?: ?string,
     *         supplier_id?: ?int, plan?: array, lender?: ?string, loan_rows?: array}  $d
     *
     * How a purchase is paid for (source "purchase"): funding "paid" = all now (cash, bank or the owner's money); "credit" = a part now (the down payment) and the rest
     * owed to a supplier on a payment plan; "loan" = a part now and the rest lent by a bank, repaid on a schedule.
     */
    public static function register(User $by, array $d): FixedAsset
    {
        self::assertTerms($d);

        $date    = Carbon::parse($d['purchase_date'])->startOfDay();
        $source  = $d['source'];
        $funding = $source === 'purchase' ? ($d['funding'] ?? 'paid') : 'paid';
        $cost    = round((float) $d['cost'], 2);
        $down    = $funding === 'paid' ? $cost : round((float) ($d['down_payment'] ?? 0), 2);
        $owed    = round($cost - $down, 2);
        $plan    = [];
        $loanRows = [];

        if ($date->greaterThan(today())) {
            throw ValidationException::withMessages(['purchase_date' => __('ui.px_future_date')]);
        }
        self::assertStart($d['start_month'], $date);

        if ($source === 'purchase') {
            OpeningBalanceService::assertNotBefore($by->company_id, $date, 'purchase_date', 'ui.fa_before_start');
            if ($down > 0 && empty($d['paid_from'])) {
                throw ValidationException::withMessages(['paid_from' => __('ui.fa_paid_from_needed')]);
            }

            if ($funding !== 'paid') {
                if ($down < 0 || $owed <= 0.004) {
                    throw ValidationException::withMessages(['down_payment' => __('ui.fa_down_too_big')]);
                }
            }

            if ($funding === 'credit') {
                if (empty($d['supplier_id']) || ! Supplier::query()->where('is_active', true)->whereKey((int) $d['supplier_id'])->exists()) {
                    throw ValidationException::withMessages(['supplier_id' => __('ui.px_supplier_needed')]);
                }
                $made = FundingMath::plan($owed, (array) ($d['plan'] ?? []));
                self::assertPlan($made['problem'], 'plan', $owed, $made['rows']);
                $plan = $made['rows'];
                self::assertDatesFrom($plan, 'plan', $date);
            }

            if ($funding === 'loan') {
                if (trim((string) ($d['lender'] ?? '')) === '') {
                    throw ValidationException::withMessages(['lender' => __('ui.fa_lender_needed')]);
                }
                $made = FundingMath::loanRows($owed, (array) ($d['loan_rows'] ?? []));
                self::assertPlan($made['problem'], 'loan_rows', $owed, $made['rows'], 'principal');
                $loanRows = $made['rows'];
                self::assertDatesFrom($loanRows, 'loan_rows', $date);
            }
        }

        return DB::transaction(function () use ($by, $d, $date, $source, $funding, $cost, $down, $owed, $plan, $loanRows) {
            [$seq, $code] = FixedAsset::nextNumber($by->company_id);
            $branch = ! empty($d['branch_id']) ? (int) $d['branch_id'] : PayablesService::branchFor($by, ($d['paid_from'] ?? null) === 'cash' ? ($d['cash_branch_id'] ?? null) : null);     // the branch whose money pays for it
            $shared = empty($d['branch_id']) && self::canBeShared($by->company_id);

            $asset = FixedAsset::withoutGlobalScopes()->create([
                'company_id' => $by->company_id, 'branch_id' => $shared ? null : $branch, 'seq' => $seq, 'code' => $code, 'name' => trim($d['name']), 'name_ar' => $d['name_ar'] ?? null, 'category' => $d['category'],
                'serial_no' => $d['serial_no'] ?? null, 'notes' => $d['notes'] ?? null, 'purchase_date' => $date->toDateString(), 'cost' => $cost,
                'salvage_value' => round((float) ($d['salvage_value'] ?? 0), 2), 'opening_accumulated' => $source === 'opening' ? round((float) ($d['opening_accumulated'] ?? 0), 2) : 0,
                'life_months' => (int) $d['life_months'], 'start_month' => $d['start_month'], 'source' => $source, 'paid_from' => $source === 'purchase' && $down > 0 ? $d['paid_from'] : null,
                'funding' => $funding, 'down_payment' => $source === 'purchase' ? $down : 0, 'supplier_id' => $funding === 'credit' ? (int) $d['supplier_id'] : null,
                'status' => 'active', 'created_by' => $by->id,
            ]);

            if ($source === 'purchase') {
                if ($down > 0 && in_array($d['paid_from'], ['cash', 'bank'], true)) {
                    PayablesService::assertCanPay($by->company_id, $d['paid_from'], $branch, $down, $date, 'cost');
                }

                $entry = JournalService::post($by->company_id, $date, "Bought {$asset->code} {$asset->name}",
                    FundingMath::purchaseLines($asset->category, $cost, $down, $d['paid_from'] ?? null, $funding === 'credit' ? $owed : 0.0, $funding === 'loan' ? $owed : 0.0), $asset, $branch, $by->id, 'purchase_date');

                $links = ['purchase_entry_id' => $entry->id];
                if ($funding === 'credit') {
                    $links['supplier_bill_id'] = PayablesService::recordAssetBill($by, $asset, (int) $d['supplier_id'], $owed, $plan, $entry->id, $branch)->id;
                }
                if ($funding === 'loan') {
                    $links['loan_id'] = LoanService::open($by, $asset, (string) $d['lender'], $owed, $loanRows, $branch)->id;
                }
                $asset->update($links);
            }

            return $asset->refresh();
        });
    }

    /**
     * Change a registered asset. The description can always change; the money terms only before any depreciation, and for a purchased asset
     * never the cost, the category or the date (they are in the books).
     */
    public static function update(FixedAsset $asset, array $d): FixedAsset
    {
        if ($asset->status !== 'active') {
            throw ValidationException::withMessages(['status' => __('ui.fa_not_active')]);
        }

        $changes = ['name' => trim($d['name']), 'name_ar' => $d['name_ar'] ?? null, 'serial_no' => $d['serial_no'] ?? null, 'notes' => $d['notes'] ?? null];
        if (! empty($d['branch_id'])) {
            $changes['branch_id'] = (int) $d['branch_id'];
        } elseif (array_key_exists('branch_id', $d) && self::canBeShared($asset->company_id)) {
            $changes['branch_id'] = null;
        }

        $money = ['salvage_value' => round((float) ($d['salvage_value'] ?? $asset->salvage_value), 2), 'life_months' => (int) ($d['life_months'] ?? $asset->life_months), 'start_month' => $d['start_month'] ?? $asset->start_month];
        $moneyChanged = $money['salvage_value'] != $asset->salvage_value || $money['life_months'] != $asset->life_months || $money['start_month'] !== $asset->start_month;

        if ($asset->source === 'opening') {
            $money += [
                'cost' => round((float) ($d['cost'] ?? $asset->cost), 2), 'opening_accumulated' => round((float) ($d['opening_accumulated'] ?? $asset->opening_accumulated), 2),
                'category' => $d['category'] ?? $asset->category, 'purchase_date' => $d['purchase_date'] ?? $asset->purchase_date->toDateString(),
            ];
            $moneyChanged = $moneyChanged || $money['cost'] != $asset->cost || $money['opening_accumulated'] != $asset->opening_accumulated || $money['category'] !== $asset->category;
        } elseif ((isset($d['cost']) && round((float) $d['cost'], 2) != $asset->cost) || (isset($d['category']) && $d['category'] !== $asset->category)) {
            throw ValidationException::withMessages(['cost' => __('ui.fa_cost_locked')]);
        }

        if ($moneyChanged && ($asset->accumulated > 0 || $asset->last_month !== null)) {
            throw ValidationException::withMessages(['life_months' => __('ui.fa_terms_locked')]);
        }

        $bought = Carbon::parse($money['purchase_date'] ?? $asset->purchase_date)->startOfDay();
        $moved  = ! $bought->isSameDay($asset->purchase_date);
        if ($moved && $bought->greaterThan(today())) {
            throw ValidationException::withMessages(['purchase_date' => __('ui.px_future_date')]);
        }
        if ($moved || $money['start_month'] !== $asset->start_month) {
            self::assertStart($money['start_month'], $bought);
        }

        self::assertTerms($money + ['cost' => $asset->cost, 'opening_accumulated' => $asset->opening_accumulated] + ['source' => $asset->source]);

        $asset->update($changes + $money);

        return $asset->refresh();
    }

    /** Take a mistaken asset out of the register, before any depreciation: its purchase entry is reversed. */
    public static function cancel(FixedAsset $asset, User $by, string $reason): FixedAsset
    {
        return DB::transaction(function () use ($asset, $by, $reason) {
            Company::query()->whereKey($asset->company_id)->lockForUpdate()->first();
            $asset = FixedAsset::withoutGlobalScopes()->whereKey($asset->id)->lockForUpdate()->firstOrFail();

            if ($asset->status !== 'active') {
                throw ValidationException::withMessages(['reason' => __('ui.fa_not_active')]);
            }
            if (DepreciationLine::withoutGlobalScopes()->where('asset_id', $asset->id)->exists()) {
                throw ValidationException::withMessages(['reason' => __('ui.fa_cancel_depreciated')]);
            }

            // what was owed for it must be untouched: no payment on its bill, no repayment of its loan
            $bill = $asset->supplier_bill_id ? SupplierBill::withoutGlobalScopes()->find($asset->supplier_bill_id) : null;
            if ($bill && ((float) $bill->paid_amount > 0.004 || SupplierPayment::withoutGlobalScopes()->where('supplier_bill_id', $bill->id)->where('status', 'posted')->exists())) {
                throw ValidationException::withMessages(['reason' => __('ui.fa_cancel_paid_bill')]);
            }
            $loan = $asset->loan_id ? Loan::withoutGlobalScopes()->find($asset->loan_id) : null;
            if ($loan && LoanInstallment::withoutGlobalScopes()->where('loan_id', $loan->id)->where('status', 'paid')->exists()) {
                throw ValidationException::withMessages(['reason' => __('ui.fa_cancel_paid_loan')]);
            }

            if ($asset->purchase_entry_id) {
                JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($asset->purchase_entry_id), "{$asset->code} removed from the register: {$reason}", $by->id, null, 'reason');
            }

            $bill?->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => mb_substr($reason, 0, 255)]);     // its entry is the asset's, reversed above
            $loan?->update(['status' => 'cancelled']);
            $asset->update(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255)]);

            return $asset->refresh();
        });
    }

    // ── depreciation ────────────────────────────────────────────────────

    /**
     * What would be charged if depreciation were run up to this month.
     *
     * @return array{rows: array<int, array<string, mixed>>, total: float}
     */
    public static function preview(string $month): array
    {
        $rows = [];

        foreach (FixedAsset::query()->where('status', 'active')->orderBy('code')->get() as $a) {
            $due = $a->dueUpTo($month);
            if ($due > 0.004) {
                $rows[] = [
                    'id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'name_ar' => $a->name_ar, 'branch_id' => $a->branch_id,
                    'from' => $a->last_month ? self::nextMonth($a->last_month) : $a->start_month, 'to' => $month, 'amount' => $due,
                ];
            }
        }

        return ['rows' => $rows, 'total' => round(array_sum(array_column($rows, 'amount')), 2)];
    }

    public static function run(User $by, string $month): DepreciationRun
    {
        $first = Carbon::parse($month.'-01')->startOfDay();
        if ($first->greaterThan(today())) {
            throw ValidationException::withMessages(['month' => __('ui.fa_future_month')]);
        }

        return DB::transaction(function () use ($by, $month, $first) {
            Company::query()->whereKey($by->company_id)->lockForUpdate()->first();

            $assets = FixedAsset::withoutGlobalScopes()->where('company_id', $by->company_id)->where('status', 'active')->orderBy('code')->get()->filter(fn (FixedAsset $a) => $a->dueUpTo($month) > 0.004);
            if ($assets->isEmpty()) {
                throw ValidationException::withMessages(['month' => __('ui.fa_nothing_due', ['month' => $month])]);
            }

            $date    = $first->copy()->endOfMonth()->startOfDay()->min(today());
            $default = self::canBeShared($by->company_id) ? null : PayablesService::branchFor($by);
            $run     = DepreciationRun::withoutGlobalScopes()->create([
                'company_id' => $by->company_id, 'month' => $month, 'status' => 'posted', 'posted_by' => $by->id,
            ] + self::nextNumber(DepreciationRun::class, 'DR', $by->company_id, $first));

            $total   = 0.0;
            $entries = [];

            foreach ($assets->groupBy(fn (FixedAsset $a) => $a->branch_id ?: $default) as $branchId => $group) {
                $sum = 0.0;

                foreach ($group as $a) {
                    $amount = $a->dueUpTo($month);
                    DepreciationLine::withoutGlobalScopes()->create([
                        'company_id' => $by->company_id, 'run_id' => $run->id, 'asset_id' => $a->id, 'from_month' => $a->last_month ? self::nextMonth($a->last_month) : $a->start_month,
                        'to_month' => $month, 'amount' => $amount,
                    ]);
                    $a->update(['accumulated' => round($a->accumulated + $amount, 2), 'last_month' => $month]);
                    $sum += $amount;
                }

                $sum = round($sum, 2);
                $entries[] = JournalService::post($by->company_id, $date, "Depreciation {$run->number} — {$month}", DepreciationMath::runLines($sum), $run, (int) $branchId ?: null, $by->id, 'month')->id;
                $total += $sum;
            }

            $run->update(['total' => round($total, 2), 'entry_ids' => $entries]);

            return $run->refresh();
        });
    }

    /** Take back the latest run, on the days it was dated, so that its month is right when it is run again (and only while none of its assets has been sold or scrapped since). */
    public static function cancelRun(DepreciationRun $run, User $by, string $reason): DepreciationRun
    {
        return DB::transaction(function () use ($run, $by, $reason) {
            Company::query()->whereKey($run->company_id)->lockForUpdate()->first();
            $run = DepreciationRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($run->status !== 'posted') {
                throw ValidationException::withMessages(['reason' => __('ui.fa_run_not_posted')]);
            }
            $later = DepreciationRun::withoutGlobalScopes()->where('company_id', $run->company_id)->where('status', 'posted')->where('id', '>', $run->id)->exists();
            if ($later) {
                throw ValidationException::withMessages(['reason' => __('ui.fa_run_latest_only')]);
            }

            $lines = DepreciationLine::withoutGlobalScopes()->where('run_id', $run->id)->get();
            $gone  = FixedAsset::withoutGlobalScopes()->whereIn('id', $lines->pluck('asset_id'))->where('status', '!=', 'active')->exists();
            if ($gone) {
                throw ValidationException::withMessages(['reason' => __('ui.fa_run_disposed')]);
            }

            foreach ((array) $run->entry_ids as $id) {
                $entry = JournalEntry::withoutGlobalScopes()->findOrFail($id);
                JournalService::reverse($entry, "Depreciation {$run->number} cancelled: {$reason}", $by->id, $entry->date, 'reason');
            }

            foreach ($lines as $l) {
                $asset = FixedAsset::withoutGlobalScopes()->find($l->asset_id);
                $l->delete();
                $last  = DepreciationLine::withoutGlobalScopes()->where('asset_id', $asset->id)->max('to_month');
                $asset->update(['accumulated' => round(max(0, $asset->accumulated - $l->amount), 2), 'last_month' => $last]);
            }

            $run->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => mb_substr($reason, 0, 255)]);

            return $run->refresh();
        });
    }

    // ── selling and scrapping ───────────────────────────────────────────

    /**
     * @param  array{method: string, date: string, proceeds?: float, proceeds_to?: ?string, note?: ?string, cash_branch_id?: ?int}  $d  cash_branch_id: of a shared asset, whose cash takes the money
     */
    public static function dispose(FixedAsset $asset, User $by, array $d): FixedAsset
    {
        $date = Carbon::parse($d['date'])->startOfDay();

        return DB::transaction(function () use ($asset, $by, $d, $date) {
            Company::query()->whereKey($asset->company_id)->lockForUpdate()->first();
            $asset = FixedAsset::withoutGlobalScopes()->whereKey($asset->id)->lockForUpdate()->firstOrFail();

            if ($asset->status !== 'active') {
                throw ValidationException::withMessages(['status' => __('ui.fa_not_active')]);
            }
            if ($date->greaterThan(today())) {
                throw ValidationException::withMessages(['date' => __('ui.px_future_date')]);
            }
            if ($date->lessThan($asset->purchase_date)) {
                throw ValidationException::withMessages(['date' => __('ui.fa_dispose_before_purchase')]);
            }

            $month    = $date->format('Y-m');
            $previous = DepreciationMath::previousMonth($month);
            if ($asset->last_month !== null && $asset->last_month >= $month) {
                throw ValidationException::withMessages(['date' => __('ui.fa_dispose_after_run', ['month' => $asset->last_month])]);
            }

            $proceeds = ($d['method'] === 'sold') ? round((float) ($d['proceeds'] ?? 0), 2) : 0.0;
            if ($proceeds > 0 && ! in_array($d['proceeds_to'] ?? null, ['cash', 'bank'], true)) {
                throw ValidationException::withMessages(['proceeds_to' => __('ui.fa_proceeds_to_needed')]);
            }

            $catchUp = $asset->dueUpTo($previous);
            $before  = round($asset->opening_accumulated + $asset->accumulated, 2);
            $lines   = DepreciationMath::disposalLines($asset->category, $asset->cost, $before, $catchUp, $proceeds, $d['proceeds_to'] ?? null);

            $shared  = ! $asset->branch_id && self::canBeShared($asset->company_id);
            $branch  = $asset->branch_id ?: ($shared ? null : PayablesService::branchFor($by));
            $memo    = ($d['method'] === 'sold' ? 'Sold' : 'Scrapped')." {$asset->code} {$asset->name}";

            // the gain or loss of a shared asset is of no branch, but cash is always in the drawer of one: it comes in by an entry of its own, through 2000 as a shared expense does
            if ($shared && $proceeds > 0 && $d['proceeds_to'] === 'cash') {
                $lines = array_map(fn (array $l) => $l['account'] === '1000' ? ['account' => PayablesMath::SUPPLIERS] + $l : $l, $lines);
                JournalService::post($asset->company_id, $date, "Cash of: {$memo}", [
                    ['account' => '1000', 'debit' => $proceeds, 'credit' => 0], ['account' => PayablesMath::SUPPLIERS, 'debit' => 0, 'credit' => $proceeds],
                ], $asset, PayablesService::branchFor($by, $d['cash_branch_id'] ?? null), $by->id, 'date');
            }

            $entry = JournalService::post($asset->company_id, $date, $memo, $lines, $asset, $branch, $by->id, 'date');

            if ($catchUp > 0.004) {
                DepreciationLine::withoutGlobalScopes()->create([
                    'company_id' => $asset->company_id, 'run_id' => null, 'asset_id' => $asset->id, 'from_month' => $asset->last_month ? self::nextMonth($asset->last_month) : $asset->start_month,
                    'to_month' => $previous, 'amount' => $catchUp,
                ]);
            }

            $asset->update([
                'accumulated' => round($asset->accumulated + $catchUp, 2), 'last_month' => $catchUp > 0.004 ? $previous : $asset->last_month, 'status' => 'disposed', 'disposed_on' => $date->toDateString(),
                'disposal_method' => $d['method'], 'disposal_proceeds' => $proceeds, 'disposal_entry_id' => $entry->id, 'disposal_note' => $d['note'] ?? null,
            ]);

            return $asset->refresh();
        });
    }

    // ── does the register agree with the books? ─────────────────────────

    /**
     * Cost and wear in the register against the books (accounts 1300, 1310, 1390). A difference means something was booked without the register
     * (typically equipment typed in the opening balances).
     *
     * @return array<string, array{register: float, books: float, difference: float}>
     */
    public static function agreement(int $companyId): array
    {
        $active = FixedAsset::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'active')->get();
        $books  = DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->where('journal_lines.company_id', $companyId)
            ->whereIn('accounts.code', ['1300', '1310', '1390'])->groupBy('accounts.code')->selectRaw('accounts.code as code, sum(debit) - sum(credit) as b')->pluck('b', 'code');

        $reg = [
            'medical' => round((float) $active->where('category', 'medical')->sum('cost'), 2), 'furniture' => round((float) $active->where('category', 'furniture')->sum('cost'), 2),
            'accumulated' => round((float) $active->sum(fn (FixedAsset $a) => $a->totalAccumulated()), 2),
        ];
        $led = ['medical' => (float) ($books['1300'] ?? 0), 'furniture' => (float) ($books['1310'] ?? 0), 'accumulated' => -(float) ($books['1390'] ?? 0)];

        return collect($reg)->map(fn ($r, $k) => ['register' => $r, 'books' => round($led[$k], 2), 'difference' => round($r - $led[$k], 2)])->all();
    }

    // ── helpers ─────────────────────────────────────────────────────────

    public static function nextMonth(string $month): string
    {
        return Carbon::parse($month.'-01')->addMonthNoOverflow()->format('Y-m');
    }

    /** Refuse a payment plan or a repayment schedule that is empty, has a row of nothing, or does not add up — saying by how much. */
    private static function assertPlan(?string $problem, string $field, float $total, array $rows, string $key = 'amount'): void
    {
        if ($problem === null) {
            return;
        }

        $sum = round(array_sum(array_column($rows, $key)), 2);

        throw ValidationException::withMessages([$field => match ($problem) {
            'empty'    => __('ui.fa_plan_empty'),
            'negative' => __('ui.fa_plan_negative'),
            default    => __('ui.fa_plan_sum', ['total' => number_format($total, 2), 'sum' => number_format($sum, 2), 'diff' => number_format(abs($total - $sum), 2)]),
        }]);
    }

    private static function assertDatesFrom(array $rows, string $field, Carbon $date): void
    {
        foreach ($rows as $r) {
            if (Carbon::parse($r['due_date'])->lessThan($date)) {
                throw ValidationException::withMessages([$field => __('ui.fa_plan_before_purchase')]);
            }
        }
    }

    /** An asset that belongs to no branch makes sense only when there is more than one. */
    public static function canBeShared(int $companyId): bool
    {
        return Branch::withoutGlobalScopes()->where('company_id', $companyId)->count() > 1;
    }

    private static function assertStart(string $month, Carbon $bought): void
    {
        if ($month < $bought->format('Y-m')) {
            throw ValidationException::withMessages(['start_month' => __('ui.fa_start_before')]);
        }
    }

    private static function assertTerms(array $d): void
    {
        $cost = round((float) $d['cost'], 2);
        $salvage = round((float) ($d['salvage_value'] ?? 0), 2);
        $opening = round((float) ($d['opening_accumulated'] ?? 0), 2);

        if ($cost <= 0) {
            throw ValidationException::withMessages(['cost' => __('ui.fa_cost_positive')]);
        }
        if ($salvage + $opening > $cost + 0.004) {
            throw ValidationException::withMessages(['salvage_value' => __('ui.fa_salvage_too_big')]);
        }
        if ((int) $d['life_months'] < 1) {
            throw ValidationException::withMessages(['life_months' => __('ui.fa_life_positive')]);
        }
    }

    private static function nextNumber(string $model, string $prefix, int $companyId, Carbon $date): array
    {
        $ym  = Numbering::ym($date->year, $date->month);
        $seq = ((int) $model::withoutGlobalScopes()->where('company_id', $companyId)->where('series_ym', $ym)->max('seq')) + 1;

        return ['number' => Numbering::format($prefix, $date->year, $date->month, $seq), 'series_ym' => $ym, 'seq' => $seq];
    }
}

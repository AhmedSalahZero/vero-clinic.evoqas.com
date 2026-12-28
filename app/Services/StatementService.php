<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\YearClosing;
use App\Support\StatementMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Reads the books and hands the totals to StatementMath: profit & loss, what we own and owe, and cash flow. */
class StatementService
{
    /** The financial year is the calendar year. */
    public static function yearStart(Carbon|string $date): Carbon
    {
        return Carbon::parse($date)->startOfYear();
    }

    /**
     * Net (debit minus credit) of every account that has activity, with its type.
     *
     * @param array{from?:?string,to?:?string,branch?:?int,opening?:string} $f  opening: 'all' | 'only' | 'none' | 'before' (see openingBalances)
     * @return array<string,array{code:string,type:string,net:float}>
     */
    private static function totals(int $companyId, array $f): array
    {
        $q = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.company_id', $companyId)
            ->when(! empty($f['from']), fn ($b) => $b->where('e.date', '>=', $f['from']))
            ->when(! empty($f['to']), fn ($b) => $b->where('e.date', '<=', $f['to']))
            ->when(! empty($f['branch']), fn ($b) => $b->where('e.branch_id', $f['branch']))
            ->when(($f['skip_opening'] ?? false), fn ($b) => $b->where('e.is_opening_balance', false))
            // The year-end entry only moves profit to retained earnings; the profit and loss and the cash flow must not see it.
            ->when(($f['skip_closing'] ?? false), fn ($b) => $b->where(fn ($w) => $w->whereNull('e.source_type')->orWhere('e.source_type', '!=', YearClosing::class)))
            ->when(isset($f['skip_closing_from']), fn ($b) => $b->where(fn ($w) => $w->whereNull('e.source_type')->orWhere('e.source_type', '!=', YearClosing::class)->orWhere('e.date', '<', $f['skip_closing_from'])))
            ->when(isset($f['before']), fn ($b) => $b->where(fn ($w) => $w->where('e.date', '<', $f['before'])->orWhere(fn ($o) => $o->where('e.is_opening_balance', true)->where('e.date', '<=', $f['to']))))
            ->groupBy('a.code', 'a.type')->selectRaw('a.code as code, a.type as type, coalesce(sum(l.debit) - sum(l.credit), 0) as net');

        $out = [];
        foreach ($q->get() as $r) {
            $out[$r->code] = ['code' => $r->code, 'type' => $r->type, 'net' => round((float) $r->net, 2)];
        }

        return $out;
    }

    private static function names(int $companyId): array
    {
        return Account::withoutGlobalScopes()->where('company_id', $companyId)->get(['code', 'name', 'name_ar'])->keyBy('code')->map(fn ($a) => ['name' => $a->name, 'name_ar' => $a->name_ar])->all();
    }

    private static function dress(array $section, array $names): array
    {
        $section['lines'] = array_map(fn ($l) => $l + (isset($l['code'], $names[$l['code']]) ? $names[$l['code']] : ['name' => null, 'name_ar' => null]), $section['lines']);

        return $section;
    }

    public static function income(int $companyId, string $from, string $to, ?int $branch): array
    {
        $rows = array_values(array_filter(self::totals($companyId, ['from' => $from, 'to' => $to, 'branch' => $branch, 'skip_opening' => true, 'skip_closing' => true]), fn ($r) => in_array($r['type'], ['income', 'expense'], true)));

        return StatementMath::income($rows);
    }

    public static function balance(int $companyId, string $asOf): array
    {
        $yearStart = self::yearStart($asOf)->toDateString();
        // This year's own closing entry is left out, so on 31 December the year's profit still shows as "profit this year";
        // from 1 January it sits in retained earnings.
        $all       = self::totals($companyId, ['to' => $asOf, 'skip_closing_from' => $yearStart]);

        $bs      = array_values(array_filter($all, fn ($r) => in_array($r['type'], ['asset', 'liability', 'equity'], true)));
        $pl      = fn (array $rows) => -array_sum(array_map(fn ($r) => in_array($r['type'], ['income', 'expense'], true) ? $r['net'] : 0, $rows));
        $total   = $pl($all);                                                                   // every profit and loss so far
        $current = $pl(self::totals($companyId, ['from' => $yearStart, 'to' => $asOf, 'skip_closing' => true]));          // this year's
        $prior   = $total - $current;                                                           // earlier years, not yet moved to retained earnings

        $r = StatementMath::balanceSheet($bs, round($current, 2), round($prior, 2));
        $r['as_of'] = $asOf;

        return $r;
    }

    public static function cash(int $companyId, string $from, string $to, array $names): array
    {
        $before = Carbon::parse($from)->toDateString();
        $open   = array_map(fn ($r) => $r['net'], self::totals($companyId, ['to' => $to, 'before' => $before]));
        $close  = array_map(fn ($r) => $r['net'], self::totals($companyId, ['to' => $to]));
        $profit = StatementMath::income(array_values(array_filter(self::totals($companyId, ['from' => $from, 'to' => $to, 'skip_opening' => true, 'skip_closing' => true]), fn ($r) => in_array($r['type'], ['income', 'expense'], true))))['net_profit'];

        // P&L accounts are not part of the balance-sheet movements.
        $types = Account::withoutGlobalScopes()->where('company_id', $companyId)->pluck('type', 'code')->all();
        $bs    = fn (array $m) => array_filter($m, fn ($v, $code) => in_array($types[$code] ?? '', ['asset', 'liability', 'equity'], true), ARRAY_FILTER_USE_BOTH);

        // what the period's books say about equipment, so the cash flow can show the wear, a gain or loss on a sale, and the money from selling
        $pl = self::totals($companyId, ['from' => $from, 'to' => $to, 'skip_opening' => true, 'skip_closing' => true]);
        $assets = [
            'depreciation' => (float) ($pl['5400']['net'] ?? 0), 'gain' => -(float) ($pl['4110']['net'] ?? 0), 'loss' => (float) ($pl['5940']['net'] ?? 0),
            'proceeds' => (float) \App\Models\FixedAsset::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'disposed')->where('disposal_method', 'sold')
                ->whereBetween('disposed_on', [$from, $to])->sum('disposal_proceeds'),
        ];

        $r = StatementMath::cashFlow($bs($open), $bs($close), $profit, array_filter($assets, fn ($v) => abs($v) > 0.004));
        foreach (['operating', 'investing', 'financing'] as $k) {
            $r[$k] = self::dress($r[$k], $names);
        }

        return $r;
    }

    /** Is every month from the first to the last day of the period closed? Then the pack is final, otherwise it is a draft. */
    public static function isFinal(int $companyId, string $from, string $to): bool
    {
        $m = Carbon::parse($from)->startOfMonth();
        $end = Carbon::parse($to)->startOfMonth();
        while ($m->lte($end)) {
            if (! AccountingPeriods::isClosed($companyId, $m)) {
                return false;
            }
            $m->addMonth();
        }

        return true;
    }

    /** All three statements for a period (and, when asked, the same period a year earlier). */
    public static function pack(Company $company, string $from, string $to, ?int $branch, bool $compare): array
    {
        $id    = $company->id;
        $names = self::names($id);
        $pf    = Carbon::parse($from)->subYear()->toDateString();
        $pt    = Carbon::parse($to)->subYear()->toDateString();
        $prevYearEnd = self::yearStart($to)->subDay()->toDateString();
        $b     = $branch ? Branch::withoutGlobalScopes()->where('company_id', $id)->find($branch) : null;

        $inc  = self::income($id, $from, $to, $b?->id);
        $incP = $compare ? self::income($id, $pf, $pt, $b?->id) : null;
        $bal  = self::balance($id, $to);
        $balP = $compare ? self::balance($id, $prevYearEnd) : null;

        $finish = function (array $cur, ?array $prior, array $keys) use ($names) {
            foreach ($keys as $k) {
                $cur[$k] = self::dress(StatementMath::align($cur[$k], $prior[$k] ?? null), $names);
            }

            return $cur;
        };

        return [
            'period' => ['from' => $from, 'to' => $to], 'compare' => $compare, 'currency' => $company->currency,
            'branch' => $b ? ['id' => $b->id, 'name' => $b->name, 'name_ar' => $b->name_ar] : null,
            'income' => ['current' => $finish($inc, $incP, ['revenue', 'discounts', 'cost', 'opex', 'other_income', 'other_expense']), 'prior' => $incP, 'prior_period' => ['from' => $pf, 'to' => $pt]],
            'balance' => ['current' => $finish($bal, $balP, ['current_assets', 'fixed_assets', 'current_liabilities', 'long_term_liabilities', 'equity']), 'prior' => $balP, 'prior_as_of' => $prevYearEnd],
            'cash' => self::cash($id, $from, $to, $names),
            'is_final' => self::isFinal($id, $from, $to),
        ];
    }
}

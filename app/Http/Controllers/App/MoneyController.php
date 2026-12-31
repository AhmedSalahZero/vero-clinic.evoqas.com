<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\MoneyMovement;
use App\Services\Audit;
use App\Services\CashBalance;
use App\Services\ExpenseDrawer;
use App\Services\MoneyService;
use App\Services\PayablesService;
use App\Support\Branches;
use App\Support\FinancialRules;
use App\Support\ListExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Cash and bank: money moved between the two, the owner's money, and paying over what payroll held back. The rules are in MoneyService. */
class MoneyController extends Controller
{
    public function index(Request $request)
    {
        $user    = auth()->user();
        $company = $user->company;
        $kinds   = MoneyService::kindsFor($user);

        $q      = trim((string) $request->query('q', ''));
        $kind   = in_array($request->query('kind'), $kinds, true) ? (string) $request->query('kind') : '';
        $status = in_array($request->query('status'), ['posted', 'voided'], true) ? (string) $request->query('status') : '';
        $from   = (string) $request->query('from', '');
        $to     = (string) $request->query('to', '');

        $list = MoneyService::visible($user)->with('branch:id,name,name_ar', 'creator:id,name', 'shift:id,number,status')
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('number', 'like', "%{$q}%")->orWhere('reference', 'like', "%{$q}%")->orWhere('note', 'like', "%{$q}%")))
            ->when($kind !== '', fn ($b) => $b->where('kind', $kind))
            ->when($status !== '', fn ($b) => $b->where('status', $status))
            ->when($from !== '', fn ($b) => $b->whereDate('moved_on', '>=', $from))->when($to !== '', fn ($b) => $b->whereDate('moved_on', '<=', $to))
            ->orderByDesc('moved_on')->orderByDesc('id');

        if (ListExport::wanted($request)) {
            $t  = ListExport::t($request);
            $ar = ListExport::locale($request) === 'ar';
            $rows = $list->limit(ListExport::LIMIT)->get()->map(fn (MoneyMovement $m) => [
                $m->number, $m->moved_on->toDateString(), $t("mv_k_{$m->kind}"), ListExport::n($m->amount), $t("px_from_{$m->place}").($m->shift ? ' '.$m->shift->number : ''),
                $ar && $m->branch?->name_ar ? $m->branch->name_ar : (string) $m->branch?->name, (string) $m->creator?->name, (string) $m->reference, (string) $m->note, $m->status === 'voided' ? $t('px_voided') : '',
            ])->all();

            return ListExport::send($request, 'cash-and-bank', $t('mv_title'), [$t('px_col_no'), $t('px_col_date'), $t('mv_f_kind'), $t('au_col_amount'), $t('mv_f_place'), $t('px_f_branch'), $t('mv_col_by'), $t('mv_col_ref'), $t('mv_col_note'), $t('px_col_status')],
                $rows, [], [20, 14, 26, 14, 24, 20, 22, 20, 36, 12]);
        }

        $branches = Branches::choices();
        $ids      = $branches->pluck('id')->all();
        $current  = Branches::current() ?: null;

        return Inertia::render('Money/Index', [
            'movements' => $list->paginate($request->boolean('print') ? ListExport::LIMIT : 25)->withQueryString()->through(fn (MoneyMovement $m) => [
                'id' => $m->id, 'number' => $m->number, 'date' => $m->moved_on->toDateString(), 'kind' => $m->kind, 'amount' => (float) $m->amount, 'place' => $m->place,
                'shift' => $m->shift?->number, 'drawer_closed' => $m->shift !== null && ! $m->shift->isOpen(), 'branch' => $m->branch?->only(['name', 'name_ar']), 'by' => $m->creator?->name,
                'reference' => $m->reference, 'note' => $m->note, 'status' => $m->status, 'void_reason' => $m->void_reason,
            ]),
            'filters'     => ['q' => $q, 'kind' => $kind, 'status' => $status, 'from' => $from, 'to' => $to],
            'kinds'       => $kinds,
            'branch_list' => $branches,
            'branch'      => PayablesService::branchFor($user),
            'all_branches' => $current === null && $branches->count() > 1,
            'drawers'     => ExpenseDrawer::choices($user, $ids),
            'safes'       => ExpenseDrawer::safe($company->id, $ids),
            'balances'    => ['cash' => round(CashBalance::ledger($company->id, $current), 2), 'bank' => round(CashBalance::ledger($company->id, null, '1010'), 2)],
            'owed'        => collect(MoneyService::OWED)->only($kinds)->map(fn (string $code) => MoneyService::owed($company->id, $code))->all(),
            'currency'    => $company->currency,
            'today'       => today()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = auth()->user();
        $d = $request->validate([
            'kind'      => ['required', Rule::in(MoneyService::KINDS)],
            'amount'    => ['required', ...FinancialRules::amount(0.01)],
            'moved_on'  => ['required', ...FinancialRules::date()],
            'place'     => [Rule::requiredIf(fn () => ! in_array($request->input('kind'), ['to_bank', 'to_cash'], true)), 'nullable', Rule::in(['cash', 'bank'])],
            'drawer'    => ['nullable', 'string', 'max:20'],
            'branch_id' => ['nullable', 'integer', ...Branches::rule($user->company_id)],
            'reference' => ['nullable', 'string', 'max:100'],
            'note'      => ['nullable', 'string', 'max:255'],
        ]);

        $m = MoneyService::record($user, $d);

        Audit::record('money.recorded', "Cash and bank {$m->number}: ".__("ui.mv_k_{$m->kind}", [], 'en'), $m, ['amount' => (float) $m->amount, 'place' => $m->place] + ($m->shift ? ['shift' => $m->shift->number] : []));

        return redirect()->route('money.index')->with('success', __('ui.mv_saved'));
    }

    public function void(Request $request, MoneyMovement $movement): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255'], 'money' => ['nullable', Rule::in([ExpenseDrawer::MISTAKE, ExpenseDrawer::RETURNED])]]);

        MoneyService::void($movement, auth()->user(), $d['reason'], $d['money'] ?? null);

        Audit::record('money.voided', "Voided {$movement->number}: {$d['reason']}", $movement, ['reason' => $d['reason']] + (isset($d['money']) ? ['money' => $d['money']] : []));

        return redirect()->route('money.index')->with('success', __('ui.mv_voided'));
    }
}

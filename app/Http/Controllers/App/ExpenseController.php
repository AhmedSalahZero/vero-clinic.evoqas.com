<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\Audit;
use App\Services\CashBalance;
use App\Services\ExpenseDrawer;
use App\Services\PayablesService;
use App\Support\Branches;
use App\Support\FinancialRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Expenses paid at once from the drawer or the bank (rent, utilities …), and the categories they are booked under. */
class ExpenseController extends Controller
{
    private const CATEGORY_ROLES = ['owner', 'accountant'];

    public function index(Request $request)
    {
        $user    = auth()->user();
        $company = $user->company;
        PayablesService::ensureCategories($company->id);

        $q      = trim((string) $request->query('q', ''));
        $cat    = (int) $request->query('category', 0);
        $status = (string) $request->query('status', '');
        $from   = (string) $request->query('from', '');
        $to     = (string) $request->query('to', '');

        $expenses = Expense::query()->inMyBranch()->with('category:id,name,name_ar', 'shift:id,number,status')
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('number', 'like', "%{$q}%")->orWhere('description', 'like', "%{$q}%")))
            ->when($cat > 0, fn ($b) => $b->where('category_id', $cat))
            ->when(in_array($status, ['posted', 'voided'], true), fn ($b) => $b->where('status', $status))
            ->when($from !== '', fn ($b) => $b->whereDate('expense_date', '>=', $from))->when($to !== '', fn ($b) => $b->whereDate('expense_date', '<=', $to))
            ->orderByDesc('expense_date')->orderByDesc('id');

        if (\App\Support\ListExport::wanted($request)) {
            $t  = \App\Support\ListExport::t($request);
            $ar = \App\Support\ListExport::locale($request) === 'ar';
            $of = Branches::column($ar, $t('fa_shared'));
            $rows = $expenses->limit(\App\Support\ListExport::LIMIT)->get()->map(fn (Expense $e) => [
                $e->number, $e->expense_date->toDateString(), $e->description, $ar && $e->category?->name_ar ? $e->category->name_ar : (string) $e->category?->name,
                $t('px_from_'.$e->paid_from).($e->shift ? ' '.$e->shift->number : ''), \App\Support\ListExport::n($e->total), $e->status === 'voided' ? $t('px_voided') : '', ...$of($e->branch_id),
            ])->all();

            return \App\Support\ListExport::send($request, 'expenses', $t('px_exp_title'), [$t('px_col_no'), $t('au_col_date'), $t('px_col_what'), $t('px_col_category'), $t('px_col_paid_from'), $t('px_col_total'), $t('px_col_status'), ...($of(null) ? [$t('px_f_branch')] : [])], $rows, [], [20, 14, 40, 22, 28, 14, 12, 18]);
        }

        $expenses = $expenses->paginate($request->boolean('print') ? \App\Support\ListExport::LIMIT : 25)->withQueryString()
            ->through(fn (Expense $e) => [
                'id' => $e->id, 'number' => $e->number, 'date' => $e->expense_date->toDateString(), 'description' => $e->description, 'category' => $e->category?->only(['name', 'name_ar']),
                'net' => (float) $e->net, 'vat' => (float) $e->vat, 'total' => (float) $e->total, 'paid_from' => $e->paid_from, 'shared' => $e->branch_id === null, 'shift' => $e->shift?->number, 'drawer_closed' => $e->shift !== null && ! $e->shift->isOpen(), 'status' => $e->status, 'has_receipt' => $e->receipt_path !== null,
                'void_reason' => $e->void_reason,
            ]);

        $month = today()->startOfMonth();
        $all   = Branches::current() === 0 && Branches::choices()->count() > 1;

        return Inertia::render('Expenses/Index', [
            'expenses'   => $expenses,
            'filters'    => ['q' => $q, 'category' => $cat ?: '', 'status' => $status, 'from' => $from, 'to' => $to],
            'categories' => ExpenseCategory::query()->where('is_active', true)->orderBy('id')->get(['id', 'name', 'name_ar', 'account_code']),
            'accounts'   => in_array($user->role, self::CATEGORY_ROLES, true)
                ? Account::query()->where('type', 'expense')->orderBy('code')->get(['code', 'name', 'name_ar']) : [],
            'branch_list'   => Branches::choices(),
            'drawers'    => ExpenseDrawer::choices($user, Branches::choices()->pluck('id')->all()),
            'branch'     => PayablesService::branchFor($user),
            'currency'   => $company->currency,
            'today'      => today()->toDateString(),
            'vat'        => ['on' => $company->hasFeature('vat'), 'rate' => (float) $company->setting('vat_rate')],
            'all_branches' => $all,
            'balances'   => [
                'cash' => round(CashBalance::ledger($company->id, $all ? null : PayablesService::branchFor($user), '1000'), 2),
                'bank' => round(CashBalance::ledger($company->id, null, '1010'), 2),
            ],
            'month_total' => (float) Expense::query()->inMyBranch()->where('status', 'posted')->where('expense_date', '>=', $month)->sum('net'),
            'can_manage_categories' => in_array($user->role, self::CATEGORY_ROLES, true),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = auth()->user();
        $d = $request->validate([
            'expense_date' => ['required', ...FinancialRules::date()],
            'category_id'  => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('company_id', $user->company_id)],
            'description'  => ['required', 'string', 'max:255'],
            'net'          => ['required', ...FinancialRules::amount(0.01)],
            'vat'          => ['nullable', 'boolean'],
            'paid_from'    => ['required', Rule::in(['cash', 'bank'])],
            'drawer'       => ['nullable', 'string', 'max:20'],
            'branch_id'    => ['nullable', 'integer', ...Branches::rule($user->company_id)],
            'cash_branch_id' => ['nullable', 'integer', ...Branches::rule($user->company_id)],
            'receipt'      => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', \App\Support\UploadRules::pdfImages(), 'max:4096'],
        ]);

        if ($file = $request->file('receipt')) {
            $d['receipt_path'] = $file->store("companies/{$user->company_id}/receipts", 'local');
            $d['receipt_name'] = mb_substr($file->getClientOriginalName(), 0, 255);
        }

        $expense = PayablesService::recordExpense($user, $d);

        Audit::record('expense.recorded', "Expense {$expense->number}: {$expense->description}", $expense, ['total' => (float) $expense->total, 'paid_from' => $expense->paid_from] + ($expense->shift ? ['shift' => $expense->shift->number] : []));

        return redirect()->route('expenses.index')->with('success', __('ui.px_expense_saved'));
    }

    public function void(Request $request, Expense $expense): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255'], 'money' => ['nullable', Rule::in([ExpenseDrawer::MISTAKE, ExpenseDrawer::RETURNED])]]);

        PayablesService::voidExpense($expense, auth()->user(), $d['reason'], $d['money'] ?? null);

        Audit::record('expense.voided', "Voided expense {$expense->number}: {$d['reason']}", $expense, ['reason' => $d['reason']] + ($expense->shift ? ['shift' => $expense->shift->number] : []) + (isset($d['money']) ? ['money' => $d['money']] : []));

        return redirect()->route('expenses.index')->with('success', __('ui.px_expense_voided'));
    }

    public function receipt(Expense $expense)
    {
        abort_unless($expense->receipt_path && Storage::disk('local')->exists($expense->receipt_path), 404);

        return Storage::disk('local')->download($expense->receipt_path, $expense->receipt_name ?: 'receipt');
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $user = auth()->user();
        abort_unless(in_array($user->role, self::CATEGORY_ROLES, true), 403, __('errors.forbidden'));

        $d = $request->validate([
            'name'         => ['required', 'string', 'max:100', Rule::unique('expense_categories', 'name')->where('company_id', $user->company_id)],
            'name_ar'      => ['nullable', 'string', 'max:100'],
            'account_code' => ['required', Rule::exists('accounts', 'code')->where('company_id', $user->company_id)->where('type', 'expense')],
        ]);

        $category = ExpenseCategory::create($d + ['company_id' => $user->company_id]);

        Audit::record('expense_category.created', "Added the expense category {$category->name}", $category, ['account' => $category->account_code]);

        return redirect()->route('expenses.index')->with('success', __('ui.px_category_saved'));
    }
}

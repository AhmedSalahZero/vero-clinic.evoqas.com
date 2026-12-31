<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Services\Audit;
use App\Services\CashBalance;
use App\Services\PayablesService;
use App\Support\Branches;
use App\Support\FinancialRules;
use App\Support\LedgerMath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Suppliers, the bills they send, and paying them. */
class BillController extends Controller
{
    /** Who may move money or undo a bill (the pharmacist records bills but does not pay them). */
    private const PAY_ROLES = ['owner', 'accountant', 'branch_manager'];

    private function mayPay(): bool
    {
        return in_array(auth()->user()->role, self::PAY_ROLES, true);
    }

    private function supplierRow(Supplier $s, ?float $owed = null): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'name_ar' => $s->name_ar, 'phone' => $s->phone, 'tax_number' => $s->tax_number, 'owed' => $owed ?? $s->owed()];
    }

    /** Every supplier we deal with, with what my branches owe him. */
    private function suppliersOwed(): \Illuminate\Support\Collection
    {
        $owed = SupplierBill::query()->inMyBranch()->where('status', 'posted')->selectRaw('supplier_id, sum(payable - paid_amount) as o')->groupBy('supplier_id')->pluck('o', 'supplier_id');

        return Supplier::query()->where('is_active', true)->orderBy('name')->get()->map(fn (Supplier $s) => $this->supplierRow($s, round((float) $owed->get($s->id, 0), 2)))->values();
    }

    public function index(Request $request)
    {
        $user    = auth()->user();
        $company = $user->company;

        $q        = trim((string) $request->query('q', ''));
        $status   = (string) $request->query('status', '');
        $supplier = (int) $request->query('supplier', 0);

        $bills = SupplierBill::query()->inMyBranch()->with('supplier:id,name,name_ar')
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('number', 'like', "%{$q}%")->orWhere('supplier_ref', 'like', "%{$q}%")
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%"))))
            ->when($supplier > 0, fn ($b) => $b->where('supplier_id', $supplier))
            ->when($status === 'cancelled', fn ($b) => $b->where('status', 'cancelled'))
            ->when($status === 'unpaid', fn ($b) => $b->where('status', 'posted')->where('paid_amount', '<=', 0.004))
            ->when($status === 'part', fn ($b) => $b->where('status', 'posted')->where('paid_amount', '>', 0.004)->whereRaw('paid_amount < payable - 0.004'))
            ->when($status === 'paid', fn ($b) => $b->where('status', 'posted')->whereRaw('paid_amount >= payable - 0.004'))
            ->orderByDesc('bill_date')->orderByDesc('id');

        if (\App\Support\ListExport::wanted($request)) {
            $t  = \App\Support\ListExport::t($request);
            $ar = \App\Support\ListExport::locale($request) === 'ar';
            if ($request->query('tab') === 'suppliers') {
                $rows = $this->suppliersOwed()->map(fn (array $s) => [$ar && $s['name_ar'] ? $s['name_ar'] : $s['name'], (string) $s['phone'], \App\Support\ListExport::n($s['owed'])])->all();

                return \App\Support\ListExport::send($request, 'suppliers', $t('px_suppliers'), [$t('px_col_supplier'), $t('px_s_phone'), $t('px_owed')], $rows, [], [30, 18, 16]);
            }
            $of = Branches::column($ar, $t('fa_shared'));
            $rows = $bills->limit(\App\Support\ListExport::LIMIT)->get()->map(fn (SupplierBill $b) => [
                $b->number, $b->bill_date->toDateString(), $b->due_date?->toDateString() ?? '', $ar && $b->supplier?->name_ar ? $b->supplier->name_ar : (string) $b->supplier?->name,
                \App\Support\ListExport::n($b->payable), \App\Support\ListExport::n($b->paid_amount), \App\Support\ListExport::n($b->balance()), $t('px_st_'.$b->payStatus()), ...$of($b->branch_id),
            ])->all();

            return \App\Support\ListExport::send($request, 'bills', $t('px_bills_title'), [$t('px_col_bill'), $t('au_col_date'), $t('px_col_due'), $t('px_col_supplier'), $t('px_col_payable'), $t('px_col_paid'), $t('px_col_balance'), $t('px_col_status'), ...($of(null) ? [$t('px_f_branch')] : [])], $rows, [], [20, 14, 14, 30, 14, 14, 14, 12, 18]);
        }

        $yesterday = today()->subDay()->toDateString();
        $bills = $bills->with('installments')->paginate($request->boolean('print') ? \App\Support\ListExport::LIMIT : 25)->withQueryString()
            ->through(fn (SupplierBill $b) => [
                'id' => $b->id, 'number' => $b->number, 'ref' => $b->supplier_ref, 'date' => $b->bill_date->toDateString(), 'due' => $b->due_date?->toDateString(), 'supplier' => $b->supplier?->only(['name', 'name_ar']),
                'payable' => (float) $b->payable, 'paid' => (float) $b->paid_amount, 'balance' => $b->balance(), 'status' => $b->payStatus(),
                'late' => $b->dueBy($yesterday) > 0.004,
            ]);

        $open = SupplierBill::query()->inMyBranch()->where('status', 'posted');

        return Inertia::render('Bills/Index', [
            'bills'     => $bills,
            'filters'   => ['q' => $q, 'status' => $status, 'supplier' => $supplier ?: ''],
            'suppliers' => $this->suppliersOwed(),
            'currency'  => $company->currency,
            'owed'      => round((float) (clone $open)->selectRaw('coalesce(sum(payable - paid_amount), 0) as o')->value('o'), 2),
            'late'      => round((clone $open)->whereRaw('payable - paid_amount > 0.004')->with('installments')->get()->sum(fn (SupplierBill $b) => $b->dueBy($yesterday)), 2),
            'can_pay'   => $this->mayPay(),
        ]);
    }

    private function supplierData(Request $request, ?Supplier $supplier = null): array
    {
        return $request->validate([
            'name'       => ['required', 'string', 'max:150', Rule::unique('suppliers', 'name')->where('company_id', auth()->user()->company_id)->ignore($supplier?->id)],
            'name_ar'    => ['nullable', 'string', 'max:150'],
            'phone'      => ['nullable', 'string', 'max:40'],
            'tax_number' => ['nullable', 'string', 'max:40'],
        ]);
    }

    public function storeSupplier(Request $request): RedirectResponse
    {
        $supplier = Supplier::create($this->supplierData($request) + ['company_id' => auth()->user()->company_id]);

        Audit::record('supplier.created', "Added the supplier {$supplier->name}", $supplier, []);

        return back()->with('success', __('ui.px_supplier_saved'));
    }

    public function updateSupplier(Request $request, Supplier $supplier): RedirectResponse
    {
        $supplier->update($this->supplierData($request, $supplier));

        Audit::record('supplier.updated', "Changed the supplier {$supplier->name}", $supplier, []);

        return back()->with('success', __('ui.px_supplier_changed'));
    }

    public function supplier(Supplier $supplier): Response
    {
        $bills    = $supplier->bills()->inMyBranch()->where('status', 'posted')->get();
        $payments = SupplierPayment::query()->whereIn('supplier_bill_id', $bills->pluck('id'))->where('status', 'posted')->with('bill:id,number')->get();

        // the supplier's account: a bill raises what we owe (shown as debit here), a payment lowers it (credit) — so a positive balance is "we owe"
        $rows = $bills->map(fn ($b) => ['date' => $b->bill_date->toDateString(), 'id' => $b->id, 'kind' => 'bill', 'number' => $b->number, 'debit' => (float) $b->payable, 'credit' => 0.0, 'order' => 0])
            ->concat($payments->map(fn ($p) => ['date' => $p->paid_on->toDateString(), 'id' => $p->bill?->id, 'kind' => 'payment', 'number' => $p->number, 'debit' => 0.0, 'credit' => (float) $p->amount, 'order' => 1]))
            ->sortBy([['date', 'asc'], ['order', 'asc'], ['number', 'asc']])->values()->all();

        $run = LedgerMath::running(0.0, $rows);

        return Inertia::render('Bills/Supplier', [
            'supplier' => $this->supplierRow($supplier), 'rows' => $run['rows'], 'owed' => $run['closing'], 'currency' => auth()->user()->company->currency,
        ]);
    }

    public function create(): Response
    {
        $user    = auth()->user();
        $company = $user->company;
        PayablesService::ensureCategories($company->id);

        return Inertia::render('Bills/Form', [
            'suppliers'  => Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_ar']),
            'categories' => ExpenseCategory::query()->where('is_active', true)->orderBy('id')->get(['id', 'name', 'name_ar']),
            'branch_list'   => Branches::choices(),
            'branch'     => PayablesService::branchFor($user),
            'all_branches' => Branches::current() === 0 && Branches::choices()->count() > 1,
            'currency'   => $company->currency,
            'today'      => today()->toDateString(),
            'vat'        => ['on' => $company->hasFeature('vat'), 'rate' => (float) $company->setting('vat_rate')],
            'wht'        => ['on' => $company->hasFeature('wht'), 'rate' => (float) $company->setting('wht_purchases')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = auth()->user();
        $d = $request->validate([
            'supplier_id'          => ['required', 'integer', Rule::exists('suppliers', 'id')->where('company_id', $user->company_id)],
            'supplier_ref'         => ['nullable', 'string', 'max:60'],
            'bill_date'            => ['required', ...FinancialRules::date()],
            'due_date'             => ['nullable', ...FinancialRules::dueDate()],
            'lines'                => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.category_id'  => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('company_id', $user->company_id)],
            'lines.*.description'  => ['required', 'string', 'max:255'],
            'lines.*.amount'       => ['required', ...FinancialRules::amount(0.01)],
            'vat'                  => ['nullable', 'boolean'],
            'wht'                  => ['nullable', 'boolean'],
            'wht_rate'             => ['nullable', 'numeric', 'min:0', 'max:100'],
            'notes'                => ['nullable', 'string', 'max:1000'],
            'branch_id'            => ['nullable', 'integer', ...Branches::rule($user->company_id)],
            'receipt'              => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', \App\Support\UploadRules::pdfImages(), 'max:4096'],
        ]);

        if ($file = $request->file('receipt')) {
            $d['receipt_path'] = $file->store("companies/{$user->company_id}/receipts", 'local');
            $d['receipt_name'] = mb_substr($file->getClientOriginalName(), 0, 255);
        }

        $bill = PayablesService::recordBill($user, $d);

        Audit::record('bill.recorded', "Bill {$bill->number}", $bill, ['payable' => (float) $bill->payable]);

        return redirect()->route('bills.show', $bill)->with('success', __('ui.px_bill_saved'));
    }

    public function show(SupplierBill $bill): Response
    {
        $user = auth()->user();
        // no branch of its own, or an asset the branches share: the cash of which one?
        [$branches, $payer] = $bill->branch_id === null || PayablesService::isOfSharedAsset($bill) ? PayablesService::cashBranches($user, $bill->branch_id) : [collect(), PayablesService::branchFor($user)];
        $bill->load(['supplier:id,name,name_ar', 'lines.category:id,name,name_ar', 'payments']);

        return Inertia::render('Bills/Show', [
            'bill' => [
                'id' => $bill->id, 'number' => $bill->number, 'ref' => $bill->supplier_ref, 'date' => $bill->bill_date->toDateString(), 'due' => $bill->due_date?->toDateString(), 'supplier' => $bill->supplier?->only(['id', 'name', 'name_ar']),
                'shared' => $bill->branch_id === null && ! $bill->is_opening,
                'net' => (float) $bill->net, 'vat_rate' => (float) $bill->vat_rate, 'vat' => (float) $bill->vat, 'wht_rate' => (float) $bill->wht_rate, 'wht' => (float) $bill->wht,
                'payable' => (float) $bill->payable, 'paid' => (float) $bill->paid_amount, 'balance' => $bill->balance(), 'status' => $bill->payStatus(),
                'notes' => $bill->is_opening || $bill->fixed_asset_id ? null : $bill->notes,     // on those two the program wrote it
                'cancel_reason' => $bill->cancel_reason, 'has_receipt' => $bill->receipt_path !== null, 'entry_id' => $bill->journal_entry_id,
                'asset' => $bill->fixed_asset_id ? \App\Models\FixedAsset::query()->inMyBranch()->whereKey($bill->fixed_asset_id)->first(['id', 'code', 'name', 'name_ar']) : null,
                'plan' => $bill->plan(),
                'lines' => $bill->lines->map(fn ($l) => ['description' => $l->description, 'category' => $l->category?->only(['name', 'name_ar']), 'amount' => (float) $l->amount])->values(),
                'payments' => $bill->payments->map(fn ($p) => [
                    'id' => $p->id, 'number' => $p->number, 'date' => $p->paid_on->toDateString(), 'amount' => (float) $p->amount, 'paid_from' => $p->paid_from, 'reference' => $p->reference,
                    'status' => $p->status, 'void_reason' => $p->void_reason, 'can_void' => Branches::allows($p->branch_id),
                ])->values(),
            ],
            'currency' => $user->company->currency,
            'today'    => today()->toDateString(),
            'branch'   => $payer,
            'balances' => [
                'cash' => round(CashBalance::ledger($user->company_id, $bill->branch_id ?: $payer, '1000'), 2),
                'bank' => round(CashBalance::ledger($user->company_id, null, '1010'), 2),
            ],
            'pay_branches' => $branches->map(fn ($b) => $b->only(['id', 'name', 'name_ar']) + ['cash' => round(CashBalance::ledger($user->company_id, $b->id, '1000'), 2)])->values(),
            'can_pay'  => $this->mayPay(),
        ]);
    }

    public function pay(Request $request, SupplierBill $bill): RedirectResponse
    {
        abort_unless($this->mayPay(), 403, __('errors.forbidden'));
        $user = auth()->user();

        $d = $request->validate([
            'amount'    => ['required', ...FinancialRules::amount(0.01)],
            'paid_from' => ['required', Rule::in(['cash', 'bank'])],
            'paid_on'   => ['required', ...FinancialRules::date()],
            'reference' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer', ...Branches::rule($user->company_id)],
        ]);

        $payment = PayablesService::payBill($bill, $user, $d);

        Audit::record('bill.paid', "Payment {$payment->number} for bill {$bill->number}", $payment, ['amount' => (float) $payment->amount, 'paid_from' => $payment->paid_from]);

        return redirect()->route('bills.show', $bill)->with('success', __('ui.px_payment_saved'));
    }

    public function voidPayment(Request $request, SupplierPayment $payment): RedirectResponse
    {
        abort_unless($this->mayPay(), 403, __('errors.forbidden'));
        Branches::assertAllows($payment->branch_id, $payment->bill->branch_id);
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        PayablesService::voidPayment($payment, auth()->user(), $d['reason']);

        Audit::record('bill.payment_voided', "Voided payment {$payment->number}: {$d['reason']}", $payment, ['reason' => $d['reason']]);

        return redirect()->route('bills.show', $payment->supplier_bill_id)->with('success', __('ui.px_payment_voided'));
    }

    public function cancel(Request $request, SupplierBill $bill): RedirectResponse
    {
        abort_unless($this->mayPay(), 403, __('errors.forbidden'));
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        PayablesService::cancelBill($bill, auth()->user(), $d['reason']);

        Audit::record('bill.cancelled', "Cancelled bill {$bill->number}: {$d['reason']}", $bill, ['reason' => $d['reason']]);

        return redirect()->route('bills.show', $bill)->with('success', __('ui.px_bill_cancelled'));
    }

    public function receipt(SupplierBill $bill)
    {
        abort_unless($bill->receipt_path && Storage::disk('local')->exists($bill->receipt_path), 404);

        return Storage::disk('local')->download($bill->receipt_path, $bill->receipt_name ?: 'receipt');
    }
}

<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DepreciationLine;
use App\Models\DepreciationRun;
use App\Models\FixedAsset;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\SupplierBill;
use App\Services\AssetService;
use App\Services\Audit;
use App\Services\LoanService;
use App\Support\DepreciationMath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Fixed assets: the register, monthly depreciation, selling and scrapping. For the owner and the accountant.
 * The clinic gives the life in YEARS; it is kept in months.
 */
class AssetController extends Controller
{
    public function index(Request $request): Response
    {
        $company = auth()->user()->company;
        $status  = in_array($request->query('status'), ['active', 'disposed', 'all'], true) ? $request->query('status') : 'active';
        $q       = trim((string) $request->query('q', ''));
        $month   = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('month')) ? (string) $request->query('month') : (today()->day <= 10 ? today()->subMonthNoOverflow()->format('Y-m') : today()->format('Y-m'));

        $active = FixedAsset::query()->where('status', 'active')->get();
        $now    = today()->format('Y-m');

        $assets = FixedAsset::query()->with('branch:id,name,name_ar')->where('status', '!=', 'cancelled')
            ->when($status !== 'all', fn ($b) => $b->where('status', $status))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")->orWhere('serial_no', 'like', "%{$q}%")))
            ->orderBy('code')->paginate(25)->withQueryString()->through(fn (FixedAsset $a) => $this->row($a));

        return Inertia::render('Assets/Index', [
            'assets'  => $assets,
            'filters' => ['q' => $q, 'status' => $status],
            'tiles'   => [
                'cost' => round((float) $active->sum('cost'), 2), 'accumulated' => round((float) $active->sum(fn (FixedAsset $a) => $a->totalAccumulated()), 2),
                'book' => round((float) $active->sum(fn (FixedAsset $a) => $a->bookValue()), 2),
                'monthly' => round((float) $active->filter(fn (FixedAsset $a) => $a->bookValue() - $a->salvage_value > 0.004 && DepreciationMath::monthIndex($a->start_month, $now) <= $a->life_months)->sum(fn (FixedAsset $a) => $a->monthly()), 2),
            ],
            'agreement' => AssetService::agreement($company->id),
            'month'   => $month,
            'preview' => AssetService::preview($month),
            'runs'    => DepreciationRun::query()->orderByDesc('id')->limit(24)->get()->map(fn (DepreciationRun $r) => ['id' => $r->id, 'number' => $r->number, 'month' => $r->month, 'status' => $r->status, 'total' => $r->total])->values(),
            'latest_run' => DepreciationRun::query()->where('status', 'posted')->max('id'),
            'financing' => $this->financingOverview(),
            'tab'     => in_array($request->query('tab'), ['depreciation', 'financing'], true) ? $request->query('tab') : 'register',
            'currency' => $company->currency,
            'this_month' => $now,
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(FixedAsset $asset): Response
    {
        return $this->form($asset);
    }

    public function store(Request $request): RedirectResponse
    {
        $asset = AssetService::register(auth()->user(), $this->validated($request));
        Audit::record('asset.registered', "Registered {$asset->code} {$asset->name}", $asset, ['cost' => $asset->cost, 'source' => $asset->source]);

        return redirect()->route('assets.show', $asset)->with('success', __('ui.fa_added', ['code' => $asset->code]));
    }

    public function update(Request $request, FixedAsset $asset): RedirectResponse
    {
        $data = $this->validated($request, $asset);
        AssetService::update($asset, $data);
        Audit::record('asset.updated', "Changed {$asset->code} {$asset->name}", $asset, ['code' => $asset->code]);

        return redirect()->route('assets.show', $asset)->with('success', __('ui.fa_saved'));
    }

    public function show(FixedAsset $asset): Response
    {
        $asset->load('branch:id,name,name_ar');
        $company = auth()->user()->company;
        $prev    = DepreciationMath::previousMonth(today()->format('Y-m'));

        return Inertia::render('Assets/Show', [
            'a'        => $this->row($asset) + [
                'name_ar' => $asset->name_ar, 'serial_no' => $asset->serial_no, 'notes' => $asset->notes, 'salvage_value' => $asset->salvage_value, 'opening_accumulated' => $asset->opening_accumulated,
                'source' => $asset->source, 'paid_from' => $asset->paid_from, 'last_month' => $asset->last_month, 'disposed_on' => $asset->disposed_on?->toDateString(), 'disposal_method' => $asset->disposal_method,
                'disposal_proceeds' => $asset->disposal_proceeds, 'disposal_note' => $asset->disposal_note, 'depreciable' => $asset->depreciable(),
            ],
            'history'  => DepreciationLine::query()->where('asset_id', $asset->id)->orderBy('id')->get()->map(fn (DepreciationLine $l) => [
                'id' => $l->id, 'from' => $l->from_month, 'to' => $l->to_month, 'amount' => $l->amount, 'run' => $l->run_id ? DepreciationRun::query()->whereKey($l->run_id)->value('number') : null,
            ])->values(),
            'book_today' => $asset->status === 'active' ? round($asset->bookValue() - $asset->dueUpTo($prev), 2) : null,
            'funding'  => $this->funding($asset),
            'today'    => today()->toDateString(),
            'currency' => $company->currency,
            'locked'   => $asset->accumulated > 0 || $asset->last_month !== null,
        ]);
    }

    public function cancel(Request $request, FixedAsset $asset): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        AssetService::cancel($asset, auth()->user(), $data['reason']);
        Audit::record('asset.cancelled', "Removed {$asset->code} from the register", $asset, ['reason' => $data['reason']]);

        return redirect()->route('assets.index')->with('success', __('ui.fa_cancelled'));
    }

    public function dispose(Request $request, FixedAsset $asset): RedirectResponse
    {
        $data = $request->validate([
            'method'      => ['required', Rule::in(['sold', 'scrapped'])],
            'date'        => ['required', 'date'],
            'proceeds'    => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'proceeds_to' => ['nullable', Rule::in(['cash', 'bank'])],
            'note'        => ['nullable', 'string', 'max:255'],
        ]);

        $asset = AssetService::dispose($asset, auth()->user(), $data);
        Audit::record('asset.disposed', ucfirst($asset->disposal_method)." {$asset->code} {$asset->name}", $asset, ['proceeds' => $asset->disposal_proceeds, 'date' => $data['date']]);

        return back()->with('success', __($asset->disposal_method === 'sold' ? 'ui.fa_sold' : 'ui.fa_scrapped'));
    }

    // ── loan repayments ─────────────────────────────────────────────────

    public function payInstallment(Request $request, LoanInstallment $installment): RedirectResponse
    {
        $data = $request->validate(['paid_from' => ['required', Rule::in(['cash', 'bank'])], 'paid_on' => ['required', 'date']]);

        $installment = LoanService::pay($installment, auth()->user(), $data);
        Audit::record('loan.repaid', "Repayment {$installment->sequence} of loan {$installment->loan_id}", $installment, ['total' => $installment->total(), 'from' => $installment->paid_from]);

        return back()->with('success', __('ui.fa_loan_paid'));
    }

    public function voidInstallment(Request $request, LoanInstallment $installment): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        LoanService::void($installment, auth()->user(), $data['reason']);
        Audit::record('loan.repayment_voided', "Voided repayment {$installment->sequence} of loan {$installment->loan_id}", $installment, ['reason' => $data['reason']]);

        return back()->with('success', __('ui.fa_loan_voided'));
    }

    // ── depreciation ────────────────────────────────────────────────────

    public function run(Request $request): RedirectResponse
    {
        $data = $request->validate(['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);

        $run = AssetService::run(auth()->user(), $data['month']);
        Audit::record('asset.depreciation_run', "Depreciation {$run->number} up to {$run->month}", $run, ['total' => $run->total]);

        return redirect('/assets?tab=depreciation&month='.$run->month)->with('success', __('ui.fa_run_done', ['number' => $run->number]));
    }

    public function cancelRun(Request $request, DepreciationRun $run): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        AssetService::cancelRun($run, auth()->user(), $data['reason']);
        Audit::record('asset.depreciation_cancelled', "Cancelled depreciation {$run->number}", $run, ['reason' => $data['reason']]);

        return back()->with('success', __('ui.fa_run_cancelled'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function validated(Request $request, ?FixedAsset $asset = null): array
    {
        $companyId = auth()->user()->company_id;

        $d = $request->validate([
            'name'          => ['required', 'string', 'max:255'],
            'name_ar'       => ['nullable', 'string', 'max:255'],
            'category'      => ['required', Rule::in(FixedAsset::CATEGORIES)],
            'serial_no'     => ['nullable', 'string', 'max:60'],
            'notes'         => ['nullable', 'string', 'max:2000'],
            'branch_id'     => ['nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $companyId)],
            'purchase_date' => ['required', 'date'],
            'cost'          => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'salvage_value' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'source'        => $asset ? ['nullable'] : ['required', Rule::in(['purchase', 'opening'])],
            'opening_accumulated' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'life_years'    => ['required', 'numeric', 'min:0.5', 'max:60'],
            'start_month'   => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'paid_from'     => ['nullable', Rule::in(['cash', 'bank', 'owner'])],
            'funding'       => ['nullable', Rule::in(['paid', 'credit', 'loan'])],
            'down_payment'  => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'supplier_id'   => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'plan'          => ['nullable', 'array', 'max:36'],
            'plan.*.mode'   => ['required', Rule::in(['percent', 'amount'])],
            'plan.*.value'  => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'plan.*.due_date' => ['required', 'date'],
            'lender'        => ['nullable', 'string', 'max:255'],
            'loan_rows'     => ['nullable', 'array', 'max:120'],
            'loan_rows.*.due_date'  => ['required', 'date'],
            'loan_rows.*.principal' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'loan_rows.*.interest'  => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);

        $d['source'] = $asset ? $asset->source : $d['source'];
        $d['life_months'] = (int) round((float) $d['life_years'] * 12);
        unset($d['life_years']);
        // depreciation starts the month AFTER the purchase (an asset already owned: this month), unless the clinic chooses another
        $d['start_month'] = $d['start_month'] ?? (($d['source'] ?? $asset?->source) === 'opening' ? today()->format('Y-m') : AssetService::nextMonth(substr($d['purchase_date'], 0, 7)));
        $d['funding'] = $d['funding'] ?? 'paid';
        return $d;
    }

    private function form(?FixedAsset $asset): Response
    {
        return Inertia::render('Assets/Form', [
            'a' => $asset ? $this->row($asset) + ['name_ar' => $asset->name_ar, 'serial_no' => $asset->serial_no, 'notes' => $asset->notes, 'salvage_value' => $asset->salvage_value, 'opening_accumulated' => $asset->opening_accumulated,
                'source' => $asset->source, 'branch_id' => $asset->branch_id, 'paid_from' => $asset->paid_from] : null,
            'locked' => $asset ? ($asset->accumulated > 0 || $asset->last_month !== null) : false,
            'categories' => FixedAsset::CATEGORIES,
            'branches' => Branch::query()->orderBy('id')->get(['id', 'name', 'name_ar'])->all(),
            'suppliers' => \App\Models\Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_ar'])->all(),
            'today' => today()->toDateString(),
            'this_month' => today()->format('Y-m'),
            'currency' => auth()->user()->company->currency,
        ]);
    }

    /** How an asset was paid for: the part paid now, the supplier's bill and its plan, or the loan and its repayments. */
    private function funding(FixedAsset $a): array
    {
        $bill = $a->supplier_bill_id ? SupplierBill::query()->with('supplier:id,name,name_ar')->find($a->supplier_bill_id) : null;
        $loan = $a->loan_id ? Loan::query()->find($a->loan_id) : null;

        return [
            'kind' => $a->funding, 'down_payment' => $a->down_payment,
            'bill' => $bill ? ['id' => $bill->id, 'number' => $bill->number, 'status' => $bill->status, 'payable' => (float) $bill->payable, 'paid' => (float) $bill->paid_amount, 'balance' => $bill->balance(),
                'supplier' => $bill->supplier?->only(['name', 'name_ar']), 'plan' => $bill->plan()] : null,
            'loan' => $loan ? ['id' => $loan->id, 'code' => $loan->code, 'lender' => $loan->lender, 'principal' => $loan->principal, 'status' => $loan->status, 'outstanding' => $loan->outstanding(),
                'installments' => $loan->installments()->get()->map(fn (LoanInstallment $i) => [
                    'id' => $i->id, 'sequence' => $i->sequence, 'due_date' => $i->due_date->toDateString(), 'principal' => $i->principal, 'interest' => $i->interest, 'total' => $i->total(),
                    'status' => $i->status, 'paid_on' => $i->paid_on?->toDateString(), 'paid_from' => $i->paid_from,
                ])->values()->all()] : null,
        ];
    }

    /** Loans and unpaid credit purchases, with what is owed and when the next payment is due. */
    private function financingOverview(): array
    {
        $loans = Loan::query()->where('status', '!=', 'cancelled')->orderBy('code')->get()->map(function (Loan $l) {
            $next = $l->installments()->where('status', 'due')->orderBy('due_date')->first();

            return [
                'id' => $l->id, 'code' => $l->code, 'lender' => $l->lender, 'principal' => $l->principal, 'outstanding' => $l->outstanding(), 'status' => $l->status,
                'next' => $next ? ['date' => $next->due_date->toDateString(), 'amount' => $next->total()] : null,
                'asset' => $l->asset_id ? FixedAsset::query()->whereKey($l->asset_id)->first(['id', 'code', 'name', 'name_ar']) : null,
            ];
        })->values();

        $credit = SupplierBill::query()->whereNotNull('fixed_asset_id')->where('status', 'posted')->with('supplier:id,name,name_ar')->orderBy('number')->get()->map(function (SupplierBill $b) {
            $next = collect($b->plan())->first(fn ($r) => $r['remaining'] > 0.004);

            return [
                'id' => $b->id, 'number' => $b->number, 'supplier' => $b->supplier?->only(['name', 'name_ar']), 'payable' => (float) $b->payable, 'balance' => $b->balance(),
                'next' => $next ? ['date' => $next['due_date'], 'amount' => $next['remaining']] : null,
                'asset' => FixedAsset::query()->whereKey($b->fixed_asset_id)->first(['id', 'code', 'name', 'name_ar']),
            ];
        })->values();

        return ['loans' => $loans, 'credit' => $credit];
    }

    private function row(FixedAsset $a): array
    {
        return [
            'id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'name_ar' => $a->name_ar, 'category' => $a->category, 'status' => $a->status,
            'branch' => $a->relationLoaded('branch') && $a->branch ? ['name' => $a->branch->name, 'name_ar' => $a->branch->name_ar] : null,
            'purchase_date' => $a->purchase_date->toDateString(), 'cost' => $a->cost, 'life_months' => $a->life_months, 'life_years' => round($a->life_months / 12, 2), 'start_month' => $a->start_month,
            'accumulated' => $a->totalAccumulated(), 'book_value' => $a->bookValue(), 'monthly' => $a->monthly(),
        ];
    }
}

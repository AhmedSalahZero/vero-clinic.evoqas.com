<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\TaxPayment;
use App\Services\Audit;
use App\Services\PayablesService;
use App\Services\TaxService;
use App\Support\Branches;
use App\Support\FinancialRules;
use App\Support\XlsxWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** VAT by month and the tax we withheld: figures, marking a month as filed, and paying the tax office. */
class TaxController extends Controller
{
    private const MANAGE = ['owner', 'accountant'];

    private function manage(): bool
    {
        return in_array(auth()->user()->role, self::MANAGE, true);
    }

    private function has(string $feature): bool
    {
        return auth()->user()->company->hasFeature($feature);
    }

    /** A month somebody files or opens again: never a guess, or another month would be filed. */
    private const MONTH = ['required', 'string', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/'];

    /** [year, month] from "2026-10", or last month by default (the month that is ready to file). */
    private function month(Request $r): array
    {
        $m = is_string($r->input('month')) ? $r->input('month') : '';
        if (preg_match('/^(\d{4})-(\d{2})$/', $m, $x) && (int) $x[2] >= 1 && (int) $x[2] <= 12 && (int) $x[1] >= 2000) {
            return [(int) $x[1], (int) $x[2]];
        }
        $d = today()->subMonthNoOverflow();

        return [$d->year, $d->month];
    }

    public function index(Request $request): Response
    {
        $u   = auth()->user();
        $id  = $u->company_id;
        [$y, $m] = $this->month($request);
        $wht = $this->has('wht');
        $vat = $this->has('vat');
        $tab = $wht && (! $vat || $request->query('tab') === 'wht') ? 'wht' : 'vat';
        $first = Carbon::create($y, $m, 1)->startOfDay();

        $payments = TaxPayment::query()->where('kind', $tab)->whereBetween('paid_on', [$first->toDateString(), $first->copy()->endOfMonth()->toDateString()])->orderByDesc('paid_on')->orderByDesc('id')->get()
            ->map(fn (TaxPayment $p) => ['id' => $p->id, 'number' => $p->number, 'date' => $p->paid_on->toDateString(), 'amount' => (float) $p->amount, 'paid_from' => $p->paid_from, 'reference' => $p->reference, 'status' => $p->status, 'void_reason' => $p->void_reason,
                'can_void' => $this->mayVoid($p)])->values();
        [$branches, $payer] = PayablesService::cashBranches($u);

        return Inertia::render('Tax/Index', [
            'tab' => $tab, 'month' => $first->format('Y-m'), 'vat_on' => $vat, 'wht_on' => $wht, 'currency' => $u->company->currency, 'today' => today()->toDateString(),
            'vat' => $tab === 'vat' ? TaxService::vatMonth($id, $y, $m) : null,
            'wht' => $tab === 'wht' ? TaxService::withholding($id, $y, $m) : null,
            'filed' => TaxService::isFiled($id, $y, $m),
            'can_file' => $this->manage() && $first->lt(today()->startOfMonth()),
            'can_pay' => $this->manage(), 'can_reopen' => $u->role === 'owner',
            'outstanding' => TaxService::outstanding($id, $tab),
            'payments' => $payments,
            'cash_branches' => $branches, 'cash_branch' => $payer,
        ]);
    }

    public function file(Request $request): RedirectResponse
    {
        abort_unless($this->manage() && $this->has('vat'), 403, __('errors.forbidden'));
        $request->validate(['month' => self::MONTH]);
        [$y, $m] = $this->month($request);
        TaxService::file(auth()->user(), $y, $m);
        Audit::record('tax.vat_filed', "VAT for {$y}-".sprintf('%02d', $m).' marked as filed', null, ['month' => sprintf('%04d-%02d', $y, $m)]);

        return back()->with('success', __('ui.tx_filed_ok'));
    }

    public function reopen(Request $request): RedirectResponse
    {
        abort_unless(auth()->user()->role === 'owner' && $this->has('vat'), 403, __('errors.forbidden'));
        $d = $request->validate(['month' => self::MONTH, 'reason' => ['required', 'string', 'min:3', 'max:255']]);
        [$y, $m] = $this->month($request);
        TaxService::reopen(auth()->user(), $y, $m);
        Audit::record('tax.vat_reopened', "VAT for {$d['month']} reopened: {$d['reason']}", null, ['month' => $d['month'], 'reason' => $d['reason']]);

        return back()->with('success', __('ui.tx_reopened_ok'));
    }

    public function pay(Request $request): RedirectResponse
    {
        abort_unless($this->manage(), 403, __('errors.forbidden'));
        $d = $request->validate([
            'kind'      => ['required', Rule::in(['vat', 'wht'])],
            'amount'    => ['required', ...FinancialRules::amount(0.01)],
            'paid_from' => ['required', Rule::in(['cash', 'bank'])],
            'paid_on'   => ['required', ...FinancialRules::date()],
            'reference' => ['nullable', 'string', 'max:100'],
            'cash_branch_id' => ['nullable', 'integer', ...Branches::rule(auth()->user()->company_id)],
        ]);
        abort_unless($this->has($d['kind']), 403, __('errors.forbidden'));

        $p = TaxService::pay(auth()->user(), $d['kind'], $d);
        Audit::record('tax.paid', "Paid {$p->amount} to the tax office ({$d['kind']}) {$p->number}", $p, ['amount' => (float) $p->amount, 'kind' => $d['kind']]);

        return back()->with('success', __('ui.tx_paid_ok'));
    }

    /** Voiding puts the cash back in the branch it left. The bank is of no branch. */
    private function mayVoid(TaxPayment $p): bool
    {
        return $p->paid_from !== 'cash' || Branches::allows($p->branch_id);
    }

    public function voidPayment(Request $request, TaxPayment $payment): RedirectResponse
    {
        abort_unless($this->manage() && $this->mayVoid($payment), 403, __('errors.forbidden'));
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        TaxService::voidPayment($payment, auth()->user(), $d['reason']);
        Audit::record('tax.payment_voided', "Voided tax payment {$payment->number}: {$d['reason']}", $payment, ['reason' => $d['reason']]);

        return back()->with('success', __('ui.tx_void_ok'));
    }

    public function excel(Request $request)
    {
        abort_unless($this->has('vat'), 403, __('errors.forbidden'));
        $u = auth()->user();
        [$y, $m] = $this->month($request);
        $v = TaxService::vatMonth($u->company_id, $y, $m);
        $loc = in_array($request->query('lang'), ['en', 'ar'], true) ? $request->query('lang') : app()->getLocale();
        $t = fn (string $k, array $r = []) => trans('ui.'.$k, $r, $loc);
        $n = fn ($x) => [(float) $x, 'n'];

        $rows = [
            [[$u->company->nameIn($loc), 't']], [[$t('tx_vat_return').' — '.sprintf('%04d-%02d', $y, $m), 'b']], [],
            [[$t('tx_sales'), 'h'], ['', 'h']],
            [$t('tx_taxable_sales'), $n($v['taxable_sales'])], [$t('tx_exempt_sales'), $n($v['exempt_sales'])],
            [$t('tx_credit_notes'), $n($v['credit_notes_base'])], [],
            [[$t('tx_vat'), 'h'], ['', 'h']],
            [$t('tx_charged'), $n($v['charged'])], [$t('tx_given_back'), $n(-$v['given_back'])], [[$t('tx_output'), 'b'], [(float) $v['output'], 'bn']],
            [[$t('tx_input'), 'b'], [(float) $v['input'], 'bn']],
            [[$t('tx_net'), 'b'], [(float) $v['net'], 'bn']],
            [$t('tx_bf'), $n($v['brought_forward'])], [$t('tx_paid_in_month'), $n(-$v['paid'])],
            [[$v['position'] >= 0 ? $t('tx_to_pay') : $t('tx_carry'), 'b'], [(float) abs($v['position']), 'bn']],
        ];
        $bytes = XlsxWriter::build([['name' => $t('tx_vat_return'), 'rows' => $rows, 'widths' => [48, 18], 'rtl' => $loc === 'ar']]);

        return response($bytes, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="vat-'.sprintf('%04d-%02d', $y, $m).'.xlsx"']);
    }
}

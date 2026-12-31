<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Claim;
use App\Models\ClaimInvoice;
use App\Models\ClaimPayment;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Rules\Day;
use App\Services\Audit;
use App\Services\ClaimService;
use App\Support\Aging;
use App\Support\Branches;
use App\Support\ClaimMath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Insurance claims: batches of insured invoices sent to an insurer, its answer, its payments, write-offs and the aging of what it owes. */
class ClaimController extends Controller
{
    public function index(Request $request): Response
    {
        $q      = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $tab    = $request->query('tab') === 'aging' ? 'aging' : 'claims';

        $claims = Claim::query()->inMyBranch()->with(['insurer:id,name,name_ar', 'lines' => fn ($l) => $l->where('state', 'open')])
            ->when(in_array($status, Claim::STATUSES, true), fn ($b) => $b->where('status', $status))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('number', 'like', "%{$q}%")->orWhere('reference', 'like', "%{$q}%")->orWhereHas('insurer', fn ($i) => $i->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%"))))
            ->orderByDesc('id')->paginate(25)->withQueryString()->through(fn (Claim $c) => $this->row($c));

        $approved = Claim::query()->inMyBranch()->with(['lines' => fn ($l) => $l->where('state', 'open')])->where('status', 'approved')->get();
        $rejected = Claim::query()->inMyBranch()->with(['lines' => fn ($l) => $l->where('state', 'open')])->where('status', 'rejected')->get();
        $since    = today()->subDays(90);
        $paid     = ClaimPayment::query()->inMyBranch()->with('claim:id,submitted_on')->where('status', 'posted')->where('received_on', '>=', $since)->get();
        $days     = $paid->filter(fn ($p) => $p->claim?->submitted_on)->map(fn ($p) => $p->claim->submitted_on->diffInDays($p->received_on, false));

        $claimable = ClaimService::claimable()->reorder()->selectRaw('insurer_id, count(*) as n')->groupBy('insurer_id')->pluck('n', 'insurer_id');

        return Inertia::render('Claims/Index', [
            'claims'   => $claims,
            'filters'  => ['q' => $q, 'status' => $status],
            'tab'      => $tab,
            'counts'   => ['all' => Claim::query()->inMyBranch()->count()] + collect(Claim::STATUSES)->mapWithKeys(fn ($s) => [$s => Claim::query()->inMyBranch()->where('status', $s)->count()])->all(),
            'tiles'    => [
                'sent'      => (float) Claim::query()->inMyBranch()->whereIn('status', ['submitted', 'pending'])->sum('claimed_amount'),
                'approved'  => round($approved->sum(fn (Claim $c) => $c->lines->sum(fn (ClaimInvoice $l) => $l->balance()['payable'])), 2),
                'rejected'  => round($rejected->sum(fn (Claim $c) => $c->lines->sum(fn (ClaimInvoice $l) => $l->balance()['rejected_left'])), 2),
                'rejected_count' => $rejected->count(),
                'collected' => round((float) $paid->sum('net'), 2),
                'avg_days'  => $days->isEmpty() ? null : (int) round($days->avg()),
            ],
            'insurers' => Insurer::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_ar'])->map(fn ($i) => [
                'id' => $i->id, 'name' => $i->name, 'name_ar' => $i->name_ar,
                'claimable' => (int) $claimable->get($i->id, 0),
            ])->values(),
            'aging'    => $tab === 'aging' ? $this->aging() : null,
            'currency' => auth()->user()->company->currency,
            'can_money' => in_array(auth()->user()->role, ClaimService::MONEY_ROLES, true),
        ]);
    }

    /** The invoices of an insurer that can go in a claim (for the "create a batch" window). */
    public function claimable(Request $request): JsonResponse
    {
        $d = $request->validate(['insurer_id' => ['required', 'integer', Rule::exists('insurers', 'id')->where('company_id', auth()->user()->company_id)]]);

        return response()->json(['invoices' => ClaimService::claimable((int) $d['insurer_id'])->with('patient:id,code,name,name_ar')->limit(300)->get()->map(fn (Invoice $i) => [
            'id' => $i->id, 'number' => $i->number, 'date' => $i->invoice_date->toDateString(), 'due' => $i->insurerDue(), 'total' => (float) $i->total,
            'patient' => ['code' => $i->patient?->code, 'name' => $i->patient?->name, 'name_ar' => $i->patient?->name_ar],
        ])->values()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'insurer_id'   => ['required', 'integer', Rule::exists('insurers', 'id')->where('company_id', auth()->user()->company_id)],
            'invoice_ids'  => ['required', 'array', 'min:1', 'max:'.ClaimService::MAX_INVOICES],
            'invoice_ids.*' => ['integer'],
            'reference'    => ['nullable', 'string', 'max:100'],
            'notes'        => ['nullable', 'string', 'max:2000'],
        ]);

        $claim = ClaimService::create(auth()->user(), Insurer::query()->findOrFail($d['insurer_id']), $d['invoice_ids'], $d['reference'] ?? null, $d['notes'] ?? null);

        Audit::record('claim.created', "Claim {$claim->number} for {$claim->insurer->name}", $claim, ['invoices' => count($d['invoice_ids']), 'amount' => (float) $claim->claimed_amount]);

        return redirect()->route('claims.show', $claim)->with('success', __('ui.bl_claim_created', ['number' => $claim->number]));
    }

    public function show(Claim $claim): Response
    {
        $user = auth()->user();
        $claim->load(['insurer', 'lines.invoice.patient', 'payments.receivedBy', 'writeoffs.invoice', 'writeoffs.creator']);

        $open     = $claim->lines->where('state', 'open');
        $payable  = round($open->sum(fn (ClaimInvoice $l) => $l->balance()['payable']), 2);
        $rejLeft  = round($open->sum(fn (ClaimInvoice $l) => $l->balance()['rejected_left']), 2);
        $isMoney  = in_array($user->role, ClaimService::MONEY_ROLES, true);
        $status   = $claim->status;

        // what the screen suggests when the insurer pays everything that is approved: the amount, and the tax each invoice carries
        $defaultTax = round($open->sum(fn (ClaimInvoice $l) => ($b = $l->balance()['payable']) > 0.004
            ? ClaimMath::withholding((float) $l->invoice->wht_amount, (float) $l->invoice->insurer_share - (float) $l->invoice->insurer_credited_amount, (float) $l->paid, (float) $l->withheld, $b) : 0), 2);

        $entries = $claim->entries()->with('lines.account')->get()->map(fn (JournalEntry $e) => [
            'id' => $e->id, 'number' => $e->number, 'date' => $e->date->toDateString(), 'memo' => $e->memo, 'reverses' => $e->reverses_id,
            'lines' => $e->lines->map(fn ($l) => ['code' => $l->account->code, 'name' => $l->account->name, 'name_ar' => $l->account->name_ar, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit])->values(),
        ])->values();

        return Inertia::render('Claims/Show', [
            'claim' => [
                'id' => $claim->id, 'number' => $claim->number, 'status' => $status, 'reference' => $claim->reference, 'notes' => $claim->notes,
                'submitted_on' => $claim->submitted_on?->toDateString(), 'responded_on' => $claim->responded_on?->toDateString(), 'claimed' => (float) $claim->claimed_amount,
                'approved' => (float) $claim->approved_amount, 'paid' => (float) $claim->paid_amount, 'withheld' => (float) $claim->withheld_amount, 'written_off' => (float) $claim->written_off_amount,
                'payable' => $payable, 'rejected_left' => $rejLeft, 'insurer' => ['id' => $claim->insurer->id, 'name' => $claim->insurer->name, 'name_ar' => $claim->insurer->name_ar, 'credit_terms_days' => $claim->insurer->credit_terms_days],
            ],
            'lines' => $claim->lines->map(function (ClaimInvoice $l) use ($status) {
                $b = $l->balance();

                return [
                    'id' => $l->id, 'state' => $l->state, 'claimed' => (float) $l->claimed, 'approved' => $l->approved === null ? null : (float) $l->approved, 'paid' => (float) $l->paid,
                    'withheld' => (float) $l->withheld, 'written_off' => (float) $l->written_off, 'reason' => $l->reason, 'payable' => $b['payable'], 'rejected_left' => $b['rejected_left'], 'outstanding' => $b['outstanding'],
                    'invoice' => ['id' => $l->invoice->id, 'number' => $l->invoice->number, 'date' => $l->invoice->invoice_date->toDateString(), 'wht_amount' => (float) $l->invoice->wht_amount,
                        'patient' => ['code' => $l->invoice->patient?->code, 'name' => $l->invoice->patient?->name, 'name_ar' => $l->invoice->patient?->name_ar]],
                    'can_release' => $l->state === 'open' && in_array($status, ['approved', 'rejected'], true) && $l->approved !== null && (float) $l->approved <= 0.004 && (float) $l->paid == 0 && (float) $l->written_off == 0,
                    'can_writeoff' => $l->state === 'open' && in_array($status, ['submitted', 'pending', 'approved', 'rejected'], true) && $b['outstanding'] > 0.004,
                ];
            })->values(),
            'payments' => $claim->payments->map(fn (ClaimPayment $p) => [
                'id' => $p->id, 'number' => $p->number, 'received_on' => $p->received_on->toDateString(), 'method' => $p->method, 'reference' => $p->reference, 'gross' => (float) $p->gross,
                'withheld' => (float) $p->withheld, 'net' => (float) $p->net, 'status' => $p->status, 'void_reason' => $p->void_reason, 'by' => $p->receivedBy?->name,
            ])->values(),
            'writeoffs' => $claim->writeoffs->map(fn ($w) => [
                'id' => $w->id, 'invoice' => $w->invoice?->number, 'amount' => (float) $w->amount, 'reason' => $w->reason, 'by' => $w->creator?->name, 'date' => $w->created_at->toDateString(),
            ])->values(),
            'entries' => $entries,
            'pay_default' => ['gross' => $payable, 'withheld' => $defaultTax],
            'can' => [
                'edit' => $status === 'draft', 'submit' => $status === 'draft' && $open->isNotEmpty(), 'pending' => $status === 'submitted', 'respond' => in_array($status, ['submitted', 'pending'], true),
                'pay' => $isMoney && $status === 'approved' && $payable > 0.004, 'writeoff' => $isMoney, 'void' => $isMoney, 'resubmit' => $status === 'rejected', 'delete' => $status === 'draft',
            ],
            'methods' => ClaimService::METHODS,
            'currency' => $user->company->currency,
        ]);
    }

    // ── actions ─────────────────────────────────────────────────────────

    public function add(Request $request, Claim $claim): RedirectResponse
    {
        $d = $request->validate(['invoice_ids' => ['required', 'array', 'min:1'], 'invoice_ids.*' => ['integer']]);

        ClaimService::add($claim, $d['invoice_ids']);

        return back()->with('success', __('ui.bl_claim_updated'));
    }

    public function remove(Request $request, Claim $claim): RedirectResponse
    {
        $d = $request->validate(['invoice_id' => ['required', 'integer']]);

        ClaimService::remove($claim, (int) $d['invoice_id']);

        return back()->with('success', __('ui.bl_claim_updated'));
    }

    public function destroy(Claim $claim): RedirectResponse
    {
        ClaimService::delete($claim);

        Audit::record('claim.deleted', "Deleted draft claim {$claim->number}", $claim);

        return redirect()->route('claims.index')->with('success', __('ui.bl_claim_deleted'));
    }

    public function submit(Request $request, Claim $claim): RedirectResponse
    {
        $d = $request->validate(['submitted_on' => ['nullable', 'date', new Day(Day::MONEY), 'before_or_equal:today'], 'reference' => ['nullable', 'string', 'max:100']]);

        $claim = ClaimService::submit($claim, auth()->user(), $d['submitted_on'] ?? null, $d['reference'] ?? null);

        Audit::record('claim.submitted', "Claim {$claim->number} sent to {$claim->insurer->name}", $claim, ['amount' => (float) $claim->claimed_amount]);

        return back()->with('success', __('ui.bl_claim_submitted', ['number' => $claim->number]));
    }

    public function pending(Claim $claim): RedirectResponse
    {
        $claim = ClaimService::markPending($claim);

        Audit::record('claim.pending', "Claim {$claim->number} is under review", $claim);

        return back()->with('success', __('ui.bl_claim_updated'));
    }

    public function respond(Request $request, Claim $claim): RedirectResponse
    {
        $d = $request->validate([
            'answers'                  => ['required', 'array', 'min:1', 'max:'.ClaimService::MAX_INVOICES],
            'answers.*.claim_invoice_id' => ['required', 'integer'],
            'answers.*.approved'       => ['required', 'numeric', 'min:0', 'max:999999999'],
            'answers.*.reason'         => ['nullable', 'string', 'max:255'],
        ]);

        $claim = ClaimService::respond($claim, $d['answers']);

        Audit::record('claim.responded', "Insurer answered claim {$claim->number}: {$claim->status}", $claim, ['approved' => (float) $claim->approved_amount, 'claimed' => (float) $claim->claimed_amount]);

        return back()->with('success', __('ui.bl_claim_answered'));
    }

    public function resubmit(Claim $claim): RedirectResponse
    {
        $claim = ClaimService::resubmit($claim, auth()->user());

        Audit::record('claim.resubmitted', "Claim {$claim->number} sent again", $claim);

        return back()->with('success', __('ui.bl_claim_resubmitted'));
    }

    public function release(Request $request, Claim $claim): RedirectResponse
    {
        $d = $request->validate(['claim_invoice_id' => ['required', 'integer']]);

        $line = $claim->lines()->whereKey($d['claim_invoice_id'])->first();
        ClaimService::release($claim, (int) $d['claim_invoice_id']);

        Audit::record('claim.released', "Invoice {$line?->invoice?->number} taken out of claim {$claim->number}", $claim);

        return back()->with('success', __('ui.bl_claim_released'));
    }

    public function pay(Request $request, Claim $claim): RedirectResponse
    {
        $d = $request->validate([
            'method'      => ['required', Rule::in(ClaimService::METHODS)],
            'gross'       => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'withheld'    => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'reference'   => ['nullable', 'string', 'max:100'],
            'received_on' => ['nullable', 'date', new Day(Day::MONEY), 'before_or_equal:today'],
        ]);

        $payment = ClaimService::pay($claim, auth()->user(), $d);

        Audit::record('claim.payment', "Payment {$payment->number} on claim {$claim->number}", $payment, ['gross' => (float) $payment->gross, 'withheld' => (float) $payment->withheld, 'net' => (float) $payment->net]);

        return back()->with('success', __('ui.bl_claim_payment_recorded', ['number' => $payment->number]));
    }

    public function voidPayment(Request $request, ClaimPayment $claimPayment): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $payment = ClaimService::voidPayment($claimPayment, auth()->user(), $d['reason']);

        Audit::record('claim.payment_voided', "Claim payment {$payment->number} voided", $payment, ['reason' => $d['reason']]);

        return back()->with('success', __('ui.bl_claim_payment_voided_ok'));
    }

    public function writeOff(Request $request, Claim $claim): RedirectResponse
    {
        $d = $request->validate(['claim_invoice_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'], 'reason' => ['required', 'string', 'max:255']]);

        $w = ClaimService::writeOff($claim, auth()->user(), (int) $d['claim_invoice_id'], (float) $d['amount'], $d['reason']);

        Audit::record('claim.writeoff', "Wrote off {$w->amount} on claim {$claim->number}", $w, ['reason' => $d['reason'], 'amount' => (float) $w->amount]);

        return back()->with('success', __('ui.bl_claim_written_off'));
    }

    // ── aging ───────────────────────────────────────────────────────────

    /** What each insurer owes, by how late it is (the due date is the invoice date plus the insurer's credit days). */
    private function aging(): array
    {
        $asOf     = today()->toDateString();
        $invoices = Invoice::query()->inMyBranch()->with('insurer:id,name,name_ar,credit_terms_days')->where('status', 'issued')->whereNotNull('insurer_id')->where('insurer_share', '>', 0.004)
            ->whereRaw('(insurer_share - insurer_credited_amount - insurer_paid_amount - insurer_written_off_amount) > 0.004')->get();

        $inClaim = ClaimInvoice::query()->whereIn('invoice_id', $invoices->pluck('id'))->where('state', 'open')->pluck('invoice_id')->flip();
        $zero    = array_fill_keys(Aging::BUCKETS, 0.0);
        $rows    = [];
        $totals  = $zero;
        $unclaimed = 0.0;

        foreach ($invoices as $i) {
            $due    = $i->insurerDue();
            $bucket = Aging::bucket(Aging::daysPastDue($i->invoice_date->toDateString(), (int) ($i->insurer?->credit_terms_days ?? 0), $asOf));
            $row    = $rows[$i->insurer_id] ??= ['insurer' => ['id' => $i->insurer_id, 'name' => $i->insurer?->name, 'name_ar' => $i->insurer?->name_ar], 'buckets' => $zero, 'total' => 0.0];

            $rows[$i->insurer_id]['buckets'][$bucket] = round($row['buckets'][$bucket] + $due, 2);
            $rows[$i->insurer_id]['total']            = round($row['total'] + $due, 2);
            $totals[$bucket]                          = round($totals[$bucket] + $due, 2);
            $unclaimed += $inClaim->has($i->id) ? 0 : $due;
        }

        $total  = round(array_sum($totals), 2);
        // the entries of what insurers pay carry no branch, so the books can only be compared for the whole group
        $ledger = Branches::pinned() !== null ? null : (float) DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.company_id', auth()->user()->company_id)->where('a.code', '1110')
            ->selectRaw('coalesce(sum(l.debit) - sum(l.credit), 0) as b')->value('b');

        return [
            'as_of' => $asOf, 'buckets' => Aging::BUCKETS, 'rows' => collect($rows)->sortByDesc('total')->values(), 'totals' => $totals, 'total' => $total,
            'unclaimed' => round($unclaimed, 2), 'ledger' => $ledger === null ? null : round($ledger, 2), 'difference' => $ledger === null ? null : round($ledger - $total, 2),
        ];
    }

    private function row(Claim $c): array
    {
        $open = $c->lines->where('state', 'open');

        return [
            'id' => $c->id, 'number' => $c->number, 'date' => ($c->submitted_on ?? $c->created_at)->toDateString(), 'status' => $c->status, 'reference' => $c->reference,
            'insurer' => ['name' => $c->insurer?->name, 'name_ar' => $c->insurer?->name_ar], 'invoices' => $open->count(), 'claimed' => (float) $c->claimed_amount,
            'approved' => (float) $c->approved_amount, 'paid' => (float) $c->paid_amount, 'written_off' => (float) $c->written_off_amount,
            'payable' => round($open->sum(fn (ClaimInvoice $l) => $l->balance()['payable']), 2), 'rejected_left' => round($open->sum(fn (ClaimInvoice $l) => $l->balance()['rejected_left']), 2),
            'note' => $open->first(fn (ClaimInvoice $l) => $l->reason !== null)?->reason,
        ];
    }
}

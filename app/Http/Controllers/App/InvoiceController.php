<?php

namespace App\Http\Controllers\App;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\CommissionLine;
use App\Models\CommissionStatement;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\Package;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JournalEntry;
use App\Models\Service;
use App\Models\User;
use App\Rules\Day;
use App\Services\Audit;
use App\Services\InvoiceBuilder;
use App\Services\InvoiceService;
use App\Services\PatientCredit;
use App\Services\PaymentService;
use App\Support\Branches;
use App\Support\InvoiceBalance;
use App\Support\Navigation;
use App\Support\OneAtATime;
use App\Support\RefundLimits;
use App\Support\DiscountLimits;
use App\Support\InvoiceMath;
use App\Support\SharedList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Invoices: the list, a draft being worked on, and the issued invoice with its accounting entry and its paper.
 * Payments arrive with the next step; claims after that.
 */
class InvoiceController extends Controller
{
    /** Who may set an issued invoice back to draft or cancel it. */
    private const CHANGE_ISSUED = ['owner', 'branch_manager', 'accountant'];

    public function index(Request $request): Response
    {
        $q      = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $digits = Patient::phoneInSearch($q);

        $due = '(invoices.patient_share - invoices.paid_amount - invoices.credited_amount)';
        // what the patient still owes, worked out in the database so the list can be filtered by it
        $payFilter = [
            'paid'    => fn ($b) => $b->where('status', 'issued')->where('patient_share', '>', 0.004)->whereRaw("{$due} <= 0.004"),
            'partial' => fn ($b) => $b->where('status', 'issued')->where('patient_share', '>', 0.004)->whereRaw("{$due} > 0.004")->where('paid_amount', '>', 0.004),
            'unpaid'  => fn ($b) => $b->where('status', 'issued')->where('patient_share', '>', 0.004)->whereRaw("{$due} > 0.004")->where('paid_amount', '<=', 0.004),
        ];

        $invoices = Invoice::query()->inMyBranch()->with(['patient:id,code,name,name_ar', 'doctor:id,name', 'insurer:id,name,name_ar'])
            ->when(in_array($status, Invoice::STATUSES, true), fn ($b) => $b->where('status', $status))
            ->when(isset($payFilter[$status]), fn ($b) => $payFilter[$status]($b))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('number', 'like', "%{$q}%")->orWhereHas('patient', fn ($p) => $p->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")
                ->when($digits, fn ($x) => $x->orWhere('phone_normal', 'like', "%{$digits}%")))))
            ->orderByDesc('invoice_date')->orderByDesc('id')->paginate(25)->withQueryString()
            ->through(fn (Invoice $i) => $this->row($i));

        // money the clinic holds for the patient of an unpaid invoice: it may have been taken in another branch, and only waits to be used here
        $credit = PatientCredit::balances($invoices->getCollection()->filter(fn ($r) => $r['due'] > 0.004)->pluck('patient.id')->filter()->all());
        $invoices->through(fn (array $r) => $r + ['patient_credit' => $r['due'] > 0.004 ? max(0.0, $credit[$r['patient']['id']] ?? 0.0) : 0.0]);

        $month = today()->startOfMonth();

        return Inertia::render('Invoices/Index', [
            'invoices' => $invoices,
            'filters'  => ['q' => $q, 'status' => $status],
            'counts'   => ['all' => Invoice::query()->inMyBranch()->count()]
                + collect(Invoice::STATUSES)->mapWithKeys(fn ($s) => [$s => Invoice::query()->inMyBranch()->where('status', $s)->count()])->all()
                + collect($payFilter)->map(fn ($f) => $f(Invoice::query()->inMyBranch())->count())->all(),
            'tiles'    => [
                'invoiced'  => (float) Invoice::query()->inMyBranch()->where('status', 'issued')->where('invoice_date', '>=', $month)->sum('total'),
                'drafts'    => Invoice::query()->inMyBranch()->where('status', 'draft')->count(),
                // what patients still owe on issued invoices (never less than nothing per invoice)
                'patients'  => (float) Invoice::query()->inMyBranch()->where('status', 'issued')->selectRaw("coalesce(sum(case when {$due} > 0 then {$due} else 0 end), 0) as d")->value('d'),
                // what insurers still owe: their share less what was credited, paid and written off
                'insurers'  => (float) Invoice::query()->inMyBranch()->where('status', 'issued')->selectRaw('coalesce(sum(case when (insurer_share - insurer_credited_amount - insurer_paid_amount - insurer_written_off_amount) > 0 then (insurer_share - insurer_credited_amount - insurer_paid_amount - insurer_written_off_amount) else 0 end), 0) as d')->value('d'),
            ],
            'currency' => auth()->user()->company->currency,
        ]);
    }

    /** A new empty draft for a patient. */
    public function store(Request $request): RedirectResponse
    {
        $company = auth()->user()->company;

        $data = $request->validate([
            'patient_id'   => ['required', 'integer', Rule::exists('patients', 'id')->where('company_id', $company->id)],
            'doctor_id'    => $this->doctorRule(),
            'invoice_date' => ['nullable', 'date', new Day(Day::MONEY), 'before_or_equal:today'],
        ]);

        $patient = \App\Models\Patient::query()->findOrFail($data['patient_id']);
        $invoice = InvoiceBuilder::blank($patient, $data['invoice_date'] ?? today(), auth()->user(), $data['doctor_id'] ?? null);

        Audit::record('invoice.created', "Draft invoice for {$patient->code}", $invoice, ['patient_id' => $patient->id]);

        return redirect()->route('invoices.show', $invoice);
    }

    public function show(Invoice $invoice): Response
    {
        $user    = auth()->user();
        $company = $user->company;

        return Inertia::render('Invoices/Show', $this->payload($invoice) + [
            'catalog'    => Service::query()->where('is_active', true)->orderBy('seq')->get(['id', 'code', 'name', 'name_ar', 'category', 'price', 'taxable'])
                ->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'name_ar' => $s->name_ar, 'category' => $s->category, 'price' => (float) $s->price, 'taxable' => (bool) $s->taxable])->values(),
            'doctors'    => $invoice->isDraft() ? $this->doctors($invoice) : [],
            'packages'   => $company->hasFeature('packages')
                ? Package::query()->with('service:id,taxable')->where('is_active', true)->orderBy('name')->get()->map(fn (Package $k) => [
                    'id' => $k->id, 'name' => $k->name, 'name_ar' => $k->name_ar, 'sessions' => $k->sessions, 'price' => (float) $k->price, 'taxable' => (bool) $k->service?->taxable,
                ])->values() : [],
            'currencies' => [
                'main' => $company->currency, 'extra' => array_values((array) $company->setting('extra_currencies')), 'rates' => (object) (array) $company->setting('currency_rates'),
            ],
            'clinic'     => [
                'name' => $company->name, 'name_ar' => $company->name_ar, 'tax_number' => $company->tax_number, 'phone' => $company->phone, 'email' => $company->email,
                'branch' => $invoice->branch ? ['name' => $invoice->branch->name, 'name_ar' => $invoice->branch->name_ar] : null,
            ],
            'my_limit'   => DiscountLimits::allowedPercent($user->role, (float) $company->setting('discount_limit_staff'), (float) $company->setting('discount_limit_manager')),
            'billing'    => $this->billing($invoice),
        ]);
    }

    /**
     * Autosave of a draft: lines, discount, notes, currency, withholding rate, doctor. Answers with the recalculated invoice.
     *
     * `touched` names the boxes changed on this page ("s5.quantity", "p3.quantity", "doctor"): the lab or another person may have changed
     * the bill meanwhile, and what was not touched here stays as it is now. A page opened before this existed does not send it, and its list replaces.
     */
    public function update(Request $request, Invoice $invoice): JsonResponse
    {
        abort_unless($invoice->isDraft(), 422, __('ui.bl_not_draft'));

        $company = auth()->user()->company;

        $data = $request->validate([
            'lines'                    => ['present', 'array', 'max:60'],
            'lines.*.service_id'       => ['nullable', 'integer', Rule::exists('services', 'id')->where('company_id', $company->id)],
            'lines.*.package_id'       => ['nullable', 'integer', Rule::exists('packages', 'id')->where('company_id', $company->id)],
            'lines.*.quantity'         => ['required', 'integer', 'between:1,99'],
            'lines.*.covered'          => ['nullable', 'boolean'],
            'lines.*.approval_number'  => ['nullable', 'string', 'max:60'],
            'discount_type'            => ['required', Rule::in(['percent', 'amount'])],
            'discount_value'           => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'discount_reason'          => ['nullable', 'string', 'max:255'],
            'notes'                    => ['nullable', 'string', 'max:2000'],
            'wht_rate'                 => ['nullable', 'numeric', 'between:0,100'],
            'currency'                 => ['nullable', 'string', 'size:3'],
            'exchange_rate'            => ['nullable', 'numeric', 'gt:0', 'max:999999'],
            'invoice_date'             => ['nullable', 'date', new Day(Day::MONEY), 'before_or_equal:today'],
            'touched'                  => ['nullable', 'array', 'max:400'],
            'touched.*'                => ['string', 'max:60'],
        ]);
        $touched = $data['touched'] ?? null;

        // each line is a service or a package, never both and never neither
        foreach ($data['lines'] as $i => $l) {
            if (empty($l['service_id']) === empty($l['package_id'])) {
                throw ValidationException::withMessages(["lines.{$i}.service_id" => __('ui.bl_line_kind')]);
            }
            if (! empty($l['package_id']) && ! $company->hasFeature('packages')) {
                throw ValidationException::withMessages(["lines.{$i}.package_id" => __('ui.bl_package_not_for_sale')]);
            }
        }

        // what was not changed on this page stays as somebody else may have left it; a page opened before the update names nothing and writes everything
        $here = fn (string $box) => $touched === null || in_array($box, $touched, true);

        // the currency: the organization's own, or one it has switched on, with a rate for it
        $currency = strtoupper($data['currency'] ?? $company->currency);
        $rate     = 1.0;
        if ($here('currency') && $currency !== $company->currency) {
            if (! in_array($currency, (array) $company->setting('extra_currencies'), true)) {
                throw ValidationException::withMessages(['currency' => __('ui.bl_currency_not_allowed', ['code' => $currency])]);
            }
            // a rate the person emptied is not filled in for him
            $emptied = $touched !== null && $request->exists('exchange_rate') && ! isset($data['exchange_rate']);
            $rate    = $emptied ? 0.0 : (float) ($data['exchange_rate'] ?? ((array) $company->setting('currency_rates'))[$currency] ?? 0);
            if ($rate <= 0) {
                throw ValidationException::withMessages(['exchange_rate' => __('ui.bl_rate_needed', ['code' => $currency])]);
            }
        }

        $invoice = OneAtATime::run($company->id, function () use ($request, $invoice, $data, $touched, $here, $company, $currency, $rate) {
            $invoice = $this->draft($invoice);
            $lines   = $this->linesToSave($invoice, $data['lines'], $touched);

            // a number, once given, stays in its month
            $date = $invoice->invoice_date;
            if ($here('invoice_date') && ! empty($data['invoice_date'])) {
                $new = Carbon::parse($data['invoice_date'])->startOfDay();
                if ($invoice->number !== null && ($new->year !== $date->year || $new->month !== $date->month)) {
                    throw ValidationException::withMessages(['invoice_date' => __('ui.bl_date_same_month')]);
                }
                $date = $new;
            }

            $oldDate = $invoice->invoice_date->toDateString();
            if (! $here('discount')) {
                $data = ['discount_type' => $invoice->discount_type, 'discount_value' => $invoice->discount_value, 'discount_reason' => $invoice->discount_reason] + $data;
            }
            $value = (float) ($data['discount_value'] ?? 0);
            $discountChanged = $data['discount_type'] !== $invoice->discount_type || abs($value - (float) $invoice->discount_value) > 0.004;

            $invoice->update([
                'discount_type' => $data['discount_type'], 'discount_value' => $value, 'discount_reason' => $data['discount_reason'] ?? null,
                'discount_approved_by' => $discountChanged ? null : $invoice->discount_approved_by,   // a changed discount needs approving again
                'notes' => $here('notes') ? ($data['notes'] ?? null) : $invoice->notes, 'currency' => $here('currency') ? $currency : $invoice->currency,
                'exchange_rate' => $here('currency') ? $rate : $invoice->exchange_rate, 'invoice_date' => $date->toDateString(),
                'vat_rate' => $company->hasFeature('vat') ? (float) $company->setting('vat_rate') : 0,
                'wht_rate' => $invoice->insurer_id ? (float) (($here('wht_rate') ? $data['wht_rate'] ?? null : $invoice->wht_rate) ?? $company->setting('wht_sales')) : 0,
                'doctor_id' => $this->doctorToSave($request, $invoice, $touched),
            ]);

            $contract = $invoice->contract_id;
            if ($date->toDateString() !== $oldDate) {
                InvoiceBuilder::applyPayer($invoice->refresh());   // another day: perhaps another payer period or contract
            }

            $services = Service::query()->whereIn('id', $lines->pluck('service_id')->filter())->get()->keyBy('id');
            $packages = Package::query()->with('service')->whereIn('id', $lines->pluck('package_id')->filter())->get()->keyBy('id');
            InvoiceBuilder::replaceLines($invoice->refresh(), $lines->map(fn ($l) => ! empty($l['package_id'])
                ? ['package' => $packages[$l['package_id']], 'quantity' => $l['quantity']]
                : ['service' => $services[$l['service_id']], 'quantity' => $l['quantity'], 'covered' => $l['covered'] ?? true] + (array_key_exists('approval_number', $l) ? ['approval_number' => $l['approval_number']] : []))->all(), $invoice->contract_id !== $contract);

            return InvoiceService::recalculate($invoice);
        });

        return response()->json($this->payload($invoice));
    }

    /** Start the draft again from the visit's services (after the visit was reopened and changed). */
    public function refresh(Invoice $invoice): RedirectResponse
    {
        abort_unless($invoice->isDraft() && $invoice->visit_id, 422, __('ui.bl_cannot_refresh'));

        OneAtATime::run($invoice->company_id, function () use ($invoice) {
            $invoice = $this->draft($invoice);
            InvoiceBuilder::refresh($invoice, $invoice->visit()->firstOrFail());
        });

        return back()->with('success', __('ui.bl_refreshed'));
    }

    public function issue(Invoice $invoice): RedirectResponse
    {
        $old     = $invoice;
        $invoice = InvoiceService::issue($invoice, auth()->user());

        if ($invoice->isNot($old)) {
            Audit::record('invoice.cancelled', "Cancelled invoice {$old->number} to correct it", $old, ['replaced_by' => $invoice->id]);
        }

        Audit::record('invoice.issued', "Issued invoice {$invoice->number}", $invoice, ['total' => (float) $invoice->total, 'patient' => (float) $invoice->patient_share, 'insurer' => (float) $invoice->insurer_share]);

        return redirect()->route('invoices.show', $invoice)->with('success', __('ui.bl_issued', ['number' => $invoice->number]));
    }

    public function backToDraft(Invoice $invoice): RedirectResponse
    {
        $this->mayChangeIssued();

        $old     = $invoice;
        $invoice = InvoiceService::backToDraft($invoice, auth()->user());

        if ($invoice->isNot($old)) {
            Audit::record('invoice.cancelled', "Cancelled invoice {$old->number} to correct it", $old, ['replaced_by' => $invoice->id]);

            return redirect()->route('invoices.show', $invoice)->with('success', __('ui.bl_replaced_done', ['number' => $old->number]));
        }

        Audit::record('invoice.reopened', "Invoice {$invoice->number} set back to draft", $invoice);

        return redirect()->route('invoices.show', $invoice)->with('success', __('ui.bl_back_to_draft_done'));
    }

    public function cancel(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->mayChangeIssued();

        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $invoice = InvoiceService::cancel($invoice, auth()->user(), $data['reason']);

        Audit::record('invoice.cancelled', "Cancelled invoice {$invoice->number}", $invoice, ['reason' => $data['reason']]);

        return redirect()->route('invoices.show', $invoice)->with('success', __('ui.bl_cancelled'));
    }

    /** Someone with a high enough limit approves the discount that is above the issuer's own. */
    public function approveDiscount(Invoice $invoice): RedirectResponse
    {
        abort_unless($invoice->isDraft(), 422, __('ui.bl_not_draft'));

        OneAtATime::run($invoice->company_id, function () use ($invoice) {
            $invoice = $this->draft($invoice);
            $user    = auth()->user();
            $company = $user->company;
            $percent = InvoiceMath::discountPercent((float) $invoice->subtotal, (float) $invoice->discount_amount);

            abort_unless(DiscountLimits::permits($user->role, $percent, (float) $company->setting('discount_limit_staff'), (float) $company->setting('discount_limit_manager')), 403, __('ui.bl_cannot_approve'));

            $invoice->update(['discount_approved_by' => $user->id]);

            Audit::record('invoice.discount_approved', "Approved a {$percent}% discount", $invoice, ['percent' => $percent]);
        });

        return back()->with('success', __('ui.bl_discount_approved'));
    }

    /** Only a draft that never had a number can be erased. Anything else is cancelled. */
    public function destroy(Invoice $invoice): RedirectResponse
    {
        OneAtATime::run($invoice->company_id, function () use ($invoice) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($invoice->isDraft() && $invoice->number === null, 422, __('ui.bl_cannot_delete'));

            Audit::record('invoice.deleted', 'Deleted a draft invoice', $invoice, ['patient_id' => $invoice->patient_id]);

            $invoice->lines()->delete();
            $invoice->delete();
        });

        return redirect()->route('invoices.index')->with('success', __('ui.bl_deleted'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The draft as it is now, inside OneAtATime::run: somebody may have issued it while this screen was open. */
    private function draft(Invoice $invoice): Invoice
    {
        $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        abort_unless($invoice->isDraft(), 422, __('ui.bl_not_draft'));

        return $invoice;
    }

    /** The lines of the draft after this save: the boxes touched on this page as it sent them, everything else as it is now. */
    private function linesToSave(Invoice $invoice, array $sent, ?array $touched): Collection
    {
        // a service may be on the bill twice: the second one is s5#2
        $keyed = function (iterable $rows): array {
            $out = $times = [];
            foreach ($rows as $i => $row) {
                $key       = empty($row['package_id']) ? 's'.$row['service_id'] : 'p'.$row['package_id'];
                $n         = $times[$key] = ($times[$key] ?? 0) + 1;
                $out[$n > 1 ? "{$key}#{$n}" : $key] = $row + ['at' => $i];
            }

            return $out;
        };
        $now  = $keyed($invoice->lines()->orderBy('sort')->get()->map(fn (InvoiceLine $l) => [
            'service_id' => $l->package_id ? null : $l->service_id, 'package_id' => $l->package_id, 'quantity' => $l->quantity, 'covered' => (bool) $l->covered, 'approval_number' => $l->approval_number,
        ])->all());
        $mine = $keyed($sent);

        if ($touched !== null) {
            foreach (array_intersect_key($mine, $now) as $key => $row) {
                foreach (['quantity', 'covered', 'approval_number'] as $box) {
                    if (! in_array("{$key}.{$box}", $touched, true)) {
                        $mine[$key][$box] = $now[$key][$box];
                    }
                }
            }
        }
        $lines = SharedList::merge($mine, $touched === null ? null : array_values(array_unique(array_map(fn (string $t) => Str::before($t, '.'), $touched))), $now);

        // what is switched off is not put on a bill any more, and what the draft had before that stays
        foreach (['service_id' => Service::class, 'package_id' => Package::class] as $field => $model) {
            $added = array_filter(array_diff_key($lines, $now), fn (array $l) => ! empty($l[$field]));
            $off   = $added ? $model::query()->whereIn('id', array_column($added, $field))->where('is_active', false)->pluck('id')->all() : [];
            foreach ($added as $line) {
                if (in_array((int) $line[$field], $off, true)) {
                    throw ValidationException::withMessages(["lines.{$line['at']}.{$field}" => __('validation.exists', ['attribute' => __("validation.attributes.{$field}")])]);
                }
            }
        }

        return collect(array_values($lines));
    }

    /** A doctor of the organization the person may choose. */
    private function doctorRule(): array
    {
        return ['nullable', 'integer', Rule::exists('users', 'id')->where(fn ($q) => $q->where('company_id', auth()->user()->company_id)->where(fn ($w) => $w->where('role', UserRole::Doctor->value)->orWhere('sees_patients', true))->where(fn ($w) => Branches::limitPeople($w)))];
    }

    /** The doctors the draft offers, with the one it has now. */
    private function doctors(Invoice $invoice): array
    {
        return User::query()->where('company_id', $invoice->company_id)->where(fn ($q) => $q->whereKey($invoice->doctor_id)
            ->orWhere(fn ($w) => $w->practicing()->where('is_active', true)->where(fn ($p) => Branches::limitPeople($p))))->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $d) => ['id' => $d->id, 'name' => $d->name])->values()->all();
    }

    /** The doctor of a visit's bill is the visit's, and one who was already given commission on the bill keeps it: a new one would be paid on top. */
    private function doctorFixed(Invoice $invoice): bool
    {
        return $invoice->visit_id || $invoice->later_visit_id || CommissionLine::query()->where('invoice_id', $invoice->id)
            ->whereIn('statement_id', CommissionStatement::query()->where('status', 'accrued')->select('id'))->exists();
    }

    private function doctorToSave(Request $request, Invoice $invoice, ?array $touched): ?int
    {
        $sent = $request->input('doctor_id');
        if (! $request->exists('doctor_id') || ($touched !== null && ! in_array('doctor', $touched, true)) || (int) $sent === (int) $invoice->doctor_id) {
            return $invoice->doctor_id;
        }
        if ($this->doctorFixed($invoice)) {
            throw ValidationException::withMessages(['doctor_id' => __('ui.inv_doctor_fixed')]);
        }
        $request->validate(['doctor_id' => $this->doctorRule()]);

        return $sent === null ? null : (int) $sent;
    }

    /** What was paid and credited on an invoice, the receipts, the credit notes, and what the person looking may do about it. */
    private function billing(Invoice $invoice): array
    {
        $user    = auth()->user();
        $company = $user->company;
        $shift   = PaymentService::openShiftOf($user);

        $payments = Payment::query()->with(['receivedBy:id,name', 'shift', 'invoice:id,branch_id'])->where('invoice_id', $invoice->id)->orderByDesc('id')->get()->map(fn (Payment $p) => [
            'id' => $p->id, 'number' => $p->number, 'type' => $p->type, 'method' => $p->method, 'status' => $p->status, 'currency' => $p->currency, 'exchange_rate' => (float) $p->exchange_rate,
            'amount_foreign' => $p->amount_foreign === null ? null : (float) $p->amount_foreign, 'amount' => (float) $p->amount, 'cleared' => (float) $p->cleared, 'fx' => (float) $p->fx_difference,
            'paid_at' => $p->paid_at->format('Y-m-d H:i'), 'by' => $p->receivedBy?->name, 'void_reason' => $p->void_reason,
            'can_void' => $p->canBeVoidedBy($user),
        ])->values();

        $credited = CreditNoteLine::query()->whereIn('invoice_line_id', $invoice->lines->pluck('id'))->selectRaw('invoice_line_id, sum(quantity) q')->groupBy('invoice_line_id')->pluck('q', 'invoice_line_id');

        return [
            'paid' => (float) $invoice->paid_amount, 'credited' => (float) $invoice->credited_amount, 'due' => $invoice->due(),
            'pay_status' => $invoice->isIssued() ? $invoice->payStatus() : null,
            'payments' => $payments,
            'credit_notes' => CreditNote::query()->where('invoice_id', $invoice->id)->orderBy('id')->get()->map(fn (CreditNote $c) => [
                'id' => $c->id, 'number' => $c->number, 'date' => $c->credit_date->toDateString(), 'total' => (float) $c->total, 'reason' => $c->reason, 'settlement' => $c->settlement, 'refund' => (float) $c->refund_amount, 'can_open' => Branches::allows($c->branch_id),
            ])->values(),
            'credited_quantity' => (object) $credited->map(fn ($q) => (int) $q)->all(),
            'patient_credit' => $invoice->patient_id ? PatientCredit::balance($invoice->patient_id) : 0.0,
            'credit_sources' => $invoice->patient_id ? PatientCredit::sources($invoice->patient_id) : ['rows' => [], 'older' => 0],
            'shift' => $shift ? ['id' => $shift->id, 'number' => $shift->number] : null,
            'can_collect' => $invoice->isIssued() && $invoice->due() > 0.004 && Navigation::allows($user, 'cashier'),
            'can_credit_note' => $invoice->isIssued() && ! $invoice->is_opening && ! $invoice->inClaim(),
            'insurer' => $invoice->insurer_id ? $this->insurerSide($invoice) : null,
            'refund_limit' => (float) $company->setting('refund_limit_staff'),
            'unlimited_refunds' => RefundLimits::permits($user->role, PHP_FLOAT_MAX),
        ];
    }

    /** What the insurer owes of an insured invoice, and where it stands in a claim. */
    private function insurerSide(Invoice $invoice): array
    {
        $line = $invoice->claimLine();

        return [
            'share' => (float) $invoice->insurer_share, 'credited' => (float) $invoice->insurer_credited_amount, 'paid' => (float) $invoice->insurer_paid_amount,
            'written_off' => (float) $invoice->insurer_written_off_amount, 'due' => $invoice->insurerDue(), 'wht_amount' => (float) $invoice->wht_amount,
            'claim' => $line ? ['id' => $line->claim->id, 'number' => $line->claim->number, 'status' => $line->claim->status] : null,
            'can_open_claims' => Navigation::allows(auth()->user(), 'claims') && ($line === null || Branches::canSee($line->claim)),
        ];
    }

    private function mayChangeIssued(): void
    {
        abort_unless(in_array(auth()->user()->role, self::CHANGE_ISSUED, true), 403, __('errors.forbidden'));
    }

    private function row(Invoice $i): array
    {
        return [
            'id' => $i->id, 'number' => $i->number, 'date' => $i->invoice_date->toDateString(), 'status' => $i->status,
            'patient' => ['id' => $i->patient?->id, 'code' => $i->patient?->code, 'name' => $i->patient?->name, 'name_ar' => $i->patient?->name_ar],
            'doctor' => $i->doctor?->name, 'insurer' => $i->insurer ? ['name' => $i->insurer->name, 'name_ar' => $i->insurer->name_ar] : null,
            'total' => (float) $i->total, 'patient_share' => (float) $i->patient_share, 'insurer_share' => (float) $i->insurer_share, 'currency' => $i->currency,
            'paid' => (float) $i->paid_amount, 'due' => $i->isIssued() ? $i->due() : 0.0, 'pay_status' => $i->isIssued() ? $i->payStatus() : null,
            'insurer_due' => $i->isIssued() ? $i->insurerDue() : 0.0,
        ];
    }

    /** Everything a screen needs to show one invoice. */
    private function payload(Invoice $invoice): array
    {
        $user    = auth()->user();
        $invoice->load(['patient', 'doctor', 'insurer', 'contract', 'lines']);
        $company = Company::query()->find($invoice->company_id);
        $percent = InvoiceMath::discountPercent((float) $invoice->subtotal, (float) $invoice->discount_amount);
        $staff   = (float) $company->setting('discount_limit_staff');
        $manager = (float) $company->setting('discount_limit_manager');

        $entries = $invoice->entries()->with(['lines.account'])->get()->map(fn (JournalEntry $e) => [
            'id' => $e->id, 'number' => $e->number, 'date' => $e->date->toDateString(), 'memo' => $e->memo, 'reverses' => $e->reverses_id, 'reason' => $e->reversal_reason,
            'lines' => $e->lines->map(fn ($l) => ['code' => $l->account->code, 'name' => $l->account->name, 'name_ar' => $l->account->name_ar, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit])->values(),
        ])->values();

        $p = $invoice->patient;

        return [
            'invoice' => [
                'id' => $invoice->id, 'number' => $invoice->number, 'status' => $invoice->status, 'invoice_date' => $invoice->invoice_date->toDateString(), 'visit_id' => $invoice->visit_id,
                'patient' => $p ? ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'name_ar' => $p->name_ar, 'phone' => $p->phone] : null,   // the opening balance of an insurer has no patient
                'doctor' => $invoice->doctor ? ['id' => $invoice->doctor->id, 'name' => $invoice->doctor->name] : null,
                'doctor_fixed' => $invoice->isDraft() && $this->doctorFixed($invoice),
                'insurer' => $invoice->insurer ? ['id' => $invoice->insurer->id, 'name' => $invoice->insurer->name, 'name_ar' => $invoice->insurer->name_ar, 'type' => $invoice->insurer->type] : null,
                'contract' => $invoice->contract ? ['id' => $invoice->contract->id, 'name' => $invoice->contract->name] : null,
                'currency' => $invoice->currency, 'exchange_rate' => (float) $invoice->exchange_rate, 'total_foreign' => $invoice->total_foreign === null ? null : (float) $invoice->total_foreign,
                'subtotal' => (float) $invoice->subtotal, 'discount_type' => $invoice->discount_type, 'discount_value' => (float) $invoice->discount_value, 'discount_amount' => (float) $invoice->discount_amount,
                'discount_percent' => $percent, 'discount_reason' => $invoice->discount_reason, 'discount_approved' => $invoice->discount_approved_by !== null,
                'vat_rate' => (float) $invoice->vat_rate, 'vat_amount' => (float) $invoice->vat_amount, 'total' => (float) $invoice->total,
                'copay_percent' => $invoice->copay_percent === null ? null : (float) $invoice->copay_percent, 'patient_share' => (float) $invoice->patient_share, 'insurer_share' => (float) $invoice->insurer_share,
                'wht_rate' => (float) $invoice->wht_rate, 'wht_amount' => (float) $invoice->wht_amount, 'notes' => $invoice->notes,
                'issued_at' => $invoice->issued_at?->format('Y-m-d H:i'), 'cancelled_at' => $invoice->cancelled_at?->format('Y-m-d H:i'), 'cancel_reason' => $invoice->cancel_reason,
            ],
            'lines' => $invoice->lines->map(fn (InvoiceLine $l) => [
                'id' => $l->id, 'service_id' => $l->package_id ? null : $l->service_id, 'package_id' => $l->package_id, 'package_sessions' => $l->package_sessions, 'name' => $l->name, 'name_ar' => $l->name_ar, 'quantity' => $l->quantity, 'unit_price' => (float) $l->unit_price,
                'standard_price' => (float) $l->standard_price, 'covered' => $l->covered, 'needs_approval' => $l->needs_approval, 'approval_number' => $l->approval_number,
                'taxable' => $l->taxable, 'amount' => (float) $l->amount, 'discount' => (float) $l->discount, 'vat' => (float) $l->vat, 'total' => round((float) $l->amount - (float) $l->discount + (float) $l->vat, 2),
            ])->values(),
            'entries'  => $entries,
            'problems' => $invoice->isDraft() ? InvoiceService::problems($invoice, $user) : (object) [],
            'can'      => [
                'edit' => $invoice->isDraft(), 'delete' => $invoice->isDraft() && $invoice->number === null,
                'makes_new'     => $invoice->isIssued() && $invoice->invoice_date->lessThan(today()->startOfMonth()),      // to edit it is to cancel it and open a copy
                'change_issued' => $invoice->isIssued() && in_array($user->role, self::CHANGE_ISSUED, true) && ! $invoice->hasPayments() && ! $invoice->inClaim() && ! $invoice->hasUsedPackages(),
                'cancel_draft' => $invoice->isDraft() && $invoice->number !== null && in_array($user->role, self::CHANGE_ISSUED, true),
                // a discount above what staff may give needs someone with a high enough limit to approve it
                'approve_discount' => $invoice->isDraft() && (float) $invoice->discount_amount > 0 && ! $invoice->discount_approved_by
                    && $percent > $staff && DiscountLimits::permits($user->role, $percent, $staff, $manager),
            ],
        ];
    }
}

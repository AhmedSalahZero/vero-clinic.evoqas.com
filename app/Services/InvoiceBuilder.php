<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CreditNoteLine;
use App\Models\Insurer;
use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Package;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitService;
use App\Support\Branches;
use App\Support\OneAtATime;
use Illuminate\Support\Carbon;

/**
 * Makes and changes DRAFT invoices: from a finished visit, or by hand. It finds who pays on the day (the patient's
 * payer period), the insurer's contract that applies that day, and prices every line from the contract or, failing that,
 * from the clinic's own price list. The money itself is worked out by InvoiceService::recalculate.
 */
class InvoiceBuilder
{
    /** A draft for a finished visit, from its service lines; null when there is nothing to bill or one already exists. */
    public static function forVisit(Visit $visit, ?User $by = null): ?Invoice
    {
        return OneAtATime::run($visit->company_id, function () use ($visit, $by) {
            if (Invoice::query()->where('visit_id', $visit->id)->where('status', '!=', 'cancelled')->exists()) {
                return null;
            }

            $items = self::itemsOf($visit);
            if ($items === []) {
                return null;
            }

            $invoice = self::blank($visit->patient, $visit->visit_date, $by, $visit->doctor_id, $visit->branch_id, $visit->id);

            self::replaceLines($invoice, $items);

            return InvoiceService::recalculate($invoice);
        });
    }

    /** The visit's list of services as the lines of its bill, without what is on another bill: tests done, and services added, after this bill was issued. */
    public static function itemsOf(Visit $visit, ?Invoice $bill = null): array
    {
        $later     = Invoice::query()->where('later_visit_id', $visit->id)->where('status', '!=', 'cancelled')->when($bill, fn ($q) => $q->whereKeyNot($bill->id))->pluck('id');
        $elsewhere = InvoiceLine::query()->whereIn('invoice_id', $later)->whereNull('package_id')->whereNotNull('service_id')->get(['service_id', 'quantity'])->groupBy('service_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->all();

        $tests = Investigation::query()->where('visit_id', $visit->id)->whereNotNull('charged_at')->whereNotNull('invoice_id')->whereNotIn('invoice_id', $later)
            ->when($bill, fn ($q) => $q->where('invoice_id', '!=', $bill->id))->get(['id', 'service_id', 'invoice_id'])
            ->filter(fn (Investigation $i) => Invoice::query()->whereKey($i->invoice_id)->where('status', '!=', 'cancelled')->whereHas('lines', fn ($q) => $q->where('service_id', $i->service_id))->exists());
        foreach ($tests as $test) {
            $elsewhere[$test->service_id] = ($elsewhere[$test->service_id] ?? 0) + 1;
        }

        return $visit->services()->get()->map(function (VisitService $s) use (&$elsewhere) {
            $there = min($s->quantity, $elsewhere[$s->service_id] ?? 0);
            $there && $elsewhere[$s->service_id] -= $there;

            return ['service' => $s->service_id ? Service::query()->find($s->service_id) : null, 'quantity' => $s->quantity - $there,
                'fallback' => ['name' => $s->name, 'name_ar' => $s->name_ar, 'price' => (float) $s->unit_price]];
        })->filter(fn (array $i) => $i['quantity'] > 0)->values()->all();
    }

    /** Make the draft of a visit again from what the visit lists now. */
    public static function refresh(Invoice $invoice, Visit $visit): Invoice
    {
        $contract = $invoice->contract_id;
        self::applyPayer($invoice);
        self::replaceLines($invoice->refresh(), self::itemsOf($visit, $invoice), $invoice->contract_id !== $contract);

        // while the visit is open again, what counts from here on is what the doctor changes after this. What he took off that is still on another bill stays to be taken off there.
        if ($visit->reopened_services !== null) {
            $now    = $visit->billableServices();
            $others = InvoiceLine::query()->whereIn('invoice_id', self::billsOf($visit)->whereKeyNot($invoice->id)->pluck('id'))->whereNull('package_id')->whereNotNull('service_id')
                ->get(['service_id', 'quantity'])->groupBy('service_id')->map(fn ($rows) => (int) $rows->sum('quantity'));
            foreach ($visit->reopened_services as $id => $before) {
                if ($before > ($now[$id] ?? 0)) {
                    $now[$id] = min($before, max($now[$id] ?? 0, $others[$id] ?? 0));
                }
            }
            $visit->update(['reopened_services' => $now]);
        }

        return InvoiceService::recalculate($invoice);
    }

    /** Every bill of a visit that still counts: its own, and those with what was added later. */
    public static function billsOf(Visit $visit): \Illuminate\Database\Eloquent\Builder
    {
        return Invoice::query()->where(fn ($q) => $q->where('visit_id', $visit->id)->orWhere('later_visit_id', $visit->id))->where('status', '!=', 'cancelled');
    }

    /**
     * A visit that was opened again is finished: what the doctor added or took off since then goes to the bill. A draft follows the visit;
     * an issued bill stays as it is, so what was added goes on a new draft (later_visit_id). What the bills already have, because the desk
     * refreshed or typed it meanwhile, is not billed again. Tests that the lab has not started are billed when it starts.
     *
     * @return array{draft: ?Invoice, less: bool} the draft that was changed, and whether an issued bill now holds more than the visit
     */
    public static function afterReopening(Visit $visit, ?User $by = null): array
    {
        return OneAtATime::run($visit->company_id, function () use ($visit, $by) {
            $visit  = Visit::query()->whereKey($visit->id)->firstOrFail();
            $before = $visit->reopened_services;
            $visit->update(['reopened_services' => null]);

            $bills = self::billsOf($visit)->orderBy('id')->get();
            if ($before === null || $bills->isEmpty()) {
                return ['draft' => null, 'less' => false];
            }

            $lines    = InvoiceLine::query()->whereIn('invoice_id', $bills->pluck('id'))->whereNull('package_id')->whereNotNull('service_id')->get();
            $credited = CreditNoteLine::query()->whereIn('invoice_line_id', $lines->pluck('id'))->selectRaw('invoice_line_id, sum(quantity) as q')->groupBy('invoice_line_id')->pluck('q', 'invoice_line_id');
            $tests    = Investigation::query()->where('visit_id', $visit->id)->get(['service_id', 'charged_at', 'invoice_id']);
            $now      = $visit->billableServices();
            $add      = $off = [];

            foreach (array_unique([...array_keys($now), ...array_keys($before)]) as $id) {
                $mine    = $tests->where('service_id', $id);
                $charged = $mine->whereNotNull('charged_at');
                $billed  = $lines->where('service_id', $id)->sum(fn (InvoiceLine $l) => $l->quantity - (int) ($credited[$l->id] ?? 0))
                    + $charged->whereNotNull('invoice_id')->whereNotIn('invoice_id', $bills->pluck('id'))->count();
                $toBill  = ($now[$id] ?? 0) - $mine->whereNull('charged_at')->count();
                $change  = ($now[$id] ?? 0) - ($before[$id] ?? 0);

                if ($change > 0 && $toBill > $billed) {
                    $add[$id] = min($change, $toBill - $billed);
                } elseif ($change < 0 && $billed > max($toBill, $charged->count())) {
                    $off[$id] = min(-$change, $billed - max($toBill, $charged->count()));
                }
            }

            $main   = $bills->firstWhere('visit_id', $visit->id);
            $target = $main?->isDraft() ? $main : ($add ? self::laterDraft($visit, $by) : null);
            $draft  = $add ? self::change($target, $add) : null;

            // taken off: first from the drafts with what was added later, then from the visit's own draft; an issued bill needs a credit note
            foreach ($bills->filter(fn (Invoice $b) => $b->isDraft())->sortByDesc(fn (Invoice $b) => [$b->visit_id === null, $b->id]) as $bill) {
                $take = array_filter(array_map(fn (int $id) => min($off[$id], (int) $lines->where('invoice_id', $bill->id)->where('service_id', $id)->sum('quantity')), array_combine(array_keys($off), array_keys($off))));
                if (! $take) {
                    continue;
                }
                foreach ($take as $id => $n) {
                    $off[$id] -= $n;
                }

                $bill = self::change($bill, array_map(fn (int $n) => -$n, $take));
                if ($bill->visit_id === null && $bill->number === null && ! $bill->lines()->exists()) {
                    $bill->delete();
                } else {
                    $draft ??= $bill;
                }
            }

            return ['draft' => $draft, 'less' => array_sum($off) > 0];
        });
    }

    /** Today's draft with what was added to a visit after its own bill was issued, or a new one. */
    private static function laterDraft(Visit $visit, ?User $by): Invoice
    {
        $draft = Invoice::query()->where('later_visit_id', $visit->id)->where('status', 'draft')->whereDate('invoice_date', today())->orderBy('id')->first();

        return $draft ?? tap(self::blank($visit->patient, today(), $by, $visit->doctor_id, $visit->branch_id), fn (Invoice $i) => $i->forceFill(['later_visit_id' => $visit->id])->save());
    }

    /**
     * Add services to a draft, or take them off, and work the totals out again. Everything else on it stays (prices, coverage, packages).
     * What is added to the bill of a visit takes the price the visit shows.
     *
     * @param array<int, int> $changes service id => how many more (or fewer)
     * @param ?int $visit the visit it was added for, when the draft does not say so itself
     */
    public static function change(Invoice $invoice, array $changes, ?int $visit = null): Invoice
    {
        $lines    = $invoice->lines()->get();
        $packages = Package::query()->with('service')->whereIn('id', $lines->pluck('package_id')->filter())->get()->keyBy('id');
        $services = Service::query()->whereIn('id', $lines->pluck('service_id')->filter()->merge(array_keys($changes)))->get()->keyBy('id');
        $visit    = $invoice->visit_id ?? $invoice->later_visit_id ?? $visit;
        $shown    = $visit ? VisitService::query()->where('visit_id', $visit)->whereIn('service_id', array_keys($changes))->orderBy('sort')->get()->keyBy('service_id') : collect();
        $items    = [];

        foreach ($lines as $l) {
            if ($l->package_id && $packages->has($l->package_id)) {
                $items[] = ['package' => $packages[$l->package_id], 'quantity' => $l->quantity];

                continue;
            }

            $quantity = $l->quantity;
            if (! $l->package_id && isset($changes[$l->service_id])) {
                $change   = max($changes[$l->service_id], -$quantity);           // what this line cannot give comes off the next line of the same service
                $quantity += $change;
                $changes[$l->service_id] -= $change;
            }

            if ($quantity > 0) {
                $items[] = $services->has($l->service_id)
                    ? ['service' => $services[$l->service_id], 'quantity' => $quantity, 'covered' => (bool) $l->covered, 'approval_number' => $l->approval_number]
                    : ['service' => null, 'quantity' => $l->quantity, 'fallback' => ['name' => $l->name, 'name_ar' => $l->name_ar, 'price' => (float) $l->unit_price]];
            }
        }

        foreach ($changes as $id => $more) {
            if ($more > 0 && $services->has($id)) {
                $s       = $shown->get($id);
                $items[] = ['service' => $services[$id], 'quantity' => $more] + ($s ? ['fallback' => ['name' => $s->name, 'name_ar' => $s->name_ar, 'price' => (float) $s->unit_price]] : []);
            }
        }

        self::replaceLines($invoice->refresh(), $items);

        return InvoiceService::recalculate($invoice);
    }

    /** An empty draft for a patient. */
    public static function blank(Patient $patient, Carbon|string $date, ?User $by = null, ?int $doctorId = null, ?int $branchId = null, ?int $visitId = null): Invoice
    {
        $company = Company::query()->findOrFail($patient->company_id);
        $date    = Carbon::parse($date)->startOfDay();

        $invoice = Invoice::create([
            'company_id' => $company->id, 'branch_id' => $branchId ?? (Branches::current() ?: Branch::query()->orderBy('id')->value('id')),
            'patient_id' => $patient->id, 'visit_id' => $visitId, 'doctor_id' => $doctorId, 'status' => 'draft', 'invoice_date' => $date->toDateString(),
            'currency' => $company->currency, 'exchange_rate' => 1, 'vat_rate' => $company->hasFeature('vat') ? (float) $company->setting('vat_rate') : 0, 'created_by' => $by?->id,
        ]);

        return self::applyPayer($invoice);
    }

    /** Who pays on the invoice date (for a corrected invoice, the date of the first one): the patient alone, or an insurer under the contract valid that day. */
    public static function applyPayer(Invoice $invoice): Invoice
    {
        $patient = Patient::query()->findOrFail($invoice->patient_id);
        $day     = $invoice->payer_on ?? $invoice->invoice_date;
        $period  = $patient->payerOn($day) ?? $patient;   // an old record with no history falls back to what it says now

        $insurer = $period->payer_type !== 'cash' && $period->insurer_id ? Insurer::query()->find($period->insurer_id) : null;
        $contract = $insurer?->contractOn($day);

        $invoice->update([
            'insurer_id' => $insurer?->id, 'contract_id' => $contract?->id, 'copay_percent' => $contract ? (float) $contract->copay_percent : null,
            // the rate the insurer will withhold: the organization's default unless the user changed it on this invoice
            'wht_rate' => $insurer ? ($invoice->wht_rate > 0 ? $invoice->wht_rate : (float) Company::query()->find($invoice->company_id)->setting('wht_sales')) : 0,
        ]);

        return $invoice;
    }

    /**
     * Replace the lines of a draft. Each item: ['service' => Service|null, 'quantity' => int, 'covered' => ?bool, 'approval_number' => ?string (left out: the one it had),
     * 'fallback' => ['name', 'name_ar', 'price'] what the visit shows, also for a line whose service no longer exists].
     * A service that is already on the invoice keeps the price it had; a new one takes the contract's price, or the price the visit shows, or the price list.
     *
     * @param bool $reprice another contract applies now: the services are priced again from their standard price. Packages stay
     */
    public static function replaceLines(Invoice $invoice, array $items, bool $reprice = false): Invoice
    {
        $company  = Company::query()->findOrFail($invoice->company_id);
        $vatOn    = (bool) $company->hasFeature('vat');
        $contract = $invoice->contract_id ? $invoice->contract : null;
        $kept     = $invoice->lines()->get()->groupBy(fn ($l) => $l->package_id ? 'p'.$l->package_id : 's'.$l->service_id);
        $seen     = [];

        $invoice->lines()->delete();

        foreach (array_values($items) as $i => $item) {
            /** @var Service|null $service */
            $service = $item['service'] ?? null;
            /** @var Package|null $package */
            $package = $item['package'] ?? null;
            $key     = $package ? 'p'.$package->id : ($service ? 's'.$service->id : '');
            $nth     = $seen[$key] = ($seen[$key] ?? -1) + 1;             // a visit may list one service twice, each at its own price
            $old     = $kept->get($key)?->get($nth) ?? $kept->get($key)?->last();
            $qty     = max(1, min($package ? 20 : 99, (int) ($item['quantity'] ?? 1)));

            if ($package) {
                // a package is always paid by the patient himself, and what is sold is its value: it waits as unearned until the sessions are given
                $under    = $package->service;
                $price    = $old ? (float) $old->unit_price : (float) $package->price;
                $name     = $old?->name ?? $package->name;
                $nameAr   = $old ? $old->name_ar : $package->name_ar;
                $standard = $old ? (float) $old->standard_price : (float) $package->price;
                $covered  = false;
                $needs    = false;
                $category = 'pkg';
                $taxable  = $vatOn && $under->taxable;
            } elseif ($service) {
                $shown    = $item['fallback'] ?? ['name' => $service->name, 'name_ar' => $service->name_ar, 'price' => (float) $service->price];
                $standard = $old ? (float) $old->standard_price : (float) $shown['price'];
                $terms    = $contract ? $contract->termsFor($service, null, $standard) : ['price' => $standard, 'covered' => true, 'needs_approval' => false];
                $price    = $old && ! $reprice ? (float) $old->unit_price : $terms['price'];
                $name     = $old?->name ?? $shown['name'];
                $nameAr   = $old ? $old->name_ar : $shown['name_ar'];
                $covered  = $terms['covered'] && ($item['covered'] ?? true);   // a person can only take coverage away, never grant it
                $needs    = $terms['needs_approval'] && $covered;
                $category = $service->category;
                $taxable  = $vatOn && $service->taxable;
            } else {
                $fb = $item['fallback'];
                [$name, $nameAr, $price, $standard, $covered, $needs, $category, $taxable] = [$fb['name'], $fb['name_ar'] ?? null, $fb['price'], $fb['price'], true, false, 'cons', false];
            }

            InvoiceLine::create([
                'company_id' => $invoice->company_id, 'invoice_id' => $invoice->id, 'service_id' => $package ? $package->service_id : $service?->id, 'name' => $name, 'name_ar' => $nameAr,
                'package_id' => $package?->id, 'package_sessions' => $package ? ($old?->package_sessions ?? $package->sessions) : null,
                'package_validity_days' => $package ? ($old ? $old->package_validity_days : $package->validity_days) : null, 'package_category' => $package ? $package->service->category : null,
                'category' => $category, 'quantity' => $qty, 'unit_price' => $price, 'standard_price' => $standard, 'taxable' => $taxable,
                'covered' => $covered, 'needs_approval' => $needs, 'approval_number' => $needs ? (array_key_exists('approval_number', $item) ? $item['approval_number'] : $old?->approval_number) : null,
                'amount' => round($qty * $price, 2), 'sort' => $i,
            ]);
        }

        return $invoice;
    }
}

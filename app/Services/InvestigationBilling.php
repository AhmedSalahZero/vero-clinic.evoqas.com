<?php

namespace App\Services;

use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Package;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitService;
use Illuminate\Support\Facades\DB;

/**
 * Puts a test on the patient's bill — but only once the work has really started (the sample is taken / the scan is done),
 * never when the doctor orders it, and never twice.
 *
 *  · The line is always added to the visit's own list of services (the list the bill is made from).
 *  · If the visit is still open, the bill is made from that list when the doctor finishes the visit — nothing more to do.
 *  · If the visit is finished and its bill is still a DRAFT, the line is added to that draft.
 *  · If the visit has no bill yet, one is made. If its bill is already issued, that bill is left alone and a NEW draft bill
 *    for the same patient is made (an issued bill is never changed behind the cashier's back).
 *  · A patient who walked in (no visit) gets a draft bill for the day; later tests of the same day go on the same draft.
 */
class InvestigationBilling
{
    public static function charge(Investigation $inv, ?User $by = null): void
    {
        if ($inv->charged_at !== null) {
            return;
        }

        DB::transaction(function () use ($inv, $by) {
            $service = $inv->service_id ? Service::query()->find($inv->service_id) : null;
            $invoice = null;

            if ($service) {
                $invoice = $inv->visit_id ? self::forVisit($inv, $service, $by) : self::standalone($inv, $service, $by);
            }

            $inv->forceFill(['charged_at' => now(), 'invoice_id' => $invoice?->id])->save();
        });
    }

    private static function forVisit(Investigation $inv, Service $service, ?User $by): ?Invoice
    {
        $visit = Visit::query()->find($inv->visit_id);
        if (! $visit) {
            return self::standalone($inv, $service, $by);
        }

        // the doctor already put this test on the visit by hand: it is on the bill already
        if (VisitService::withoutGlobalScopes()->where('visit_id', $visit->id)->where('service_id', $service->id)->exists()) {
            return Invoice::query()->where('visit_id', $visit->id)->where('status', '!=', 'cancelled')->orderBy('id')->first();
        }

        VisitService::create([
            'company_id' => $visit->company_id, 'visit_id' => $visit->id, 'service_id' => $service->id, 'visit_order_id' => $inv->visit_order_id,
            'name' => $service->name, 'name_ar' => $service->name_ar, 'quantity' => 1, 'unit_price' => $service->price,
            'sort' => ((int) VisitService::withoutGlobalScopes()->where('visit_id', $visit->id)->max('sort')) + 1,
        ]);

        if (! $visit->isFinished()) {
            return null;                                            // the bill is made from the visit's list when the doctor finishes it
        }

        $existing = Invoice::query()->where('visit_id', $visit->id)->where('status', '!=', 'cancelled')->orderBy('id')->first();

        if (! $existing) {
            return InvoiceBuilder::forVisit($visit->refresh(), $by);
        }

        if ($existing->isDraft()) {
            return self::addTo($existing, $service);
        }

        return self::standalone($inv, $service, $by);              // the visit's bill is already issued: a new draft, the issued one stays as it is
    }

    /** A draft bill for the patient (the day's draft with no visit, or a new one) carrying this test. */
    private static function standalone(Investigation $inv, Service $service, ?User $by): Invoice
    {
        $patient = Patient::query()->findOrFail($inv->patient_id);
        $today   = today()->toDateString();

        $draft = Invoice::query()->where('patient_id', $patient->id)->whereNull('visit_id')->where('status', 'draft')->whereDate('invoice_date', $today)
            ->when($inv->branch_id, fn ($q) => $q->where('branch_id', $inv->branch_id))->orderBy('id')->first();

        $draft ??= InvoiceBuilder::blank($patient, $today, $by, $inv->ordered_by, $inv->branch_id);

        return self::addTo($draft, $service);
    }

    /** Add one line to a draft bill, keeping what it already has (prices, coverage, packages), and work the totals out again. */
    private static function addTo(Invoice $invoice, Service $service): Invoice
    {
        $lines = $invoice->lines()->get();

        if ($lines->contains(fn (InvoiceLine $l) => $l->service_id === $service->id && ! $l->package_id)) {
            return $invoice;                                         // already there
        }

        $packages = Package::query()->with('service')->whereIn('id', $lines->pluck('package_id')->filter())->get()->keyBy('id');

        $items = $lines->map(function (InvoiceLine $l) use ($packages) {
            if ($l->package_id && $packages->has($l->package_id)) {
                return ['package' => $packages[$l->package_id], 'quantity' => $l->quantity];
            }

            $svc = $l->service_id ? Service::query()->find($l->service_id) : null;

            return $svc
                ? ['service' => $svc, 'quantity' => $l->quantity, 'covered' => (bool) $l->covered, 'approval_number' => $l->approval_number]
                : ['service' => null, 'quantity' => $l->quantity, 'fallback' => ['name' => $l->name, 'name_ar' => $l->name_ar, 'price' => (float) $l->unit_price]];
        })->all();

        $items[] = ['service' => $service, 'quantity' => 1];

        InvoiceBuilder::replaceLines($invoice->refresh(), $items);

        return InvoiceService::recalculate($invoice);
    }
}

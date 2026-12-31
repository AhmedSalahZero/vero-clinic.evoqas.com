<?php

namespace App\Services;

use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitOrder;
use App\Models\VisitService;
use App\Support\OneAtATime;

/**
 * Puts a test on the patient's bill — but only once the work has really started (the sample is taken / the scan is done),
 * never when the doctor orders it, and never twice.
 *
 *  · The line is always added to the visit's own list of services (the list the bill is made from).
 *  · If the visit is still open, the bill is made from that list when the doctor finishes the visit — nothing more to do.
 *  · If the visit is finished and its bill is still a DRAFT, the line is added to that draft.
 *  · If the visit has no bill yet, one is made. If its bill is already issued, that bill is left alone and a NEW draft bill
 *    for the same patient is made (an issued bill is never changed behind the cashier's back).
 *  · A visit that was opened again after its bill was made follows the same two rules: finishing it again makes no second bill.
 *  · A patient who walked in (no visit) gets a draft bill for the day; later tests of the same day go on the same draft,
 *    and the same test done twice is counted twice.
 */
class InvestigationBilling
{
    public static function charge(Investigation $inv, ?User $by = null): void
    {
        OneAtATime::run($inv->company_id, function () use ($inv, $by) {
            if (Investigation::withoutGlobalScopes()->whereKey($inv->id)->value('charged_at') !== null) {
                return;
            }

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

        $existing = Invoice::query()->where('visit_id', $visit->id)->where('status', '!=', 'cancelled')->orderBy('id')->first();

        // the doctor already put this test on the visit by hand: it is on a bill of the visit, or will be when the bill is made
        $typed = (int) VisitService::withoutGlobalScopes()->where('visit_id', $visit->id)->where('service_id', $service->id)->sum('quantity');
        if ($typed && ! $existing) {
            return null;
        }

        if ($existing && ($bill = self::billedAlready($inv, $visit, $service, $typed))) {
            return $bill;
        }

        $typed || VisitService::create([
            'company_id' => $visit->company_id, 'visit_id' => $visit->id, 'service_id' => $service->id, 'visit_order_id' => $inv->visit_order_id,
            'name' => $service->name, 'name_ar' => $service->name_ar, 'quantity' => 1,
            'unit_price' => VisitOrder::query()->whereKey($inv->visit_order_id)->value('price') ?? $service->price,                     // what it cost when the doctor ordered it
            'sort' => ((int) VisitService::withoutGlobalScopes()->where('visit_id', $visit->id)->max('sort')) + 1,
        ]);

        // the bill is made from the visit's list when the doctor finishes it; a visit that was opened again has its bill already and gets no second one
        if (! $existing) {
            return $visit->isFinished() ? InvoiceBuilder::forVisit($visit->refresh(), $by) : null;
        }

        if ($existing->isDraft()) {
            return InvoiceBuilder::change($existing, [$service->id => 1]);
        }

        return self::standalone($inv, $service, $by);              // the visit's bill is already issued: a new draft, the issued one stays as it is
    }

    /** The bill of the visit that has this test already, typed by the doctor or the desk; null when it still has to be added. */
    private static function billedAlready(Investigation $inv, Visit $visit, Service $service, int $typed): ?Invoice
    {
        $bills  = InvoiceBuilder::billsOf($visit)->orderBy('id')->get()->keyBy('id');
        $lines  = InvoiceLine::query()->whereIn('invoice_id', $bills->keys())->where('service_id', $service->id)->whereNull('package_id')->get(['invoice_id', 'quantity'])->groupBy('invoice_id')->map(fn ($rows) => (int) $rows->sum('quantity'));
        $others = Investigation::withoutGlobalScopes()->where('visit_id', $visit->id)->where('service_id', $service->id)->whereKeyNot($inv->id)->get(['invoice_id', 'charged_at']);
        $done   = $others->whereNotNull('charged_at');
        $billed = $lines->sum() + $done->whereNotNull('invoice_id')->whereNotIn('invoice_id', $bills->keys())->count();

        // as many as the doctor typed (a test the lab has not started waits for its own start), and at least one for each test done
        if ($billed < max($typed - $others->whereNull('charged_at')->count(), $done->count() + 1)) {
            return null;
        }

        $id = $lines->keys()->first(fn (int $id) => $done->where('invoice_id', $id)->count() < $lines[$id]) ?? $lines->keys()->first();

        return $id ? $bills[$id] : null;
    }

    /** A draft bill for the patient carrying this test: the one with what was added later to the same visit, the day's draft that belongs to no visit, or a new one. */
    private static function standalone(Investigation $inv, Service $service, ?User $by): Invoice
    {
        $today  = today()->toDateString();
        $drafts = fn () => Invoice::query()->where('patient_id', $inv->patient_id)->whereNull('visit_id')->where('status', 'draft')->whereDate('invoice_date', $today)
            ->when($inv->branch_id, fn ($q) => $q->where('branch_id', $inv->branch_id))->orderBy('id');

        // a walk-in is requested by the person at the lab: only someone who treats patients goes on the bill as its doctor
        $doctor = $inv->ordered_by && User::query()->practicing()->whereKey($inv->ordered_by)->exists() ? $inv->ordered_by : null;
        $draft  = ($inv->visit_id ? $drafts()->where('later_visit_id', $inv->visit_id)->first() : null) ?? $drafts()->whereNull('later_visit_id')->first()
            ?? InvoiceBuilder::blank(Patient::query()->findOrFail($inv->patient_id), $today, $by, $doctor, $inv->branch_id);

        // what is on the visit's own bills was looked at already; on another draft somebody may have typed the test before the work started
        return $inv->visit_id && $draft->later_visit_id === $inv->visit_id ? InvoiceBuilder::change($draft, [$service->id => 1]) : self::addTo($draft, $service, $inv);
    }

    /** Add one line to a draft bill, keeping what it already has (prices, coverage, packages), and work the totals out again. */
    private static function addTo(Invoice $invoice, Service $service, Investigation $inv): Invoice
    {
        $there = $invoice->lines()->where('service_id', $service->id)->whereNull('package_id')->first();

        if ($there) {
            $charged = Investigation::withoutGlobalScopes()->where('invoice_id', $invoice->id)->where('service_id', $service->id)->whereNotNull('charged_at')->whereKeyNot($inv->id)->count();

            if ($charged < $there->quantity) {
                return $invoice;                                     // somebody typed it on the bill before the work started
            }
        }

        return InvoiceBuilder::change($invoice, [$service->id => 1], $inv->visit_id);
    }
}

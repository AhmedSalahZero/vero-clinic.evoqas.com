<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Package;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitService;
use App\Support\Branches;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
        if (Invoice::query()->where('visit_id', $visit->id)->where('status', '!=', 'cancelled')->exists()) {
            return null;
        }

        $services = $visit->services()->get();
        if ($services->isEmpty()) {
            return null;
        }

        return DB::transaction(function () use ($visit, $services, $by) {
            $invoice = self::blank($visit->patient, $visit->visit_date, $by, $visit->doctor_id, $visit->branch_id, $visit->id);

            self::replaceLines($invoice, $services->map(fn (VisitService $s) => [
                'service' => $s->service_id ? Service::query()->find($s->service_id) : null, 'quantity' => $s->quantity,
                'fallback' => ['name' => $s->name, 'name_ar' => $s->name_ar, 'price' => (float) $s->unit_price],
            ])->all());

            return InvoiceService::recalculate($invoice);
        });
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

    /** Who pays on the invoice date: the patient alone, or an insurer under the contract valid that day. */
    public static function applyPayer(Invoice $invoice): Invoice
    {
        $patient = Patient::query()->findOrFail($invoice->patient_id);
        $period  = $patient->payerOn($invoice->invoice_date) ?? $patient;   // an old record with no history falls back to what it says now

        $insurer = $period->payer_type !== 'cash' && $period->insurer_id ? Insurer::query()->find($period->insurer_id) : null;
        $contract = $insurer?->contractOn($invoice->invoice_date);

        $invoice->update([
            'insurer_id' => $insurer?->id, 'contract_id' => $contract?->id, 'copay_percent' => $contract ? (float) $contract->copay_percent : null,
            // the rate the insurer will withhold: the organization's default unless the user changed it on this invoice
            'wht_rate' => $insurer ? ($invoice->wht_rate > 0 ? $invoice->wht_rate : (float) Company::query()->find($invoice->company_id)->setting('wht_sales')) : 0,
        ]);

        return $invoice;
    }

    /**
     * Replace the lines of a draft. Each item: ['service' => Service|null, 'quantity' => int, 'covered' => ?bool, 'approval_number' => ?string,
     * 'fallback' => ['name', 'name_ar', 'price'] for a line whose service no longer exists].
     * A service that is already on the invoice keeps the price it had; a new one is priced from the contract or the price list.
     */
    public static function replaceLines(Invoice $invoice, array $items): Invoice
    {
        $company  = Company::query()->findOrFail($invoice->company_id);
        $vatOn    = (bool) $company->hasFeature('vat');
        $contract = $invoice->contract_id ? $invoice->contract : null;
        $kept     = $invoice->lines()->get()->keyBy(fn ($l) => $l->package_id ? 'p'.$l->package_id : 's'.$l->service_id);

        $invoice->lines()->delete();

        foreach (array_values($items) as $i => $item) {
            /** @var Service|null $service */
            $service = $item['service'] ?? null;
            /** @var Package|null $package */
            $package = $item['package'] ?? null;
            $old     = $package ? $kept->get('p'.$package->id) : ($service ? $kept->get('s'.$service->id) : null);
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
                $terms = $contract ? $contract->termsFor($service) : ['price' => (float) $service->price, 'covered' => true, 'needs_approval' => false];
                $price = $old ? (float) $old->unit_price : $terms['price'];
                $name  = $old?->name ?? $service->name;
                $nameAr = $old ? $old->name_ar : $service->name_ar;
                $standard = $old ? (float) $old->standard_price : (float) $service->price;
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
                'covered' => $covered, 'needs_approval' => $needs, 'approval_number' => $needs ? ($item['approval_number'] ?? $old?->approval_number) : null,
                'amount' => round($qty * $price, 2), 'sort' => $i,
            ]);
        }

        return $invoice;
    }
}

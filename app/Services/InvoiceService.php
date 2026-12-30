<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\DiscountLimits;
use App\Support\InvoiceMath;
use App\Support\InvoicePosting;
use App\Support\Numbering;
use App\Support\OneAtATime;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The life of an invoice: draft → issued → cancelled.
 *
 *  recalculate   works out every amount of a draft from its lines (InvoiceMath)
 *  issue         checks it, gives it its number (first time only), posts its accounting entry
 *  backToDraft   reverses the entry so the invoice can be edited, then it is issued again. An invoice of an earlier month is
 *                cancelled instead, and a copy dated today is edited: that month and its VAT stay as they were
 *  cancel        reverses the entry and keeps the invoice as cancelled, with the reason
 *
 * Everything that touches the books needs the month to be open. An issued invoice is never erased.
 */
class InvoiceService
{
    /** Work out the amounts of an invoice from its lines and save them (on the invoice and on each line). */
    public static function recalculate(Invoice $invoice): Invoice
    {
        $invoice = Invoice::query()->findOrFail($invoice->id);
        $lines   = $invoice->lines()->get();
        $insured = $invoice->insurer_id !== null && $invoice->contract_id !== null;

        $calc = InvoiceMath::calculate(
            $lines->map(fn (InvoiceLine $l) => ['amount' => round($l->quantity * (float) $l->unit_price, 2), 'taxable' => $l->taxable, 'covered' => $l->covered])->values()->all(),
            (float) $invoice->vat_rate,
            ['type' => $invoice->discount_type, 'value' => (float) $invoice->discount_value],
            $insured ? (float) $invoice->copay_percent : null,
            $invoice->insurer_id ? (float) $invoice->wht_rate : 0.0,
        );

        foreach ($lines->values() as $i => $line) {
            $line->update(['amount' => round($line->quantity * (float) $line->unit_price, 2), 'discount' => $calc['lines'][$i]['discount'], 'vat' => $calc['lines'][$i]['vat']]);
        }

        $rate = (float) $invoice->exchange_rate;
        $invoice->update([
            'subtotal' => $calc['subtotal'], 'discount_amount' => $calc['discount'], 'vat_amount' => $calc['vat'], 'total' => $calc['total'],
            'patient_share' => $calc['patient'], 'insurer_share' => $calc['insurer'], 'wht_amount' => $calc['wht'],
            'total_foreign' => $invoice->currency !== Company::query()->find($invoice->company_id)->currency ? InvoiceMath::toForeign($calc['total'], $rate) : null,
        ]);

        return $invoice->refresh();
    }

    /** What stops an invoice from being issued, as [field => message]. Empty means it can be issued by this person. */
    public static function problems(Invoice $invoice, User $by): array
    {
        $company = Company::query()->findOrFail($invoice->company_id);
        $lines   = $invoice->lines()->get();
        $out     = [];

        if ($lines->isEmpty()) {
            $out['lines'] = __('ui.bl_no_lines');
        }

        if (AccountingPeriods::isClosed($invoice->company_id, $invoice->invoice_date)) {
            $out['invoice_date'] = __('ui.bl_period_closed', ['period' => $invoice->invoice_date->format('Y-m')]);
        }

        // an insured patient needs a contract that is valid on the day
        if ($invoice->insurer_id && ! $invoice->contract_id) {
            $out['insurer'] = __('ui.bl_no_contract', ['insurer' => $invoice->insurer?->name]);
        }

        $missing = $lines->filter(fn (InvoiceLine $l) => $l->covered && $l->needs_approval && trim((string) $l->approval_number) === '');
        if ($missing->isNotEmpty()) {
            $out['approvals'] = __('ui.bl_needs_approval', ['services' => $missing->pluck('name')->implode('، ')]);
        }

        if ((float) $invoice->discount_amount > 0) {
            if (trim((string) $invoice->discount_reason) === '') {
                $out['discount_reason'] = __('ui.bl_discount_reason');
            }

            $percent = InvoiceMath::discountPercent((float) $invoice->subtotal, (float) $invoice->discount_amount);
            $staff   = (float) $company->setting('discount_limit_staff');
            $manager = (float) $company->setting('discount_limit_manager');
            $mine    = DiscountLimits::permits($by->role, $percent, $staff, $manager);
            $approver = $invoice->discount_approved_by ? User::query()->find($invoice->discount_approved_by) : null;

            if (! $mine && ! ($approver && DiscountLimits::permits($approver->role, $percent, $staff, $manager))) {
                $out['discount'] = __('ui.bl_discount_limit', ['percent' => $percent, 'limit' => DiscountLimits::allowedPercent($by->role, $staff, $manager)]);
            }
        }

        if ($invoice->currency !== $company->currency) {
            if (! in_array($invoice->currency, (array) $company->setting('extra_currencies'), true)) {
                $out['currency'] = __('ui.bl_currency_not_allowed', ['code' => $invoice->currency]);
            } elseif ((float) $invoice->exchange_rate <= 0) {
                $out['exchange_rate'] = __('ui.bl_rate_needed', ['code' => $invoice->currency]);
            }
        }

        return $out;
    }

    /** @throws ValidationException when something stops it (see problems()) */
    public static function issue(Invoice $invoice, User $by): Invoice
    {
        return OneAtATime::run($invoice->company_id, function () use ($invoice, $by) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($invoice->isDraft(), 422, __('ui.bl_not_draft'));

            // it was issued in an earlier month and set back to draft since: like an issued one, it is corrected on a copy dated today
            if ($invoice->number !== null && $invoice->invoice_date->lessThan(today()->startOfMonth())) {
                $invoice = self::correctToday(self::cancel($invoice, $by, __('ui.bl_replaced')), $by);
            }

            $invoice = self::recalculate($invoice);

            if ($problems = self::problems($invoice, $by)) {
                throw ValidationException::withMessages($problems);
            }

            // the number is given the first time only, so issued invoices have no gaps and an edited one keeps its number
            if ($invoice->number === null) {
                $date = $invoice->invoice_date;
                $ym   = Numbering::ym($date->year, $date->month);
                $seq  = ((int) Invoice::withoutGlobalScopes()->where('company_id', $invoice->company_id)->where('series_ym', $ym)->max('seq')) + 1;

                $invoice->forceFill(['series_ym' => $ym, 'seq' => $seq, 'number' => Numbering::format('INV', $date->year, $date->month, $seq)])->save();
            }

            $calc  = ['patient' => (float) $invoice->patient_share, 'insurer' => (float) $invoice->insurer_share, 'discount' => (float) $invoice->discount_amount, 'vat' => (float) $invoice->vat_amount];
            $lines = $invoice->lines()->get()->map(fn (InvoiceLine $l) => ['category' => $l->category, 'amount' => (float) $l->amount])->all();
            $entry = InvoicePosting::lines($lines, $calc);

            $posted = count($entry) >= 2
                ? JournalService::post($invoice->company_id, $invoice->invoice_date, "Invoice {$invoice->number}", $entry, $invoice, $invoice->branch_id, $by->id, 'invoice_date')
                : null;   // an invoice for free services has nothing to post

            $invoice->update(['status' => 'issued', 'journal_entry_id' => $posted?->id, 'issued_at' => now(), 'issued_by' => $by->id]);

            PackageService::createFromInvoice($invoice, $by);      // a package sold becomes the patient's package

            // remember the last rate used for this currency, to pre-fill the next invoice
            $company = Company::query()->find($invoice->company_id);
            if ($invoice->currency !== $company->currency) {
                $rates = (array) $company->setting('currency_rates');
                $rates[$invoice->currency] = (float) $invoice->exchange_rate;
                $company->update(['settings' => array_replace($company->settings ?? [], ['currency_rates' => $rates])]);
            }

            return $invoice->refresh();
        });
    }

    /** Set an issued invoice back to draft so it can be edited: its entry is reversed first. One of an earlier month gives back a new draft dated today. */
    public static function backToDraft(Invoice $invoice, User $by): Invoice
    {
        return OneAtATime::run($invoice->company_id, function () use ($invoice, $by) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            self::assertCanChangeIssued($invoice);

            if ($invoice->invoice_date->lessThan(today()->startOfMonth())) {
                return self::correctToday(self::cancel($invoice, $by, __('ui.bl_replaced')), $by);
            }

            AccountingPeriods::assertOpen($invoice->company_id, $invoice->invoice_date, 'invoice_date');
            PackageService::removeForInvoice($invoice);              // refused if a session of its packages was already given

            if ($invoice->journal_entry_id) {
                JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($invoice->journal_entry_id), "Invoice {$invoice->number} set back to draft", $by->id, null, 'invoice_date');
            }

            $invoice->update(['status' => 'draft', 'journal_entry_id' => null, 'issued_at' => null, 'issued_by' => null]);

            return $invoice->refresh();
        });
    }

    /** The same invoice as a new draft dated today, with the tests that were billed on it. */
    private static function correctToday(Invoice $cancelled, User $by): Invoice
    {
        $draft = $cancelled->replicate(['number', 'series_ym', 'seq', 'journal_entry_id', 'issued_at', 'issued_by', 'cancelled_at', 'cancelled_by', 'cancel_reason']);
        $draft->fill(['status' => 'draft', 'invoice_date' => today()->toDateString(), 'created_by' => $by->id])
            ->forceFill(['payer_on' => $cancelled->payer_on ?? $cancelled->invoice_date])->save();       // who pays stays as it was

        foreach ($cancelled->lines()->get() as $line) {
            $line->replicate()->fill(['invoice_id' => $draft->id])->save();
        }

        Investigation::query()->where('invoice_id', $cancelled->id)->update(['invoice_id' => $draft->id]);

        return self::recalculate($draft);
    }

    /** Cancel an invoice, keeping it with its number and the reason. An issued one is reversed; a draft that had a number has nothing to reverse. */
    public static function cancel(Invoice $invoice, User $by, string $reason): Invoice
    {
        return OneAtATime::run($invoice->company_id, function () use ($invoice, $by, $reason) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_if($invoice->status === 'cancelled', 422, __('ui.bl_already_cancelled'));

            if ($invoice->isIssued()) {
                self::assertCanChangeIssued($invoice);
                AccountingPeriods::assertOpen($invoice->company_id, $invoice->invoice_date, 'invoice_date');
                PackageService::removeForInvoice($invoice);

                if ($invoice->journal_entry_id) {
                    JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($invoice->journal_entry_id), "Invoice {$invoice->number} cancelled: {$reason}", $by->id, null, 'invoice_date');
                }
            }

            $invoice->update(['status' => 'cancelled', 'journal_entry_id' => null, 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => $reason]);

            return $invoice->refresh();
        });
    }

    /** Money or a claim stands in the way of changing an issued invoice. */
    private static function assertCanChangeIssued(Invoice $invoice): void
    {
        abort_unless($invoice->isIssued(), 422, __('ui.bl_not_issued'));
        abort_if($invoice->hasPayments(), 422, __('ui.bl_has_payments'));
        abort_if($invoice->inClaim(), 422, __('ui.bl_in_claim'));
    }
}

<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Services\Audit;
use App\Services\CreditNoteService;
use App\Support\Branches;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Credit notes: take some lines of an issued invoice back, and settle any money already paid. */
class CreditNoteController extends Controller
{
    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        $d = $request->validate([
            'lines'                   => ['required', 'array', 'min:1', 'max:60'],
            'lines.*.invoice_line_id' => ['required', 'integer'],
            'lines.*.quantity'        => ['required', 'integer', 'min:1', 'max:99'],
            'reason'                  => ['required', 'string', 'max:255'],
            'settlement'              => ['nullable', Rule::in(['cash', 'bank', 'credit'])],
        ]);

        $note = CreditNoteService::issue($invoice, auth()->user(), $d);

        Audit::record('credit_note.issued', "Credit note {$note->number} on invoice {$invoice->number}", $note, ['total' => (float) $note->total, 'settlement' => $note->settlement, 'reason' => $d['reason']]);

        return redirect()->route('invoices.show', $invoice)->with('success', __('ui.bl_credit_note_issued', ['number' => $note->number]));
    }

    public function show(CreditNote $creditNote): Response
    {
        $company = auth()->user()->company;
        $creditNote->load(['invoice', 'patient', 'lines.invoiceLine']);

        return Inertia::render('CreditNotes/Show', [
            'note' => [
                'id' => $creditNote->id, 'number' => $creditNote->number, 'date' => $creditNote->credit_date->toDateString(), 'reason' => $creditNote->reason,
                'subtotal' => (float) $creditNote->subtotal, 'discount' => (float) $creditNote->discount_amount, 'vat' => (float) $creditNote->vat_amount, 'total' => (float) $creditNote->total,
                'settlement' => $creditNote->settlement, 'refund_amount' => (float) $creditNote->refund_amount,
                'patient_total' => (float) $creditNote->patient_total, 'insurer_total' => (float) $creditNote->insurer_total,
            ],
            'lines' => $creditNote->lines->map(fn ($l) => [
                'name' => $l->invoiceLine->name, 'name_ar' => $l->invoiceLine->name_ar, 'quantity' => $l->quantity, 'amount' => (float) $l->amount, 'discount' => (float) $l->discount, 'vat' => (float) $l->vat,
            ])->values(),
            'invoice' => ['id' => $creditNote->invoice->id, 'can_open' => Branches::canSee($creditNote->invoice), 'number' => $creditNote->invoice->number],
            'patient' => ['id' => $creditNote->patient->id, 'code' => $creditNote->patient->code, 'name' => $creditNote->patient->name, 'name_ar' => $creditNote->patient->name_ar],
            'main_currency' => $company->currency,
            'clinic' => ['name' => $company->name, 'name_ar' => $company->name_ar, 'tax_number' => $company->tax_number, 'phone' => $company->phone],
        ]);
    }
}

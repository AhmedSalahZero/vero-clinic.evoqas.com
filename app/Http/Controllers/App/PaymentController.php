<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Payment;
use App\Services\Audit;
use App\Services\PatientCredit;
use App\Services\PaymentService;
use App\Support\Branches;
use App\Support\Navigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Taking money: a payment against an invoice, an advance, giving credit back, voiding, and the receipt on paper. */
class PaymentController extends Controller
{
    public function collect(Request $request, Invoice $invoice): RedirectResponse
    {
        $d = $request->validate([
            'method'        => ['nullable', Rule::in(Payment::METHODS)],
            'amount'        => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'credit_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'currency'      => ['nullable', 'string', 'size:3'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999'],
            'reference'     => ['nullable', 'string', 'max:100'],
        ]);

        $payment = PaymentService::collect($invoice, auth()->user(), $d);

        Audit::record('payment.received', "Receipt {$payment->number} for invoice {$invoice->number}", $payment, ['amount' => (float) $payment->amount, 'method' => $payment->method, 'invoice' => $invoice->number]);

        return redirect()->route('invoices.show', $invoice)->with('success', __('ui.bl_payment_recorded', ['number' => $payment->number]));
    }

    public function advance(Request $request, Patient $patient): RedirectResponse
    {
        $d = $request->validate([
            'method'        => ['required', Rule::in(Payment::METHODS)],
            'amount'        => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'currency'      => ['nullable', 'string', 'size:3'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999'],
            'reference'     => ['nullable', 'string', 'max:100'],
        ]);

        $payment = PaymentService::advance($patient, auth()->user(), $d);

        Audit::record('payment.advance', "Advance {$payment->number} from {$patient->code}", $payment, ['amount' => (float) $payment->amount, 'method' => $payment->method]);

        return $this->toPatient($patient)->with('success', __('ui.bl_advance_recorded', ['number' => $payment->number]));
    }

    public function refundCredit(Request $request, Patient $patient): RedirectResponse
    {
        $d = $request->validate([
            'method'    => ['required', Rule::in(Payment::METHODS)],
            'amount'    => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);

        $payment = PaymentService::refundCredit($patient, auth()->user(), $d);

        Audit::record('payment.refunded', "Credit refunded to {$patient->code} ({$payment->number})", $payment, ['amount' => (float) $payment->amount, 'method' => $payment->method]);

        return $this->toPatient($patient)->with('success', __('ui.bl_refund_recorded', ['number' => $payment->number]));
    }

    public function void(Request $request, Payment $payment): RedirectResponse
    {
        abort_unless($payment->voidableByBranch(), 403, __('ui.branch_other_forbidden'));
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $payment = PaymentService::void($payment, auth()->user(), $d['reason']);

        Audit::record('payment.voided', "Receipt {$payment->number} voided", $payment, ['reason' => $d['reason']]);

        return back()->with('success', __('ui.bl_voided'));
    }

    /** Back to the patient's billing page — or, for someone who has no patients screen, back where they were. */
    private function toPatient(Patient $patient): RedirectResponse
    {
        return Navigation::allows(auth()->user(), 'patients')
            ? redirect()->route('patients.show', ['patient' => $patient, 'tab' => 'bill'])
            : back();
    }

    /** The receipt, for printing. */
    public function receipt(Payment $payment): Response
    {
        $company = auth()->user()->company;
        $payment->load(['patient', 'invoice', 'shift.cashier', 'receivedBy']);

        return Inertia::render('Payments/Receipt', [
            'payment' => [
                'id' => $payment->id, 'number' => $payment->number, 'type' => $payment->type, 'status' => $payment->status, 'method' => $payment->method, 'currency' => $payment->currency,
                'exchange_rate' => (float) $payment->exchange_rate, 'amount_foreign' => $payment->amount_foreign === null ? null : (float) $payment->amount_foreign, 'amount' => (float) $payment->amount,
                'cleared' => (float) $payment->cleared, 'fx' => (float) $payment->fx_difference, 'reference' => $payment->reference, 'paid_at' => $payment->paid_at->format('Y-m-d H:i'),
                'by' => $payment->receivedBy?->name, 'shift' => $payment->shift?->number, 'void_reason' => $payment->void_reason,
                'can_void' => $payment->canBeVoidedBy(auth()->user()),
            ],
            'patient' => ['id' => $payment->patient->id, 'code' => $payment->patient->code, 'name' => $payment->patient->name, 'name_ar' => $payment->patient->name_ar],
            'invoice' => $payment->invoice ? [
                'id' => $payment->invoice->id, 'can_open' => Branches::canSee($payment->invoice), 'number' => $payment->invoice->number, 'total' => (float) $payment->invoice->total, 'patient_share' => (float) $payment->invoice->patient_share,
                'paid' => (float) $payment->invoice->paid_amount, 'credited' => (float) $payment->invoice->credited_amount, 'due' => $payment->invoice->due(),
            ] : null,
            'credit' => PatientCredit::balance($payment->patient_id),
            'main_currency' => $company->currency,
            'clinic' => ['name' => $company->name, 'name_ar' => $company->name_ar, 'tax_number' => $company->tax_number, 'phone' => $company->phone],
        ]);
    }
}

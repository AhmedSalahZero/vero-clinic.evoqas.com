<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Support\CreditMath;
use App\Support\Numbering;
use App\Support\OneAtATime;
use App\Support\PaymentMath;
use App\Support\RefundLimits;
use Illuminate\Validation\ValidationException;

/**
 * A credit note takes some of an issued invoice back: chosen lines and quantities, with their share of the discount and the VAT.
 * It is the way to correct an invoice once money has been received, and the way to correct a CLOSED month (it is dated today).
 *
 * Entry: Debit revenue (before discount) and VAT payable, Credit discounts allowed and the patient's receivable.
 * If the patient had already paid more than he now owes, that part is given back (cash or bank — never more than the cash or the bank balance there is)
 * or kept as his credit.
 *
 * An INSURED invoice is corrected the same way: what is left of it is split again between the patient and the insurer (the same co-pay
 * rule, to the whole pound) and each owes less by the difference. It can be corrected only while it is in no claim — after a rejection
 * the invoice is taken out of the claim first.
 */
class CreditNoteService
{
    /**
     * @param array{lines: array<int, array{invoice_line_id: int, quantity: int}>, reason: string, settlement?: ?string} $d
     */
    public static function issue(Invoice $invoice, User $by, array $d): CreditNote
    {
        return OneAtATime::run($invoice->company_id, function () use ($invoice, $by, $d) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($invoice->isIssued(), 422, __('ui.bl_not_issued'));
            abort_if($invoice->is_opening, 422, __('ui.ob_invoice_protected'));

            $insured = $invoice->insurer_id !== null;
            if ($insured && $invoice->inClaim()) {
                throw ValidationException::withMessages(['lines' => __('ui.bl_credit_in_claim')]);
            }

            $company = Company::query()->findOrFail($invoice->company_id);
            $lines   = $invoice->lines()->get()->keyBy('id');
            $doneAll = CreditNoteLine::query()->whereIn('invoice_line_id', $lines->keys())
                ->selectRaw('invoice_line_id, coalesce(sum(quantity),0) q, coalesce(sum(amount),0) a, coalesce(sum(discount),0) d, coalesce(sum(vat),0) v')->groupBy('invoice_line_id')->get()->keyBy('invoice_line_id');

            // what each chosen line comes to
            $parts = [];
            foreach ($d['lines'] as $i => $req) {
                $qty = (int) $req['quantity'];
                /** @var InvoiceLine|null $line */
                $line = $lines->get((int) $req['invoice_line_id']);

                if (! $line || $qty < 1) {
                    throw ValidationException::withMessages(["lines.{$i}.quantity" => __('ui.bl_credit_line')]);
                }
                if ($line->package_id) {
                    throw ValidationException::withMessages(["lines.{$i}.quantity" => __('ui.bl_credit_package')]);     // a package is cancelled, not credited
                }

                $done = $doneAll->get($line->id) ?? (object) ['q' => 0, 'a' => 0, 'd' => 0, 'v' => 0];
                if ($qty > $line->quantity - (int) $done->q) {
                    throw ValidationException::withMessages(["lines.{$i}.quantity" => __('ui.bl_credit_too_many', ['left' => $line->quantity - (int) $done->q])]);
                }

                $parts[] = [
                    'line' => $line, 'quantity' => $qty,
                    'amount' => CreditMath::portion($line->quantity, (float) $line->amount, (int) $done->q, (float) $done->a, $qty),
                    'discount' => CreditMath::portion($line->quantity, (float) $line->discount, (int) $done->q, (float) $done->d, $qty),
                    'vat' => CreditMath::portion($line->quantity, (float) $line->vat, (int) $done->q, (float) $done->v, $qty),
                ];
            }

            $subtotal = round(array_sum(array_column($parts, 'amount')), 2);
            $discount = round(array_sum(array_column($parts, 'discount')), 2);
            $vat      = round(array_sum(array_column($parts, 'vat')), 2);
            $total    = round($subtotal - $discount + $vat, 2);

            if (! RefundLimits::permits($by->role, $total, (float) $company->setting('refund_limit_staff'))) {
                throw ValidationException::withMessages(['lines' => __('ui.bl_refund_limit', ['limit' => number_format((float) $company->setting('refund_limit_staff'), 2)])]);
            }

            // who owes less: a self-pay invoice, the patient alone; an insured one is split again from what is left of it
            $patientCut = $total;
            $insurerCut = 0.0;

            if ($insured) {
                $taking    = collect($parts)->keyBy(fn ($p) => $p['line']->id);
                $remaining = $lines->map(function (InvoiceLine $l) use ($doneAll, $taking) {
                    $done = $doneAll->get($l->id);
                    $part = $taking->get($l->id);

                    return [
                        'covered' => (bool) $l->covered,
                        'vat'     => (float) $l->vat - (float) ($done->v ?? 0) - (float) ($part['vat'] ?? 0),
                        'total'   => ((float) $l->amount - (float) ($done->a ?? 0) - (float) ($part['amount'] ?? 0))
                                   - ((float) $l->discount - (float) ($done->d ?? 0) - (float) ($part['discount'] ?? 0))
                                   + ((float) $l->vat - (float) ($done->v ?? 0) - (float) ($part['vat'] ?? 0)),
                    ];
                })->values()->all();

                $after      = CreditMath::shares($remaining, (float) $invoice->copay_percent);
                $patientCut = round(((float) $invoice->patient_share - (float) $invoice->credited_amount) - $after['patient'], 2);
                $insurerCut = round(((float) $invoice->insurer_share - (float) $invoice->insurer_credited_amount) - $after['insurer'], 2);

                if ($patientCut < -0.004 || $insurerCut < -0.004 || abs($patientCut + $insurerCut - $total) > 0.015) {
                    throw ValidationException::withMessages(['lines' => __('ui.bl_credit_split')]);
                }
                $patientCut = max(0.0, $patientCut);
                $insurerCut = max(0.0, $insurerCut);
                $newTax     = CreditMath::insurerTax($remaining, $after['insurer'], (float) $invoice->wht_rate);
            }

            $newCredited = round((float) $invoice->credited_amount + $patientCut, 2);
            if ($newCredited > (float) $invoice->patient_share + 0.004) {
                throw ValidationException::withMessages(['lines' => __('ui.bl_credit_more_than_invoice')]);
            }

            // money already paid beyond what he now owes
            $overpaid   = CreditMath::overpaid((float) $invoice->patient_share, $newCredited, (float) $invoice->paid_amount);
            $settlement = $overpaid > 0.004 ? (string) ($d['settlement'] ?? '') : 'none';

            if ($overpaid > 0.004 && ! in_array($settlement, ['cash', 'bank', 'credit'], true)) {
                throw ValidationException::withMessages(['settlement' => __('ui.bl_settlement_needed', ['amount' => number_format($overpaid, 2)])]);
            }

            $shift = null;
            if (in_array($settlement, ['cash', 'bank'], true)) {
                if (! RefundLimits::permits($by->role, $overpaid, (float) $company->setting('refund_limit_staff'))) {
                    throw ValidationException::withMessages(['settlement' => __('ui.bl_refund_limit', ['limit' => number_format((float) $company->setting('refund_limit_staff'), 2)])]);
                }
                $shift = PaymentService::openShiftOf($by) ?? throw ValidationException::withMessages(['shift' => __('ui.bl_no_open_shift')]);
                PaymentService::assertMoneyIsEnough($settlement === 'cash' ? 'cash' : 'transfer', $overpaid, $shift, 'settlement');
            }

            // the credit note and its entry (dated today, so a closed month is corrected from the open one)
            $now = now();
            $ym  = Numbering::ym($now->year, $now->month);
            $seq = ((int) CreditNote::withoutGlobalScopes()->where('company_id', $invoice->company_id)->where('series_ym', $ym)->max('seq')) + 1;

            $note = CreditNote::withoutGlobalScopes()->create([
                'company_id' => $invoice->company_id, 'branch_id' => $invoice->branch_id, 'number' => Numbering::format('CN', $now->year, $now->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'invoice_id' => $invoice->id, 'patient_id' => $invoice->patient_id, 'credit_date' => $now->toDateString(), 'subtotal' => $subtotal, 'discount_amount' => $discount,
                'vat_amount' => $vat, 'total' => $total, 'patient_total' => $patientCut, 'insurer_total' => $insurerCut, 'reason' => $d['reason'], 'settlement' => $settlement, 'refund_amount' => $overpaid > 0.004 ? $overpaid : 0, 'created_by' => $by->id,
            ]);

            foreach ($parts as $p) {
                CreditNoteLine::withoutGlobalScopes()->create(['company_id' => $invoice->company_id, 'credit_note_id' => $note->id, 'invoice_line_id' => $p['line']->id,
                    'quantity' => $p['quantity'], 'amount' => $p['amount'], 'discount' => $p['discount'], 'vat' => $p['vat']]);
            }

            $entry = CreditMath::lines(array_map(fn ($p) => ['category' => $p['line']->category, 'amount' => $p['amount']], $parts), $discount, $vat, $insurerCut);

            // money he paid that is now kept as his credit rides on the same entry
            if ($settlement === 'credit') {
                $entry[] = ['account' => '1100', 'debit' => $overpaid, 'credit' => 0.0];
                $entry[] = ['account' => '2300', 'debit' => 0.0, 'credit' => $overpaid];
            }

            if (count($entry) >= 2) {
                $posted = JournalService::post($invoice->company_id, $now, "Credit note {$note->number}", $entry, $note, $invoice->branch_id, $by->id, 'lines');
                $note->update(['journal_entry_id' => $posted->id]);
            }

            $invoice->credited_amount         = $newCredited;
            $invoice->insurer_credited_amount = round((float) $invoice->insurer_credited_amount + $insurerCut, 2);

            if ($insured) {
                $invoice->wht_amount = $newTax;     // the tax the insurer will deduct follows what it still owes
            }

            if ($overpaid > 0.004) {
                $invoice->paid_amount = round(max(0, (float) $invoice->paid_amount - $overpaid), 2);
            }
            $invoice->save();

            // money given back: a receipt of its own (type refund)
            if (in_array($settlement, ['cash', 'bank'], true)) {
                $method = $settlement === 'cash' ? 'cash' : 'transfer';

                PaymentService::record([
                    'company_id' => $invoice->company_id, 'branch_id' => $shift->branch_id, 'type' => 'refund', 'source' => 'invoice', 'patient_id' => $invoice->patient_id,
                    'invoice_id' => $invoice->id, 'credit_note_id' => $note->id, 'shift_id' => $shift->id, 'method' => $method, 'currency' => $company->currency, 'exchange_rate' => 1,
                    'amount' => $overpaid, 'cleared' => $overpaid,
                ], [['account' => '1100', 'debit' => $overpaid, 'credit' => 0.0], ['account' => PaymentMath::moneyAccount($method), 'debit' => 0.0, 'credit' => $overpaid]], $by, 'settlement');
            }

            return $note->refresh();
        });
    }
}

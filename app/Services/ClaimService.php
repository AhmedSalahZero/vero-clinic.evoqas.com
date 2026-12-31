<?php

namespace App\Services;

use App\Models\Claim;
use App\Models\ClaimInvoice;
use App\Models\ClaimPayment;
use App\Models\ClaimPaymentLine;
use App\Models\ClaimWriteoff;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\ClaimMath;
use App\Support\Numbering;
use App\Support\OneAtATime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Insurance claims, from invoice to settlement.
 *
 *   create / add / remove     a batch of invoices for one insurer (a draft while it is put together)
 *   submit, markPending       sent to the insurer, then under review
 *   respond                   the insurer's answer for each invoice: how much it approves and why not the rest
 *   pay                       the insurer pays (part or all): bank, withholding tax receivable, insurer receivable cleared
 *   writeOff                  give up on an amount: bad debts and claim rejections
 *   release / resubmit        after a rejection: take an invoice out to be corrected, or send the rejected invoices again
 *   voidPayment               undo a payment recorded by mistake (its entry is reversed)
 *
 * The status of a claim is always worked out from its lines (ClaimMath::status), never typed in.
 */
class ClaimService
{
    /** Who may record what the insurer paid, give up on money, or undo a payment. */
    public const MONEY_ROLES = ['owner', 'branch_manager', 'accountant'];
    public const METHODS = ['transfer', 'cheque'];
    public const MAX_INVOICES = 200;

    /** The insured invoices of an insurer that can go in a claim now: issued, still owed, and in no claim. */
    public static function claimable(?int $insurerId = null): Builder
    {
        return Invoice::query()->inMyBranch()->where('status', 'issued')->when($insurerId !== null, fn ($q) => $q->where('insurer_id', $insurerId), fn ($q) => $q->whereNotNull('insurer_id'))->where('insurer_share', '>', 0.004)
            ->whereRaw('(invoices.insurer_share - invoices.insurer_credited_amount - invoices.insurer_paid_amount - invoices.insurer_written_off_amount) > 0.004')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('claim_invoices')->whereColumn('claim_invoices.invoice_id', 'invoices.id')->where('claim_invoices.state', 'open'))
            ->orderBy('invoice_date')->orderBy('id');
    }

    // ── putting a claim together ────────────────────────────────────────

    public static function create(User $by, Insurer $insurer, array $invoiceIds, ?string $reference = null, ?string $notes = null): Claim
    {
        return OneAtATime::run($insurer->company_id, function () use ($by, $insurer, $invoiceIds, $reference, $notes) {
            $ids      = array_values(array_unique(array_map('intval', $invoiceIds)));
            $invoices = self::pick($insurer->id, $ids);

            $now = now();
            $ym  = Numbering::ym($now->year, $now->month);
            $seq = ((int) Claim::withoutGlobalScopes()->where('company_id', $insurer->company_id)->where('series_ym', $ym)->max('seq')) + 1;

            $claim = Claim::withoutGlobalScopes()->create([
                'company_id' => $insurer->company_id, 'number' => Numbering::format('CL', $now->year, $now->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'insurer_id' => $insurer->id, 'status' => 'draft', 'reference' => $reference, 'notes' => $notes, 'created_by' => $by->id,
            ]);

            self::attach($claim, $invoices, 0);

            return self::refresh($claim);
        });
    }

    public static function add(Claim $claim, array $invoiceIds): Claim
    {
        return self::change($claim, function (Claim $claim) use ($invoiceIds) {
            self::assertDraft($claim);

            $have     = $claim->lines()->count();
            $invoices = self::pick($claim->insurer_id, array_values(array_unique(array_map('intval', $invoiceIds))), $have);

            self::attach($claim, $invoices, $have);

            return self::refresh($claim);
        });
    }

    public static function remove(Claim $claim, int $invoiceId): Claim
    {
        return self::change($claim, function (Claim $claim) use ($invoiceId) {
            self::assertDraft($claim);

            $claim->lines()->where('invoice_id', $invoiceId)->delete();

            return self::refresh($claim);
        });
    }

    public static function delete(Claim $claim): void
    {
        self::change($claim, function (Claim $claim) {
            self::assertDraft($claim);

            $claim->delete();           // its lines go with it
        });
    }

    // ── sending it and the insurer's answer ─────────────────────────────

    public static function submit(Claim $claim, User $by, Carbon|string|null $on = null, ?string $reference = null): Claim
    {
        return self::change($claim, function (Claim $claim) use ($by, $on, $reference) {
            self::assertDraft($claim);

            if (! $claim->lines()->where('state', 'open')->exists()) {
                throw ValidationException::withMessages(['invoices' => __('ui.bl_claim_no_invoices')]);
            }

            $claim->update(['status' => 'submitted', 'submitted_on' => Carbon::parse($on ?? today())->toDateString(), 'submitted_by' => $by->id, 'reference' => $reference ?: $claim->reference]);

            return self::refresh($claim);
        });
    }

    public static function markPending(Claim $claim): Claim
    {
        return self::change($claim, function (Claim $claim) {
            self::assertState($claim, ['submitted']);

            $claim->update(['status' => 'pending']);

            return self::refresh($claim);
        });
    }

    /**
     * @param array<int, array{claim_invoice_id: int, approved: float|int|string, reason?: ?string}> $answers one for every invoice still in the claim
     */
    public static function respond(Claim $claim, array $answers): Claim
    {
        return self::change($claim, function (Claim $claim) use ($answers) {
            self::assertState($claim, ['submitted', 'pending']);

            $lines = $claim->lines()->where('state', 'open')->get();
            $given = collect($answers)->keyBy(fn ($a) => (int) $a['claim_invoice_id']);

            foreach ($lines as $line) {
                $a = $given->get($line->id);

                if ($a === null || ! isset($a['approved']) || $a['approved'] === '') {
                    throw ValidationException::withMessages(['answers' => __('ui.bl_claim_answer_missing')]);
                }

                $approved = round((float) $a['approved'], 2);
                if ($approved < 0 || $approved > (float) $line->claimed + 0.004) {
                    throw ValidationException::withMessages(['answers' => __('ui.bl_claim_approved_range')]);
                }
                if ($approved < (float) $line->claimed - 0.004 && trim((string) ($a['reason'] ?? '')) === '') {
                    throw ValidationException::withMessages(['answers' => __('ui.bl_claim_reason_needed')]);
                }

                $line->update(['approved' => min($approved, (float) $line->claimed), 'reason' => $approved < (float) $line->claimed - 0.004 ? trim((string) $a['reason']) : null]);
            }

            $claim->update(['responded_on' => today()->toDateString()]);

            return self::refresh($claim);
        });
    }

    // ── the insurer pays ────────────────────────────────────────────────

    /**
     * Record a payment. `gross` is the insurer's receivable it clears (all that is approved and unpaid, by default); the
     * withholding tax it deducted is worked out from the invoices unless it is given; the bank receives the difference.
     *
     * @param array{method: string, gross?: float|int|string|null, withheld?: float|int|string|null, reference?: ?string, received_on?: ?string} $d
     */
    public static function pay(Claim $claim, User $by, array $d): ClaimPayment
    {
        self::assertMoneyRole($by);

        return self::change($claim, function (Claim $claim) use ($by, $d) {
            if ($claim->status !== 'approved') {
                throw ValidationException::withMessages(['gross' => __('ui.bl_claim_not_payable')]);
            }
            if (! in_array($d['method'] ?? '', self::METHODS, true)) {
                throw ValidationException::withMessages(['method' => __('ui.bl_claim_method')]);
            }

            $on = Carbon::parse($d['received_on'] ?? today())->startOfDay();
            if ($claim->submitted_on && $on->lt($claim->submitted_on)) {
                throw ValidationException::withMessages(['received_on' => __('ui.bl_claim_paid_before_sent', ['date' => $claim->submitted_on->toDateString()])]);
            }

            $lines    = $claim->lines()->where('state', 'open')->with('invoice')->get();
            $payables = $lines->mapWithKeys(fn (ClaimInvoice $l) => [$l->id => $l->balance()['payable']])->filter(fn ($v) => $v > 0.004);
            $payable  = round($payables->sum(), 2);

            $gross = round((float) (($d['gross'] ?? null) === null || $d['gross'] === '' ? $payable : $d['gross']), 2);
            if ($gross <= 0) {
                throw ValidationException::withMessages(['gross' => __('ui.bl_amount_needed')]);
            }

            $split = ClaimMath::allocate($payables->all(), $gross);
            if ($split['left'] > 0.004) {
                throw ValidationException::withMessages(['gross' => __('ui.bl_claim_pay_too_much', ['due' => number_format($payable, 2)])]);
            }
            $cleared = array_filter($split['allocation'], fn ($v) => $v > 0.004);

            // the withholding tax: from each invoice, or the total the insurer says it deducted
            $tax = [];
            foreach ($cleared as $id => $amount) {
                $line = $lines->firstWhere('id', $id);
                $tax[$id] = ClaimMath::withholding((float) $line->invoice->wht_amount, (float) $line->invoice->insurer_share - (float) $line->invoice->insurer_credited_amount, (float) $line->paid, (float) $line->withheld, $amount);
            }
            if (($d['withheld'] ?? null) !== null && $d['withheld'] !== '') {
                $given = round((float) $d['withheld'], 2);
                if ($given < 0 || $given > $gross + 0.004) {
                    throw ValidationException::withMessages(['withheld' => __('ui.bl_claim_withheld_range')]);
                }
                $tax = ClaimMath::spread($cleared, $given);
            }

            $withheld = round(array_sum($tax), 2);
            $net      = round($gross - $withheld, 2);

            $ym  = Numbering::ym($on->year, $on->month);
            $seq = ((int) ClaimPayment::withoutGlobalScopes()->where('company_id', $claim->company_id)->where('series_ym', $ym)->max('seq')) + 1;

            $payment = ClaimPayment::withoutGlobalScopes()->create([
                'company_id' => $claim->company_id, 'claim_id' => $claim->id, 'number' => Numbering::format('IP', $on->year, $on->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'method' => $d['method'], 'reference' => $d['reference'] ?? null, 'received_on' => $on->toDateString(), 'gross' => $gross, 'withheld' => $withheld, 'net' => $net,
                'status' => 'posted', 'received_by' => $by->id,
            ]);

            $entry = JournalService::post($claim->company_id, $on, "Claim payment {$payment->number} — {$claim->number}", ClaimMath::paymentLines($gross, $withheld), $payment, null, $by->id, 'received_on');
            $payment->update(['journal_entry_id' => $entry->id]);

            foreach ($cleared as $id => $amount) {
                $line = $lines->firstWhere('id', $id);

                ClaimPaymentLine::withoutGlobalScopes()->create(['company_id' => $claim->company_id, 'claim_payment_id' => $payment->id, 'claim_invoice_id' => $line->id, 'cleared' => $amount, 'withheld' => $tax[$id]]);
                $line->update(['paid' => round((float) $line->paid + $amount, 2), 'withheld' => round((float) $line->withheld + $tax[$id], 2)]);

                $invoice = Invoice::query()->whereKey($line->invoice_id)->lockForUpdate()->firstOrFail();
                $invoice->insurer_paid_amount = round((float) $invoice->insurer_paid_amount + $amount, 2);
                $invoice->save();
            }

            self::refresh($claim);

            return $payment->refresh();
        });
    }

    /** Undo a payment recorded by mistake: its entry is reversed and the invoices owe again. */
    public static function voidPayment(ClaimPayment $payment, User $by, string $reason): ClaimPayment
    {
        self::assertMoneyRole($by);

        return OneAtATime::run($payment->company_id, function () use ($payment, $by, $reason) {
            $payment = ClaimPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($payment->status === 'posted', 422, __('ui.bl_claim_payment_voided'));
            CashBalance::assertBankEnough((float) $payment->net, CashBalance::ledger($payment->company_id, null, '1010'), 'payment');

            JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($payment->journal_entry_id), "Claim payment {$payment->number} voided: {$reason}", $by->id, null, 'payment');

            foreach ($payment->lines()->get() as $pl) {
                $line = ClaimInvoice::query()->whereKey($pl->claim_invoice_id)->lockForUpdate()->firstOrFail();
                $line->update(['paid' => round(max(0, (float) $line->paid - (float) $pl->cleared), 2), 'withheld' => round(max(0, (float) $line->withheld - (float) $pl->withheld), 2)]);

                $invoice = Invoice::query()->whereKey($line->invoice_id)->lockForUpdate()->firstOrFail();
                $invoice->insurer_paid_amount = round(max(0, (float) $invoice->insurer_paid_amount - (float) $pl->cleared), 2);
                $invoice->save();
            }

            $payment->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => $reason]);
            self::refresh($payment->claim);

            return $payment->refresh();
        });
    }

    // ── giving up, fixing, sending again ────────────────────────────────

    /** Give up on part of what an insurer owes on one invoice of a claim. */
    public static function writeOff(Claim $claim, User $by, int $claimInvoiceId, float $amount, string $reason): ClaimWriteoff
    {
        self::assertMoneyRole($by);

        return self::change($claim, function (Claim $claim) use ($by, $claimInvoiceId, $amount, $reason) {
            self::assertState($claim, ['submitted', 'pending', 'approved', 'rejected']);

            $line = ClaimInvoice::query()->where('claim_id', $claim->id)->where('state', 'open')->whereKey($claimInvoiceId)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['claim_invoice_id' => __('ui.bl_claim_line')]);

            $due    = $line->balance()['outstanding'];
            $amount = round($amount, 2);

            if ($amount <= 0 || $amount > $due + 0.004) {
                throw ValidationException::withMessages(['amount' => __('ui.bl_claim_writeoff_too_much', ['due' => number_format($due, 2)])]);
            }

            $invoice = Invoice::query()->whereKey($line->invoice_id)->lockForUpdate()->firstOrFail();

            $writeoff = ClaimWriteoff::withoutGlobalScopes()->create([
                'company_id' => $claim->company_id, 'claim_id' => $claim->id, 'claim_invoice_id' => $line->id, 'invoice_id' => $invoice->id, 'amount' => $amount,
                'reason' => $reason, 'created_by' => $by->id,
            ]);

            $entry = JournalService::post($claim->company_id, today(), "Claim write-off — {$claim->number}, invoice {$invoice->number}", ClaimMath::writeOffLines($amount), $writeoff, $invoice->branch_id, $by->id, 'amount');
            $writeoff->update(['journal_entry_id' => $entry->id]);

            $line->update(['written_off' => round((float) $line->written_off + $amount, 2)]);
            $invoice->insurer_written_off_amount = round((float) $invoice->insurer_written_off_amount + $amount, 2);
            $invoice->save();

            self::refresh($claim);

            return $writeoff;
        });
    }

    /** An invoice the insurer rejected completely is taken out of the claim, so it can be corrected and claimed again. */
    public static function release(Claim $claim, int $claimInvoiceId): Claim
    {
        return self::change($claim, function (Claim $claim) use ($claimInvoiceId) {
            self::assertState($claim, ['approved', 'rejected']);

            $line = $claim->lines()->where('state', 'open')->whereKey($claimInvoiceId)->first();

            if (! $line || $line->approved === null || (float) $line->approved > 0.004 || (float) $line->paid > 0 || (float) $line->written_off > 0) {
                throw ValidationException::withMessages(['claim_invoice_id' => __('ui.bl_claim_nothing_to_release')]);
            }

            $line->update(['state' => 'returned']);

            return self::refresh($claim);
        });
    }

    /** The invoices the insurer rejected completely go back to "sent": the same claim, a new submission. */
    public static function resubmit(Claim $claim, User $by): Claim
    {
        return self::change($claim, function (Claim $claim) use ($by) {
            self::assertState($claim, ['rejected']);

            $lines = $claim->lines()->where('state', 'open')->get()->filter(fn (ClaimInvoice $l) => $l->approved !== null && (float) $l->approved <= 0.004 && (float) $l->paid == 0 && (float) $l->written_off == 0);

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['claim' => __('ui.bl_claim_nothing_to_resubmit')]);
            }

            foreach ($lines as $l) {
                $l->update(['approved' => null, 'reason' => null]);
            }

            $claim->update(['status' => 'submitted', 'submitted_on' => today()->toDateString(), 'submitted_by' => $by->id, 'responded_on' => null]);

            return self::refresh($claim);
        });
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * Every change of a claim goes through here: one at a time, on the claim as it is now. Check its state inside.
     *
     * @template T
     *
     * @param callable(Claim): T $work
     *
     * @return T
     */
    private static function change(Claim $claim, callable $work): mixed
    {
        return OneAtATime::run($claim->company_id, fn () => $work(Claim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail()));
    }

    /** Work the totals and the status of a claim out from its lines. */
    public static function refresh(Claim $claim): Claim
    {
        $claim = Claim::query()->findOrFail($claim->id);
        $lines = $claim->lines()->get();
        $open  = $lines->where('state', 'open');

        $status = ClaimMath::status($claim->status, $lines->map(fn (ClaimInvoice $l) => $l->forStatus())->all());

        $claim->update([
            'claimed_amount' => round($open->sum('claimed'), 2), 'approved_amount' => round($open->whereNotNull('approved')->sum('approved'), 2),
            'paid_amount' => round($lines->sum('paid'), 2), 'withheld_amount' => round($lines->sum('withheld'), 2), 'written_off_amount' => round($lines->sum('written_off'), 2),
            'status' => $status, 'closed_at' => $status === 'settled' ? ($claim->closed_at ?? now()) : null,
        ]);

        return $claim->refresh();
    }

    /** @return \Illuminate\Support\Collection<int, Invoice> */
    private static function pick(int $insurerId, array $ids, int $already = 0)
    {
        if ($ids === []) {
            throw ValidationException::withMessages(['invoices' => __('ui.bl_claim_no_invoices')]);
        }
        if ($already + count($ids) > self::MAX_INVOICES) {
            throw ValidationException::withMessages(['invoices' => __('ui.bl_claim_too_many')]);
        }

        $invoices = self::claimable($insurerId)->whereIn('invoices.id', $ids)->lockForUpdate()->get();

        if ($invoices->count() !== count($ids)) {
            throw ValidationException::withMessages(['invoices' => __('ui.bl_claim_invoices_invalid')]);
        }

        return $invoices;
    }

    private static function attach(Claim $claim, $invoices, int $startAt): void
    {
        foreach ($invoices->values() as $i => $invoice) {
            ClaimInvoice::withoutGlobalScopes()->create([
                'company_id' => $claim->company_id, 'claim_id' => $claim->id, 'invoice_id' => $invoice->id, 'claimed' => $invoice->insurerDue(), 'sort' => $startAt + $i,
            ]);
        }
    }

    private static function assertDraft(Claim $claim): void
    {
        abort_unless($claim->status === 'draft', 422, __('ui.bl_claim_not_draft'));
    }

    private static function assertState(Claim $claim, array $allowed): void
    {
        if (! in_array($claim->status, $allowed, true)) {
            throw ValidationException::withMessages(['claim' => __('ui.bl_claim_state', ['status' => __('ui.cl_status_'.$claim->status)])]);
        }
    }

    private static function assertMoneyRole(User $by): void
    {
        abort_unless(in_array($by->role, self::MONEY_ROLES, true), 403, __('errors.forbidden'));
    }
}

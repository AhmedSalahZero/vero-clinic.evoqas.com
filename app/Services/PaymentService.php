<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\MoneyMovement;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\User;
use App\Support\Branches;
use App\Support\Numbering;
use App\Support\OneAtATime;
use App\Support\PaymentMath;
use App\Support\RefundLimits;
use App\Support\ShiftMath;
use Illuminate\Validation\ValidationException;

/**
 * Money at the counter. Every payment is taken inside a cashier shift, is numbered RC-YYYY-MM-NNNNN and posts its entry at once:
 *   payment   Debit cash / bank, Credit patient receivable (and an exchange gain or loss when a foreign payment settles a foreign invoice)
 *   advance   Debit cash / bank, Credit patient credits & advances
 *   credit    Debit patient credits, Credit patient receivable (no money moves)
 *   refund    Credit cash / bank — never more than the cash, or the bank balance, there is
 * A payment can be voided (with an automatic reversal) while its shift is still open. At the end of the shift the drawer is
 * counted; a difference is posted to Cash over/short and alerts the manager.
 */
class PaymentService
{
    // ── shifts ──────────────────────────────────────────────────────────

    public static function openShiftOf(User $by): ?CashierShift
    {
        return CashierShift::query()->where('cashier_id', $by->id)->where('status', 'open')->first();
    }

    public static function openShift(User $by, float $float, ?int $branchId = null): CashierShift
    {
        $branch = $branchId ?: (Branches::current() ?: ($by->branch_id ?: Branch::query()->orderBy('id')->value('id')));

        return OneAtATime::run($by->company_id, function () use ($by, $float, $branch) {
            if (self::openShiftOf($by)) {
                throw ValidationException::withMessages(['shift' => __('ui.bl_shift_open')]);
            }

            // the float is money the books already hold for this branch, and that is not in another open drawer
            $free = round(max(0, CashBalance::ledger($by->company_id, $branch) - self::inOpenDrawers($by->company_id, $branch)), 2);
            if (round($float, 2) > $free + 0.004) {
                throw ValidationException::withMessages(['opening_float' => __('ui.bl_float_not_in_books', ['available' => number_format($free, 2)])]);
            }

            $now = now();
            $ym  = Numbering::ym($now->year, $now->month);
            $seq = ((int) CashierShift::withoutGlobalScopes()->where('company_id', $by->company_id)->where('series_ym', $ym)->max('seq')) + 1;

            return CashierShift::withoutGlobalScopes()->create([
                'company_id' => $by->company_id, 'branch_id' => $branch, 'number' => Numbering::format('SH', $now->year, $now->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'cashier_id' => $by->id, 'status' => 'open', 'opening_float' => round($float, 2), 'opened_at' => $now,
            ]);
        });
    }

    private static function requireShift(User $by): CashierShift
    {
        return self::openShiftOf($by) ?? throw ValidationException::withMessages(['shift' => __('ui.bl_no_open_shift')]);
    }

    /** What went through a shift, by method, the expenses its drawer paid, the cash taken out of it to the bank or elsewhere (moved), and what should be in the drawer. */
    public static function totals(CashierShift $shift): array
    {
        $rows = Payment::query()->where('shift_id', $shift->id)->where('status', 'posted')->whereIn('type', ['payment', 'advance', 'refund'])->get();

        $by = ['cash' => 0.0, 'card' => 0.0, 'wallet' => 0.0, 'transfer' => 0.0];
        $cashIn = $cashOut = 0.0;

        foreach ($rows as $p) {
            $sign = $p->type === 'refund' ? -1 : 1;
            $by[$p->method] = ($by[$p->method] ?? 0) + $sign * (float) $p->amount;

            if ($p->method === 'cash') {
                $p->type === 'refund' ? $cashOut += (float) $p->amount : $cashIn += (float) $p->amount;
            }
        }

        $expenses = (float) Expense::query()->where('shift_id', $shift->id)->where('status', 'posted')->sum('total');
        $moved    = (float) MoneyMovement::query()->where('shift_id', $shift->id)->where('status', 'posted')->sum('amount');
        $cashOut += $expenses + $moved;

        return ['by_method' => array_map(fn ($v) => round($v, 2), $by), 'cash_in' => round($cashIn, 2), 'cash_out' => round($cashOut, 2), 'expenses' => round($expenses, 2), 'moved' => round($moved, 2),
            'expected' => ShiftMath::expected((float) $shift->opening_float, $cashIn, $cashOut)];
    }

    /** The cash that should be in the open drawers of a branch, one of them left out when asked. */
    private static function inOpenDrawers(int $companyId, ?int $branchId, ?int $except = null): float
    {
        return (float) CashierShift::withoutGlobalScopes()->where('company_id', $companyId)->where('branch_id', $branchId)->where('status', 'open')->when($except, fn ($q) => $q->whereKeyNot($except))
            ->get()->sum(fn (CashierShift $s) => self::totals($s)['expected']);
    }

    /** Count the drawer and close the shift. A difference is posted to Cash over/short and alerts the managers. */
    public static function closeShift(CashierShift $shift, User $by, array $counts, ?float $counted = null, ?string $notes = null): CashierShift
    {
        return OneAtATime::run($shift->company_id, function () use ($shift, $by, $counts, $counted, $notes) {
            $shift = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            abort_unless($shift->isOpen(), 422, __('ui.bl_shift_closed'));

            $totals   = self::totals($shift);
            $counted  = $counts ? ShiftMath::counted($counts) : round((float) $counted, 2);
            $variance = ShiftMath::variance($counted, $totals['expected']);
            $entry    = null;

            // a shortage takes no more from the books than they hold above the cash that is really there: what was counted, and the other open drawers.
            // Money that left the drawer without being tied to the shift (a supplier) has left the books already, and they never go below zero (D-7). The shift and the alert show the whole difference
            $posted = $variance < 0 ? max($variance, -max(0, round(CashBalance::ledger($shift->company_id, $shift->branch_id) - $counted - self::inOpenDrawers($shift->company_id, $shift->branch_id, $shift->id), 2))) : $variance;

            if ($lines = ShiftMath::entry($posted)) {
                $entry = JournalService::post($shift->company_id, now(), "Cash over/short — shift {$shift->number}", $lines, $shift, $shift->branch_id, $by->id, 'counted_cash');
            }

            $shift->update([
                'status' => 'closed', 'closed_at' => now(), 'closed_by' => $by->id, 'expected_cash' => $totals['expected'], 'counted_cash' => $counted,
                'variance' => $variance, 'counts' => $counts ?: null, 'notes' => $notes, 'journal_entry_id' => $entry?->id,
            ]);

            // any difference, over or short, is put in front of the managers
            if (abs($variance) >= 0.005) {
                Alert::withoutGlobalScopes()->create([
                    'company_id' => $shift->company_id, 'branch_id' => $shift->branch_id, 'kind' => 'cash_variance', 'severity' => $variance < 0 ? 'danger' : 'warning',
                    'data' => ['shift_id' => $shift->id, 'number' => $shift->number, 'cashier' => $shift->cashier?->name, 'variance' => $variance, 'expected' => $totals['expected'], 'counted' => $counted],
                ]);
            }

            return $shift->refresh();
        });
    }

    // ── payments ────────────────────────────────────────────────────────

    /** The patient pays (all or part of) what he owes on an issued invoice; he may also use his credit. */
    public static function collect(Invoice $invoice, User $by, array $d): Payment
    {
        return OneAtATime::run($invoice->company_id, function () use ($invoice, $by, $d) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($invoice->isIssued(), 422, __('ui.bl_pay_not_issued'));

            $company = Company::query()->findOrFail($invoice->company_id);
            $due     = $invoice->due();

            if ($due <= 0.004) {
                throw ValidationException::withMessages(['amount' => __('ui.bl_nothing_due')]);
            }

            $credit = round((float) ($d['credit_amount'] ?? 0), 2);
            $amount = round((float) ($d['amount'] ?? 0), 2);

            if ($credit <= 0 && $amount <= 0) {
                throw ValidationException::withMessages(['amount' => __('ui.bl_amount_needed')]);
            }

            $last = null;

            if ($credit > 0) {
                $available = PatientCredit::balance($invoice->patient_id);

                if ($credit > $available + 0.004) {
                    throw ValidationException::withMessages(['credit_amount' => __('ui.bl_credit_not_enough', ['available' => number_format($available, 2)])]);
                }
                if ($credit > $due + 0.004) {
                    throw ValidationException::withMessages(['credit_amount' => __('ui.bl_exceeds_balance', ['due' => number_format($due, 2)])]);
                }

                $last = self::record([
                    'company_id' => $invoice->company_id, 'branch_id' => $invoice->branch_id, 'type' => 'credit_applied', 'patient_id' => $invoice->patient_id, 'invoice_id' => $invoice->id,
                    'method' => 'credit', 'currency' => $company->currency, 'exchange_rate' => 1, 'amount' => $credit, 'cleared' => $credit,
                ], [['account' => '2300', 'debit' => $credit, 'credit' => 0], ['account' => '1100', 'debit' => 0, 'credit' => $credit]], $by, 'credit_amount');

                $invoice->paid_amount = round((float) $invoice->paid_amount + $credit, 2);
                $invoice->save();
                $due = round($due - $credit, 2);
            }

            if ($amount > 0) {
                $shift  = self::requireShift($by);
                $method = (string) ($d['method'] ?? '');

                if (! in_array($method, Payment::METHODS, true)) {
                    throw ValidationException::withMessages(['method' => __('ui.bl_method_needed')]);
                }

                [$currency, $rate] = self::currencyOf($company, $d);
                $r = PaymentMath::settle($amount, $currency, $rate, $company->currency, $invoice->currency, (float) $invoice->exchange_rate, $due);

                if ($r['cleared'] > $due + 0.004) {
                    throw ValidationException::withMessages(['amount' => __('ui.bl_exceeds_balance', ['due' => number_format($due, 2)])]);
                }

                $last = self::record([
                    'company_id' => $invoice->company_id, 'branch_id' => $shift->branch_id, 'type' => 'payment', 'patient_id' => $invoice->patient_id, 'invoice_id' => $invoice->id,
                    'shift_id' => $shift->id, 'method' => $method, 'currency' => $currency, 'exchange_rate' => $rate, 'amount_foreign' => $currency !== $company->currency ? $amount : null,
                    'amount' => $r['received'], 'cleared' => $r['cleared'], 'fx_difference' => $r['fx'], 'reference' => $d['reference'] ?? null,
                ], PaymentMath::lines($method, $r['received'], $r['cleared'], $r['fx']), $by);

                $invoice->paid_amount = round((float) $invoice->paid_amount + $r['cleared'], 2);
                $invoice->save();
                self::rememberRate($company, $currency, $rate);
            }

            return $last;
        });
    }

    /** Money paid ahead, not against any invoice: it becomes the patient's credit. */
    public static function advance(Patient $patient, User $by, array $d): Payment
    {
        return OneAtATime::run($patient->company_id, function () use ($patient, $by, $d) {
            $company = Company::query()->findOrFail($patient->company_id);
            $shift   = self::requireShift($by);
            $method  = (string) ($d['method'] ?? '');
            $amount  = round((float) ($d['amount'] ?? 0), 2);

            if (! in_array($method, Payment::METHODS, true)) {
                throw ValidationException::withMessages(['method' => __('ui.bl_method_needed')]);
            }
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => __('ui.bl_amount_needed')]);
            }

            [$currency, $rate] = self::currencyOf($company, $d);
            $r = PaymentMath::settle($amount, $currency, $rate, $company->currency, $company->currency, 1.0);

            $payment = self::record([
                'company_id' => $patient->company_id, 'branch_id' => $shift->branch_id, 'type' => 'advance', 'patient_id' => $patient->id, 'shift_id' => $shift->id,
                'method' => $method, 'currency' => $currency, 'exchange_rate' => $rate, 'amount_foreign' => $currency !== $company->currency ? $amount : null,
                'amount' => $r['received'], 'cleared' => $r['received'], 'reference' => $d['reference'] ?? null,
            ], [['account' => PaymentMath::moneyAccount($method), 'debit' => $r['received'], 'credit' => 0], ['account' => '2300', 'debit' => 0, 'credit' => $r['received']]], $by);

            self::rememberRate($company, $currency, $rate);

            return $payment;
        });
    }

    /** Give back credit the patient does not want to use. */
    public static function refundCredit(Patient $patient, User $by, array $d): Payment
    {
        return OneAtATime::run($patient->company_id, function () use ($patient, $by, $d) {
            $company = Company::query()->findOrFail($patient->company_id);
            $amount  = round((float) ($d['amount'] ?? 0), 2);
            $method  = (string) ($d['method'] ?? 'cash');

            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => __('ui.bl_amount_needed')]);
            }
            if (! in_array($method, Payment::METHODS, true)) {
                throw ValidationException::withMessages(['method' => __('ui.bl_method_needed')]);
            }
            if ($amount > PatientCredit::balance($patient->id) + 0.004) {
                throw ValidationException::withMessages(['amount' => __('ui.bl_credit_not_enough', ['available' => number_format(PatientCredit::balance($patient->id), 2)])]);
            }
            if (! RefundLimits::permits($by->role, $amount, (float) $company->setting('refund_limit_staff'))) {
                throw ValidationException::withMessages(['amount' => __('ui.bl_refund_limit', ['limit' => number_format((float) $company->setting('refund_limit_staff'), 2)])]);
            }

            $shift = self::requireShift($by);
            self::assertMoneyIsEnough($method, $amount, $shift);

            return self::record([
                'company_id' => $patient->company_id, 'branch_id' => $shift->branch_id, 'type' => 'refund', 'source' => 'credit', 'patient_id' => $patient->id, 'shift_id' => $shift->id,
                'method' => $method, 'currency' => $company->currency, 'exchange_rate' => 1, 'amount' => $amount, 'cleared' => $amount, 'reference' => $d['reference'] ?? null,
            ], [['account' => '2300', 'debit' => $amount, 'credit' => 0], ['account' => PaymentMath::moneyAccount($method), 'debit' => 0, 'credit' => $amount]], $by);
        });
    }

    /** Undo a payment or an advance — only while its shift is still open. The entry is reversed automatically. */
    public static function void(Payment $payment, User $by, string $reason): Payment
    {
        return OneAtATime::run($payment->company_id, function () use ($payment, $by, $reason) {
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($payment->status === 'posted' && in_array($payment->type, ['payment', 'advance'], true), 422, __('ui.bl_cannot_void'));

            $shift = $payment->shift;
            abort_unless($shift && $shift->isOpen(), 422, __('ui.bl_void_shift_closed'));
            abort_unless($shift->cashier_id === $by->id || in_array($by->role, ['owner', 'branch_manager', 'accountant'], true), 403, __('errors.forbidden'));

            if ($payment->type === 'advance' && PatientCredit::balance($payment->patient_id) < (float) $payment->amount - 0.004) {
                throw ValidationException::withMessages(['payment' => __('ui.bl_advance_used')]);
            }

            $invoice = $payment->type === 'payment' && $payment->invoice_id ? Invoice::query()->whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail() : null;

            // a credit note already gave this money back, in cash or as credit: undoing the receipt would give it back a second time
            if ($invoice && (float) $invoice->paid_amount < (float) $payment->cleared - 0.004) {
                throw ValidationException::withMessages(['payment' => __('ui.bl_void_given_back')]);
            }

            self::assertMoneyIsEnough($payment->method, (float) $payment->amount, $shift, 'payment');

            JournalService::reverse(\App\Models\JournalEntry::withoutGlobalScopes()->findOrFail($payment->journal_entry_id), "Receipt {$payment->number} voided: {$reason}", $by->id, null, 'payment');

            if ($invoice) {
                $invoice->paid_amount = round(max(0, (float) $invoice->paid_amount - (float) $payment->cleared), 2);
                $invoice->save();
            }

            $payment->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => $reason]);

            return $payment->refresh();
        });
    }

    // ── shared helpers (also used by credit notes) ──────────────────────

    /** Money cannot be paid out when the account it comes from does not hold it: the drawer and the cash ledger for cash, the bank ledger for card, wallet and transfer. */
    public static function assertMoneyIsEnough(string $method, float $amount, CashierShift $shift, string $field = 'amount'): void
    {
        if ($method !== 'cash') {
            CashBalance::assertBankEnough($amount, CashBalance::ledger($shift->company_id, null, '1010'), $field);

            return;
        }

        CashBalance::assertEnough($amount, CashBalance::ledger($shift->company_id, $shift->branch_id), self::totals($shift)['expected'], $field);
    }

    /** Take a numbered receipt and post its entry. Call inside OneAtATime::run. */
    public static function record(array $attrs, array $lines, User $by, string $field = 'amount'): Payment
    {
        Company::query()->whereKey($attrs['company_id'])->lockForUpdate()->first();

        $now = now();
        $ym  = Numbering::ym($now->year, $now->month);
        $seq = ((int) Payment::withoutGlobalScopes()->where('company_id', $attrs['company_id'])->where('series_ym', $ym)->max('seq')) + 1;

        $payment = Payment::withoutGlobalScopes()->create($attrs + [
            'number' => Numbering::format('RC', $now->year, $now->month, $seq), 'series_ym' => $ym, 'seq' => $seq, 'status' => 'posted', 'paid_at' => $now, 'received_by' => $by->id,
        ]);

        $entry = JournalService::post($attrs['company_id'], $now, "Receipt {$payment->number}", $lines, $payment, $attrs['branch_id'] ?? null, $by->id, $field);
        $payment->update(['journal_entry_id' => $entry->id]);

        return $payment->refresh();
    }

    /** @return array{0: string, 1: float} the currency of a payment and its rate: the main currency at 1, or an enabled one at the rate typed */
    private static function currencyOf(Company $company, array $d): array
    {
        $currency = strtoupper((string) ($d['currency'] ?? $company->currency));

        if ($currency === $company->currency) {
            return [$currency, 1.0];
        }

        if (! in_array($currency, (array) $company->setting('extra_currencies'), true)) {
            throw ValidationException::withMessages(['currency' => __('ui.bl_currency_not_allowed', ['code' => $currency])]);
        }

        $rate = (float) ($d['exchange_rate'] ?? 0);
        if ($rate <= 0) {
            throw ValidationException::withMessages(['exchange_rate' => __('ui.bl_rate_needed', ['code' => $currency])]);
        }

        return [$currency, $rate];
    }

    private static function rememberRate(Company $company, string $currency, float $rate): void
    {
        if ($currency === $company->currency) {
            return;
        }

        $rates = (array) $company->setting('currency_rates');
        $rates[$currency] = $rate;
        $company->update(['settings' => array_replace($company->settings ?? [], ['currency_rates' => $rates])]);
    }
}

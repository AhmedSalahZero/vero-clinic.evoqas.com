<?php

namespace App\Services;

use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\TaxFiling;
use App\Models\TaxPayment;
use App\Models\User;
use App\Support\Numbering;
use App\Support\PackageMath;
use App\Support\VatMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** VAT by month (sales minus purchases, D-10), marking a month as filed, and paying the tax office. */
class TaxService
{
    public const VAT_OUTPUT = '2100';
    public const VAT_INPUT  = '1150';
    public const WHT_PAYABLE = '2150';
    public const WHT_RECEIVABLE = '1160';

    // ── reading the books ───────────────────────────────────────────────

    /**
     * Credits and debits on one account over a range, leaving out our own payments to the tax office (they are tracked on their own).
     *
     * @return array{credit:float,debit:float}
     */
    public static function movement(int $companyId, string $code, ?string $from, ?string $to): array
    {
        $r = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.company_id', $companyId)->where('a.code', $code)
            ->when($from, fn ($b) => $b->where('e.date', '>=', $from))->when($to, fn ($b) => $b->where('e.date', '<=', $to))
            ->where(fn ($w) => $w->whereNull('e.source_type')->orWhere('e.source_type', '!=', TaxPayment::class))
            ->selectRaw('coalesce(sum(l.credit), 0) as c, coalesce(sum(l.debit), 0) as d')->first();

        return ['credit' => round((float) $r->c, 2), 'debit' => round((float) $r->d, 2)];
    }

    public static function paid(int $companyId, string $kind, ?string $from, ?string $to): float
    {
        return round((float) TaxPayment::withoutGlobalScopes()->where('company_id', $companyId)->where('kind', $kind)->where('status', 'posted')
            ->when($from, fn ($b) => $b->where('paid_on', '>=', $from))->when($to, fn ($b) => $b->where('paid_on', '<=', $to))->sum('amount'), 2);
    }

    /** Net VAT (sales minus purchases) and payments over a range; null bounds are open-ended. */
    private static function vatRange(int $companyId, ?string $from, ?string $to): array
    {
        $out = self::movement($companyId, self::VAT_OUTPUT, $from, $to);
        $in  = self::movement($companyId, self::VAT_INPUT, $from, $to);

        return [
            'charged' => $out['credit'], 'given_back' => $out['debit'], 'output' => round($out['credit'] - $out['debit'], 2),
            'input' => round($in['debit'] - $in['credit'], 2), 'paid' => self::paid($companyId, 'vat', $from, $to),
        ];
    }

    /** What the clinic owes the tax office (positive) or is owed (negative) at the end of a day. */
    public static function vatPosition(int $companyId, string $asOf): float
    {
        $r = self::vatRange($companyId, null, $asOf);

        return round($r['output'] - $r['input'] - $r['paid'], 2);
    }

    /** The VAT return of one month, with its sales split and what was brought forward. */
    public static function vatMonth(int $companyId, int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();
        $from  = $start->toDateString();
        $to    = $start->copy()->endOfMonth()->toDateString();

        $m  = self::vatRange($companyId, $from, $to);
        $bf = self::vatPosition($companyId, $start->copy()->subDay()->toDateString());
        $r  = VatMath::month($m['output'], $m['input'], $bf, $m['paid']);

        // an invoice cancelled in a later month was a sale of its own month, and is given back in the month it was cancelled: its VAT moves the same way
        $sales = DB::table('invoice_lines as il')->join('invoices as i', 'i.id', '=', 'il.invoice_id')->where('i.company_id', $companyId)
            ->where(fn ($q) => $q->where('i.status', 'issued')->orWhere(fn ($w) => $w->where('i.status', 'cancelled')->whereNotNull('i.issued_at')->where('i.cancelled_at', '>', $to.' 23:59:59')))
            ->where('i.is_opening', false)->whereBetween('i.invoice_date', [$from, $to])
            ->selectRaw('coalesce(sum(case when il.taxable then il.amount - il.discount else 0 end), 0) as taxable, coalesce(sum(case when il.taxable then 0 else il.amount - il.discount end), 0) as exempt')->first();
        $credits = DB::table('credit_notes')->where('company_id', $companyId)->whereBetween('credit_date', [$from, $to])
            ->selectRaw('coalesce(sum(subtotal - discount_amount), 0) as base, coalesce(sum(vat_amount), 0) as vat')->first();
        $cancelled = DB::table('invoices')->where('company_id', $companyId)->where('status', 'cancelled')->whereNotNull('issued_at')->where('is_opening', false)
            ->where('invoice_date', '<', $from)->whereBetween('cancelled_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('coalesce(sum(subtotal - discount_amount), 0) as base, coalesce(sum(vat_amount), 0) as vat')->first();
        // the sessions a cancelled package never gave
        $packs = DB::table('patient_packages')->where('company_id', $companyId)->where('status', 'cancelled')->whereBetween('closed_at', [$from.' 00:00:00', $to.' 23:59:59'])->get(['value', 'discount', 'vat', 'recognized'])
            ->map(fn ($p) => PackageMath::cancel((float) $p->value, (float) $p->discount, (float) $p->vat, (float) $p->recognized));

        return $r + [
            'year' => $year, 'month' => $month, 'from' => $from, 'to' => $to,
            'charged' => $m['charged'], 'given_back' => $m['given_back'],
            'taxable_sales' => round((float) $sales->taxable, 2), 'exempt_sales' => round((float) $sales->exempt, 2),
            'credit_notes_base' => round((float) $credits->base + (float) $cancelled->base + $packs->sum(fn ($p) => $p['unused'] - $p['discount']), 2),
            'credit_notes_vat' => round((float) $credits->vat + (float) $cancelled->vat + $packs->sum('vat'), 2),
        ];
    }

    /** What the clinic withheld from suppliers and still has to pay over, and what insurers withheld from the clinic. */
    public static function withholding(int $companyId, int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();
        $from  = $start->toDateString();
        $to    = $start->copy()->endOfMonth()->toDateString();

        $pay    = self::movement($companyId, self::WHT_PAYABLE, $from, $to);
        $payAll = self::movement($companyId, self::WHT_PAYABLE, null, today()->toDateString());
        $rec    = self::movement($companyId, self::WHT_RECEIVABLE, $from, $to);
        $recAll = self::movement($companyId, self::WHT_RECEIVABLE, null, today()->toDateString());

        return [
            'year' => $year, 'month' => $month, 'from' => $from, 'to' => $to,
            'withheld_by_us' => round($pay['credit'] - $pay['debit'], 2), 'paid_over' => self::paid($companyId, 'wht', $from, $to),
            'we_owe' => round($payAll['credit'] - $payAll['debit'] - self::paid($companyId, 'wht', null, today()->toDateString()), 2),
            'withheld_from_us' => round($rec['debit'] - $rec['credit'], 2), 'to_collect' => round($recAll['debit'] - $recAll['credit'], 2),
        ];
    }

    // ── filing ──────────────────────────────────────────────────────────

    public static function isFiled(int $companyId, int $year, int $month): bool
    {
        return TaxFiling::withoutGlobalScopes()->where('company_id', $companyId)->where('kind', 'vat')->where('year', $year)->where('month', $month)->exists();
    }

    /** The one gate: nothing may be posted to the VAT accounts on a day of a month whose VAT is filed. */
    public static function assertVatOpen(int $companyId, Carbon $date, array $codes, string $field = 'date'): void
    {
        if (! array_intersect($codes, [self::VAT_OUTPUT, self::VAT_INPUT])) {
            return;
        }
        if (self::isFiled($companyId, $date->year, $date->month)) {
            throw ValidationException::withMessages([$field => __('ui.tx_locked', ['period' => $date->format('Y-m')])]);
        }
    }

    public static function file(User $by, int $year, int $month): TaxFiling
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();
        if ($start->greaterThanOrEqualTo(today()->startOfMonth())) {
            throw ValidationException::withMessages(['month' => __('ui.tx_not_over')]);
        }

        return DB::transaction(function () use ($by, $year, $month) {
            Company::query()->whereKey($by->company_id)->lockForUpdate()->first();
            if (self::isFiled($by->company_id, $year, $month)) {
                throw ValidationException::withMessages(['month' => __('ui.tx_already_filed')]);
            }

            return TaxFiling::withoutGlobalScopes()->create(['company_id' => $by->company_id, 'kind' => 'vat', 'year' => $year, 'month' => $month,
                'figures' => self::vatMonth($by->company_id, $year, $month), 'filed_by' => $by->id, 'filed_at' => now()]);
        });
    }

    public static function reopen(User $by, int $year, int $month): void
    {
        if (! TaxFiling::withoutGlobalScopes()->where('company_id', $by->company_id)->where('kind', 'vat')->where('year', $year)->where('month', $month)->delete()) {
            throw ValidationException::withMessages(['reason' => __('ui.tx_not_filed')]);
        }
    }

    // ── paying the tax office ───────────────────────────────────────────

    /** How much can still be paid over right now. */
    public static function outstanding(int $companyId, string $kind): float
    {
        if ($kind === 'vat') {
            return max(0.0, self::vatPosition($companyId, today()->toDateString()));
        }
        $m = self::movement($companyId, self::WHT_PAYABLE, null, today()->toDateString());

        return max(0.0, round($m['credit'] - $m['debit'] - self::paid($companyId, 'wht', null, today()->toDateString()), 2));
    }

    public static function pay(User $by, string $kind, array $d): TaxPayment
    {
        $date = Carbon::parse($d['paid_on'])->startOfDay();
        if ($date->isFuture()) {
            throw ValidationException::withMessages(['paid_on' => __('ui.px_future_date')]);
        }
        $amount = round((float) $d['amount'], 2);
        $from   = $d['paid_from'];

        return DB::transaction(function () use ($by, $kind, $d, $date, $amount, $from) {
            Company::query()->whereKey($by->company_id)->lockForUpdate()->first();

            $left = self::outstanding($by->company_id, $kind);
            if ($amount > $left + 0.004) {
                throw ValidationException::withMessages(['amount' => __('ui.tx_more_than_owed', ['owed' => number_format($left, 2)])]);
            }

            AccountingPeriods::assertOpen($by->company_id, $date, 'paid_on');
            $branch = PayablesService::branchFor($by, $from === 'cash' ? ($d['cash_branch_id'] ?? null) : null);
            PayablesService::assertCanPay($by->company_id, $from, $branch, $amount, $date, 'amount');

            $ym  = Numbering::ym($date->year, $date->month);
            $seq = ((int) TaxPayment::withoutGlobalScopes()->where('company_id', $by->company_id)->where('series_ym', $ym)->max('seq')) + 1;
            $p   = TaxPayment::withoutGlobalScopes()->create([
                'company_id' => $by->company_id, 'branch_id' => $branch, 'number' => Numbering::format('TX', $date->year, $date->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'kind' => $kind, 'paid_on' => $date->toDateString(), 'amount' => $amount, 'paid_from' => $from, 'reference' => $d['reference'] ?? null, 'status' => 'posted', 'created_by' => $by->id,
            ]);

            $account = $kind === 'vat' ? self::VAT_OUTPUT : self::WHT_PAYABLE;
            $entry = JournalService::post($by->company_id, $date, ($kind === 'vat' ? 'VAT' : 'Withholding tax')." paid to the tax office {$p->number}", [
                ['account' => $account, 'debit' => $amount, 'credit' => 0], ['account' => $from === 'cash' ? '1000' : '1010', 'debit' => 0, 'credit' => $amount],
            ], $p, $branch, $by->id, 'paid_on');
            $p->update(['journal_entry_id' => $entry->id]);

            return $p->refresh();
        });
    }

    public static function voidPayment(TaxPayment $payment, User $by, string $reason): TaxPayment
    {
        return DB::transaction(function () use ($payment, $by, $reason) {
            Company::query()->whereKey($payment->company_id)->lockForUpdate()->first();
            $payment = TaxPayment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status !== 'posted') {
                throw ValidationException::withMessages(['reason' => __('ui.px_already_voided')]);
            }

            JournalService::reverse(JournalEntry::withoutGlobalScopes()->findOrFail($payment->journal_entry_id), "Payment {$payment->number} voided: {$reason}", $by->id, null, 'reason');
            $payment->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr($reason, 0, 255)]);

            return $payment->refresh();
        });
    }
}

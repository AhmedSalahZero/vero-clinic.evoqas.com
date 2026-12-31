<?php

namespace App\Services;

use App\Models\ClaimInvoice;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OpeningBalance;
use App\Models\Payment;
use App\Models\User;
use App\Support\Numbering;
use App\Support\OpeningMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opening balances: what the clinic already had on the day it started using Vero Clinic.
 *
 *  · The person types it in plain terms (cash in each branch, the bank, stock, equipment); OpeningMath turns it into balanced entries
 *    against the owners' share (3000), which is calculated, never typed — so it can never be "out of balance".
 *  · Patients who owe become opening invoices (collected at the cashier, protected from edit / cancel / credit); patients who paid ahead become credit.
 *  · One posted opening at a time.
 *  · It can be cleared and redone only until the first real transaction is recorded: after that the books rely on it.
 *    Clearing reverses its entries, dated the opening day so the months in between keep the right figures, and keeps everything visible.
 *  · It is never dated after the first record of the clinic: the figures typed would count that record twice.
 */
class OpeningBalanceService
{
    /** The posted opening of an organization, if there is one. */
    public static function active(int $companyId): ?OpeningBalance
    {
        return OpeningBalance::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->latest('id')->first();
    }

    /** Has anything else been recorded in the books (an invoice, a payment, a shift …)? Then the opening can no longer be redone. */
    public static function booksHaveMoved(int $companyId): bool
    {
        return JournalEntry::withoutGlobalScopes()->where('company_id', $companyId)
            ->where(fn ($q) => $q->whereNull('source_type')->orWhere('source_type', '!=', OpeningBalance::class))
            ->exists();
    }

    /**
     * Nothing is owed or bought before the opening day: the opening already holds it. The opening day itself is allowed.
     *
     * @throws ValidationException
     */
    public static function assertNotBefore(int $companyId, Carbon $date, string $field, string $text = 'ui.ob_before_start'): void
    {
        $start = self::active($companyId)?->as_of;
        if ($start && $date->lessThan($start)) {
            throw ValidationException::withMessages([$field => __($text, ['date' => $start->toDateString()])]);
        }
    }

    /** The day of the first record that still counts, or null. An entry that was reversed is left out together with its reversal. */
    private static function firstRecord(int $companyId): ?string
    {
        $date = DB::table('journal_entries as e')->where('e.company_id', $companyId)->whereNull('e.reverses_id')
            ->where(fn ($q) => $q->whereNull('e.source_type')->orWhere('e.source_type', '!=', OpeningBalance::class))
            ->whereNotExists(fn ($q) => $q->from('journal_entries as r')->whereColumn('r.reverses_id', 'e.id'))->min('e.date');

        return $date ? Carbon::parse($date)->toDateString() : null;
    }

    /**
     * @param array $d as_of, cash [{branch_id, amount}], bank, stock, equipment [{name, group, cost, accumulated}]
     *
     * @throws ValidationException when there is nothing to post, one is already posted, or the month is closed
     */
    public static function post(Company $company, User $by, array $d): OpeningBalance
    {
        $asOf = Carbon::parse($d['as_of'])->startOfDay();

        try {
            $built = OpeningMath::build($d);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['equipment' => __('ui.ob_depreciated_too_much')]);
        }

        if (! $built['entries']) {
            throw ValidationException::withMessages(['amounts' => __('ui.ob_nothing')]);
        }

        return DB::transaction(function () use ($company, $by, $d, $asOf, $built) {
            Company::query()->whereKey($company->id)->lockForUpdate()->first();

            if (self::active($company->id)) {
                throw ValidationException::withMessages(['as_of' => __('ui.ob_already')]);
            }
            if (($first = self::firstRecord($company->id)) && $asOf->toDateString() > $first) {
                throw ValidationException::withMessages(['as_of' => __('ui.ob_books_from', ['date' => $first])]);
            }

            $opening = OpeningBalance::create([
                'company_id' => $company->id, 'as_of' => $asOf->toDateString(), 'status' => 'posted', 'data' => $d,
                'assets' => $built['assets'], 'liabilities' => $built['liabilities'], 'equity' => $built['equity'], 'created_by' => $by->id,
            ]);

            $clinicEntry = null;
            foreach ($built['entries'] as $e) {
                $posted = JournalService::post($company->id, $asOf, $e['memo'], $e['lines'], $opening, $e['branch_id'], $by->id, 'as_of', null, null, true);
                if ($e['branch_id'] === null) {
                    $clinicEntry = $posted;
                }
            }

            self::recordPatients($company, $opening, $d, $asOf, $clinicEntry, $by);
            self::recordInsurersAndSuppliers($company, $opening, $d, $asOf, $clinicEntry, $by);

            return $opening->refresh();
        });
    }

    /**
     * What patients owe become issued invoices that the cashier collects like any other (but can never be edited, cancelled or credited);
     * what patients paid ahead becomes their credit, exactly like an advance taken at the cashier.
     */
    private static function recordPatients(Company $company, OpeningBalance $opening, array $d, Carbon $asOf, ?JournalEntry $entry, User $by): void
    {
        $n = 0;
        foreach ($d['owing'] ?? [] as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            Invoice::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'branch_id' => null, 'number' => 'OB-'.$opening->id.'-'.(++$n), 'patient_id' => (int) $row['patient_id'], 'status' => 'issued',
                'invoice_date' => $asOf->toDateString(), 'currency' => $company->currency, 'exchange_rate' => 1, 'subtotal' => $amount, 'total' => $amount,
                'patient_share' => $amount, 'insurer_share' => 0, 'notes' => 'Opening balance', 'is_opening' => true, 'journal_entry_id' => $entry?->id,
                'issued_at' => now(), 'issued_by' => $by->id, 'created_by' => $by->id,
            ]);
        }

        foreach ($d['advances'] ?? [] as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            $ym  = Numbering::ym(now()->year, now()->month);
            $seq = ((int) Payment::withoutGlobalScopes()->where('company_id', $company->id)->where('series_ym', $ym)->max('seq')) + 1;
            Payment::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'branch_id' => null, 'number' => Numbering::format('RC', now()->year, now()->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'type' => 'advance', 'status' => 'posted', 'patient_id' => (int) $row['patient_id'], 'method' => null, 'currency' => $company->currency, 'exchange_rate' => 1,
                'amount' => $amount, 'cleared' => $amount, 'reference' => 'Opening balance', 'is_opening' => true, 'paid_at' => $asOf, 'received_by' => $by->id,
                'journal_entry_id' => $entry?->id,
            ]);
        }
    }

    /**
     * What an insurance company owed on day one becomes an issued invoice with no patient, collected through a claim like any other;
     * what a supplier was owed becomes a bill that is paid like any other (but never cancelled on its own).
     */
    private static function recordInsurersAndSuppliers(Company $company, OpeningBalance $opening, array $d, Carbon $asOf, ?JournalEntry $entry, User $by): void
    {
        $n = 0;
        foreach ($d['insurers'] ?? [] as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            Invoice::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'branch_id' => null, 'number' => 'OB-'.$opening->id.'-I'.(++$n), 'patient_id' => null, 'insurer_id' => (int) $row['insurer_id'], 'status' => 'issued',
                'invoice_date' => $asOf->toDateString(), 'currency' => $company->currency, 'exchange_rate' => 1, 'subtotal' => $amount, 'total' => $amount,
                'patient_share' => 0, 'insurer_share' => $amount, 'notes' => 'Opening balance', 'is_opening' => true, 'journal_entry_id' => $entry?->id,
                'issued_at' => now(), 'issued_by' => $by->id, 'created_by' => $by->id,
            ]);
        }

        $seq = (int) \App\Models\SupplierBill::withoutGlobalScopes()->where('company_id', $company->id)->where('series_ym', 0)->max('seq');
        $n   = 0;
        foreach ($d['suppliers'] ?? [] as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            \App\Models\SupplierBill::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'branch_id' => null, 'number' => 'OB-'.$opening->id.'-S'.(++$n), 'series_ym' => 0, 'seq' => ++$seq, 'supplier_id' => (int) $row['supplier_id'],
                'bill_date' => $asOf->toDateString(), 'due_date' => $asOf->toDateString(), 'net' => $amount, 'vat_rate' => 0, 'vat' => 0, 'wht_rate' => 0, 'wht' => 0, 'payable' => $amount,
                'paid_amount' => 0, 'status' => 'posted', 'is_opening' => true, 'notes' => 'Opening balance', 'journal_entry_id' => $entry?->id, 'created_by' => $by->id,
            ]);
        }
    }

    /** Why the opening cannot be cleared right now, or null when it can. */
    public static function blockedReason(OpeningBalance $opening): ?string
    {
        if (! $opening->isPosted()) {
            return __('ui.ob_not_posted');
        }

        if (self::booksHaveMoved($opening->company_id)) {
            return __('ui.ob_cannot_clear');
        }

        // a claim posts nothing until it is paid, but it already asks the insurer for the opening invoice
        $claim = ClaimInvoice::withoutGlobalScopes()->join('claims', 'claims.id', '=', 'claim_invoices.claim_id')->join('invoices', 'invoices.id', '=', 'claim_invoices.invoice_id')
            ->where('claim_invoices.company_id', $opening->company_id)->where('claim_invoices.state', 'open')->where('invoices.is_opening', true)
            ->where('invoices.number', 'like', 'OB-'.$opening->id.'-%')->orderBy('claims.id')->first(['claims.number', 'claims.status']);

        return $claim ? __($claim->status === 'draft' ? 'ui.ob_in_claim' : 'ui.ob_in_claim_sent', ['number' => $claim->number]) : null;
    }

    /**
     * Take the opening back so it can be entered again. Its entries are reversed — not deleted — and the opening is marked cleared.
     *
     * @throws ValidationException when the books have moved on, a claim holds one of its invoices, or the month of the opening is closed
     */
    public static function clear(OpeningBalance $opening, User $by, string $reason): OpeningBalance
    {
        return DB::transaction(function () use ($opening, $by, $reason) {
            Company::query()->whereKey($opening->company_id)->lockForUpdate()->first();
            $opening = OpeningBalance::withoutGlobalScopes()->whereKey($opening->id)->lockForUpdate()->firstOrFail();

            if ($problem = self::blockedReason($opening)) {
                throw ValidationException::withMessages(['clear' => $problem]);
            }

            $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $opening->company_id)
                ->where('source_type', OpeningBalance::class)->where('source_id', $opening->id)->whereNull('reverses_id')->get();

            foreach ($entries as $entry) {
                JournalService::reverse($entry, "Opening balance cleared: {$reason}", $by->id, $entry->date, 'clear');
            }

            // the opening invoices and advances go with it (kept, marked cancelled / voided — never deleted)
            Invoice::withoutGlobalScopes()->where('company_id', $opening->company_id)->where('is_opening', true)->where('number', 'like', 'OB-'.$opening->id.'-%')
                ->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => mb_substr("Opening balance cleared: {$reason}", 0, 255)]);
            \App\Models\SupplierBill::withoutGlobalScopes()->where('company_id', $opening->company_id)->where('is_opening', true)->where('number', 'like', 'OB-'.$opening->id.'-S%')
                ->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => mb_substr("Opening balance cleared: {$reason}", 0, 255)]);
            Payment::withoutGlobalScopes()->where('company_id', $opening->company_id)->where('is_opening', true)->where('status', 'posted')
                ->whereIn('journal_entry_id', $entries->pluck('id'))->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr("Opening balance cleared: {$reason}", 0, 255)]);

            $opening->update(['status' => 'cleared', 'cleared_at' => now(), 'cleared_by' => $by->id, 'clear_reason' => mb_substr($reason, 0, 255)]);

            return $opening->refresh();
        });
    }
}

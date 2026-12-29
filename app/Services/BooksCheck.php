<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\SupplierBill;
use App\Support\LedgerMath;
use App\Support\PackageMath;
use Illuminate\Support\Facades\DB;

/**
 * The automatic tie-outs. Each check compares the books with something that was worked out another way, and says plainly whether they agree.
 * A difference is never hidden or rounded away. Runs every time the page is opened.
 *
 * Each check: key, ok, ledger (what the books say), other (what the other way says; null when there is nothing to compare), difference, count (how many bad items).
 * Checks that cannot be made yet are listed in PENDING so nobody thinks they were done.
 */
class BooksCheck
{
    /** Tie-outs that arrive with later steps (their data does not exist yet, or needs the statements to cross-check). */
    public const PENDING = [];

    public static function run(int $companyId): array
    {
        $checks = [
            self::entriesBalanced($companyId),
            self::booksBalanced($companyId),
            self::reversalsMirror($companyId),
            self::patientReceivables($companyId),
            self::insurerReceivables($companyId),
            self::supplierPayables($companyId),
            self::vatOutput($companyId),
            self::vatInput($companyId),
            self::whtPayable($companyId),
            self::patientCredits($companyId),
            self::whtReceivable($companyId),
            self::cashAndBank($companyId),
        ];

        return ['checks' => $checks, 'pending' => self::PENDING, 'all_ok' => collect($checks)->every(fn ($c) => $c['ok'])];
    }

    private static function lines(int $companyId)
    {
        return DB::table('journal_lines as l')->where('l.company_id', $companyId);
    }

    /** Debits minus credits on one account, over the whole life of the books. */
    public static function ledger(int $companyId, string $code): float
    {
        return round((float) self::lines($companyId)->join('accounts as a', 'a.id', '=', 'l.account_id')->where('a.code', $code)
            ->selectRaw('coalesce(sum(l.debit) - sum(l.credit), 0) as b')->value('b'), 2);
    }

    private static function result(string $key, bool $ok, float $ledger, ?float $other, int $count = 0): array
    {
        return ['key' => $key, 'ok' => $ok, 'ledger' => round($ledger, 2), 'other' => $other === null ? null : round($other, 2), 'difference' => $other === null ? 0.0 : round($ledger - $other, 2), 'count' => $count];
    }

    /** Every single entry has equal debits and credits. */
    private static function entriesBalanced(int $companyId): array
    {
        $bad = (int) DB::query()->fromSub(self::lines($companyId)->selectRaw('l.journal_entry_id, sum(l.debit) as d, sum(l.credit) as c')->groupBy('l.journal_entry_id'), 't')
            ->whereRaw('abs(t.d - t.c) > 0.004')->count();

        return self::result('entries_balanced', $bad === 0, 0, null, $bad);
    }

    /** All debits in the books equal all credits. */
    private static function booksBalanced(int $companyId): array
    {
        $r    = self::lines($companyId)->selectRaw('coalesce(sum(l.debit), 0) as d, coalesce(sum(l.credit), 0) as c')->first();
        $diff = round((float) $r->d - (float) $r->c, 2);

        return self::result('books_balanced', abs($diff) <= 0.004, (float) $r->d, (float) $r->c);
    }

    /** Each reversal is the exact opposite of the entry it undoes, and no entry was undone twice. */
    private static function reversalsMirror(int $companyId): array
    {
        $reversals = DB::table('journal_entries')->where('company_id', $companyId)->whereNotNull('reverses_id')->get(['id', 'reverses_id']);
        if ($reversals->isEmpty()) {
            return self::result('reversals', true, 0, null, 0);
        }

        $ids  = $reversals->pluck('id')->merge($reversals->pluck('reverses_id'))->unique()->all();
        $sums = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.company_id', $companyId)->whereIn('l.journal_entry_id', $chunk)
                ->groupBy('l.journal_entry_id', 'a.code')->selectRaw('l.journal_entry_id as e, a.code as code, sum(l.debit) as d, sum(l.credit) as c')->get() as $row) {
                $sums[$row->e][$row->code] = ['debit' => (float) $row->d, 'credit' => (float) $row->c];
            }
        }

        $bad = 0;
        foreach ($reversals as $r) {
            if (! LedgerMath::mirrors($sums[$r->reverses_id] ?? [], $sums[$r->id] ?? [])) {
                $bad++;
            }
        }
        $bad += $reversals->groupBy('reverses_id')->filter(fn ($g) => $g->count() > 1)->count();

        return self::result('reversals', $bad === 0, 0, null, $bad);
    }

    /** What patients owe in the books against what their issued invoices say they still owe. */
    private static function patientReceivables(int $companyId): array
    {
        $other = Invoice::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'issued')->get(['patient_share', 'paid_amount', 'credited_amount'])
            ->sum(fn (Invoice $i) => $i->due());
        $ledger = self::ledger($companyId, '1100');

        return self::result('patient_receivables', abs($ledger - $other) <= 0.004, $ledger, (float) $other);
    }

    /** What the clinic owes suppliers in the books (account 2000, a credit) against what the supplier bills still say is unpaid. */
    /** VAT we charged and still owe: the books against the invoices, less credit notes, the sessions a cancelled package never gave, and what was paid to the tax office. */
    private static function vatOutput(int $companyId): array
    {
        $inv = (float) \App\Models\Invoice::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'issued')->sum('vat_amount');
        $cn  = (float) \App\Models\CreditNote::withoutGlobalScopes()->where('company_id', $companyId)->sum('vat_amount');
        $paid = TaxService::paid($companyId, 'vat', null, null);
        $packs = \App\Models\PatientPackage::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'cancelled')->where('vat', '>', 0)->get()
            ->sum(fn ($p) => PackageMath::cancel((float) $p->value, (float) $p->discount, (float) $p->vat, (float) $p->recognized)['vat']);
        $other = $inv - $cn - $packs - $paid;
        $ledger = -self::ledger($companyId, '2100');

        return self::result('vat_output', abs($ledger - $other) <= 0.004, $ledger, $other);
    }

    /** VAT we paid on purchases and expenses and can claim: the books against the bills and expenses. */
    private static function vatInput(int $companyId): array
    {
        $other = (float) \App\Models\Expense::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->sum('vat')
            + (float) SupplierBill::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->sum('vat');
        $ledger = self::ledger($companyId, '1150');

        return self::result('vat_input', abs($ledger - $other) <= 0.004, $ledger, $other);
    }

    /** Tax we withheld from suppliers and still owe: the books against the bills, less what was paid over. */
    private static function whtPayable(int $companyId): array
    {
        $other = (float) SupplierBill::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->sum('wht') - TaxService::paid($companyId, 'wht', null, null);
        $ledger = -self::ledger($companyId, '2150');

        return self::result('wht_payable', abs($ledger - $other) <= 0.004, $ledger, $other);
    }

    /**
     * What the clinic holds for patients (account 2300): advances and credit not yet used, plus the unearned value of packages whose
     * sessions have not all been given. The books against the patients' own records.
     */
    private static function patientCredits(int $companyId): array
    {
        $in = (float) \App\Models\Payment::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->where('type', 'advance')->sum('amount')
            + (float) \App\Models\CreditNote::withoutGlobalScopes()->where('company_id', $companyId)->where('settlement', 'credit')->sum('refund_amount')
            + (float) \App\Models\PatientPackage::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'cancelled')->sum('released');
        $out = (float) \App\Models\Payment::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->where('type', 'credit_applied')->sum('amount')
            + (float) \App\Models\Payment::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->where('type', 'refund')->where('source', 'credit')->sum('amount');
        $unearned = (float) \App\Models\PatientPackage::withoutGlobalScopes()->where('company_id', $companyId)->where('status', '!=', 'cancelled')->selectRaw('coalesce(sum(value - recognized), 0) as u')->value('u');

        $other  = $in - $out + $unearned;
        $ledger = -self::ledger($companyId, '2300');

        return self::result('patient_credits', abs($ledger - $other) <= 0.004, $ledger, $other);
    }

    /** Tax insurers withheld from what they paid us, which we can claim back (account 1160): the books against the claim payments. */
    private static function whtReceivable(int $companyId): array
    {
        $other  = (float) \App\Models\ClaimPayment::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->sum('withheld');
        $ledger = self::ledger($companyId, '1160');

        return self::result('wht_receivable', abs($ledger - $other) <= 0.004, $ledger, $other);
    }

    /**
     * Cash and bank in the books against the cash flow statement from the first day: what the cash flow says we started with plus what
     * it says changed must be what is there. Cash and bank can also never be below zero (decision D-7), so a negative balance is a failure too.
     */
    private static function cashAndBank(int $companyId): array
    {
        $flow   = StatementService::cash($companyId, '2000-01-01', today()->toDateString(), []);
        $other  = $flow['opening_cash'] + $flow['net_change'];
        $ledger = self::ledger($companyId, '1000') + self::ledger($companyId, '1010');
        $negative = (int) (self::ledger($companyId, '1000') < -0.004) + (int) (self::ledger($companyId, '1010') < -0.004);

        return self::result('cash_bank', abs($ledger - $other) <= 0.004 && $negative === 0, $ledger, $other, $negative);
    }

    private static function supplierPayables(int $companyId): array
    {
        $other  = (float) SupplierBill::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->selectRaw('coalesce(sum(payable - paid_amount), 0) as o')->value('o');
        $ledger = -self::ledger($companyId, '2000');

        return self::result('supplier_payables', abs($ledger - $other) <= 0.004, $ledger, $other);
    }

    /** What insurers owe in the books against what the issued invoices say they still owe. */
    private static function insurerReceivables(int $companyId): array
    {
        $other = Invoice::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'issued')->whereNotNull('insurer_id')
            ->get(['insurer_share', 'insurer_credited_amount', 'insurer_paid_amount', 'insurer_written_off_amount'])->sum(fn (Invoice $i) => $i->insurerDue());
        $ledger = self::ledger($companyId, '1110');

        return self::result('insurer_receivables', abs($ledger - $other) <= 0.004, $ledger, (float) $other);
    }
}

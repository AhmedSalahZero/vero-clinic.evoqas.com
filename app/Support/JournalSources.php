<?php

namespace App\Support;

use App\Models\CashierShift;
use App\Models\Claim;
use App\Models\ClaimPayment;
use App\Models\ClaimWriteoff;
use App\Models\CreditNote;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OpeningBalance;
use App\Models\PackageSession;
use App\Models\PatientPackage;
use App\Models\Payment;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use Illuminate\Support\Collection;

/**
 * Where an entry came from: the document behind it (an invoice, a receipt, a claim, a shift …), its number, the screen it lives on,
 * and the patient or insurer it concerns. An entry with no document behind it is "manual".
 */
final class JournalSources
{
    public const KINDS = [
        Invoice::class        => 'invoice',
        Payment::class        => 'payment',
        CreditNote::class     => 'credit_note',
        Claim::class          => 'claim',
        ClaimPayment::class   => 'claim_payment',
        ClaimWriteoff::class  => 'claim_writeoff',
        CashierShift::class   => 'shift',
        PatientPackage::class => 'package',
        PackageSession::class => 'package_session',
        OpeningBalance::class => 'opening',
        Expense::class        => 'expense',
        SupplierBill::class   => 'bill',
        SupplierPayment::class => 'bill_payment',
        \App\Models\TaxPayment::class => 'tax_payment',
        \App\Models\YearClosing::class => 'year_closing',
        \App\Models\AdjustmentEntry::class => 'adjustment',
    ];

    public static function kind(?string $class): string
    {
        return $class === null ? 'manual' : (self::KINDS[$class] ?? 'other');
    }

    /** The class that stands for a kind ("invoice" → Invoice::class), for filtering. */
    public static function classOf(string $kind): ?string
    {
        return array_search($kind, self::KINDS, true) ?: null;
    }

    /**
     * @param Collection<int, JournalEntry> $entries
     *
     * @return array<int, array{kind: string, number: ?string, url: ?string, party: ?array{name: ?string, name_ar: ?string}}> by entry id
     */
    public static function describe(Collection $entries): array
    {
        $out = [];

        foreach ($entries->groupBy('source_type') as $class => $group) {
            $class = (string) $class;
            $kind  = self::kind($class === '' ? null : $class);

            if ($kind === 'manual' || $kind === 'other') {
                foreach ($group as $e) {
                    $out[$e->id] = ['kind' => $kind, 'number' => null, 'url' => null, 'party' => null];
                }
                continue;
            }

            $models = $class::withoutGlobalScopes()->whereIn('id', $group->pluck('source_id')->unique())->get()->keyBy('id');
            $loads  = match ($kind) {
                'invoice', 'payment', 'credit_note', 'package' => ['patient:id,name,name_ar'],
                'claim' => ['insurer:id,name,name_ar'],
                'bill' => ['supplier:id,name,name_ar'],
                'bill_payment' => ['bill.supplier:id,name,name_ar'],
                default => [],
            };
            if ($loads) {
                $models->load($loads);
            }

            foreach ($group as $e) {
                $m = $models->get($e->source_id);
                $out[$e->id] = $m ? self::one($kind, $m) : ['kind' => $kind, 'number' => null, 'url' => null, 'party' => null];
            }
        }

        return $out;
    }

    private static function one(string $kind, $m): array
    {
        $party = fn ($p) => $p ? ['name' => $p->name, 'name_ar' => $p->name_ar] : null;

        return match ($kind) {
            'invoice'         => ['kind' => $kind, 'number' => $m->number, 'url' => "/invoices/{$m->id}", 'party' => $party($m->patient)],
            'payment'         => ['kind' => $kind, 'number' => $m->number, 'url' => $m->invoice_id ? "/invoices/{$m->invoice_id}" : "/payments/{$m->id}", 'party' => $party($m->patient)],
            'credit_note'     => ['kind' => $kind, 'number' => $m->number, 'url' => "/credit-notes/{$m->id}", 'party' => $party($m->patient)],
            'claim'           => ['kind' => $kind, 'number' => $m->number, 'url' => "/claims/{$m->id}", 'party' => $party($m->insurer)],
            'claim_payment'   => ['kind' => $kind, 'number' => $m->number, 'url' => "/claims/{$m->claim_id}", 'party' => null],
            'claim_writeoff'  => ['kind' => $kind, 'number' => null, 'url' => "/claims/{$m->claim_id}", 'party' => null],
            'shift'           => ['kind' => $kind, 'number' => $m->number, 'url' => null, 'party' => null],
            'package'         => ['kind' => $kind, 'number' => $m->number, 'url' => "/packages/{$m->id}", 'party' => $party($m->patient)],
            'package_session' => ['kind' => $kind, 'number' => (string) $m->number, 'url' => "/packages/{$m->patient_package_id}", 'party' => null],
            'opening'         => ['kind' => $kind, 'number' => null, 'url' => '/opening-balances', 'party' => null],
            'expense'         => ['kind' => $kind, 'number' => $m->number, 'url' => '/expenses', 'party' => null],
            'bill'            => ['kind' => $kind, 'number' => $m->number, 'url' => "/bills/{$m->id}", 'party' => $party($m->supplier)],
            'bill_payment'    => ['kind' => $kind, 'number' => $m->number, 'url' => "/bills/{$m->supplier_bill_id}", 'party' => $party($m->bill?->supplier)],
            'tax_payment'     => ['kind' => $kind, 'number' => $m->number, 'url' => '/tax', 'party' => null],
            'year_closing'    => ['kind' => $kind, 'number' => (string) $m->year, 'url' => '/auditor/closing', 'party' => null],
            'adjustment'      => ['kind' => $kind, 'number' => $m->number, 'url' => "/auditor/closing/adjustments/{$m->id}", 'party' => null],
            default           => ['kind' => $kind, 'number' => null, 'url' => null, 'party' => null],
        };
    }
}

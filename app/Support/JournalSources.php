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
use App\Models\MoneyMovement;
use App\Models\OpeningBalance;
use App\Models\PackageSession;
use App\Models\PatientPackage;
use App\Models\Payment;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Services\MoneyService;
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
        MoneyMovement::class  => 'money',
        SupplierBill::class   => 'bill',
        SupplierPayment::class => 'bill_payment',
        \App\Models\TaxPayment::class => 'tax_payment',
        \App\Models\YearClosing::class => 'year_closing',
        \App\Models\AdjustmentEntry::class => 'adjustment',
        \App\Models\PayrollRun::class => 'payroll',
        \App\Models\PayrollPayment::class => 'payroll_payment',
        \App\Models\CommissionStatement::class => 'commission',
        \App\Models\DoctorPayment::class => 'commission_payment',
        \App\Models\FixedAsset::class => 'asset',
        \App\Models\DepreciationRun::class => 'depreciation',
        \App\Models\Loan::class => 'loan',
    ];

    /** The screen each document opens on. */
    private const SCREENS = [
        'invoice' => 'invoices', 'payment' => 'invoices', 'credit_note' => 'invoices', 'claim' => 'claims', 'claim_payment' => 'claims', 'claim_writeoff' => 'claims',
        'package' => 'packages', 'package_session' => 'packages', 'opening' => 'opening', 'expense' => 'expenses', 'money' => 'money', 'bill' => 'payables', 'bill_payment' => 'payables',
        'tax_payment' => 'tax', 'year_closing' => 'closing', 'adjustment' => 'closing',
        'payroll' => 'payroll', 'payroll_payment' => 'payroll', 'commission' => 'doctors', 'commission_payment' => 'doctors', 'asset' => 'assets', 'depreciation' => 'assets', 'loan' => 'assets',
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
                'commission', 'commission_payment' => ['doctor'],
                'bill_payment' => ['bill.supplier:id,name,name_ar'],
                default => [],
            };
            if ($loads) {
                $models->load($loads);
            }

            $opens = self::opens($kind, $models);

            foreach ($group as $e) {
                $m = $models->get($e->source_id);
                $out[$e->id] = $m ? self::one($kind, $m) : ['kind' => $kind, 'number' => null, 'url' => null, 'party' => null];
                if ($m && ! $opens->has($m->id)) {
                    $out[$e->id]['url'] = null;
                }
            }
        }

        return $out;
    }

    /**
     * The documents this person may open: the screen is theirs, and the record behind the link is of their branch. One query for the group.
     *
     * @return Collection<int, mixed> keyed by document id
     */
    private static function opens(string $kind, Collection $models): Collection
    {
        $user = auth()->user();

        if (! isset(self::SCREENS[$kind]) || ! Navigation::allows($user, self::SCREENS[$kind])) {
            return collect();
        }

        // the list hides the owner's money from a branch manager, so the link to it is hidden too
        if ($kind === 'money') {
            $seen = MoneyService::visible($user)->whereIn('id', $models->keys())->pluck('id')->flip();

            return $models->filter(fn ($m) => $seen->has($m->id));
        }

        // a package of another branch opens for whoever has the patients screen
        if (Branches::pinned() === null || (in_array($kind, ['package', 'package_session'], true) && Navigation::allows($user, 'patients'))) {
            return $models;
        }

        $record = match ($kind) {
            'invoice' => fn ($m) => [Invoice::class, $m->id],
            'payment' => fn ($m) => $m->invoice_id ? [Invoice::class, $m->invoice_id] : [Payment::class, $m->id],
            'credit_note' => fn ($m) => [CreditNote::class, $m->id],
            'claim' => fn ($m) => [Claim::class, $m->id],
            'claim_payment', 'claim_writeoff' => fn ($m) => [Claim::class, $m->claim_id],
            'package' => fn ($m) => [PatientPackage::class, $m->id],
            'package_session' => fn ($m) => [PatientPackage::class, $m->patient_package_id],
            'expense' => fn ($m) => [Expense::class, $m->id],
            'bill' => fn ($m) => [SupplierBill::class, $m->id],
            'bill_payment' => fn ($m) => [SupplierBill::class, $m->supplier_bill_id],
            'asset' => fn ($m) => [\App\Models\FixedAsset::class, $m->id],
            'loan' => fn ($m) => [\App\Models\Loan::class, $m->id],
            default => null,   // a list or a page of the whole group
        };
        if (in_array($kind, ['commission', 'commission_payment'], true)) {   // it opens on the page of the doctor, which is of the doctor's own branch
            return $models->filter(fn ($m) => $m->doctor?->branch_id === Branches::pinned());
        }
        if ($kind === 'depreciation') {   // one entry for every branch: not for a pinned person
            return collect();
        }
        if ($record === null) {
            return $models;
        }

        $seen = $models->map($record)->groupBy(0)->map(fn ($pairs, $class) => $class::query()->inMyBranch()->whereIn('id', $pairs->pluck(1)->unique())->pluck('id')->flip());

        return $models->filter(fn ($m) => $seen[$record($m)[0]]->has($record($m)[1]));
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
            'money'           => ['kind' => $kind, 'number' => $m->number, 'url' => '/money', 'party' => null],
            'bill'            => ['kind' => $kind, 'number' => $m->number, 'url' => "/bills/{$m->id}", 'party' => $party($m->supplier)],
            'bill_payment'    => ['kind' => $kind, 'number' => $m->number, 'url' => "/bills/{$m->supplier_bill_id}", 'party' => $party($m->bill?->supplier)],
            'tax_payment'     => ['kind' => $kind, 'number' => $m->number, 'url' => '/tax', 'party' => null],
            'year_closing'    => ['kind' => $kind, 'number' => (string) $m->year, 'url' => '/auditor/closing', 'party' => null],
            'adjustment'      => ['kind' => $kind, 'number' => $m->number, 'url' => "/auditor/closing/adjustments/{$m->id}", 'party' => null],
            'payroll'         => ['kind' => $kind, 'number' => $m->number, 'url' => "/payroll/{$m->id}", 'party' => null],
            'payroll_payment' => ['kind' => $kind, 'number' => $m->number, 'url' => "/payroll/{$m->run_id}", 'party' => null],
            'commission', 'commission_payment' => ['kind' => $kind, 'number' => $m->number, 'url' => "/doctors/{$m->user_id}", 'party' => $party($m->doctor)],
            'asset'           => ['kind' => $kind, 'number' => $m->code, 'url' => "/assets/{$m->id}", 'party' => null],
            'depreciation'    => ['kind' => $kind, 'number' => $m->number, 'url' => '/assets?tab=depreciation', 'party' => null],
            'loan'            => ['kind' => $kind, 'number' => $m->code, 'url' => '/assets?tab=financing', 'party' => null],
            default           => ['kind' => $kind, 'number' => null, 'url' => null, 'party' => null],
        };
    }
}

<?php

namespace App\Services;

use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\SupplierBill;
use App\Support\Aging;
use App\Support\AgingMath;
use Illuminate\Support\Carbon;

/** Who owes us and who we owe, by how late it is — for patients, insurers and suppliers — tied to the books. */
class AgingService
{
    public const TABS = ['patients', 'insurers', 'suppliers'];

    /** @return list<array{party:int,due:string,amount:float}> */
    private static function items(int $companyId, string $tab): array
    {
        if ($tab === 'patients') {
            return Invoice::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'issued')->whereRaw('(patient_share - paid_amount - credited_amount) > 0.004')
                ->get()->map(fn (Invoice $i) => ['party' => $i->patient_id, 'due' => $i->invoice_date->toDateString(), 'amount' => $i->due()])->all();
        }

        if ($tab === 'insurers') {
            $terms = Insurer::withoutGlobalScopes()->where('company_id', $companyId)->pluck('credit_terms_days', 'id');

            return Invoice::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'issued')->whereNotNull('insurer_id')->where('insurer_share', '>', 0.004)
                ->get()->map(fn (Invoice $i) => ['party' => $i->insurer_id, 'due' => Carbon::parse($i->invoice_date)->addDays(max(0, (int) ($terms[$i->insurer_id] ?? 0)))->toDateString(), 'amount' => $i->insurerDue()])->all();
        }

        $items = [];

        foreach (SupplierBill::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->with(['installments' => fn ($q) => $q->withoutGlobalScopes()])->get() as $b) {
            $plan = $b->installments;

            if ($plan->isEmpty()) {
                $items[] = ['party' => $b->supplier_id, 'due' => ($b->due_date ?? $b->bill_date)->toDateString(), 'amount' => $b->balance()];

                continue;
            }

            // a payment plan: every installment ages on its own due date, what was paid going to the oldest first
            foreach (\App\Support\FundingMath::allocate($plan->pluck('amount')->all(), (float) $b->paid_amount) as $i => $row) {
                if ($row['remaining'] > 0.004) {
                    $items[] = ['party' => $b->supplier_id, 'due' => $plan[$i]->due_date->toDateString(), 'amount' => $row['remaining']];
                }
            }
        }

        return $items;
    }

    private static function parties(int $companyId, string $tab, array $ids): array
    {
        $model = match ($tab) { 'patients' => Patient::class, 'insurers' => Insurer::class, default => \App\Models\Supplier::class };

        return $model::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $ids)->get(['id', 'name', 'name_ar'])->keyBy('id')->all();
    }

    public static function report(int $companyId, string $tab, ?string $asOf = null): array
    {
        $asOf  = $asOf ?? today()->toDateString();
        $bands = AgingMath::bands(self::items($companyId, $tab), $asOf);
        $names = self::parties($companyId, $tab, array_keys($bands['rows']));

        $rows = collect($bands['rows'])->map(fn ($r, $id) => [
            'party' => ['id' => (int) $id, 'name' => $names[$id]->name ?? '—', 'name_ar' => $names[$id]->name_ar ?? null],
            'buckets' => $r['buckets'], 'total' => $r['total'],
            'late' => round($r['total'] - $r['buckets']['current'], 2),
        ])->sortByDesc('total')->values();

        $ledger = match ($tab) {
            'patients'  => BooksCheck::ledger($companyId, '1100'),
            'insurers'  => BooksCheck::ledger($companyId, '1110'),
            default     => -BooksCheck::ledger($companyId, '2000'),
        };

        return [
            'tab' => $tab, 'as_of' => $asOf, 'buckets' => Aging::BUCKETS, 'rows' => $rows, 'totals' => $bands['totals'], 'total' => $bands['total'],
            'late' => round($bands['total'] - $bands['totals']['current'], 2), 'ledger' => round($ledger, 2), 'difference' => round($ledger - $bands['total'], 2),
        ];
    }
}

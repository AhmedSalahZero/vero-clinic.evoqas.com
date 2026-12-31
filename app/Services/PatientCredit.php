<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CreditNote;
use App\Models\PatientPackage;
use App\Models\Payment;
use App\Support\Navigation;
use Illuminate\Support\Arr;

/** What the clinic holds for a patient: advances paid, plus credit-note money kept as credit and what a cancelled package gave back, less what was used or given back. */
class PatientCredit
{
    /** The most moves the screens list beside the credit. */
    private const MOVES = 10;

    public static function balance(int $patientId): float
    {
        $in  = (float) Payment::query()->where('patient_id', $patientId)->where('status', 'posted')->where('type', 'advance')->sum('amount')
             + (float) CreditNote::query()->where('patient_id', $patientId)->where('settlement', 'credit')->sum('refund_amount')
             + (float) PatientPackage::query()->where('patient_id', $patientId)->where('status', 'cancelled')->sum('released');   // the sessions not given of a cancelled package
        $out = (float) Payment::query()->where('patient_id', $patientId)->where('status', 'posted')->where('type', 'credit_applied')->sum('amount')
             + (float) Payment::query()->where('patient_id', $patientId)->where('status', 'posted')->where('type', 'refund')->where('source', 'credit')->sum('amount');

        return round($in - $out, 2);
    }

    /** The same balance for the patients of one page of a list, with a fixed number of queries. @return array<int, float> */
    public static function balances(array $patientIds): array
    {
        $ids = array_values(array_unique($patientIds));
        if (! $ids) {
            return [];
        }

        $sum = fn ($query, string $column) => $query->whereIn('patient_id', $ids)->selectRaw("patient_id, sum({$column}) as t")->groupBy('patient_id')->pluck('t', 'patient_id');
        $in  = [
            $sum(Payment::query()->where('status', 'posted')->where('type', 'advance'), 'amount'),
            $sum(CreditNote::query()->where('settlement', 'credit'), 'refund_amount'),
            $sum(PatientPackage::query()->where('status', 'cancelled'), 'released'),
        ];
        $out = $sum(Payment::query()->where('status', 'posted')->where(fn ($q) => $q->where('type', 'credit_applied')->orWhere(fn ($w) => $w->where('type', 'refund')->where('source', 'credit'))), 'amount');

        return collect($ids)->mapWithKeys(fn ($id) => [$id => round(collect($in)->sum(fn ($s) => (float) ($s[$id] ?? 0)) - (float) ($out[$id] ?? 0), 2)])->all();
    }

    /**
     * How the credit came to be what it is, newest first: every advance, credit note and cancelled package since it was last zero, and what
     * was used on an invoice or given back (below zero). The reference says which bill an advance was paid for, or which invoice used the money.
     *
     * An advance carries the id of its receipt, for somebody who may open receipts.
     *
     * @return array{rows: array<int, array{id?: ?int, date: string, kind: string, number: string, amount: float, reference: ?string, branch: ?array}>, older: int}
     */
    public static function sources(int $patientId): array
    {
        if (self::balance($patientId) <= 0.004) {
            return ['rows' => [], 'older' => 0];
        }

        $payments = Payment::query()->with('invoice:id,number')->where('patient_id', $patientId)->where('status', 'posted')
            ->where(fn ($q) => $q->whereIn('type', ['advance', 'credit_applied'])->orWhere(fn ($w) => $w->where('type', 'refund')->where('source', 'credit')))->orderBy('id')->get()->toBase();
        $in = $payments->where('type', 'advance')
            ->map(fn (Payment $p) => ['id' => $p->id, 'at' => $p->paid_at, 'kind' => 'advance', 'number' => $p->number, 'amount' => (float) $p->amount, 'reference' => $p->reference, 'branch' => $p->branch_id])
            ->concat(CreditNote::query()->where('patient_id', $patientId)->where('settlement', 'credit')->where('refund_amount', '>', 0.004)->orderBy('id')->get()
                ->map(fn (CreditNote $c) => ['at' => $c->created_at, 'kind' => 'credit_note', 'number' => $c->number, 'amount' => (float) $c->refund_amount, 'reference' => null, 'branch' => $c->branch_id]))
            ->concat(PatientPackage::query()->where('patient_id', $patientId)->where('status', 'cancelled')->where('released', '>', 0.004)->orderBy('id')->get()
                ->map(fn (PatientPackage $k) => ['at' => $k->closed_at ?? $k->updated_at, 'kind' => 'package', 'number' => $k->number, 'amount' => (float) $k->released, 'reference' => null, 'branch' => $k->branch_id]));
        $out = $payments->where('type', '!=', 'advance')
            ->map(fn (Payment $p) => ['at' => $p->paid_at, 'kind' => $p->type === 'refund' ? 'refund' : 'used', 'number' => $p->number, 'amount' => -(float) $p->amount, 'reference' => $p->type === 'refund' ? $p->reference : $p->invoice?->number, 'branch' => $p->branch_id]);

        // in one second the money comes in before it goes out
        $left = 0.0;
        $rows = [];
        foreach ($in->concat($out)->sortBy('at')->values() as $row) {
            $left = round($left + $row['amount'], 2);
            $rows[] = $row;
            if (abs($left) <= 0.004) {
                $rows = [];
            }
        }

        $branches = Branch::query()->get(['id', 'name', 'name_ar'])->keyBy('id');
        $shown = array_slice(array_reverse($rows), 0, self::MOVES);
        $user  = auth()->user();
        $open  = $user && Navigation::allows($user, 'invoices') ? Payment::query()->inMyBranch()->whereIn('id', array_filter(array_column($shown, 'id')))->pluck('id')->flip() : collect();

        return [
            'rows'  => array_map(fn ($r) => ['date' => $r['at']->toDateString(), 'branch' => $branches->get($r['branch'])?->only(['name', 'name_ar'])] + array_merge(Arr::except($r, ['at', 'branch']), isset($r['id']) ? ['id' => $open->has($r['id']) ? $r['id'] : null] : []), $shown),
            'older' => count($rows) - count($shown),
        ];
    }
}

<?php

namespace App\Services;

use App\Models\ExpenseCategory;
use App\Models\Investigation;
use App\Models\InvestigationResult;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServiceResultField;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitOrder;
use App\Models\VisitService;
use App\Support\InvestigationFlow;
use App\Support\Numbering;
use App\Support\OneAtATime;
use App\Support\ResultFlags;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Laboratory and radiology: requests, results, reports.
 *
 *  · The doctor's order in the visit becomes a request here. Nothing is charged for an order. The test goes on the patient's bill
 *    when the sample is taken / the scan is done (InvestigationBilling) — and a request that has been started cannot be taken off.
 *  · A lab request keeps a COPY of the test's values with their units and normal ranges, so changing the test list later
 *    never alters an old result. Each typed value gets its mark (low / high / normal) from ResultFlags.
 *  · Finishing a request that was done at an outside lab records what they charge as a supplier bill (category
 *    "Outsourced lab & imaging") — the books are updated by the existing bill service, nothing new is posted here. A bill that the accountant
 *    cancelled does not count: the next release makes a new one, after its cost is typed again.
 */
class InvestigationService
{
    public const PREFIX = ['lab' => 'LAB', 'rad' => 'RAD'];

    /** The next number of the month for this kind of request: LAB-2026-11-00001. */
    public static function nextNumber(int $companyId, string $kind, Carbon $date): array
    {
        $ym  = Numbering::ym($date->year, $date->month);
        $seq = ((int) Investigation::withoutGlobalScopes()->where('company_id', $companyId)->where('kind', $kind)->where('series_ym', $ym)->max('seq')) + 1;

        return ['number' => Numbering::format(self::PREFIX[$kind], $date->year, $date->month, $seq), 'series_ym' => $ym, 'seq' => $seq];
    }

    // ── creating ────────────────────────────────────────────────────────

    /**
     * A new request. $d: patient_id, service (Service), visit_id?, visit_order_id?, branch_id?, ordered_by?
     */
    public static function create(array $d, ?User $by = null): Investigation
    {
        /** @var Service $service */
        $service = $d['service'];

        return OneAtATime::run($service->company_id, function () use ($d, $service, $by) {
            $now = now();
            $inv = Investigation::withoutGlobalScopes()->create([
                'company_id' => $service->company_id, 'branch_id' => $d['branch_id'] ?? null, 'patient_id' => $d['patient_id'],
                'visit_id' => $d['visit_id'] ?? null, 'visit_order_id' => $d['visit_order_id'] ?? null,
                'service_id' => $service->id, 'kind' => $service->category, 'name' => $service->name, 'name_ar' => $service->name_ar,
                'status' => InvestigationFlow::first($service->category), 'ordered_by' => $d['ordered_by'] ?? $by?->id, 'requested_at' => $now, 'created_by' => $by?->id,
            ] + self::nextNumber($service->company_id, $service->category, $now));

            self::ensureResults($inv);

            return $inv;
        });
    }

    /** A request for a patient who walked in (no visit): the lab adds it. Remember: it still has to go on a bill. */
    public static function walkIn(User $by, Patient $patient, Service $service, ?int $branchId = null): Investigation
    {
        return self::create(['patient_id' => $patient->id, 'service' => $service, 'branch_id' => $branchId ?: PayablesService::branchFor($by)], $by);
    }

    /** A lab request gets its list of values from the clinic's test list (or one open line named after the test). A scan has none. */
    public static function ensureResults(Investigation $inv): void
    {
        if ($inv->kind !== 'lab' || ! $inv->isOpen() || InvestigationResult::withoutGlobalScopes()->where('investigation_id', $inv->id)->exists()) {
            return;
        }

        $fields = $inv->service_id ? ServiceResultField::withoutGlobalScopes()->where('service_id', $inv->service_id)->orderBy('sort')->orderBy('id')->get() : collect();

        if ($fields->isEmpty()) {
            InvestigationResult::withoutGlobalScopes()->create(['company_id' => $inv->company_id, 'investigation_id' => $inv->id, 'name' => $inv->name, 'name_ar' => $inv->name_ar, 'sort' => 0]);

            return;
        }

        foreach ($fields as $i => $f) {
            InvestigationResult::withoutGlobalScopes()->create([
                'company_id' => $inv->company_id, 'investigation_id' => $inv->id, 'field_id' => $f->id, 'name' => $f->name, 'name_ar' => $f->name_ar,
                'unit' => $f->unit, 'ref_low' => $f->ref_low, 'ref_high' => $f->ref_high, 'sort' => $i,
            ]);
        }
    }

    // ── the doctor's orders ─────────────────────────────────────────────

    /**
     * Make the visit's orders match this list of lab / imaging services: new ones become requests and go on the bill,
     * removed ones leave the bill — but a request that has already been started cannot be taken back.
     *
     * @throws ValidationException
     */
    public static function syncOrders(Visit $visit, array $serviceIds, ?User $by = null): void
    {
        OneAtATime::run($visit->company_id, function () use ($visit, $serviceIds, $by) {
            $wanted   = collect($serviceIds)->map(fn ($id) => (int) $id)->unique()->values();
            $existing = VisitOrder::withoutGlobalScopes()->where('visit_id', $visit->id)->orderBy('id')->get()->keyBy('service_id');

            foreach ($existing as $serviceId => $order) {
                if ($wanted->contains($serviceId)) {
                    // an order saved before this phase has no request yet: make it now
                    if (! Investigation::withoutGlobalScopes()->where('visit_order_id', $order->id)->exists()) {
                        self::createForOrder($visit, $order, Service::query()->find($order->service_id), $by);
                    }

                    continue;
                }

                $inv = Investigation::withoutGlobalScopes()->where('visit_order_id', $order->id)->first();

                if ($inv && $inv->status !== InvestigationFlow::first($inv->kind)) {
                    throw ValidationException::withMessages(['service_ids' => __('ui.lx_order_started', ['name' => $order->name, 'number' => $inv->number])]);
                }

                if ($inv) {
                    self::deleteRecord($inv);
                }

                if (! $inv?->charged_at) {
                    VisitService::withoutGlobalScopes()->where('visit_id', $visit->id)->where('visit_order_id', $order->id)->delete();
                }
                $order->delete();
            }

            foreach ($wanted as $serviceId) {
                if ($existing->has($serviceId)) {
                    continue;
                }

                $service = Service::query()->findOrFail($serviceId);
                $order   = VisitOrder::create([
                    'company_id' => $visit->company_id, 'visit_id' => $visit->id, 'service_id' => $service->id,
                    'kind' => $service->category, 'name' => $service->name, 'name_ar' => $service->name_ar, 'price' => $service->price,
                ]);

                self::createForOrder($visit, $order, $service, $by);
            }
        });
    }

    private static function createForOrder(Visit $visit, VisitOrder $order, ?Service $service, ?User $by): ?Investigation
    {
        if (! $service) {
            return null;
        }

        return self::create([
            'patient_id' => $visit->patient_id, 'service' => $service, 'visit_id' => $visit->id, 'visit_order_id' => $order->id,
            'branch_id' => $visit->branch_id, 'ordered_by' => $visit->doctor_id,
        ], $by);
    }

    // ── doing the work ──────────────────────────────────────────────────

    /** The sample is taken / the scan is done. */
    public static function start(Investigation $inv, User $by): Investigation
    {
        OneAtATime::run($inv->company_id, function () use ($inv, $by) {
            $inv->refresh();
            if ($inv->status !== InvestigationFlow::first($inv->kind)) {
                throw ValidationException::withMessages(['status' => __('ui.lx_already_started')]);
            }

            $inv->update(['status' => InvestigationFlow::middle($inv->kind), 'started_at' => now(), 'started_by' => $by->id]);
            InvestigationBilling::charge($inv, $by);
        });

        return $inv;
    }

    /**
     * Save what was typed. $values: result id => value. Lab: marks are worked out here, never trusted from the screen.
     * Radiology: findings and impression. Works on an unfinished request only.
     *
     * $was: what each box changed on that screen held before (values by result id, comment, findings, impression). Only these are written, and one that
     * somebody else changed meanwhile is refused once. Null: a page opened before this existed, everything is written.
     *
     * @param  array<int|string, ?string>  $values
     *
     * @throws ValidationException
     */
    public static function saveWork(Investigation $inv, array $values, ?string $comment, ?string $findings = null, ?string $impression = null, ?array $was = null): Investigation
    {
        self::assertOpen($inv);

        return DB::transaction(function () use ($inv, $values, $comment, $findings, $impression, $was) {
            if ($was !== null) {
                $values = array_intersect_key($values, (array) ($was['values'] ?? []));
                self::assertNotChanged($inv, $values, ['comment' => $comment, 'findings' => $findings, 'impression' => $impression], $was);
            }
            $here = fn (string $box) => $was === null || array_key_exists($box, $was);

            if ($inv->kind === 'lab') {
                self::ensureResults($inv);

                $abnormal = false;
                foreach (InvestigationResult::withoutGlobalScopes()->where('investigation_id', $inv->id)->get() as $row) {
                    if (! array_key_exists($row->id, $values)) {
                        continue;
                    }

                    $value = $values[$row->id] === null ? null : trim((string) $values[$row->id]);
                    $value = $value === '' ? null : $value;
                    $flag  = ResultFlags::flag($value, $row->ref_low, $row->ref_high);
                    $row->update(['value' => $value, 'flag' => $flag]);
                }

                $abnormal = InvestigationResult::withoutGlobalScopes()->where('investigation_id', $inv->id)->whereIn('flag', [ResultFlags::LOW, ResultFlags::HIGH])->exists();
                $inv->has_abnormal = $abnormal;
            } else {
                $inv->findings   = $here('findings') ? ($findings === null ? null : trim($findings)) : $inv->findings;
                $inv->impression = $here('impression') ? ($impression === null ? null : trim($impression)) : $inv->impression;
            }

            if ($here('comment')) {
                $inv->comment = $comment === null || trim($comment) === '' ? null : trim($comment);
            }
            $inv->save();

            return $inv;
        });
    }

    /** Two people typed in the same box: the second is told what it holds now, and saves again after looking. */
    private static function assertNotChanged(Investigation $inv, array $values, array $texts, array $was): void
    {
        $moved = fn (mixed $now, mixed $mine, mixed $before) => ! in_array(trim((string) $now), [trim((string) $mine), is_scalar($before) ? trim((string) $before) : ''], true);
        $clash = [];

        foreach (InvestigationResult::withoutGlobalScopes()->where('investigation_id', $inv->id)->whereIn('id', array_keys($values))->pluck('value', 'id') as $id => $now) {
            if ($moved($now, $values[$id], $was['values'][$id])) {
                $clash["values.{$id}"] = __('ui.pt_changed_meanwhile', ['now' => $now ?? '—']);
            }
        }
        foreach (array_intersect_key($texts, $was) as $box => $mine) {
            if ($moved($inv->{$box}, $mine, $was[$box])) {
                $clash[$box] = __('ui.lx_wrote_meanwhile');
            }
        }

        if ($clash) {
            throw ValidationException::withMessages($clash + ['clash' => implode(',', array_keys($clash))]);
        }
    }

    /**
     * Done at an outside lab / centre, and what they charge. Can be changed until the request is finished.
     *
     * @param  array{external: bool, supplier_id?: ?int, external_cost?: ?float, external_ref?: ?string}  $d
     */
    public static function saveOutside(Investigation $inv, array $d): Investigation
    {
        self::assertOpen($inv);

        if (empty($d['external'])) {
            $inv->update(['external' => false, 'supplier_id' => null, 'external_cost' => null, 'external_ref' => null]);

            return $inv;
        }

        $supplierId = ! empty($d['supplier_id']) ? Supplier::query()->where('is_active', true)->find((int) $d['supplier_id'])?->id : null;
        if (! empty($d['supplier_id']) && ! $supplierId) {
            throw ValidationException::withMessages(['supplier_id' => __('ui.px_supplier_needed')]);
        }

        $inv->update([
            'external' => true, 'supplier_id' => $supplierId,
            'external_cost' => isset($d['external_cost']) && $d['external_cost'] !== '' ? round((float) $d['external_cost'], 2) : null,
            'external_ref' => $d['external_ref'] ?? null,
        ]);

        return $inv;
    }

    /**
     * Finish the request: the lab result is released / the scan report is signed. A lab request needs at least one value,
     * a report needs its findings; an outside request needs the supplier and the cost (that is how the charge reaches the books).
     *
     * @throws ValidationException
     */
    public static function release(Investigation $inv, User $by): Investigation
    {
        self::assertOpen($inv);

        if ($inv->kind === 'lab') {
            $filled = InvestigationResult::withoutGlobalScopes()->where('investigation_id', $inv->id)->whereNotNull('value')->exists();
            if (! $filled) {
                throw ValidationException::withMessages(['results' => __('ui.lx_need_result')]);
            }
        } elseif (trim((string) $inv->findings) === '') {
            throw ValidationException::withMessages(['findings' => __('ui.lx_need_findings')]);
        }

        if ($inv->external && (! $inv->supplier_id || (float) $inv->external_cost <= 0)) {
            throw ValidationException::withMessages(['external_cost' => __('ui.lx_need_outside')]);
        }

        return OneAtATime::run($inv->company_id, function () use ($inv, $by) {
            $inv = Investigation::withoutGlobalScopes()->whereKey($inv->id)->lockForUpdate()->firstOrFail();
            self::assertOpen($inv);

            if ($inv->external && ! $inv->liveBill()) {
                $bill = PayablesService::recordBill($by, [
                    'supplier_id' => $inv->supplier_id, 'supplier_ref' => $inv->external_ref, 'bill_date' => today()->toDateString(), 'branch_id' => $inv->branch_id,
                    'lines' => [['category_id' => self::outsideCategory($inv->company_id)->id, 'description' => $inv->name.' · '.$inv->number, 'amount' => (float) $inv->external_cost]],
                    'notes' => $inv->number,
                ]);
                $inv->supplier_bill_id = $bill->id;
            }

            InvestigationBilling::charge($inv, $by);                 // a request released without the middle step is charged now, once

            $inv->forceFill([
                'status' => InvestigationFlow::last($inv->kind), 'released_at' => now(), 'released_by' => $by->id,
                'started_at' => $inv->started_at ?? now(), 'started_by' => $inv->started_by ?? $by->id,
            ])->save();

            return $inv;
        });
    }

    /** A finished request is corrected: it goes back to the middle step; what was typed is kept. */
    public static function reopen(Investigation $inv): Investigation
    {
        if (! $inv->isFinished()) {
            throw ValidationException::withMessages(['status' => __('ui.lx_not_finished')]);
        }

        $inv->update(['status' => InvestigationFlow::reopenedStatus($inv->kind), 'released_at' => null, 'released_by' => null]);

        return $inv;
    }

    /** A request nobody has started and that did not come from a visit can be removed. */
    public static function deleteRecord(Investigation $inv): void
    {
        foreach ($inv->files()->get() as $file) {
            Storage::disk('local')->delete($file->path);
        }

        $inv->delete();
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function assertOpen(Investigation $inv): void
    {
        if (! $inv->isOpen()) {
            throw ValidationException::withMessages(['status' => __('ui.lx_is_finished')]);
        }
    }

    private static function outsideCategory(int $companyId): ExpenseCategory
    {
        PayablesService::ensureCategories($companyId);

        $category = ExpenseCategory::withoutGlobalScopes()->where('company_id', $companyId)->where('account_code', '5020')->where('is_active', true)->first();

        if (! $category) {
            throw ValidationException::withMessages(['external_cost' => __('ui.lx_no_category')]);
        }

        return $category;
    }
}

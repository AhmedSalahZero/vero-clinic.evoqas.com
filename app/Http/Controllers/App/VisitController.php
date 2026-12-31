<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Diagnosis;
use App\Models\Patient;
use App\Models\QueueEntry;
use App\Models\Service;
use App\Models\Visit;
use App\Models\VisitDiagnosis;
use App\Models\VisitOrder;
use App\Models\Investigation;
use App\Services\InvestigationService;
use App\Support\InvestigationFlow;
use App\Models\VisitPrescription;
use App\Models\VisitService;
use App\Models\VisitVital;
use App\Services\AppointmentBooking;
use App\Services\Audit;
use App\Services\InvoiceBuilder;
use App\Services\QueueService;
use App\Support\AllergyCheck;
use App\Support\Branches;
use App\Support\Navigation;
use App\Support\OneAtATime;
use App\Support\SharedList;
use App\Support\Vitals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The visit: what happens when the patient reaches the doctor — vitals, notes, diagnosis, prescription,
 * the orders and the services performed — and the button that sends the patient on to billing.
 *
 * Everything here is clinical, so it needs the "Clinical record" permission. A finished visit is read-only
 * until someone with that permission reopens it (the reopening is recorded).
 *
 * Diagnoses and drugs are NOT pre-loaded: the organization's doctors write them, and what they wrote earlier
 * is offered as they type, so the list grows from real use.
 *
 * A nurse and a doctor may have the same visit open. Each save says what was changed on that screen (`touched` for the rows of a
 * list, `was` for boxes: what the box held before), and only that is written. A page opened before this existed sends neither
 * and replaces everything, as it always did.
 */
class VisitController extends Controller
{
    public const FOLLOW_UP = [7, 14, 30, 60, 90];
    public const SICK_LEAVE = [0, 1, 2, 3, 5, 7, 10, 14];

    private const VITALS = ['bp_systolic', 'bp_diastolic', 'pulse', 'temperature', 'spo2', 'weight', 'height'];

    /** From a queue card: open (or start) the visit of that arrival. */
    public function open(QueueEntry $entry): RedirectResponse
    {
        $this->clinical();
        abort_if($entry->status === 'left', 404);

        $visit = OneAtATime::run($entry->company_id, function () use ($entry) {
            $entry = QueueEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($existing = Visit::query()->where('queue_entry_id', $entry->id)->first()) {
                return $existing;
            }

            $visit = Visit::create([
                'company_id' => $entry->company_id, 'branch_id' => $entry->branch_id, 'patient_id' => $entry->patient_id, 'doctor_id' => $entry->doctor_id,
                'queue_entry_id' => $entry->id, 'appointment_id' => $entry->appointment_id, 'visit_date' => $entry->queue_date, 'status' => 'open', 'created_by' => auth()->id(),
            ]);

            // The service chosen at check-in is the first line of the bill.
            if ($entry->service) {
                VisitService::create([
                    'company_id' => $visit->company_id, 'visit_id' => $visit->id, 'service_id' => $entry->service_id, 'name' => $entry->service->name,
                    'name_ar' => $entry->service->name_ar, 'quantity' => 1, 'unit_price' => $entry->service->price, 'sort' => 0,
                ]);
            }

            Audit::record('visit.started', "Visit started for {$entry->patient->code}", $visit, ['doctor_id' => $visit->doctor_id]);

            return $visit;
        });

        return redirect()->route('visits.show', $visit);
    }

    public function show(Request $request, Visit $visit): Response
    {
        $this->clinical();

        $visit->load(['patient', 'doctor.doctorProfile', 'queueEntry', 'vitals.takenBy', 'diagnoses', 'prescriptions', 'services', 'orders']);
        $patient = $visit->patient;
        $company = auth()->user()->company;

        $previous = Visit::query()->with('diagnoses')->where('patient_id', $patient->id)->whereKeyNot($visit->id)->where('status', 'finished')
            ->where('visit_date', '<=', $visit->visit_date)->orderByDesc('visit_date')->orderByDesc('id')->first();

        $catalog = Service::query()->where('is_active', true)->orderBy('seq')->get(['id', 'code', 'name', 'name_ar', 'price', 'category']);

        return Inertia::render('Visits/Show', [
            'visit' => [
                'id' => $visit->id, 'status' => $visit->status, 'date' => $visit->visit_date->toDateString(),
                'chief_complaint' => $visit->chief_complaint, 'examination' => $visit->examination, 'plan' => $visit->plan,
                'follow_up_days' => $visit->follow_up_days, 'sick_leave_days' => $visit->sick_leave_days,
                'finished_at' => $visit->finished_at?->format('H:i'), 'queue_status' => $visit->queueEntry?->status, 'queue_entry_id' => $visit->queue_entry_id,
                'doctor' => ['id' => $visit->doctor_id, 'name' => $visit->doctor?->name, 'specialty' => $visit->doctor ? AppointmentBooking::profileFor($visit->doctor)->specialty : null,
                    'specialty_ar' => $visit->doctor ? AppointmentBooking::profileFor($visit->doctor)->specialty_ar : null],
            ],
            'patient' => [
                'id' => $patient->id, 'code' => $patient->code, 'name' => $patient->name, 'name_ar' => $patient->name_ar, 'gender' => $patient->gender, 'age' => $patient->age, 'age_in' => $patient->ageIn(),
                'allergies' => $patient->allergies, 'no_known_allergies' => (bool) $patient->no_known_allergies, 'chronic_conditions' => $patient->chronic_conditions, 'blood_group' => $patient->blood_group,
                'payer_type' => $patient->payer_type, 'insurer_name' => $patient->insurer_name, 'insurer_name_ar' => $patient->insurer?->name_ar,
            ],
            'vitals' => $this->vitalsRow($visit->vitals, $patient),
            'diagnoses' => $visit->diagnoses->map(fn (VisitDiagnosis $d) => ['id' => $d->id, 'name' => $d->name, 'code' => $d->code])->values(),
            'prescriptions' => $this->rxRows($visit->prescriptions),
            'alerts' => $this->alerts($patient, $visit->prescriptions->pluck('drug')->all()),
            'services' => $this->serviceRows($visit->services),
            'orders' => $this->orderRows($visit),
            'catalog' => $catalog->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'name_ar' => $s->name_ar, 'price' => (float) $s->price, 'category' => $s->category])->values(),
            'previous' => $previous ? [
                'id' => $previous->id, 'date' => $previous->visit_date->toDateString(), 'complaint' => $previous->chief_complaint,
                'diagnoses' => $previous->diagnoses->pluck('name')->all(),
            ] : null,
            'features' => ['lab' => (bool) $company->hasFeature('lab'), 'radiology' => (bool) $company->hasFeature('radiology'), 'insurance' => (bool) $company->hasFeature('insurance')],
            'currency' => $company->currency,
            'clinic' => ['name' => $company->name, 'name_ar' => $company->name_ar, 'branch' => $visit->branch ? ['name' => $visit->branch->name, 'name_ar' => $visit->branch->name_ar] : null],
            'can_edit' => $this->mine($visit),
            'tab' => in_array($request->query('tab'), ['c', 'o', 'r', 'b'], true) ? $request->query('tab') : 'c',
            'follow_up_choices' => self::FOLLOW_UP,
            'sick_leave_choices' => self::SICK_LEAVE,
        ]);
    }

    /** Autosave of the notes. */
    public function update(Request $request, Visit $visit): JsonResponse
    {
        $this->editable($visit);

        $data = $request->validate([
            'chief_complaint' => ['nullable', 'string', 'max:5000'],
            'examination'     => ['nullable', 'string', 'max:5000'],
            'plan'            => ['nullable', 'string', 'max:5000'],
            'follow_up_days'  => ['nullable', 'integer', 'min:1', 'max:365'],
            'sick_leave_days' => ['nullable', 'integer', 'min:0', 'max:90'],
            'was'             => ['nullable', 'array'],
            'was.*'           => ['nullable', 'max:5000'],
        ]);
        $was  = $request->has('was') ? (array) $request->input('was') : null;
        $data = array_merge(collect($data)->except('was')->all(), ['sick_leave_days' => $data['sick_leave_days'] ?? 0]);

        $theirs = OneAtATime::run($visit->company_id, function () use ($visit, $data, $was) {
            $this->editable($visit->refresh());

            if ($was !== null) {
                $data = array_intersect_key($data, $was);
                // the same text box written by two people: refused once, with what the other person wrote
                $clash = array_filter(['chief_complaint', 'examination', 'plan'], fn ($box) => array_key_exists($box, $data)
                    && ! in_array((string) $visit->{$box}, [(string) $data[$box], $this->text($was[$box])], true));
                if ($clash) {
                    return $visit->only($clash);
                }
            }

            $visit->update($data);

            return null;
        });

        if ($theirs) {
            return response()->json([
                'message' => __('ui.vs_wrote_meanwhile'), 'errors' => array_fill_keys(array_keys($theirs), [__('ui.vs_wrote_meanwhile')]), 'theirs' => $theirs,
            ], 422);
        }

        return response()->json(['saved_at' => now()->format('H:i')]);
    }

    /** The measurements (one set per visit; recording again corrects it). */
    public function vitals(Request $request, Visit $visit): RedirectResponse
    {
        $this->editable($visit);

        $data = $request->validate([
            'bp_systolic'  => ['nullable', 'integer', 'between:40,300'],
            'bp_diastolic' => ['nullable', 'integer', 'between:20,200'],
            'pulse'        => ['nullable', 'integer', 'between:20,250'],
            'temperature'  => ['nullable', 'numeric', 'between:30,45'],
            'spo2'         => ['nullable', 'integer', 'between:50,100'],
            'weight'       => ['nullable', 'numeric', 'between:1,400'],
            'height'       => ['nullable', 'integer', 'between:30,250'],
        ]);

        $was = $request->has('was') ? (array) $request->input('was') : null;

        $data = OneAtATime::run($visit->company_id, function () use ($visit, $data, $was) {
            $this->editable($visit->refresh());

            if ($was !== null) {
                // the blood pressure is one measurement in two boxes
                $here = array_unique([...array_keys($was), ...(array_intersect(['bp_systolic', 'bp_diastolic'], array_keys($was)) ? ['bp_systolic', 'bp_diastolic'] : [])]);
                $data = array_replace($visit->vitals()->first()?->only(self::VITALS) ?? [], array_intersect_key($data, array_flip($here)));
            }

            $data = array_filter($data, fn ($v) => $v !== null && $v !== '');

            if (! $data) {
                throw ValidationException::withMessages(['bp_systolic' => __('ui.vs_vitals_empty')]);
            }
            if (isset($data['bp_systolic'], $data['bp_diastolic']) && $data['bp_diastolic'] >= $data['bp_systolic']) {
                throw ValidationException::withMessages(['bp_diastolic' => __('ui.vs_bp_order')]);
            }
            if (isset($data['bp_systolic']) xor isset($data['bp_diastolic'])) {
                throw ValidationException::withMessages(['bp_diastolic' => __('ui.vs_bp_both')]);
            }

            VisitVital::query()->updateOrCreate(
                ['visit_id' => $visit->id],
                $data + ['company_id' => $visit->company_id, 'patient_id' => $visit->patient_id, 'taken_by' => auth()->id(), 'taken_at' => now()]
                    + array_fill_keys(self::VITALS, null)
            );

            return $data;
        });

        Audit::record('visit.vitals', "Vitals recorded for {$visit->patient->code}", $visit, ['fields' => array_keys($data)]);

        return back()->with('success', __('ui.vs_vitals_saved'));
    }

    // ── diagnosis (written by the doctors) ──────────────────────────────

    public function addDiagnosis(Request $request, Visit $visit): RedirectResponse
    {
        $this->editable($visit);

        $data = $request->validate(['name' => ['required', 'string', 'max:200'], 'code' => ['nullable', 'string', 'max:20']]);

        $name = Diagnosis::clean($data['name']);
        $key  = Diagnosis::keyFor($name);
        $code = isset($data['code']) && trim($data['code']) !== '' ? trim($data['code']) : null;

        if ($key === '') {
            throw ValidationException::withMessages(['name' => __('ui.vs_dx_empty')]);
        }

        DB::transaction(function () use ($visit, $name, $key, $code) {
            $dx = Diagnosis::query()->firstOrCreate(
                ['company_id' => $visit->company_id, 'key' => $key],
                ['name' => $name, 'code' => $code, 'uses' => 0, 'created_by' => auth()->id()]
            );

            // A code added later is kept for the next doctor.
            if ($code && ! $dx->code) {
                $dx->code = $code;
            }

            if ($visit->diagnoses()->where('diagnosis_id', $dx->id)->exists()) {
                $dx->save();

                return;
            }

            $dx->uses++;
            $dx->save();

            VisitDiagnosis::create([
                'company_id' => $visit->company_id, 'visit_id' => $visit->id, 'diagnosis_id' => $dx->id, 'name' => $dx->name,
                'code' => $dx->code, 'sort' => (int) $visit->diagnoses()->max('sort') + 1,
            ]);
        });

        return back();
    }

    public function removeDiagnosis(Visit $visit, VisitDiagnosis $diagnosis): RedirectResponse
    {
        $this->editable($visit);
        abort_unless($diagnosis->visit_id === $visit->id, 404);

        if (VisitDiagnosis::query()->whereKey($diagnosis->id)->delete() && $diagnosis->diagnosis_id) {
            Diagnosis::query()->whereKey($diagnosis->diagnosis_id)->where('uses', '>', 0)->decrement('uses');
        }

        return back();
    }

    /** What the organization's doctors have already written: offered while a doctor types. */
    public function searchDiagnoses(Request $request): JsonResponse
    {
        $this->clinical();

        $q = trim((string) $request->query('q', ''));

        $found = Diagnosis::query()
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('code', 'like', "{$q}%")))
            ->orderByDesc('uses')->orderBy('name')->limit(8)->get(['id', 'name', 'code', 'uses']);

        return response()->json(['diagnoses' => $found]);
    }

    // ── prescription ────────────────────────────────────────────────────

    /** Replace the whole prescription (the page sends it as it is being written). */
    public function savePrescription(Request $request, Visit $visit): JsonResponse
    {
        $this->editable($visit);

        $data = $request->validate([
            'items'             => ['present', 'array', 'max:30'],
            'items.*.drug'      => ['required', 'string', 'max:150'],
            'items.*.dose'      => ['nullable', 'string', 'max:100'],
            'items.*.frequency' => ['nullable', 'string', 'max:100'],
            'items.*.duration'  => ['nullable', 'string', 'max:100'],
            'touched'           => ['nullable', 'array', 'max:100'],
            'touched.*'         => ['string', 'max:170'],
        ], ['items.*.drug.required' => __('ui.vs_rx_name_missing')]);

        $items = OneAtATime::run($visit->company_id, function () use ($visit, $data) {
            $this->editable($visit->refresh());

            $mine    = $this->byDrug($data['items']);
            $now     = $this->byDrug($this->rxRows($visit->prescriptions()->get()));
            $touched = isset($data['touched']) ? array_map(fn ($key) => preg_replace_callback('/^(.*)(#\d+)$/su', fn ($m) => Str::trim($m[1]).$m[2], $key) ?? $key, $data['touched']) : null;
            // a changed row that is in neither list is a name this screen writes in another way: what it shows is kept, never dropped without a word
            if ($touched !== null && array_diff($touched, array_keys($mine), array_keys($now))) {
                $touched = [...$touched, ...array_keys(array_diff_key($mine, $now))];
            }
            $items = array_values(SharedList::merge($mine, $touched, $now));

            $visit->prescriptions()->delete();

            foreach ($items as $i => $row) {
                VisitPrescription::create([
                    'company_id' => $visit->company_id, 'visit_id' => $visit->id, 'drug' => trim($row['drug']),
                    'dose' => $row['dose'] ?? null, 'frequency' => $row['frequency'] ?? null, 'duration' => $row['duration'] ?? null, 'sort' => $i,
                ]);
            }

            return $this->rxRows($visit->prescriptions()->get());
        });

        return response()->json(['items' => $items, 'alerts' => $this->alerts($visit->patient, array_column($items, 'drug'))]);
    }

    /** The doctors' own list of drugs: what has been prescribed here before, most used first. */
    public function searchDrugs(Request $request): JsonResponse
    {
        $this->clinical();

        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return response()->json(['drugs' => []]);
        }

        $found = VisitPrescription::query()->where('drug', 'like', "%{$q}%")
            ->selectRaw('min(drug) as drug, count(*) as n')->groupByRaw('lower(drug)')->orderByDesc('n')->limit(8)->get();

        return response()->json(['drugs' => $found->pluck('drug')->values()]);
    }

    /** Printing a prescription is recorded. */
    public function printed(Visit $visit): JsonResponse
    {
        $this->clinical();

        Audit::record('visit.rx_printed', "Prescription of {$visit->patient->code} printed", $visit, ['drugs' => $visit->prescriptions()->count()]);

        return response()->json(['ok' => true]);
    }

    // ── services and orders ─────────────────────────────────────────────

    public function saveServices(Request $request, Visit $visit): JsonResponse
    {
        $this->editable($visit);
        $company = auth()->user()->company;

        $data = $request->validate([
            'items'              => ['present', 'array', 'max:60'],
            'items.*.service_id' => ['required', 'integer', Rule::exists('services', 'id')->where('company_id', $company->id)],
            'items.*.quantity'   => ['required', 'integer', 'between:1,99'],
            'touched'            => ['nullable', 'array', 'max:100'],
            'touched.*'          => ['integer'],
        ]);

        OneAtATime::run($visit->company_id, function () use ($visit, $data) {
            $this->editable($visit->refresh());

            // A line that was already on the visit keeps the name and price it had; a new one takes today's.
            $kept = $visit->services()->get()->keyBy('service_id');
            $rows = array_values($data['items']);
            if (isset($data['touched'])) {
                $merged = SharedList::merge(array_column($rows, 'quantity', 'service_id'), $data['touched'], $kept->map(fn ($l) => $l->quantity)->all());
                $rows   = array_map(fn ($id, $quantity) => ['service_id' => $id, 'quantity' => $quantity], array_keys($merged), $merged);
            }

            $services = Service::query()->whereIn('id', array_column($rows, 'service_id'))->get()->keyBy('id');
            // only what is new on the visit has to be in the price list today
            foreach ($data['items'] as $i => $item) {
                $service = $services->get($item['service_id']);
                if ($service && ! $service->is_active && ! $kept->has($service->id)) {
                    throw ValidationException::withMessages(["items.{$i}.service_id" => __('ui.vs_service_off', ['name' => app()->getLocale() === 'ar' ? ($service->name_ar ?: $service->name) : $service->name])]);
                }
            }

            $visit->services()->delete();

            foreach ($rows as $i => $row) {
                $service = $services->get($row['service_id']);
                $old     = $kept->get($row['service_id']);

                VisitService::create([
                    'company_id' => $visit->company_id, 'visit_id' => $visit->id, 'service_id' => $row['service_id'], 'visit_order_id' => $old?->visit_order_id,
                    'name' => $old?->name ?? $service->name, 'name_ar' => $old ? $old->name_ar : $service->name_ar,
                    'quantity' => (int) $row['quantity'], 'unit_price' => $old?->unit_price ?? $service->price, 'sort' => $i,
                ]);
            }

            // a test the lab has already done is on the bill for good: a screen that was open before it was charged must not take it off
            foreach ($kept->filter(fn ($l) => $l->visit_order_id && ! collect($rows)->contains('service_id', $l->service_id)) as $line) {
                VisitService::create([
                    'company_id' => $visit->company_id, 'visit_id' => $visit->id, 'service_id' => $line->service_id, 'visit_order_id' => $line->visit_order_id,
                    'name' => $line->name, 'name_ar' => $line->name_ar, 'quantity' => $line->quantity, 'unit_price' => $line->unit_price, 'sort' => count($rows) + $line->sort,
                ]);
            }
        });

        return response()->json(['services' => $this->serviceRows($visit->services()->get())]);
    }

    public function saveOrders(Request $request, Visit $visit): JsonResponse
    {
        $this->editable($visit);
        $company = auth()->user()->company;

        $data = $request->validate([
            'service_ids'   => ['present', 'array', 'max:60'],
            'service_ids.*' => ['integer', Rule::exists('services', 'id')->where('company_id', $company->id)->whereIn('category', ['lab', 'rad'])],
            'touched'       => ['nullable', 'array', 'max:100'],
            'touched.*'     => ['integer'],
        ]);

        OneAtATime::run($visit->company_id, function () use ($visit, $data) {
            $this->editable($visit->refresh());
            $ids = array_map(intval(...), $data['service_ids']);
            if (isset($data['touched'])) {
                $ids = array_values(SharedList::merge(array_combine($ids, $ids), $data['touched'], $visit->orders()->pluck('service_id', 'service_id')->all()));
            }
            InvestigationService::syncOrders($visit, $ids, auth()->user());
        });

        $visit->load('orders');

        return response()->json(['count' => $visit->orders->count(), 'services' => $this->serviceRows($visit->services()->get()), 'orders' => $this->orderRows($visit)]);
    }

    // ── finishing ───────────────────────────────────────────────────────

    /** The doctor is done: the patient moves on to billing and the visit becomes read-only. */
    public function finish(Visit $visit): RedirectResponse
    {
        $this->editable($visit);

        // the bill is part of it: a visit is never finished with something left off its bill
        [$invoice, $changed] = OneAtATime::run($visit->company_id, function () use ($visit) {
            $this->editable($visit->refresh());

            $entry = $visit->queueEntry()->first();
            // the desk may have moved the patient on from the board already; before the doctor there is nothing to finish
            if ($entry && ! in_array($entry->status, ['inconsult', 'billing', 'done'], true)) {
                throw ValidationException::withMessages(['visit' => __('ui.vs_not_with_doctor')]);
            }

            $visit->update(['status' => 'finished', 'finished_at' => now(), 'finished_by' => auth()->id()]);

            if ($entry?->status === 'inconsult') {
                QueueService::advance($entry);
            }

            // the bill is ready for the cashier: a draft made from the services of the visit; one that was opened again changes the bill it has
            return [InvoiceBuilder::forVisit($visit->refresh(), auth()->user()), InvoiceBuilder::afterReopening($visit, auth()->user())];
        });

        if ($invoice) {
            Audit::record('invoice.created', "Draft invoice for {$visit->patient->code} from the visit", $invoice, ['visit_id' => $visit->id]);
        }

        if ($changed['draft']) {
            Audit::record('invoice.visit_changes', "Bill of {$visit->patient->code} follows the visit that was opened again", $changed['draft'], ['visit_id' => $visit->id]);
        }
        if ($changed['less']) {
            session()->flash('warning', __('ui.vs_bill_has_more'));
        }

        Audit::record('visit.finished', "Visit finished for {$visit->patient->code}", $visit, ['diagnoses' => $visit->diagnoses()->count(), 'drugs' => $visit->prescriptions()->count()]);

        return Navigation::allows(auth()->user(), 'queue')
            ? redirect()->route('queue.index')->with('success', __('ui.vs_finished'))
            : redirect()->route('patients.show', $visit->patient_id)->with('success', __('ui.vs_finished'));
    }

    /** A finished visit can be opened again to correct it. */
    public function reopen(Visit $visit): RedirectResponse
    {
        $this->clinical();
        abort_unless($this->mine($visit), 403, __('ui.vs_other_branch'));

        OneAtATime::run($visit->company_id, function () use ($visit) {
            abort_unless($visit->refresh()->isFinished(), 422, __('ui.vs_not_finished'));

            $visit->update(['status' => 'open', 'finished_at' => null, 'finished_by' => null, 'reopened_services' => $visit->billableServices()]);
        });

        Audit::record('visit.reopened', "Visit of {$visit->patient->code} reopened", $visit);

        return back()->with('success', __('ui.vs_reopened'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function clinical(): void
    {
        abort_unless(Navigation::can(auth()->user(), 'clinical'), 403, __('errors.forbidden'));
    }

    /** A visit of another branch is read, not changed. A doctor who moved still finishes the visits they had open, and reopens none. */
    private function mine(Visit $visit): bool
    {
        return Branches::allows($visit->branch_id) || (! $visit->isFinished() && $visit->doctor_id === auth()->id());
    }

    /** Clinical permission, a visit of this person's branch, and it must still be open. */
    private function editable(Visit $visit): void
    {
        $this->clinical();
        abort_unless($this->mine($visit), 403, __('ui.vs_other_branch'));
        abort_if($visit->isFinished(), 422, __('ui.vs_is_finished'));
    }

    /** Which prescribed drugs clash with the patient's recorded allergies: [rowIndex => [{type, word}]]. */
    private function alerts(Patient $patient, array $drugs): array
    {
        $out = [];

        foreach (array_values($drugs) as $i => $drug) {
            if ($clash = AllergyCheck::clashes($patient->allergies, (string) $drug)) {
                $out[$i] = $clash;
            }
        }

        return $out;
    }

    private function rxRows($rows): array
    {
        return $rows->map(fn (VisitPrescription $r) => ['drug' => $r->drug, 'dose' => $r->dose, 'frequency' => $r->frequency, 'duration' => $r->duration])->values()->all();
    }

    /** The tests ordered in this visit, each with how far the lab or radiology has got (and where to look at it, if this person may). */
    private function orderRows(Visit $visit): array
    {
        $byOrder = Investigation::query()->where('visit_id', $visit->id)->get()->keyBy('visit_order_id');
        $user    = auth()->user();

        return $visit->orders->map(function (VisitOrder $o) use ($byOrder, $user) {
            $inv = $byOrder->get($o->id);

            return [
                'service_id' => $o->service_id, 'kind' => $o->kind, 'name' => $o->name, 'name_ar' => $o->name_ar,
                'investigation_id' => $inv?->id, 'number' => $inv?->number, 'status' => $inv?->status,
                'locked' => $inv ? $inv->status !== InvestigationFlow::first($inv->kind) : false,
                'can_open' => $inv ? Navigation::allows($user, $o->kind === 'rad' ? 'radiology' : 'lab') : false,
            ];
        })->values()->all();
    }

    /** The rows of a prescription by drug: the name and which row of that name it is, because a taper has the same drug twice. The page makes the same names. */
    private function byDrug(array $rows): array
    {
        $out  = [];
        $seen = [];

        foreach ($rows as $row) {
            $name = Str::trim($row['drug']);
            $n    = $seen[$name] = ($seen[$name] ?? 0) + 1;
            $out["{$name}#{$n}"] = $row;
        }

        return $out;
    }

    /** What a box held, as the database would keep it. */
    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function serviceRows($rows): array
    {
        return $rows->map(fn (VisitService $s) => [
            'service_id' => $s->service_id, 'name' => $s->name, 'name_ar' => $s->name_ar, 'quantity' => $s->quantity,
            'unit_price' => (float) $s->unit_price, 'total' => $s->lineTotal(),
        ])->values()->all();
    }

    private function vitalsRow(?VisitVital $v, Patient $patient): ?array
    {
        if (! $v) {
            return null;
        }

        $age = $patient->age;
        $bmi = $v->bmi();

        return [
            'bp_systolic' => $v->bp_systolic, 'bp_diastolic' => $v->bp_diastolic, 'pulse' => $v->pulse,
            'temperature' => $v->temperature === null ? null : (float) $v->temperature, 'spo2' => $v->spo2,
            'weight' => $v->weight === null ? null : (float) $v->weight, 'height' => $v->height, 'bmi' => $bmi,
            'by' => $v->takenBy?->name, 'at' => $v->taken_at?->format('H:i'),
            'flags' => [
                'bp'          => Vitals::flag('bp', [$v->bp_systolic, $v->bp_diastolic], $age),
                'pulse'       => Vitals::flag('pulse', $v->pulse, $age),
                'temperature' => Vitals::flag('temperature', $v->temperature === null ? null : (float) $v->temperature, $age),
                'spo2'        => Vitals::flag('spo2', $v->spo2, $age),
                'bmi'         => Vitals::flag('bmi', $bmi, $age),
            ],
        ];
    }
}

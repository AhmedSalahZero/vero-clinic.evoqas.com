<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Investigation;
use App\Models\InvestigationFile;
use App\Models\InvestigationResult;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServiceResultField;
use App\Models\Supplier;
use App\Services\Audit;
use App\Services\InvestigationService;
use App\Support\Branches;
use App\Support\InvestigationFlow;
use App\Support\Navigation;
use App\Support\OneAtATime;
use App\Support\ResultFlags;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laboratory and radiology: the worklist, one request (type the results / write the report), the printed report,
 * and the clinic's own list of tests with their normal ranges.
 *
 * Two menu entries (Laboratory, Radiology) share this controller; `kind` is `lab` or `rad`. Opening a list needs the
 * menu entry; opening one request needs the entry of ITS kind; typing and releasing needs one of the working roles
 * (InvestigationFlow::WRITERS); the nurse may take the sample or start the scan.
 */
class InvestigationController extends Controller
{
    private const MODULE = ['lab' => 'lab', 'rad' => 'radiology'];

    // ── the worklist ────────────────────────────────────────────────────

    public function index(Request $request, string $kind): Response
    {
        $user   = auth()->user();
        $branch = Branches::current();
        $q      = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $steps  = InvestigationFlow::statuses($kind);

        $base = Investigation::query()->where('kind', $kind)->when($branch, fn ($b) => $b->where('branch_id', $branch));

        $counts = (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $rows = (clone $base)->with(['patient:id,code,name,name_ar', 'orderedBy:id,name'])
            ->when(in_array($status, $steps, true), fn ($b) => $b->where('status', $status))
            ->when($status === 'abnormal', fn ($b) => $b->where('has_abnormal', true))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('number', 'like', "%{$q}%")->orWhere('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")
                ->orWhereHas('patient', fn ($p) => $p->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%"))))
            ->orderByRaw('case when status = ? then 1 else 0 end', [InvestigationFlow::last($kind)])   // unfinished work first
            ->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (Investigation $i) => $this->row($i));

        $last = InvestigationFlow::last($kind);
        $week = (clone $base)->where('status', $last)->where('released_at', '>=', now()->subDays(7))->get(['requested_at', 'released_at']);
        $avg  = $week->isEmpty() ? null : round($week->avg(fn ($i) => $i->requested_at->diffInMinutes($i->released_at, true)) / 60, 1);

        return Inertia::render('Investigations/Index', [
            'kind'    => $kind,
            'rows'    => $rows,
            'filters' => ['q' => $q, 'status' => $status],
            'steps'   => $steps,
            'counts'  => ['all' => (int) $counts->sum(), 'abnormal' => (clone $base)->where('has_abnormal', true)->count()] + collect($steps)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
            'tiles'   => [
                'today'    => (clone $base)->whereDate('requested_at', today())->count(),
                'waiting'  => (int) ($counts[InvestigationFlow::first($kind)] ?? 0),
                'working'  => (int) ($counts[InvestigationFlow::middle($kind)] ?? 0),
                'turnaround_hours' => $avg,
            ],
            'tests'   => Service::query()->where('category', $kind)->where('is_active', true)->orderBy('seq')->get(['id', 'code', 'name', 'name_ar'])->all(),
            'can_write' => InvestigationFlow::mayWrite($user->role),
            'can_start' => InvestigationFlow::mayStart($user->role),
            'can_edit_tests' => $kind === 'lab' && InvestigationFlow::mayEditTests($user->role),
            'base'    => $kind === 'lab' ? '/lab' : '/radiology',
        ]);
    }

    /** Patients to pick from when the lab adds a request for someone who walked in. */
    public function patients(Request $request, string $kind): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return response()->json(['patients' => []]);
        }

        $digits = Patient::phoneInSearch($q);

        $found = Patient::query()->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")
            ->when($digits, fn ($b) => $b->orWhere('phone_normal', 'like', "%{$digits}%")))
            ->orderByDesc('id')->limit(8)->get(['id', 'code', 'name', 'name_ar', 'phone']);

        return response()->json(['patients' => $found->map(fn (Patient $p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'name_ar' => $p->name_ar, 'phone' => $p->phone])->values()]);
    }

    /** The lab adds a request for a patient who walked in (no visit). */
    public function store(Request $request, string $kind): RedirectResponse
    {
        abort_unless(InvestigationFlow::mayStart(auth()->user()->role), 403, __('errors.forbidden'));

        $data = $request->validate([
            'patient_id' => ['required', 'integer', Rule::exists('patients', 'id')->where('company_id', auth()->user()->company_id)],
            'service_id' => ['required', 'integer', Rule::exists('services', 'id')->where('company_id', auth()->user()->company_id)->where('category', $kind)->where('is_active', true)],
        ]);

        $inv = InvestigationService::walkIn(auth()->user(), Patient::query()->findOrFail($data['patient_id']), Service::query()->findOrFail($data['service_id']));

        Audit::record('investigation.requested', "Added {$inv->number} {$inv->name}", $inv, ['number' => $inv->number]);

        return redirect("/investigations/{$inv->id}")->with('success', __('ui.lx_added', ['number' => $inv->number]));
    }

    // ── one request ─────────────────────────────────────────────────────

    public function show(Investigation $investigation): Response
    {
        $this->gate($investigation);
        $user = auth()->user();
        $mine = Branches::allows($investigation->branch_id);

        if ($mine) {
            InvestigationService::ensureResults($investigation);
        }
        $investigation->load(['patient', 'orderedBy:id,name', 'startedBy:id,name', 'releasedBy:id,name', 'supplier:id,name,name_ar', 'bill:id,number,status,branch_id', 'results', 'files', 'visit:id,visit_date']);

        $open = $investigation->isOpen();

        return Inertia::render('Investigations/Show', [
            'inv'      => $this->detail($investigation),
            'previous' => $this->previous($investigation),
            'suppliers' => $mine && $open && InvestigationFlow::mayWrite($user->role)
                ? Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_ar'])->all() : [],
            'steps'    => InvestigationFlow::statuses($investigation->kind),
            'can_start'  => $mine && $open && $investigation->status === InvestigationFlow::first($investigation->kind) && InvestigationFlow::mayStart($user->role),
            'can_write'  => $mine && $open && InvestigationFlow::mayWrite($user->role),
            'can_reopen' => $mine && $investigation->isFinished() && InvestigationFlow::mayWrite($user->role),
            'can_delete' => $mine && $investigation->visit_id === null && $investigation->status === InvestigationFlow::first($investigation->kind) && InvestigationFlow::mayWrite($user->role),
            'can_invoices' => Navigation::allows($user, 'invoices'),
            'branch'   => $mine ? null : Branch::query()->whereKey($investigation->branch_id)->first(['name', 'name_ar']),
            'base'     => $investigation->kind === 'lab' ? '/lab' : '/radiology',
        ]);
    }

    /** Take the sample / start the scan. */
    public function start(Investigation $investigation): RedirectResponse
    {
        $this->gate($investigation);
        abort_unless(InvestigationFlow::mayStart(auth()->user()->role), 403, __('errors.forbidden'));
        Branches::assertAllows($investigation->branch_id);

        InvestigationService::start($investigation, auth()->user());
        Audit::record('investigation.started', "Started {$investigation->number}", $investigation, ['number' => $investigation->number]);

        return back()->with('success', __($investigation->kind === 'lab' ? 'ui.lx_sample_taken' : 'ui.lx_scan_started'));
    }

    /** Save what was typed so far (results or report, comment, outside lab). */
    public function save(Request $request, Investigation $investigation): RedirectResponse
    {
        $this->write($investigation);
        OneAtATime::run($investigation->company_id, fn () => $this->persist($request, $investigation->refresh()));

        return back()->with('success', __('ui.lx_saved'));
    }

    /** Save and finish: the lab result is released / the scan report is signed. */
    public function release(Request $request, Investigation $investigation): RedirectResponse
    {
        $this->write($investigation);

        // what was typed is kept even when the release is refused (for example a missing result)
        $refused = OneAtATime::run($investigation->company_id, function () use ($request, $investigation) {
            $this->persist($request, $investigation->refresh());

            try {
                InvestigationService::release($investigation->refresh(), auth()->user());
            } catch (ValidationException $e) {
                return $e;
            }

            return null;
        });

        if ($refused) {
            throw $refused;
        }

        Audit::record('investigation.released', "Released {$investigation->number} {$investigation->name}", $investigation, ['number' => $investigation->number, 'outside' => (bool) $investigation->external]);

        return redirect("/investigations/{$investigation->id}")->with('success', __($investigation->kind === 'lab' ? 'ui.lx_released' : 'ui.lx_signed'));
    }

    /** Correct a finished request: it goes back to the middle step. */
    public function reopen(Investigation $investigation): RedirectResponse
    {
        $this->write($investigation);
        InvestigationService::reopen($investigation);
        Audit::record('investigation.reopened', "Reopened {$investigation->number} for correction", $investigation, ['number' => $investigation->number]);

        return back()->with('success', __('ui.lx_reopened'));
    }

    /** A walk-in request nobody has started can be removed. */
    public function destroy(Investigation $investigation): RedirectResponse
    {
        $this->write($investigation);
        $base = $investigation->kind === 'lab' ? '/lab' : '/radiology';

        OneAtATime::run($investigation->company_id, function () use ($investigation) {
            $investigation->refresh();
            abort_unless($investigation->visit_id === null && $investigation->status === InvestigationFlow::first($investigation->kind), 422, __('ui.lx_cannot_remove'));
            InvestigationService::deleteRecord($investigation);
        });
        Audit::record('investigation.removed', "Removed {$investigation->number}", null, ['number' => $investigation->number]);

        return redirect($base)->with('success', __('ui.lx_removed'));
    }

    // ── files ───────────────────────────────────────────────────────────

    public function storeFile(Request $request, Investigation $investigation): RedirectResponse
    {
        $this->write($investigation);
        abort_unless($investigation->isOpen(), 422, __('ui.lx_is_finished'));

        $request->validate(['file' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,webp', \App\Support\UploadRules::pdfImages()]]);
        abort_if($investigation->files()->count() >= 20, 422, __('ui.lx_too_many_files'));

        $file = $request->file('file');
        $path = $file->store("companies/{$investigation->company_id}/investigations/{$investigation->id}", 'local');

        InvestigationFile::create([
            'company_id' => $investigation->company_id, 'investigation_id' => $investigation->id, 'name' => $file->getClientOriginalName(),
            'path' => $path, 'mime' => $file->getClientMimeType(), 'size' => $file->getSize(), 'uploaded_by' => auth()->id(),
        ]);

        Audit::record('investigation.file_added', "Attached a file to {$investigation->number}", $investigation, ['name' => $file->getClientOriginalName()]);

        return back()->with('success', __('ui.lx_file_added'));
    }

    public function downloadFile(Investigation $investigation, InvestigationFile $file): StreamedResponse
    {
        $this->gate($investigation);
        abort_unless($file->investigation_id === $investigation->id, 404);
        abort_unless(Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->download($file->path, $file->name);
    }

    public function destroyFile(Investigation $investigation, InvestigationFile $file): RedirectResponse
    {
        $this->write($investigation);
        abort_unless($investigation->isOpen(), 422, __('ui.lx_is_finished'));
        abort_unless($file->investigation_id === $investigation->id, 404);

        abort_unless(InvestigationFile::query()->whereKey($file->id)->delete(), 404);     // two presses at once: only one removes it
        Storage::disk('local')->delete($file->path);
        Audit::record('investigation.file_removed', "Removed a file from {$investigation->number}", $investigation, ['name' => $file->name]);

        return back()->with('success', __('ui.lx_file_removed'));
    }

    // ── the printed report ──────────────────────────────────────────────

    public function report(Investigation $investigation): Response
    {
        $this->gate($investigation);
        abort_unless($investigation->isFinished(), 404);

        $investigation->load(['patient', 'orderedBy:id,name', 'releasedBy:id,name', 'results']);
        $company = auth()->user()->company;
        Audit::record('investigation.printed', "Opened the report {$investigation->number}", $investigation, ['number' => $investigation->number]);

        return Inertia::render('Investigations/Report', [
            'inv'    => $this->detail($investigation),
            'clinic' => ['name' => $company->name, 'name_ar' => $company->name_ar, 'phone' => $company->phone, 'tax_number' => $company->tax_number],
        ]);
    }

    // ── the clinic's own list of tests and their normal ranges ──────────

    public function tests(): Response
    {
        $this->editTests();

        $fields = ServiceResultField::query()->orderBy('sort')->orderBy('id')->get()->groupBy('service_id');

        return Inertia::render('Investigations/Tests', [
            'tests' => Service::query()->where('category', 'lab')->orderBy('seq')->get(['id', 'code', 'name', 'name_ar', 'is_active'])->map(fn (Service $s) => [
                'id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'name_ar' => $s->name_ar, 'is_active' => $s->is_active,
                'fields' => ($fields[$s->id] ?? collect())->map(fn (ServiceResultField $f) => [
                    'name' => $f->name, 'name_ar' => $f->name_ar, 'unit' => $f->unit, 'ref_low' => $f->ref_low, 'ref_high' => $f->ref_high,
                ])->values()->all(),
            ])->values()->all(),
        ]);
    }

    public function saveTest(Request $request, Service $service): RedirectResponse
    {
        $this->editTests();
        abort_unless($service->category === 'lab', 404);

        $data = $request->validate([
            'fields'              => ['present', 'array', 'max:40'],
            'fields.*.name'       => ['required', 'string', 'max:120'],
            'fields.*.name_ar'    => ['nullable', 'string', 'max:120'],
            'fields.*.unit'       => ['nullable', 'string', 'max:30'],
            'fields.*.ref_low'    => ['nullable', 'numeric', 'between:-999999999,999999999'],
            'fields.*.ref_high'   => ['nullable', 'numeric', 'between:-999999999,999999999'],
        ]);

        foreach ($data['fields'] as $i => $f) {
            if (isset($f['ref_low'], $f['ref_high']) && $f['ref_low'] !== '' && $f['ref_high'] !== '' && (float) $f['ref_low'] > (float) $f['ref_high']) {
                throw ValidationException::withMessages(["fields.{$i}.ref_high" => __('ui.lx_range_order')]);
            }
        }

        DB::transaction(function () use ($service, $data) {
            ServiceResultField::query()->where('service_id', $service->id)->delete();

            foreach (array_values($data['fields']) as $i => $f) {
                ServiceResultField::create([
                    'company_id' => $service->company_id, 'service_id' => $service->id, 'sort' => $i,
                    'name' => trim($f['name']), 'name_ar' => ($f['name_ar'] ?? '') !== '' ? trim($f['name_ar']) : null, 'unit' => ($f['unit'] ?? '') !== '' ? trim($f['unit']) : null,
                    'ref_low' => ($f['ref_low'] ?? '') !== '' ? (float) $f['ref_low'] : null, 'ref_high' => ($f['ref_high'] ?? '') !== '' ? (float) $f['ref_high'] : null,
                ]);
            }
        });

        Audit::record('lab.test_saved', "Updated the values of {$service->code} {$service->name}", $service, ['fields' => count($data['fields'])]);

        return back()->with('success', __('ui.lx_test_saved', ['name' => $service->name]));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** Who may open this request: the menu entry of its kind, and for a request of another branch the clinical record too. */
    private function gate(Investigation $inv): void
    {
        $user = auth()->user();

        abort_unless(Navigation::allows($user, self::MODULE[$inv->kind] ?? '-'), 403, __('errors.forbidden'));
        abort_unless(Branches::allows($inv->branch_id) || Navigation::can($user, 'clinical'), 403, __('errors.forbidden'));
    }

    /** Who may type, attach, release or correct. */
    private function write(Investigation $inv): void
    {
        $this->gate($inv);
        abort_unless(InvestigationFlow::mayWrite(auth()->user()->role), 403, __('errors.forbidden'));
        Branches::assertAllows($inv->branch_id);
    }

    private function editTests(): void
    {
        abort_unless(Navigation::allows(auth()->user(), 'lab') && InvestigationFlow::mayEditTests(auth()->user()->role), 403, __('errors.forbidden'));
    }

    private function persist(Request $request, Investigation $inv): void
    {
        $data = $request->validate([
            'values'        => ['nullable', 'array', 'max:60'],
            'values.*'      => ['nullable', 'string', 'max:160'],
            'comment'       => ['nullable', 'string', 'max:2000'],
            'findings'      => ['nullable', 'string', 'max:10000'],
            'impression'    => ['nullable', 'string', 'max:5000'],
            'external'      => ['nullable', 'boolean'],
            'supplier_id'   => ['nullable', 'integer'],
            'external_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'external_ref'  => ['nullable', 'string', 'max:60'],
            'was'           => ['nullable', 'array'],
        ]);
        $was = $request->has('was') ? (array) $request->input('was') : null;

        $billed = $inv->liveBill();
        if ($inv->supplier_bill_id && ! $billed) {
            $inv->update(['supplier_bill_id' => null, 'external_cost' => null]);       // its bill was cancelled: the cost is typed again, never taken from it
        }

        // a bill already made for the outside lab cannot be changed from here
        if (! $billed && ($was === null || array_key_exists('outside', $was))) {
            InvestigationService::saveOutside($inv, [
                'external' => (bool) ($data['external'] ?? false), 'supplier_id' => $data['supplier_id'] ?? null,
                'external_cost' => $data['external_cost'] ?? null, 'external_ref' => $data['external_ref'] ?? null,
            ]);
        }

        InvestigationService::saveWork($inv->refresh(), $data['values'] ?? [], $data['comment'] ?? null, $data['findings'] ?? null, $data['impression'] ?? null, $was);
    }

    private function row(Investigation $i): array
    {
        return [
            'id' => $i->id, 'number' => $i->number, 'status' => $i->status, 'kind' => $i->kind, 'name' => $i->name, 'name_ar' => $i->name_ar,
            'requested_at' => $i->requested_at->toIso8601String(), 'requested' => $i->requested_at->format('H:i'), 'requested_date' => $i->requested_at->toDateString(),
            'patient' => ['id' => $i->patient_id, 'code' => $i->patient?->code, 'name' => $i->patient?->name, 'name_ar' => $i->patient?->name_ar],
            'ordered_by' => $i->orderedBy?->name, 'external' => (bool) $i->external, 'has_abnormal' => (bool) $i->has_abnormal, 'from_visit' => $i->visit_id !== null,
        ];
    }

    private function detail(Investigation $i): array
    {
        $again = $i->bill?->status === 'cancelled' && $i->isOpen();       // the cost of a cancelled bill is not offered for the next one

        return $this->row($i) + [
            'visit_id' => $i->visit_id, 'visit_date' => $i->visit?->visit_date?->toDateString(),
            'started_at' => $i->started_at?->format('Y-m-d H:i'), 'started_by' => $i->startedBy?->name,
            'released_at' => $i->released_at?->format('Y-m-d H:i'), 'released_by' => $i->releasedBy?->name,
            'findings' => $i->findings, 'impression' => $i->impression, 'comment' => $i->comment,
            'external_cost' => $i->external_cost === null || $again ? null : (float) $i->external_cost, 'external_ref' => $i->external_ref,
            'supplier' => $i->supplier ? ['id' => $i->supplier->id, 'name' => $i->supplier->name, 'name_ar' => $i->supplier->name_ar] : null,
            'bill' => Branches::canSee($i->bill) ? ['id' => $i->bill->id, 'number' => $i->bill->number, 'cancelled' => $i->bill->status === 'cancelled'] : null,
            'charged_at' => $i->charged_at?->toDateString(),
            'invoice' => $i->invoice_id && ($inv = \App\Models\Invoice::query()->inMyBranch()->find($i->invoice_id)) ? ['id' => $inv->id, 'number' => $inv->number, 'status' => $inv->status] : null,
            'patient_full' => $i->patient ? ['gender' => $i->patient->gender, 'age' => $i->patient->age, 'age_in' => $i->patient->ageIn(), 'allergies' => $i->patient->allergies] : null,
            'results' => $i->results->map(fn (InvestigationResult $r) => [
                'id' => $r->id, 'name' => $r->name, 'name_ar' => $r->name_ar, 'unit' => $r->unit, 'ref_low' => $r->ref_low, 'ref_high' => $r->ref_high,
                'range' => ResultFlags::range($r->ref_low, $r->ref_high), 'value' => $r->value, 'flag' => $r->flag,
            ])->values()->all(),
            'files' => $i->files->map(fn (InvestigationFile $f) => ['id' => $f->id, 'name' => $f->name, 'size' => $f->size, 'mime' => $f->mime])->values()->all(),
        ];
    }

    /** What this patient's last finished result of the same test said (value by name), so the technician and doctor can compare. */
    private function previous(Investigation $i): ?array
    {
        if ($i->kind !== 'lab' || ! $i->service_id) {
            return null;
        }

        $before = Investigation::query()->where('patient_id', $i->patient_id)->where('service_id', $i->service_id)->where('status', InvestigationFlow::last('lab'))
            ->whereKeyNot($i->id)->orderByDesc('released_at')->first();

        if (! $before) {
            return null;
        }

        return [
            'number' => $before->number, 'date' => $before->released_at?->toDateString(),
            'values' => InvestigationResult::query()->where('investigation_id', $before->id)->whereNotNull('value')->get(['name', 'value'])->pluck('value', 'name')->all(),
        ];
    }
}

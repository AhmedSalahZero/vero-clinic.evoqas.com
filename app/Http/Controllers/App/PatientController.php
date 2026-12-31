<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\PatientPayer;
use App\Models\Visit;
use App\Models\PatientPackage;
use App\Rules\Day;
use App\Services\PatientCredit;
use App\Services\PaymentService;
use App\Models\VisitVital;
use App\Services\Audit;
use App\Services\PatientPayerService;
use App\Support\Branches;
use App\Support\Impersonation;
use App\Support\ImportValues;
use App\Support\Navigation;
use App\Support\OneAtATime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Patients: the list, registration (with a live duplicate check), the profile and its documents.
 *
 * Who sees what:
 *   · everyone who may open Patients sees the demographics (name, phone, payer …);
 *   · only people with the "Clinical record" permission see or change allergies, conditions,
 *     history, the visit timeline and documents. Opening a patient is written to the activity
 *     record (once per person, patient and day).
 *
 * Two people may have the same file open: the form says which boxes were changed on it (`was`: what each held before), and only those are written.
 */
class PatientController extends Controller
{
    /** What the window kept from an insurer it no longer shows is not looked at. */
    private const INSURED = 'exclude_unless:payer_type,insurance,corporate';

    private const CLINICAL_FIELDS = ['blood_group', 'allergies', 'no_known_allergies', 'chronic_conditions', 'surgeries', 'family_history'];

    /** The boxes where the later person does not simply win: what somebody else wrote meanwhile is shown first. */
    private const WRITTEN = ['name', 'name_ar', 'date_of_birth', 'phone', 'email', 'national_id', 'address', 'blood_group', 'allergies', 'chronic_conditions', 'surgeries', 'family_history', 'emergency_contact', 'emergency_details'];

    public function index(Request $request): Response
    {
        $user     = auth()->user();
        $clinical = Navigation::can($user, 'clinical');
        $branch   = Branches::current();

        $q     = trim((string) $request->query('q', ''));
        $payer = (string) $request->query('payer', '');

        $base = Patient::query()->when($branch, fn ($b) => $b->where('branch_id', $branch));

        $byPayer = (clone $base)->selectRaw('payer_type, count(*) as n')->groupBy('payer_type')->pluck('n', 'payer_type');

        // the list is the branch's own patients; a search finds everyone, because the patient file is shared by the branches
        $everywhere = Branches::pinned() !== null && $q !== '';
        $names      = $everywhere ? $this->branchNames() : null;

        $patients = ($everywhere ? Patient::query() : (clone $base))->with('insurer:id,name,name_ar')
            ->withCount(['visits as visits_count' => fn ($q) => $q->where('status', 'finished')])
            ->withMax(['visits as last_visit' => fn ($q) => $q->where('status', 'finished')], 'visit_date')
            ->when(in_array($payer, Patient::PAYERS, true), fn ($b) => $b->where('payer_type', $payer))
            ->when($q !== '', function ($b) use ($q) {
                $digits = Patient::phoneInSearch($q);
                $b->where(function ($w) use ($q, $digits) {
                    $w->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")
                      ->orWhere('code', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")
                      ->orWhere('national_id', 'like', "%{$q}%");
                    if ($digits) {
                        $w->orWhere('phone_normal', 'like', "%{$digits}%");
                    }
                });
            })
            ->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (Patient $p) => $this->row($p) + ['elsewhere' => $names && $p->branch_id !== Branches::pinned() ? ($names[$p->branch_id] ?? ['name' => null, 'name_ar' => null]) : null]);

        return Inertia::render('Patients/Index', [
            'patients' => $patients,
            'filters'  => ['q' => $q, 'payer' => $payer],
            'counts'   => [
                'all'       => (int) $byPayer->sum(),
                'cash'      => (int) ($byPayer['cash'] ?? 0),
                'insurance' => (int) ($byPayer['insurance'] ?? 0),
                'corporate' => (int) ($byPayer['corporate'] ?? 0),
            ],
            'tiles' => [
                'total'    => (int) $byPayer->sum(),
                'new'      => (clone $base)->where('created_at', '>=', now()->startOfMonth())->count(),
                'insured'  => (int) (($byPayer['insurance'] ?? 0) + ($byPayer['corporate'] ?? 0)),
                // Allergy alerts are clinical information.
                'allergy'  => $clinical ? (clone $base)->whereNotNull('allergies')->where('allergies', '!=', '')->count() : null,
            ],
            'insurance_on' => (bool) auth()->user()->company->hasFeature('insurance'),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(Patient $patient): Response
    {
        return $this->form($patient);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = auth()->user();
        $data = $this->validated($request);

        $patient = DB::transaction(function () use ($data, $user) {
            [$seq, $code] = Patient::nextNumber($user->company_id);

            return Patient::create($data + [
                'company_id' => $user->company_id,
                'branch_id'  => Branches::current() ?: $user->branch_id,
                'seq'        => $seq,
                'code'       => $code,
                'created_by' => $user->id,
            ]);
        });

        PatientPayerService::open($patient, $data, $user);

        Audit::record('patient.created', "Registered patient {$patient->code}", $patient, ['code' => $patient->code]);

        // "Save and book" / "Save and check in" only exist once those screens do.
        $after = (string) $request->input('after', 'save');
        if ($after === 'book' && Route::has('appointments.index')) {
            return redirect()->route('appointments.index', ['patient' => $patient->id])->with('success', __('ui.pt_created', ['code' => $patient->code]));
        }
        if ($after === 'checkin' && Route::has('queue.index')) {
            return redirect()->route('queue.index', ['checkin' => $patient->id])->with('success', __('ui.pt_created', ['code' => $patient->code]));
        }

        return redirect()->route('patients.show', $patient)->with('success', __('ui.pt_created', ['code' => $patient->code]));
    }

    public function update(Request $request, Patient $patient): RedirectResponse
    {
        $data = $this->validated($request, $patient);
        $was  = $request->has('was') ? (array) $request->input('was') : null;

        $changed = OneAtATime::run($patient->company_id, function () use ($patient, $data, $was) {
            $patient->refresh();

            if ($was !== null) {
                $data = $this->changedHere($patient, $data, $was);
            }

            $patient->fill($data);
            if (filled($patient->allergies)) {
                $patient->no_known_allergies = false;
            }
            $changed = array_keys($patient->getDirty());
            $patient->save();

            return $changed;
        });

        if ($changed) {
            Audit::record('patient.updated', "Updated patient {$patient->code} (".implode(', ', $changed).')', $patient, ['changed' => $changed]);
        }

        return redirect()->route('patients.show', $patient)->with('success', __('ui.pt_saved'));
    }

    public function show(Request $request, Patient $patient): Response
    {
        $user     = auth()->user();
        $clinical = Navigation::can($user, 'clinical');

        $this->recordView($patient);

        // for somebody pinned to one branch: the branch of a record that is not theirs (null when it is)
        $pinned    = Branches::pinned() !== null;
        $names     = $pinned ? $this->branchNames() : [];
        $elsewhere = fn (?int $branchId) => Branches::allows($branchId) ? null : ($names[$branchId] ?? null);

        $tabs = $clinical ? ['ov', 'tl', 'mh', 'bill', 'doc'] : ['ov', 'bill'];
        $tab  = in_array($request->query('tab'), $tabs, true) ? $request->query('tab') : 'ov';

        return Inertia::render('Patients/Show', [
            'patient'     => $this->profile($patient, $clinical),
            'tabs'        => $tabs,
            'tab'         => $tab,
            'can_clinical' => $clinical,
            'insurance_on' => (bool) $user->company->hasFeature('insurance'),
            'can_change_payer' => $user->company->hasFeature('insurance') && Navigation::can($user, 'payer'),
            'payers'      => $this->payerHistory($patient),
            'insurers'    => $user->company->hasFeature('insurance') ? $this->insurerList() : [],
            'can_book'    => Navigation::allows($user, 'appointments'),
            'can_invoices' => Navigation::allows($user, 'invoices'),
            'packages'    => Navigation::allows($user, 'packages')
                ? PatientPackage::query()->where('patient_id', $patient->id)->orderByDesc('id')->limit(30)->get()->map(fn (PatientPackage $p) => [
                    'id' => $p->id, 'number' => $p->number, 'name' => $p->name, 'name_ar' => $p->name_ar, 'used' => $p->sessions_used, 'total' => $p->sessions_total, 'status' => $p->status, 'elsewhere' => $elsewhere($p->branch_id),
                ])->values() : [],
            'credit'      => Navigation::allows($user, 'invoices') ? [
                'balance' => PatientCredit::balance($patient->id), 'sources' => PatientCredit::sources($patient->id), 'can_receive' => Navigation::allows($user, 'cashier'), 'has_shift' => PaymentService::openShiftOf($user) !== null,
                'currencies' => ['main' => $user->company->currency, 'extra' => array_values((array) $user->company->setting('extra_currencies')), 'rates' => (object) (array) $user->company->setting('currency_rates')],
            ] : null,
            'show_due'    => $pinned,   // what is left on each invoice: whoever takes money for another branch has to know how much
            'invoices'    => Navigation::allows($user, 'invoices')
                ? Invoice::query()->where('patient_id', $patient->id)->orderByDesc('invoice_date')->orderByDesc('id')->limit(50)->get()->map(fn (Invoice $i) => [
                    'id' => $i->id, 'number' => $i->number, 'date' => $i->invoice_date->toDateString(), 'status' => $i->status, 'total' => (float) $i->total,
                    'patient_share' => (float) $i->patient_share, 'insurer_share' => (float) $i->insurer_share, 'currency' => $i->currency,
                    'due' => $pinned && $i->isIssued() ? $i->due() : null, 'elsewhere' => $elsewhere($i->branch_id),
                ])->values() : [],
            'upcoming'    => Appointment::query()->with(['doctor:id,name', 'service:id,name,name_ar'])
                ->where('patient_id', $patient->id)->whereIn('status', ['booked', 'arrived'])->where('ends_at', '>=', now())
                ->orderBy('starts_at')->limit(3)->get()->map(fn (Appointment $a) => [
                    'id' => $a->id, 'date' => $a->starts_at->toDateString(), 'time' => $a->starts_at->format('H:i'), 'duration' => $a->duration_minutes,
                    'status' => $a->status, 'doctor' => $a->doctor?->name, 'service' => $a->service ? ['name' => $a->service->name, 'name_ar' => $a->service->name_ar] : null,
                    'elsewhere' => $elsewhere($a->branch_id),
                ])->values(),
            'summary'     => [
                'visits' => Visit::query()->where('patient_id', $patient->id)->where('status', 'finished')->count(),
                'last_visit' => Visit::query()->where('patient_id', $patient->id)->where('status', 'finished')->max('visit_date'),
            ],
            'tests'       => $clinical ? \App\Models\Investigation::query()->where('patient_id', $patient->id)->orderByDesc('id')->limit(15)->get()->map(fn (\App\Models\Investigation $i) => [
                'id' => $i->id, 'number' => $i->number, 'kind' => $i->kind, 'name' => $i->name, 'name_ar' => $i->name_ar, 'status' => $i->status, 'date' => $i->requested_at->toDateString(),
                'abnormal' => (bool) $i->has_abnormal, 'can_open' => Navigation::allows($user, $i->kind === 'rad' ? 'radiology' : 'lab'), 'elsewhere' => $elsewhere($i->branch_id),
            ])->values() : [],
            'history'     => $clinical ? $this->history($patient, $elsewhere) : null,
            'documents'   => $clinical ? $patient->documents->map(fn (PatientDocument $d) => [
                'id' => $d->id, 'name' => $d->name, 'size' => (int) $d->size, 'mime' => $d->mime, 'date' => $d->created_at->toDateString(),
            ])->values() : [],
        ]);
    }

    /**
     * "Change payer": from a given day a different party pays (self-pay → insurance …). The previous
     * period is kept with its dates; the same day, or a ticked correction, fixes the current period instead.
     */
    public function changePayer(Request $request, Patient $patient): RedirectResponse
    {
        $user = auth()->user();
        abort_unless(Navigation::can($user, 'payer'), 403, __('errors.forbidden'));
        abort_unless($user->company->hasFeature('insurance'), 403, __('errors.forbidden'));

        $data = $request->validate([
            'payer_type'    => ['required', Rule::in(Patient::PAYERS)],
            'insurer_id'    => [self::INSURED, 'nullable', 'integer', $this->insurerRule($user->company_id, $request->input('payer_type')), Rule::requiredIf(fn () => in_array($request->input('payer_type'), ['insurance', 'corporate'], true))],
            'member_number' => [self::INSURED, 'nullable', 'string', 'max:60'],
            'card_expiry'   => [self::INSURED, 'nullable', 'date', new Day],
            'starts_on'     => ['required', 'date', new Day, 'before_or_equal:today'],
            'note'          => ['nullable', 'string', 'max:255'],
            'correction'    => ['nullable', 'boolean'],
        ]);
        foreach ($data as $k => $v) {
            if ($v === '') {
                $data[$k] = null;
            }
        }

        $data['insurer_name'] = ! empty($data['insurer_id']) ? Insurer::query()->whereKey($data['insurer_id'])->value('name') : null;

        $before = $patient->only(PatientPayerService::FIELDS);

        $result = PatientPayerService::change(
            $patient, $data, Carbon::parse($data['starts_on']), $user, $data['note'] ?? null, (bool) ($data['correction'] ?? false)
        );

        if ($result === 'unchanged') {
            return back()->withErrors(['payer_type' => __('ui.pt_payer_nothing')]);
        }

        Audit::record('patient.payer_changed', "Payer of {$patient->code}: {$before['payer_type']} → {$data['payer_type']} ({$result})", $patient, [
            'from' => $before['payer_type'], 'to' => $data['payer_type'], 'insurer' => $data['insurer_name'] ?? null,
            'starts_on' => $data['starts_on'], 'result' => $result,
        ]);

        return redirect()->route('patients.show', $patient)->with('success', __('ui.pt_payer_changed'));
    }

    // ── duplicate check (used live by the registration page) ────────────

    public function duplicates(Request $request): JsonResponse
    {
        $phone = Patient::normalizePhone($request->query('phone'));
        $nid   = trim((string) $request->query('national_id', ''));
        $name  = mb_strtolower(trim((string) $request->query('name', '')));
        $skip  = (int) $request->query('exclude', 0);

        $found = collect();

        $add = function ($query, string $reason) use ($found, $skip) {
            foreach ($query->when($skip, fn ($b) => $b->whereKeyNot($skip))->limit(3)->get() as $p) {
                if (! $found->has($p->id)) {
                    $found->put($p->id, [
                        'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'name_ar' => $p->name_ar,
                        'phone' => $p->phone, 'reason' => $reason, 'url' => route('patients.show', $p),
                    ]);
                }
            }
        };

        if ($phone && strlen($phone) >= 7) {
            $add(Patient::query()->where('phone_normal', $phone), 'phone');
        }
        if (strlen($nid) >= 5) {
            $add(Patient::query()->where('national_id', $nid), 'nid');
        }
        if (mb_strlen($name) >= 4) {
            $add(Patient::query()->where(fn ($w) => $w->whereRaw('lower(name) = ?', [$name])->orWhereRaw('lower(name_ar) = ?', [$name])), 'name');
        }

        return response()->json(['matches' => $found->values()->take(3)]);
    }

    // ── documents ───────────────────────────────────────────────────────

    public function storeDocument(Request $request, Patient $patient): RedirectResponse
    {
        $this->requireClinical();

        $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', \App\Support\UploadRules::documents()]]);

        $file = $request->file('file');
        $path = $file->store("companies/{$patient->company_id}/patients/{$patient->id}", 'local');

        PatientDocument::create([
            'company_id' => $patient->company_id, 'patient_id' => $patient->id,
            'name' => $file->getClientOriginalName(), 'path' => $path,
            'mime' => $file->getClientMimeType(), 'size' => $file->getSize(), 'uploaded_by' => auth()->id(),
        ]);

        Audit::record('patient.document_added', "Added a document to {$patient->code}", $patient, ['name' => $file->getClientOriginalName()]);

        return redirect()->route('patients.show', ['patient' => $patient, 'tab' => 'doc'])->with('success', __('ui.pt_doc_added'));
    }

    public function downloadDocument(Patient $patient, PatientDocument $document): StreamedResponse
    {
        $this->requireClinical();
        abort_unless($document->patient_id === $patient->id, 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->download($document->path, $document->name);
    }

    public function destroyDocument(Patient $patient, PatientDocument $document): RedirectResponse
    {
        $this->requireClinical();
        abort_unless($document->patient_id === $patient->id, 404);

        abort_unless(PatientDocument::query()->whereKey($document->id)->delete(), 404);   // two presses at once: only one removes it
        Storage::disk('local')->delete($document->path);

        Audit::record('patient.document_removed', "Removed a document of {$patient->code}", $patient, ['name' => $document->name]);

        return redirect()->route('patients.show', ['patient' => $patient, 'tab' => 'doc'])->with('success', __('ui.pt_doc_removed'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The visits of a patient, newest first: the timeline, the recent visits, the blood-pressure trend and recent medicines. */
    private function history(Patient $patient, \Closure $elsewhere): array
    {
        $visits = Visit::query()->with(['doctor:id,name', 'diagnoses', 'prescriptions', 'vitals', 'services'])
            ->where('patient_id', $patient->id)->orderByDesc('visit_date')->orderByDesc('id')->limit(60)->get();

        $rows = $visits->map(fn (Visit $v) => [
            'id' => $v->id, 'date' => $v->visit_date->toDateString(), 'status' => $v->status, 'doctor' => $v->doctor?->name,
            'complaint' => $v->chief_complaint, 'plan' => $v->plan, 'follow_up_days' => $v->follow_up_days, 'sick_leave_days' => $v->sick_leave_days,
            'diagnoses' => $v->diagnoses->pluck('name')->values()->all(),
            'drugs' => $v->prescriptions->pluck('drug')->values()->all(),
            'services' => $v->services->count(),
            'bp' => $v->vitals && $v->vitals->bp_systolic ? $v->vitals->bp_systolic.'/'.$v->vitals->bp_diastolic : null,
            'elsewhere' => $elsewhere($v->branch_id),
        ])->values()->all();

        $trend = VisitVital::query()->where('patient_id', $patient->id)->whereNotNull('bp_systolic')->whereNotNull('bp_diastolic')
            ->orderByDesc('taken_at')->limit(10)->get()->reverse()->values()
            ->map(fn (VisitVital $v) => ['date' => $v->taken_at->toDateString(), 'sys' => $v->bp_systolic, 'dia' => $v->bp_diastolic, 'pulse' => $v->pulse])->all();

        $recent = $visits->filter(fn (Visit $v) => $v->visit_date->gte(today()->subDays(30)))->flatMap(
            fn (Visit $v) => $v->prescriptions->map(fn ($r) => ['drug' => $r->drug, 'dose' => $r->dose, 'frequency' => $r->frequency, 'duration' => $r->duration, 'date' => $v->visit_date->toDateString()])
        )->values()->all();

        return ['visits' => $rows, 'bp_trend' => $trend, 'medications' => $recent];
    }

    /** @return array<int, array{name: string, name_ar: ?string}> */
    private function branchNames(): array
    {
        return \App\Models\Branch::query()->get(['id', 'name', 'name_ar'])->mapWithKeys(fn ($b) => [$b->id => $b->only(['name', 'name_ar'])])->all();
    }

    /** The insurers that can be chosen (switched on, this organization's). */
    private function insurerList(): array
    {
        return Insurer::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_ar', 'type'])->all();
    }

    /** Switched on, this organization's, and of the kind that pays: an insurance company or a corporate client. */
    private function insurerRule(int $companyId, mixed $type): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('insurers', 'id')->where('company_id', $companyId)->where('is_active', true)->where('type', is_string($type) ? $type : '');
    }

    private function requireClinical(): void
    {
        abort_unless(Navigation::can(auth()->user(), 'clinical'), 403, __('errors.forbidden'));
    }

    /** One line of the audit record per person, patient and day. */
    private function recordView(Patient $patient): void
    {
        $who = Impersonation::impersonator()?->id ?? auth()->id();

        $already = AuditLog::query()
            ->where('event', 'patient.viewed')->where('user_id', $who)
            ->where('subject_type', 'Patient')->where('subject_id', $patient->id)
            ->where('created_at', '>=', today())->exists();

        if (! $already) {
            Audit::record('patient.viewed', "Opened patient {$patient->code}", $patient, ['code' => $patient->code]);
        }
    }

    /** Every period of who-pays, newest first. A patient without any line yet shows the current payer from registration. */
    private function payerHistory(Patient $patient): array
    {
        $rows = $patient->payers()->with(['changedBy:id,name', 'insurer:id,name,name_ar'])->get();

        if ($rows->isEmpty()) {
            return [[
                'id' => 0, 'payer_type' => $patient->payer_type, 'insurer_id' => $patient->insurer_id, 'insurer_name' => $patient->insurer_name, 'insurer_name_ar' => $patient->insurer?->name_ar,
                'member_number' => $patient->member_number, 'card_expiry' => $patient->card_expiry?->toDateString(),
                'starts_on' => $patient->created_at->toDateString(), 'ends_on' => null, 'note' => null, 'by' => null, 'current' => true,
            ]];
        }

        return $rows->map(fn (PatientPayer $r) => [
            'id' => $r->id, 'payer_type' => $r->payer_type, 'insurer_id' => $r->insurer_id, 'insurer_name' => $r->insurer_name, 'insurer_name_ar' => $r->insurer?->name_ar, 'member_number' => $r->member_number,
            'card_expiry' => $r->card_expiry?->toDateString(), 'starts_on' => $r->starts_on->toDateString(),
            'ends_on' => $r->ends_on?->toDateString(), 'note' => $r->note, 'by' => $r->changedBy?->name, 'current' => $r->ends_on === null,
        ])->values()->all();
    }

    private function form(?Patient $patient): Response
    {
        $user = auth()->user();

        return Inertia::render('Patients/Form', [
            'patient' => $patient ? [
                'id' => $patient->id, 'code' => $patient->code,
                'name' => $patient->name, 'name_ar' => $patient->name_ar, 'gender' => $patient->gender,
                'date_of_birth' => $patient->date_of_birth?->toDateString(), 'phone' => $patient->phone, 'email' => $patient->email,
                'national_id' => $patient->national_id, 'source' => $patient->source, 'address' => $patient->address,
                'payer_type' => $patient->payer_type, 'insurer_id' => $patient->insurer_id, 'insurer_name' => $patient->insurer_name, 'member_number' => $patient->member_number,
                'card_expiry' => $patient->card_expiry?->toDateString(),
                'emergency_contact' => $patient->emergency_contact, 'emergency_details' => $patient->emergency_details,
                ...(Navigation::can($user, 'clinical') ? $this->medical($patient) : []),
            ] : null,
            'can_clinical' => Navigation::can($user, 'clinical'),
            'insurance_on' => (bool) $user->company->hasFeature('insurance'),
            'insurers'     => $this->insurerList(),
            'can_manage_insurers' => Navigation::allows($user, 'contracts'),
            'sources'      => Patient::SOURCES,
            'blood_groups' => Patient::BLOOD,
            'after_actions' => [
                'book'    => Route::has('appointments.index'),
                'checkin' => Route::has('queue.index'),
            ],
        ]);
    }

    /** Validate and clean the form. Clinical fields are ignored for people without the clinical permission. */
    private function validated(Request $request, ?Patient $patient = null): array
    {
        $user      = auth()->user();
        $insurance = (bool) $user->company->hasFeature('insurance');
        $clinical  = Navigation::can($user, 'clinical');

        $data = $request->validate([
            'name'    => ['nullable', 'string', 'max:150', 'required_without:name_ar'],
            'name_ar' => ['nullable', 'string', 'max:150', 'required_without:name'],
            'gender'  => ['required', Rule::in(['M', 'F'])],
            'date_of_birth' => ['nullable', 'date', new Day, 'before_or_equal:today'],
            'phone'   => ['required', 'string', 'max:40', function (string $box, mixed $value, \Closure $fail) use ($patient) {
                // an old number that was not changed never stops the rest of the file
                if (is_string($value) && $value !== $patient?->phone && strlen(preg_replace('/\D+/', '', ImportValues::latin($value))) < 6) {
                    $fail(__('ui.pt_phone_digits'));
                }
            }],
            'email'   => ['nullable', 'email', 'max:255'],
            'national_id' => ['nullable', 'string', 'max:40'],
            'source'  => ['nullable', Rule::in(Patient::SOURCES)],
            'address' => ['nullable', 'string', 'max:255'],

            // who pays is chosen when registering; later only "Change payer" changes it, so what an edit sends is not looked at
            ...($patient ? [] : [
                'payer_type'    => ['nullable', Rule::in(Patient::PAYERS)],
                'insurer_id'    => [self::INSURED, 'nullable', 'integer', $this->insurerRule($user->company_id, $request->input('payer_type')), Rule::requiredIf(fn () => $insurance && in_array($request->input('payer_type'), ['insurance', 'corporate'], true))],
                'member_number' => [self::INSURED, 'nullable', 'string', 'max:60'],
                'card_expiry'   => [self::INSURED, 'nullable', 'date', new Day],
            ]),

            'blood_group'        => ['nullable', Rule::in(Patient::BLOOD)],
            'allergies'          => ['nullable', 'string', 'max:2000'],
            'no_known_allergies' => ['nullable', 'boolean'],
            'chronic_conditions' => ['nullable', 'string', 'max:2000'],
            'surgeries'          => ['nullable', 'string', 'max:2000'],
            'family_history'     => ['nullable', 'string', 'max:2000'],

            'emergency_contact' => ['nullable', 'string', 'max:150'],
            'emergency_details' => ['nullable', 'string', 'max:150'],
        ]);

        // One name is enough; the other language falls back to it on screen.
        $data['payer_type'] = $insurance ? ($data['payer_type'] ?? 'cash') : 'cash';
        if ($data['payer_type'] === 'cash') {
            $data['insurer_id'] = $data['member_number'] = $data['card_expiry'] = null;
        }
        // The insurer's name is kept as it was on this day, next to the link.
        $data['insurer_name'] = ! empty($data['insurer_id']) ? Insurer::query()->whereKey($data['insurer_id'])->value('name') : null;

        $data['phone_normal'] = Patient::normalizePhone($data['phone']);

        // Blank text boxes are stored as nothing.
        foreach ($data as $k => $v) {
            if ($v === '') {
                $data[$k] = null;
            }
        }

        if (array_key_exists('no_known_allergies', $data)) {
            $data['no_known_allergies'] = (bool) $data['no_known_allergies'] && ! filled($data['allergies'] ?? null);
        }

        if (! $clinical) {
            $data = Arr::except($data, self::CLINICAL_FIELDS);
        }

        // Editing details never changes who pays: that is "Change payer", which keeps the history.
        if ($patient) {
            $data = Arr::except($data, PatientPayerService::FIELDS);
        }

        return $data;
    }

    /**
     * Only the boxes changed on this form, and never over what somebody else wrote in the same box meanwhile: that is refused once and shown.
     * Runs after the clinical boxes were taken out for people who may not see them, so no reason can tell them one.
     *
     * @throws ValidationException
     */
    private function changedHere(Patient $patient, array $data, array $was): array
    {
        $data  = array_intersect_key($data, $was + (array_key_exists('phone', $was) ? ['phone_normal' => null] : []));
        $text  = fn (mixed $v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (is_scalar($v) ? Str::trim((string) $v) : '');   // the form's text comes without invisible marks, the saved one may have them
        $clash = [];

        foreach (array_intersect(self::WRITTEN, array_keys($data)) as $box) {
            $now = $text($patient->{$box});
            if ($now !== $text($was[$box]) && $now !== $text($data[$box])) {
                $clash[$box] = __('ui.pt_changed_meanwhile', ['now' => $now === '' ? '—' : $now]);
            }
        }

        if ($clash) {
            throw ValidationException::withMessages($clash + ['clash' => implode(',', array_keys($clash))]);
        }

        return $data;
    }

    private function medical(Patient $p): array
    {
        return ['no_known_allergies' => (bool) $p->no_known_allergies] + Arr::only($p->getAttributes(), self::CLINICAL_FIELDS);
    }

    private function row(Patient $p): array
    {
        return [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'name_ar' => $p->name_ar, 'gender' => $p->gender,
            'age' => $p->age, 'age_in' => $p->ageIn(), 'phone' => $p->phone, 'payer_type' => $p->payer_type, 'insurer_name' => $p->insurer_name, 'insurer_name_ar' => $p->insurer?->name_ar,
            'visits' => (int) ($p->visits_count ?? 0), 'last_visit' => $p->last_visit ? substr((string) $p->last_visit, 0, 10) : null,
        ];
    }

    private function profile(Patient $p, bool $clinical): array
    {
        $base = $this->row($p) + [
            'date_of_birth' => $p->date_of_birth?->toDateString(), 'email' => $p->email, 'national_id' => $p->national_id,
            'source' => $p->source, 'address' => $p->address, 'member_number' => $p->member_number,
            'card_expiry' => $p->card_expiry?->toDateString(), 'registered' => $p->created_at->toDateString(),
            'emergency_contact' => $p->emergency_contact, 'emergency_details' => $p->emergency_details,
            'branch' => $p->branch ? ['name' => $p->branch->name, 'name_ar' => $p->branch->name_ar] : null,
        ];

        return $clinical ? $base + $this->medical($p) : $base;
    }
}

<?php

namespace App\Http\Controllers\App;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Models\Package;
use App\Models\PackageSession;
use App\Models\Patient;
use App\Models\PatientPackage;
use App\Models\Service;
use App\Models\User;
use App\Rules\Day;
use App\Services\Audit;
use App\Services\PackageService;
use App\Support\Branches;
use App\Support\Navigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Prepaid packages: what is for sale, what patients bought, the sessions given, and what is still held as unearned. */
class PackageController extends Controller
{
    private const FILTERS = ['active', 'partial', 'completed', 'expired', 'cancelled'];

    public function index(Request $request): Response
    {
        $user    = auth()->user();
        $company = $user->company;
        $q       = trim((string) $request->query('q', ''));
        $status  = (string) $request->query('status', '');
        $tab     = $request->query('tab') === 'catalog' ? 'catalog' : 'sold';
        $need    = (bool) $company->setting('packages_need_payment');
        $digits  = Patient::phoneInSearch($q);
        $due     = fn ($w) => $w->whereRaw('(patient_share - paid_amount - credited_amount) > 0.004');

        $rows = PatientPackage::query()->inMyBranch()->with(['patient:id,code,name,name_ar', 'invoice'])
            ->when($status === 'partial', fn ($b) => $b->where('status', 'active')->whereHas('invoice', $due))
            ->when($status === 'active', fn ($b) => $b->where('status', 'active')->whereDoesntHave('invoice', $due))
            ->when(in_array($status, ['completed', 'expired', 'cancelled'], true), fn ($b) => $b->where('status', $status))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('number', 'like', "%{$q}%")->orWhere('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")
                ->orWhereHas('patient', fn ($p) => $p->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")
                    ->when($digits, fn ($x) => $x->orWhere('phone_normal', 'like', "%{$digits}%")))))
            ->orderByDesc('id')->paginate(25)->withQueryString()->through(fn (PatientPackage $p) => $this->row($p, $need));

        $active = PatientPackage::query()->inMyBranch()->where('status', 'active');

        return Inertia::render('Packages/Index', [
            'packages' => $rows,
            'filters'  => ['q' => $q, 'status' => $status],
            'tab'      => $tab,
            'counts'   => [
                'all' => PatientPackage::query()->inMyBranch()->count(), 'active' => PatientPackage::query()->inMyBranch()->where('status', 'active')->whereDoesntHave('invoice', $due)->count(),
                'partial' => PatientPackage::query()->inMyBranch()->where('status', 'active')->whereHas('invoice', $due)->count(),
                'completed' => PatientPackage::query()->inMyBranch()->where('status', 'completed')->count(), 'expired' => PatientPackage::query()->inMyBranch()->where('status', 'expired')->count(),
                'cancelled' => PatientPackage::query()->inMyBranch()->where('status', 'cancelled')->count(),
            ],
            'tiles'    => [
                'active'   => (clone $active)->count(),
                'sessions' => (int) (clone $active)->selectRaw('coalesce(sum(sessions_total - sessions_used), 0) as n')->value('n'),
                'unearned' => round((float) (clone $active)->selectRaw('coalesce(sum(value - recognized), 0) as n')->value('n'), 2),
            ],
            'templates' => Package::query()->with('service:id,name,name_ar,price,category')->orderByDesc('is_active')->orderBy('name')->get()->map(fn (Package $k) => [
                'id' => $k->id, 'name' => $k->name, 'name_ar' => $k->name_ar, 'sessions' => $k->sessions, 'price' => (float) $k->price, 'validity_days' => $k->validity_days, 'is_active' => $k->is_active,
                'notes' => $k->notes, 'service' => $k->service ? ['id' => $k->service->id, 'name' => $k->service->name, 'name_ar' => $k->service->name_ar, 'price' => (float) $k->service->price, 'category' => $k->service->category] : null,
                'regular_price' => $k->service ? round((float) $k->service->price * $k->sessions, 2) : null,
            ])->values(),
            'services' => Service::query()->where('is_active', true)->orderBy('seq')->get(['id', 'code', 'name', 'name_ar', 'price', 'category'])->map(fn ($s) => [
                'id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'name_ar' => $s->name_ar, 'price' => (float) $s->price, 'category' => $s->category,
            ])->values(),
            'doctors'  => $this->doctors(),
            'can_manage' => in_array($user->role, PackageService::MANAGER_ROLES, true),
            'need_payment' => $need,
            'currency' => $company->currency,
        ]);
    }

    public function show(PatientPackage $patientPackage): Response
    {
        $this->reachable($patientPackage);
        $user = auth()->user();
        $need = (bool) $user->company->setting('packages_need_payment');
        $pp   = $patientPackage->load(['patient', 'invoice.patient', 'sessions.doctor', 'sessions.creator']);
        $row  = $this->row($pp, $need);

        $sessionIds = $pp->sessions->pluck('id');
        $entries = JournalEntry::query()->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('source_type', PackageSession::class)->whereIn('source_id', $sessionIds))
            ->orWhere(fn ($w) => $w->where('source_type', PatientPackage::class)->where('source_id', $pp->id)))->with('lines.account')->orderBy('id')->get()
            ->map(fn (JournalEntry $e) => [
                'id' => $e->id, 'number' => $e->number, 'date' => $e->date->toDateString(), 'memo' => $e->memo, 'reverses' => $e->reverses_id,
                'lines' => $e->lines->map(fn ($l) => ['code' => $l->account->code, 'name' => $l->account->name, 'name_ar' => $l->account->name_ar, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit])->values(),
            ])->values();

        return Inertia::render('Packages/Show', [
            'package'  => $row + ['value' => (float) $pp->value, 'discount' => (float) $pp->discount, 'vat' => (float) $pp->vat, 'recognized' => (float) $pp->recognized, 'released' => (float) $pp->released,
                'category' => $pp->category, 'closed_at' => $pp->closed_at?->format('Y-m-d H:i'), 'cancel_reason' => $pp->cancel_reason],
            'sessions' => $pp->sessions->map(fn (PackageSession $s) => [
                'id' => $s->id, 'number' => $s->number, 'performed_on' => $s->performed_on->toDateString(), 'doctor' => $s->doctor?->name, 'value' => (float) $s->value, 'notes' => $s->notes,
                'status' => $s->status, 'by' => $s->creator?->name, 'void_reason' => $s->void_reason,
            ])->values(),
            'invoice'  => ['id' => $pp->invoice->id, 'can_open' => Branches::canSee($pp->invoice), 'number' => $pp->invoice->number, 'status' => $pp->invoice->status, 'patient_share' => (float) $pp->invoice->patient_share, 'paid' => (float) $pp->invoice->paid_amount,
                'credited' => (float) $pp->invoice->credited_amount, 'due' => $pp->invoice->due()],
            'branch'   => Branches::allows($pp->branch_id) ? null : \App\Models\Branch::query()->whereKey($pp->branch_id)->first(['name', 'name_ar']),
            'credit_waiting' => PackageService::creditWaiting($pp),
            'entries'  => $entries,
            'doctors'  => $this->doctors(),
            'can'      => [
                'session' => $pp->status === 'active', 'manage' => in_array($user->role, PackageService::MANAGER_ROLES, true) && Branches::allows($pp->branch_id),
            ],
            'currency' => $user->company->currency,
        ]);
    }

    // ── selling and the sessions ────────────────────────────────────────

    /** Start a sale: a draft invoice with the package on it, which the cashier then issues and collects. */
    public function sell(Request $request): RedirectResponse
    {
        $company = auth()->user()->company;
        $d = $request->validate([
            'patient_id' => ['required', 'integer', Rule::exists('patients', 'id')->where('company_id', $company->id)],
            'package_id' => ['required', 'integer', Rule::exists('packages', 'id')->where('company_id', $company->id)->where('is_active', true)],
            'quantity'   => ['nullable', 'integer', 'between:1,20'],
        ]);

        $patient = Patient::query()->findOrFail($d['patient_id']);
        $package = Package::query()->findOrFail($d['package_id']);
        $invoice = PackageService::sell(auth()->user(), $patient, $package, (int) ($d['quantity'] ?? 1));

        Audit::record('package.sell', "Package {$package->name} put on a draft invoice for {$patient->code}", $invoice, ['package' => $package->name]);

        return redirect()->route('invoices.show', $invoice)->with('success', __('ui.bl_package_draft'));
    }

    public function session(Request $request, PatientPackage $patientPackage): RedirectResponse
    {
        $this->reachable($patientPackage);
        $d = $request->validate([
            'performed_on' => ['nullable', 'date', new Day(Day::MONEY), 'before_or_equal:today'],
            'doctor_id'    => ['nullable', 'integer', $this->doctorRule()],
            'notes'        => ['nullable', 'string', 'max:255'],
        ]);

        $session = PackageService::recordSession($patientPackage, auth()->user(), $d);

        Audit::record('package.session', "Session {$session->number} of {$patientPackage->number}", $session, ['value' => (float) $session->value, 'package' => $patientPackage->number]);

        return back()->with('success', __('ui.bl_session_recorded', ['n' => $session->number, 'total' => $patientPackage->sessions_total]));
    }

    public function voidSession(Request $request, PackageSession $packageSession): RedirectResponse
    {
        Branches::assertAllows($packageSession->patientPackage->branch_id);
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $session = PackageService::voidSession($packageSession, auth()->user(), $d['reason']);

        Audit::record('package.session_voided', "Session {$session->number} undone", $session, ['reason' => $d['reason']]);

        return back()->with('success', __('ui.bl_session_undone'));
    }

    public function cancel(Request $request, PatientPackage $patientPackage): RedirectResponse
    {
        Branches::assertAllows($patientPackage->branch_id);
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $pp = PackageService::cancel($patientPackage, auth()->user(), $d['reason']);

        Audit::record('package.cancelled', "Package {$pp->number} cancelled", $pp, ['reason' => $d['reason'], 'credit' => (float) $pp->released]);

        return back()->with('success', __('ui.bl_package_cancelled', ['amount' => number_format((float) $pp->released, 2)]));
    }

    public function expire(PatientPackage $patientPackage): RedirectResponse
    {
        Branches::assertAllows($patientPackage->branch_id);
        $pp = PackageService::expire($patientPackage, auth()->user());

        Audit::record('package.expired', "Package {$pp->number} expired", $pp);

        return back()->with('success', __('ui.bl_package_expired_ok'));
    }

    // ── what the clinic sells ───────────────────────────────────────────

    public function storeTemplate(Request $request): RedirectResponse
    {
        $this->mayManage();
        $package = Package::create($this->validated($request) + ['company_id' => auth()->user()->company_id]);

        Audit::record('package.template_created', "Package {$package->name} added", $package, ['sessions' => $package->sessions, 'price' => (float) $package->price]);

        return back()->with('success', __('ui.bl_template_saved'));
    }

    public function updateTemplate(Request $request, Package $template): RedirectResponse
    {
        $this->mayManage();
        $template->update($this->validated($request));

        Audit::record('package.template_updated', "Package {$template->name} changed", $template, ['price' => (float) $template->price, 'active' => $template->is_active]);

        return back()->with('success', __('ui.bl_template_saved'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** A patient takes a session in any branch, but the way to a package of another branch is the patient file: without that screen it does not exist. */
    private function reachable(PatientPackage $package): void
    {
        abort_unless(Branches::canSee($package) || Navigation::allows(auth()->user(), 'patients'), 404);
    }

    private function mayManage(): void
    {
        abort_unless(in_array(auth()->user()->role, PackageService::MANAGER_ROLES, true), 403, __('errors.forbidden'));
    }

    private function validated(Request $request): array
    {
        $company = auth()->user()->company;

        $d = $request->validate([
            'name'          => ['required', 'string', 'max:120'],
            'name_ar'       => ['nullable', 'string', 'max:120'],
            'service_id'    => ['required', 'integer', Rule::exists('services', 'id')->where('company_id', $company->id)->where('is_active', true)],
            'sessions'      => ['required', 'integer', 'between:1,200'],
            'price'         => ['required', 'numeric', 'min:0', 'max:9999999'],
            'validity_days' => ['nullable', 'integer', 'between:1,3650'],
            'is_active'     => ['nullable', 'boolean'],
            'notes'         => ['nullable', 'string', 'max:255'],
        ]);

        // a field left empty on the form means "nothing", so a change can also clear one
        $d += ['name_ar' => null, 'validity_days' => null, 'notes' => null];
        $d['is_active'] = $d['is_active'] ?? true;

        return $d;
    }

    private function doctorRule()
    {
        $company = auth()->user()->company;

        return Rule::exists('users', 'id')->where(fn ($q) => $q->where('company_id', $company->id)->where('is_active', true)->where(fn ($w) => $w->where('role', UserRole::Doctor->value)->orWhere('sees_patients', true)));
    }

    private function doctors(): array
    {
        return User::query()->where('company_id', auth()->user()->company_id)->practicing()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $d) => ['id' => $d->id, 'name' => $d->name])->values()->all();
    }

    private function row(PatientPackage $p, bool $need): array
    {
        $invoice  = $p->invoice;
        $due      = $invoice ? $invoice->due() : 0.0;
        $price    = $p->price();
        $fraction = $invoice ? \App\Support\PackageMath::paidFraction((float) $invoice->patient_share, (float) $invoice->paid_amount, (float) $invoice->credited_amount) : 1.0;
        $allowed  = $invoice ? $p->sessionsAllowed($need) : 0;
        $active   = $p->status === 'active';

        return [
            'id' => $p->id, 'number' => $p->number, 'name' => $p->name, 'name_ar' => $p->name_ar, 'status' => $p->status,
            'state' => $active && $due > 0.004 ? 'partial' : $p->status,
            'patient' => ['id' => $p->patient->id, 'code' => $p->patient->code, 'name' => $p->patient->name, 'name_ar' => $p->patient->name_ar],
            'used' => $p->sessions_used, 'total' => $p->sessions_total, 'price' => $price, 'paid' => round($price * $fraction, 2),
            'sold_on' => $p->sold_on->toDateString(), 'expires_on' => $p->expires_on?->toDateString(), 'time_up' => $active && $p->isExpired(),
            'unearned' => $p->unearned(), 'allowed' => $allowed, 'next_value' => $active && $p->sessionsLeft() > 0 ? \App\Support\PackageMath::nextSessionValue($p->sessions_total, (float) $p->value, $p->sessions_used, (float) $p->recognized) : 0.0,
            'blocked_unpaid' => $active && $p->sessionsLeft() > 0 && ! $p->isExpired() && $p->sessions_used >= $allowed,
            'can_session' => $active && $p->sessionsLeft() > 0 && ! $p->isExpired() && $p->sessions_used < $allowed,
            'invoice_id' => $p->invoice_id,
        ];
    }
}

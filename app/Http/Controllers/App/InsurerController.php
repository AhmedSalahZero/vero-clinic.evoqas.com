<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PatientPayer;
use App\Services\Audit;
use App\Support\Branches;
use App\Support\OneAtATime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Insurers and corporate clients: who the clinic bills besides the patient, with their credit terms and
 * contracts. They are never deleted (old invoices and claims point to them); they are switched off.
 */
class InsurerController extends Controller
{
    public function index(): Response
    {
        $today = today();

        $insurers = Insurer::query()->withCount(['patients', 'contracts'])->with('contracts')->orderByDesc('is_active')->orderBy('name')->get();

        // what each one still owes, the same figure as the aging tab of the claims
        $left = 'insurer_share - insurer_credited_amount - insurer_paid_amount - insurer_written_off_amount';
        $owed = Invoice::query()->inMyBranch()->where('status', 'issued')->whereNotNull('insurer_id')->whereRaw("({$left}) > 0.004")->selectRaw("insurer_id, sum({$left}) as owed")->groupBy('insurer_id')->pluck('owed', 'insurer_id');

        return Inertia::render('Insurers/Index', [
            'insurers' => $insurers->map(function (Insurer $i) use ($today, $owed) {
                $contract = $i->contracts->first(fn (InsurerContract $c) => $c->is_active && $c->starts_on->lte($today) && ($c->ends_on === null || $c->ends_on->gte($today)));

                return [
                    'id' => $i->id, 'name' => $i->name, 'name_ar' => $i->name_ar, 'type' => $i->type, 'is_active' => $i->is_active,
                    'credit_terms_days' => $i->credit_terms_days, 'credit_limit' => $i->credit_limit === null ? null : (float) $i->credit_limit,
                    'patients' => $i->patients_count, 'contracts' => $i->contracts_count,
                    'copay' => $contract ? (float) $contract->copay_percent : null, 'contract' => $contract?->name,
                    'outstanding' => round((float) ($owed[$i->id] ?? 0), 2),
                ];
            })->values(),
            'currency' => auth()->user()->company->currency,
            'today'    => $today->toDateString(),
            'one_branch' => Branches::pinned() !== null,      // the credit limit is for the whole clinic, the figure is for one branch only
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(Insurer $insurer): Response
    {
        return $this->form($insurer);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $insurer = Insurer::create($data + ['company_id' => auth()->user()->company_id, 'created_by' => auth()->id()]);

        Audit::record('insurer.created', "Added insurer {$insurer->name}", $insurer, ['type' => $insurer->type]);

        return redirect()->route('insurers.show', $insurer)->with('success', __('ui.ins_created'));
    }

    public function update(Request $request, Insurer $insurer): RedirectResponse
    {
        $data    = $this->validated($request, $insurer);
        $changed = OneAtATime::run($insurer->company_id, function () use ($insurer, $data) {
            $changed = array_keys($insurer->fill($data)->getDirty());
            $insurer->save();

            // the patients of the insurer and their payer periods follow its kind; a period he paid himself does not
            foreach ([Patient::query(), PatientPayer::query()] as $linked) {
                $linked->where('insurer_id', $insurer->id)->whereNotIn('payer_type', ['cash', $insurer->type])->update(['payer_type' => $insurer->type]);
            }

            return $changed;
        });

        if ($changed) {
            Audit::record('insurer.updated', "Updated insurer {$insurer->name} (".implode(', ', $changed).')', $insurer, ['changed' => $changed]);
        }

        return redirect()->route('insurers.show', $insurer)->with('success', __('ui.ins_saved'));
    }

    public function toggleActive(Insurer $insurer): RedirectResponse
    {
        $insurer->update(['is_active' => ! $insurer->is_active]);

        Audit::record('insurer.updated', ($insurer->is_active ? 'Switched on' : 'Switched off')." insurer {$insurer->name}", $insurer, ['changed' => ['is_active']]);

        return back()->with('success', __($insurer->is_active ? 'ui.ins_on' : 'ui.ins_off'));
    }

    public function show(Insurer $insurer): Response
    {
        $contracts = $insurer->contracts()->withCount('lines')->get();

        return Inertia::render('Insurers/Show', [
            'insurer' => [
                'id' => $insurer->id, 'name' => $insurer->name, 'name_ar' => $insurer->name_ar, 'type' => $insurer->type, 'is_active' => $insurer->is_active,
                'credit_terms_days' => $insurer->credit_terms_days, 'credit_limit' => $insurer->credit_limit === null ? null : (float) $insurer->credit_limit,
                'tax_number' => $insurer->tax_number, 'contact_name' => $insurer->contact_name, 'phone' => $insurer->phone, 'email' => $insurer->email, 'notes' => $insurer->notes,
                'patients' => $insurer->patients()->count(),
            ],
            'contracts' => $contracts->map(fn (InsurerContract $c) => [
                'id' => $c->id, 'name' => $c->name, 'starts_on' => $c->starts_on->toDateString(), 'ends_on' => $c->ends_on?->toDateString(),
                'copay' => (float) $c->copay_percent, 'unlisted_covered' => $c->unlisted_covered, 'lines' => $c->lines_count, 'state' => $c->state(),
            ])->values(),
            'currency' => auth()->user()->company->currency,
        ]);
    }

    private function form(?Insurer $insurer): Response
    {
        return Inertia::render('Insurers/Form', [
            'insurer' => $insurer ? [
                'id' => $insurer->id, 'name' => $insurer->name, 'name_ar' => $insurer->name_ar, 'type' => $insurer->type,
                'credit_terms_days' => $insurer->credit_terms_days, 'credit_limit' => $insurer->credit_limit === null ? null : (float) $insurer->credit_limit,
                'tax_number' => $insurer->tax_number, 'contact_name' => $insurer->contact_name, 'phone' => $insurer->phone, 'email' => $insurer->email,
                'notes' => $insurer->notes, 'is_active' => $insurer->is_active,
            ] : null,
            'currency' => auth()->user()->company->currency,
        ]);
    }

    private function validated(Request $request, ?Insurer $insurer = null): array
    {
        $companyId = auth()->user()->company_id;

        $data = $request->validate([
            'name'              => ['required', 'string', 'max:150', Rule::unique('insurers', 'name')->where('company_id', $companyId)->ignore($insurer?->id)],
            'name_ar'           => ['nullable', 'string', 'max:150'],
            'type'              => ['required', Rule::in(Insurer::TYPES)],
            'credit_terms_days' => ['required', 'integer', 'between:0,365'],
            'credit_limit'      => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'tax_number'        => ['nullable', 'string', 'max:40'],
            'contact_name'      => ['nullable', 'string', 'max:150'],
            'phone'             => ['nullable', 'string', 'max:40'],
            'email'             => ['nullable', 'email', 'max:255'],
            'notes'             => ['nullable', 'string', 'max:2000'],
            'is_active'         => ['nullable', 'boolean'],
        ]);

        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        return $data;
    }
}

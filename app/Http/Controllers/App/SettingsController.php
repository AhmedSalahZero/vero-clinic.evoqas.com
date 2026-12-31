<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\AppointmentBooking;
use App\Services\Audit;
use App\Support\SettingsRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Clinic owner: organization details, branches, tax and accounting choices. */
class SettingsController extends Controller
{
    public function index(): Response
    {
        $company = auth()->user()->company;

        return Inertia::render('Settings/Index', [
            'company' => Arr::only($company->getAttributes(), [
                'id', 'name', 'name_ar', 'commercial_register', 'tax_number', 'phone', 'email', 'country', 'currency',
            ]),
            'settings' => $company->allSettings(),
            'features' => [
                'branches' => $company->hasFeature('branches'),
                'vat'      => $company->hasFeature('vat'),
                'wht'      => $company->hasFeature('wht'),
            ],
            'branch_list' => Branch::query()->orderByDesc('is_active')->orderBy('id')->get()->map(fn (Branch $b) => [
                'id' => $b->id, 'name' => $b->name, 'name_ar' => $b->name_ar, 'code' => $b->code,
                'address' => $b->address, 'phone' => $b->phone, 'is_active' => $b->is_active,
            ]),
            'branch_limit'    => ['used' => Branch::query()->where('is_active', true)->count(), 'max' => null],
            'currency_locked' => $this->hasPostings($company),
        ]);
    }

    public function updateOrganization(Request $request): RedirectResponse
    {
        $company = auth()->user()->company;

        $data = $request->validate([
            'name'                => ['required', 'string', 'max:150'],
            'name_ar'             => ['nullable', 'string', 'max:150'],
            'commercial_register' => ['nullable', 'string', 'max:60'],
            'tax_number'          => ['nullable', 'string', 'max:60'],
            'phone'               => ['nullable', 'string', 'max:40'],
            'email'               => ['nullable', 'email', 'max:255'],
        ]);

        $before = Arr::only($company->getAttributes(), array_keys($data));
        $company->update($data);

        Audit::record('settings.updated', 'Updated organization details', $company, [
            'section' => 'organization',
            'changed' => array_keys(array_filter($before, fn ($v, $k) => $v != ($data[$k] ?? null), ARRAY_FILTER_USE_BOTH)),
        ]);

        return back()->with('success', __('ui.settings_saved'));
    }

    public function updateAccounting(Request $request): RedirectResponse
    {
        $company = auth()->user()->company;

        $data = $request->validate(SettingsRules::accounting() + [
            'currency' => SettingsRules::currency($this->hasPostings($company)),
        ], SettingsRules::currencyMessages());

        $changes = [];
        $new = array_intersect_key($data, array_flip(SettingsRules::accountingKeys()));

        // The additional currencies: upper case, no repeats, never the main currency itself.
        if (array_key_exists('extra_currencies', $new)) {
            $new['extra_currencies'] = array_values(array_diff(array_unique(array_map('strtoupper', (array) $new['extra_currencies'])), [strtoupper(trim((string) ($data['currency'] ?? $company->currency))) ?: $company->currency, $company->currency]));
        }
        foreach (['discount_limit_staff', 'discount_limit_manager', 'refund_limit_staff'] as $limit) {
            if (array_key_exists($limit, $new) && $new[$limit] === null) {
                unset($new[$limit]);   // left empty: the starting value stays
            }
        }

        $same = fn ($a, $b) => (is_array($a) ? json_encode(array_values($a)) : (string) $a) === (is_array($b) ? json_encode(array_values($b)) : (string) $b);
        foreach ($new as $k => $v) {
            if (! $same($company->setting($k), $v)) {
                $changes[$k] = ['from' => $company->setting($k), 'to' => $v];
            }
        }

        // The currency of the books cannot change once anything has been posted.
        $currency = strtoupper(trim((string) ($data['currency'] ?? ''))) ?: $company->currency;
        if ($currency !== $company->currency && ! $this->hasPostings($company)) {
            $changes['currency'] = ['from' => $company->currency, 'to' => $currency];
            $company->currency = $currency;
        }

        $company->settings = array_replace($company->settings ?? [], $new);
        $company->save();

        Audit::record('settings.updated', 'Updated tax & accounting settings', $company, ['section' => 'accounting', 'changes' => $changes]);

        return back()->with('success', __('ui.settings_saved'));
    }

    public function storeBranch(Request $request): RedirectResponse
    {
        $company = auth()->user()->company;
        $data    = $this->branchData($request);

        if (! $company->hasFeature('branches')) {
            return back()->with('error', __('ui.branches_feature_off'));
        }
        $branch = Branch::create($data + ['company_id' => $company->id]);
        Audit::record('branch.created', "Added branch {$branch->name}", $branch, ['name' => $branch->name]);

        return back()->with('success', __('ui.branch_saved'));
    }

    public function updateBranch(Request $request, Branch $branch): RedirectResponse
    {
        $branch->update($this->branchData($request));
        Audit::record('branch.updated', "Updated branch {$branch->name}", $branch, ['name' => $branch->name]);

        return back()->with('success', __('ui.branch_saved'));
    }

    public function toggleBranch(Branch $branch): RedirectResponse
    {
        $company = auth()->user()->company;

        if ($branch->is_active) {
            if (Branch::query()->where('is_active', true)->count() <= 1) {
                return back()->with('error', __('ui.last_branch'));
            }
            $branch->update(['is_active' => false]);
            Audit::record('branch.deactivated', "Deactivated branch {$branch->name}", $branch);

            $booked = AppointmentBooking::stillBookedIn($branch->id);

            return $booked
                ? back()->with('warning', __('ui.branch_deactivated').' '.__('ui.branch_still_booked', ['n' => $booked]))
                : back()->with('success', __('ui.branch_deactivated'));
        }

        $branch->update(['is_active' => true]);
        Audit::record('branch.updated', "Reactivated branch {$branch->name}", $branch);

        return back()->with('success', __('ui.branch_reactivated'));
    }

    private function branchData(Request $request): array
    {
        return $request->validate([
            'name'    => ['required', 'string', 'max:150'],
            'name_ar' => ['nullable', 'string', 'max:150'],
            'code'    => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone'   => ['nullable', 'string', 'max:40'],
        ]);
    }

    private function hasPostings(Company $company): bool
    {
        return JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->exists();
    }
}

<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\Audit;
use App\Support\SettingsRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Three-step set-up of a clinic: who you are, which modules, how the books
 * behave. Each step is saved on its own, so leaving half-way loses nothing.
 * The clinic owner sets up their own clinic; the platform owner opens
 * the same wizard for any clinic with ?company=ID.
 */
class SetupController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        $company = $this->target($request);

        if (! $company) {
            return redirect()->route('platform.organizations.index')->with('info', __('ui.pick_clinic_to_set_up'));
        }

        return Inertia::render('Setup/Wizard', [
            'company' => [
                'id' => $company->id, 'name' => $company->name, 'name_ar' => $company->name_ar,
                'clinic_type' => $company->clinic_type, 'country' => $company->country, 'currency' => $company->currency,
                'completed' => $company->setup_completed_at !== null,
            ],
            'settings'        => $company->allSettings(),
            'features'        => array_replace(array_fill_keys(array_keys(config('clinic.features')), false), $company->features ?? []),
            'catalog'         => collect(config('clinic.features'))->map(fn ($f, $k) => [
                'key' => $k, 'icon' => $f['icon'], 'en' => $f['en'], 'ar' => $f['ar'], 'desc_en' => $f['desc_en'], 'desc_ar' => $f['desc_ar'],
            ])->values(),
            'currency_locked' => JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->exists(),
            'for_platform'    => auth()->user()->isSuperAdmin(),
            'start_step'      => in_array((int) $request->query('step'), [1, 2, 3], true) ? (int) $request->query('step') : 1,
        ]);
    }

    public function save(Request $request, int $step): RedirectResponse
    {
        abort_unless(in_array($step, [1, 2, 3], true), 404);

        // Which modules an organization has is decided by the Super Admin alone, from outside the
        // organization (Organizations → Modules). An Organization Admin — and the Super Admin while
        // "inside" an organization, who is then acting as that admin — can look but never change.
        if ($step === 2 && ! auth()->user()->isSuperAdmin()) {
            return back()->with('error', __('ui.modules_set_by_platform'));
        }

        $company = $this->target($request);
        abort_unless($company, 404);

        match ($step) {
            1 => $this->saveDetails($request, $company),
            2 => $this->saveModules($request, $company),
            3 => $this->saveAccounting($request, $company),
        };

        Audit::record('setup.updated', "Set-up step {$step} saved", $company, ['step' => $step], $company->id);

        if ($step === 3) {
            if ($company->setup_completed_at === null) {
                $company->forceFill(['setup_completed_at' => now()])->save();
            }

            return redirect(auth()->user()->isSuperAdmin() ? route('platform.organizations.index') : route('dashboard'))
                ->with('success', __('ui.setup_complete'));
        }

        return back()->with('success', __('ui.setup_step_saved'));
    }

    // ── steps ───────────────────────────────────────────────────

    private function saveDetails(Request $request, Company $company): void
    {
        $locked = JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->exists();

        $data = $request->validate([
            'name'             => ['required', 'string', 'max:150'],
            'name_ar'          => ['nullable', 'string', 'max:150'],
            'clinic_type'      => ['required', Rule::in(['general', 'dental', 'pediatrics', 'dermatology', 'physio', 'other'])],
            'country'          => ['required', 'string', 'size:2'],
            'currency'         => SettingsRules::currency($locked),
            'default_language' => ['required', Rule::in(['en', 'ar'])],
        ], SettingsRules::currencyMessages());

        $company->fill([
            'name' => $data['name'], 'name_ar' => $data['name_ar'] ?? null,
            'clinic_type' => $data['clinic_type'], 'country' => strtoupper($data['country']),
        ]);
        if (! $locked && ! empty($data['currency'])) {
            $company->currency = strtoupper(trim($data['currency']));
        }
        $company->settings = array_replace($company->settings ?? [], ['default_language' => $data['default_language']]);
        $company->save();
    }

    private function saveModules(Request $request, Company $company): void
    {
        $request->validate(['features' => ['required', 'array'], 'features.*' => ['boolean']]);

        $features = array_fill_keys(array_keys(config('clinic.features')), false);
        foreach ($request->input('features', []) as $key => $on) {
            if (array_key_exists($key, $features)) {
                $features[$key] = filter_var($on, FILTER_VALIDATE_BOOLEAN);
            }
        }
        // Dispensing medicine needs stock; no stock means nothing to dispense.
        if ($features['dispense']) {
            $features['inventory'] = true;
        }
        if (! $features['inventory']) {
            $features['dispense'] = false;
        }

        $company->update(['features' => $features]);
    }

    private function saveAccounting(Request $request, Company $company): void
    {
        $data = $request->validate(SettingsRules::accounting());

        $company->settings = array_replace($company->settings ?? [], $data);
        $company->save();
    }

    /** The clinic being set up: the owner's own, or (platform owner) the one named in ?company=. */
    private function target(Request $request): ?Company
    {
        $user = auth()->user();

        if (! $user->isSuperAdmin()) {
            return $user->company;
        }

        $id = $request->input('company', $request->query('company'));

        return is_scalar($id) && $id ? Company::query()->find($id) : null;
    }
}

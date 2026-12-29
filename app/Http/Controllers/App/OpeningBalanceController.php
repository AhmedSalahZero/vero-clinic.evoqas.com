<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\OpeningBalance;
use App\Models\Patient;
use App\Services\Audit;
use App\Services\OpeningBalanceService;
use App\Support\FinancialRules;
use App\Support\OpeningMath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Opening balances — a short, guided form for what the clinic already had on its first day. Done once; it can be redone until
 * the first real transaction is recorded. Owner and accountant.
 */
class OpeningBalanceController extends Controller
{
    public function index(Request $request): Response
    {
        $user    = auth()->user();
        $company = $user->company;
        $opening = OpeningBalanceService::active($company->id);

        $names = $opening ? Patient::query()->whereIn('id', collect(array_merge($opening->data['owing'] ?? [], $opening->data['advances'] ?? []))->pluck('patient_id')->unique())
            ->get(['id', 'name', 'name_ar'])->keyBy('id')->map(fn (Patient $p) => ['name' => $p->name, 'name_ar' => $p->name_ar]) : collect();

        // lines brought in from an Excel file (nothing is saved: they are put on the form to be checked, then saved as usual)
        $prefill = null;
        if (! $opening && ($file = \App\Services\ImportService::find($user, $request->query('import')))) {
            $analysis = \App\Services\ImportService::analyze('opening', $user, $file['path'], $file['ext']);
            $prefill  = $analysis['fatal'] ? null : \App\Services\ImportService::prefill($analysis);
        }

        return Inertia::render('OpeningBalance/Index', [
            'prefill'  => $prefill,
            'patients' => $names,
            'branch_list' => Branch::query()->where('is_active', true)->orderBy('id')->get()->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->name, 'name_ar' => $b->name_ar])->values(),
            'insurers' => \App\Models\Insurer::query()->orderBy('name')->get(['id', 'name', 'name_ar'])->values(),
            'suppliers' => \App\Models\Supplier::query()->orderBy('name')->get(['id', 'name', 'name_ar'])->values(),
            'currency' => $company->currency,
            'today'    => Carbon::today()->toDateString(),
            'opening'  => $opening ? [
                'id'          => $opening->id,
                'as_of'       => $opening->as_of->toDateString(),
                'data'        => $opening->data,
                'assets'      => (float) $opening->assets,
                'liabilities' => (float) $opening->liabilities,
                'equity'      => (float) $opening->equity,
                'entries'     => JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', OpeningBalance::class)
                    ->where('source_id', $opening->id)->whereNull('reverses_id')->orderBy('id')->get(['id', 'number', 'branch_id'])
                    ->map(fn ($e) => ['id' => $e->id, 'number' => $e->number, 'branch_id' => $e->branch_id])->values(),
                'blocked'     => OpeningBalanceService::blockedReason($opening),
            ] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user    = auth()->user();
        $company = $user->company;

        $data = $request->validate([
            'as_of'                   => ['required', ...FinancialRules::date()],
            'cash'                    => ['nullable', 'array', 'max:50'],
            'cash.*.branch_id'        => ['required', 'integer', Rule::exists('branches', 'id')->where('company_id', $company->id)],
            'cash.*.amount'           => ['nullable', ...FinancialRules::amount(0)],
            'bank'                    => ['nullable', ...FinancialRules::amount(0)],
            'stock'                   => ['nullable', ...FinancialRules::amount(0)],
            'equipment'               => ['nullable', 'array', 'max:50'],
            'equipment.*.name'        => ['required', 'string', 'max:120'],
            'equipment.*.group'       => ['required', Rule::in(array_keys(OpeningMath::EQUIPMENT_ACCOUNTS))],
            'equipment.*.cost'        => ['required', ...FinancialRules::amount(0.01)],
            'equipment.*.accumulated' => ['nullable', ...FinancialRules::amount(0)],
            'owing'                   => ['nullable', 'array', 'max:200'],
            'owing.*.patient_id'      => ['required', 'integer', Rule::exists('patients', 'id')->where('company_id', $company->id)],
            'owing.*.amount'          => ['required', ...FinancialRules::amount(0.01)],
            'advances'                => ['nullable', 'array', 'max:200'],
            'advances.*.patient_id'   => ['required', 'integer', Rule::exists('patients', 'id')->where('company_id', $company->id)],
            'advances.*.amount'       => ['required', ...FinancialRules::amount(0.01)],
            'insurers'                => ['nullable', 'array', 'max:100'],
            'insurers.*.insurer_id'   => ['required', 'integer', Rule::exists('insurers', 'id')->where('company_id', $company->id)],
            'insurers.*.amount'       => ['required', ...FinancialRules::amount(0.01)],
            'suppliers'               => ['nullable', 'array', 'max:200'],
            'suppliers.*.supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('company_id', $company->id)],
            'suppliers.*.amount'      => ['required', ...FinancialRules::amount(0.01)],
        ]);

        foreach ($data['equipment'] ?? [] as $i => $row) {
            if ((float) ($row['accumulated'] ?? 0) > (float) $row['cost'] + 0.004) {
                throw ValidationException::withMessages(["equipment.{$i}.accumulated" => __('ui.ob_depreciated_too_much')]);
            }
        }

        $opening = OpeningBalanceService::post($company, $user, $data);

        Audit::record('opening.posted', "Recorded the opening balance as of {$opening->as_of->toDateString()}", $opening, ['as_of' => $opening->as_of->toDateString(), 'equity' => (float) $opening->equity]);

        return redirect()->route('opening.index')->with('success', __('ui.ob_saved'));
    }

    public function clear(Request $request, OpeningBalance $openingBalance): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        OpeningBalanceService::clear($openingBalance, auth()->user(), $data['reason']);

        Audit::record('opening.cleared', "Cleared the opening balance as of {$openingBalance->as_of->toDateString()}: {$data['reason']}", $openingBalance, ['reason' => $data['reason']]);

        return redirect()->route('opening.index')->with('success', __('ui.ob_cleared'));
    }
}

<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\ContractService;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\Service;
use App\Rules\Day;
use App\Services\Audit;
use App\Support\Coverage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A contract with an insurer: its dates, the co-payment and the price list. Two active contracts of the same
 * insurer cannot overlap in time, so the one that applies on any day is never in doubt.
 */
class InsurerContractController extends Controller
{
    public function create(Insurer $insurer): Response
    {
        return $this->form($insurer, null);
    }

    public function edit(InsurerContract $contract): Response
    {
        return $this->form($contract->insurer, $contract);
    }

    public function store(Request $request, Insurer $insurer): RedirectResponse
    {
        [$data, $items] = $this->validated($request, $insurer, null);

        $contract = DB::transaction(function () use ($data, $items, $insurer) {
            $contract = InsurerContract::create($data + ['company_id' => $insurer->company_id, 'insurer_id' => $insurer->id, 'created_by' => auth()->id()]);
            $this->saveLines($contract, $items);

            return $contract;
        });

        Audit::record('contract.created', "Added contract {$contract->name} for {$insurer->name}", $contract, ['insurer_id' => $insurer->id, 'copay' => (float) $contract->copay_percent, 'lines' => count($items)]);

        return redirect()->route('insurers.show', $insurer)->with('success', __('ui.ins_contract_created'));
    }

    public function update(Request $request, InsurerContract $contract): RedirectResponse
    {
        [$data, $items] = $this->validated($request, $contract->insurer, $contract);

        DB::transaction(function () use ($contract, $data, $items) {
            $contract->update($data);
            $this->saveLines($contract, $items);
        });

        Audit::record('contract.updated', "Updated contract {$contract->name} of {$contract->insurer->name}", $contract, ['lines' => count($items)]);

        return redirect()->route('insurers.show', $contract->insurer_id)->with('success', __('ui.ins_contract_saved'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function form(Insurer $insurer, ?InsurerContract $contract): Response
    {
        $company = auth()->user()->company;
        $lines   = $contract ? $contract->lines()->get()->keyBy('service_id') : collect();

        return Inertia::render('Insurers/ContractForm', [
            'insurer'  => ['id' => $insurer->id, 'name' => $insurer->name, 'name_ar' => $insurer->name_ar, 'type' => $insurer->type],
            'contract' => $contract ? [
                'id' => $contract->id, 'name' => $contract->name, 'starts_on' => $contract->starts_on->toDateString(), 'ends_on' => $contract->ends_on?->toDateString(),
                'copay_percent' => (float) $contract->copay_percent, 'unlisted_covered' => $contract->unlisted_covered, 'notes' => $contract->notes, 'is_active' => $contract->is_active,
            ] : null,
            'services' => Service::query()->where('is_active', true)->orderBy('seq')->get()->map(function (Service $s) use ($lines) {
                $line = $lines->get($s->id);

                return [
                    'id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'name_ar' => $s->name_ar, 'category' => $s->category, 'standard' => (float) $s->price,
                    'listed' => $line !== null, 'price' => $line?->price === null ? null : (float) $line->price,
                    'covered' => $line ? (bool) $line->covered : true, 'needs_approval' => $line ? (bool) $line->needs_approval : false,
                ];
            })->values(),
            'categories' => Service::CATEGORIES,
            'currency'   => $company->currency,
            'today'      => today()->toDateString(),
        ]);
    }

    /** @return array{0: array, 1: array} the contract fields and the price-list lines */
    private function validated(Request $request, Insurer $insurer, ?InsurerContract $contract): array
    {
        $companyId = auth()->user()->company_id;

        $data = $request->validate([
            'name'             => ['required', 'string', 'max:150'],
            'starts_on'        => ['required', 'date', new Day],
            'ends_on'          => ['nullable', 'date', new Day, 'after_or_equal:starts_on'],
            'copay_percent'    => ['required', 'numeric', 'between:0,100'],
            'unlisted_covered' => ['nullable', 'boolean'],
            'notes'            => ['nullable', 'string', 'max:2000'],
            'is_active'        => ['nullable', 'boolean'],
            'items'                  => ['nullable', 'array', 'max:500'],
            'items.*.service_id'     => ['required', 'integer', Rule::exists('services', 'id')->where('company_id', $companyId)],
            'items.*.price'          => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'items.*.covered'        => ['nullable', 'boolean'],
            'items.*.needs_approval' => ['nullable', 'boolean'],
        ]);

        $items = collect($data['items'] ?? [])->unique('service_id')->map(fn ($i) => [
            'service_id' => (int) $i['service_id'], 'price' => ($i['price'] ?? '') === '' ? null : $i['price'],
            'covered' => (bool) ($i['covered'] ?? true), 'needs_approval' => (bool) ($i['needs_approval'] ?? false),
        ])->values()->all();
        unset($data['items']);

        $data['starts_on'] = Carbon::parse($data['starts_on'])->toDateString();
        $data['ends_on']   = ! empty($data['ends_on']) ? Carbon::parse($data['ends_on'])->toDateString() : null;
        $data['unlisted_covered'] = (bool) ($data['unlisted_covered'] ?? true);
        $data['is_active']        = (bool) ($data['is_active'] ?? true);

        // The contract that applies on any day must be one: no two active contracts of an insurer may overlap.
        if ($data['is_active']) {
            $clash = $insurer->contracts()->where('is_active', true)->when($contract, fn ($q) => $q->whereKeyNot($contract->id))->get()
                ->first(fn (InsurerContract $c) => Coverage::periodsOverlap($data['starts_on'], $data['ends_on'] ?? null, $c->starts_on->toDateString(), $c->ends_on?->toDateString()));

            if ($clash) {
                throw ValidationException::withMessages(['starts_on' => __('ui.ins_contract_overlap', [
                    'name' => $clash->name, 'from' => $clash->starts_on->toDateString(), 'to' => $clash->ends_on?->toDateString() ?? '…',
                ])]);
            }
        }

        return [$data, $items];
    }

    private function saveLines(InsurerContract $contract, array $items): void
    {
        $contract->lines()->delete();

        foreach ($items as $i) {
            ContractService::create($i + ['company_id' => $contract->company_id, 'contract_id' => $contract->id]);
        }
    }
}

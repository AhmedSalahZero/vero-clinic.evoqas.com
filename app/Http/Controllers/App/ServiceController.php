<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Services & prices — the starter list behind appointments and the queue. Services are never
 * deleted (old appointments and invoices point to them); they are switched off.
 */
class ServiceController extends Controller
{
    public function index(Request $request): Response
    {
        $company  = auth()->user()->company;
        $q        = trim((string) $request->query('q', ''));
        $category = (string) $request->query('category', '');

        $counts = Service::query()->selectRaw('category, count(*) as n')->groupBy('category')->pluck('n', 'category');

        $services = Service::query()
            ->when(in_array($category, Service::CATEGORIES, true), fn ($b) => $b->where('category', $category))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")))
            ->orderBy('seq')
            ->paginate(50)->withQueryString()
            ->through(fn (Service $s) => $this->row($s));

        return Inertia::render('Services/Index', [
            'services'   => $services,
            'filters'    => ['q' => $q, 'category' => $category],
            'categories' => Service::CATEGORIES,
            'counts'     => ['all' => (int) $counts->sum()] + collect(Service::CATEGORIES)->mapWithKeys(fn ($c) => [$c => (int) ($counts[$c] ?? 0)])->all(),
            'currency'   => $company->currency,
            'vat_on'     => (bool) $company->hasFeature('vat'),
            'vat_rate'   => (float) $company->setting('vat_rate'),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(Service $service): Response
    {
        return $this->form($service);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = auth()->user();
        $data = $this->validated($request);

        $service = DB::transaction(function () use ($data, $user) {
            [$seq, $code] = Service::nextNumber($user->company_id);

            return Service::create($data + ['company_id' => $user->company_id, 'seq' => $seq, 'code' => $code, 'created_by' => $user->id]);
        });

        Audit::record('service.created', "Added service {$service->code} {$service->name}", $service, ['code' => $service->code, 'price' => (float) $service->price]);

        return redirect()->route('services.index')->with('success', __('ui.sv_created', ['code' => $service->code]));
    }

    public function update(Request $request, Service $service): RedirectResponse
    {
        $service->fill($this->validated($request));
        $changed = array_keys($service->getDirty());
        $service->save();

        if ($changed) {
            Audit::record('service.updated', "Updated service {$service->code} (".implode(', ', $changed).')', $service, ['changed' => $changed]);
        }

        return redirect()->route('services.index')->with('success', __('ui.sv_saved'));
    }

    public function toggleActive(Service $service): RedirectResponse
    {
        $service->update(['is_active' => ! $service->is_active]);

        Audit::record('service.updated', ($service->is_active ? 'Switched on' : 'Switched off')." service {$service->code}", $service, ['changed' => ['is_active']]);

        return back()->with('success', __($service->is_active ? 'ui.sv_on' : 'ui.sv_off'));
    }

    private function form(?Service $service): Response
    {
        $company = auth()->user()->company;

        return Inertia::render('Services/Form', [
            'service' => $service ? [
                'id' => $service->id, 'code' => $service->code, 'category' => $service->category, 'name' => $service->name, 'name_ar' => $service->name_ar,
                'price' => (float) $service->price, 'cost' => $service->cost === null ? null : (float) $service->cost,
                'duration_minutes' => $service->duration_minutes, 'taxable' => $service->taxable, 'is_active' => $service->is_active,
            ] : null,
            'categories' => Service::CATEGORIES,
            'currency'   => $company->currency,
            'vat_on'     => (bool) $company->hasFeature('vat'),
            'vat_rate'   => (float) $company->setting('vat_rate'),
        ]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name'             => ['required', 'string', 'max:150'],
            'name_ar'          => ['nullable', 'string', 'max:150'],
            'category'         => ['required', Rule::in(Service::CATEGORIES)],
            'price'            => ['required', 'numeric', 'min:0', 'max:9999999'],
            'cost'             => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'duration_minutes' => ['required', 'integer', 'min:5', 'max:480'],
            'taxable'          => ['nullable', 'boolean'],
            'is_active'        => ['nullable', 'boolean'],
        ]);

        $data['taxable']   = auth()->user()->company->hasFeature('vat') && (bool) ($data['taxable'] ?? false);
        $data['is_active'] = (bool) ($data['is_active'] ?? true);
        $data['name_ar']   = ($data['name_ar'] ?? '') === '' ? null : $data['name_ar'];

        return $data;
    }

    private function row(Service $s): array
    {
        return [
            'id' => $s->id, 'code' => $s->code, 'category' => $s->category, 'name' => $s->name, 'name_ar' => $s->name_ar,
            'price' => (float) $s->price, 'cost' => $s->cost === null ? null : (float) $s->cost, 'margin' => $s->marginPercent(),
            'duration_minutes' => $s->duration_minutes, 'taxable' => $s->taxable, 'is_active' => $s->is_active,
        ];
    }
}

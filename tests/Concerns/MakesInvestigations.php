<?php

namespace Tests\Concerns;

use App\Models\Investigation;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServiceResultField;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Visit;
use App\Services\InvestigationService;
use Illuminate\Support\Facades\Cache;

/**
 * The stage for the laboratory and radiology tests: a visit in progress, a lab test with two values (hemoglobin, WBC) and their
 * normal ranges, a scan, and a request made the way the doctor's order makes it. Use together with BillsPatients (clinic, "now", people).
 */
trait MakesInvestigations
{
    /** A lab test that reports two values: Hemoglobin 12–16 g/dL and WBC 4–11. */
    protected function labTest(string $name = 'CBC', bool $withValues = true): Service
    {
        $service = Service::factory()->create(['company_id' => $this->company->id, 'name' => $name, 'category' => 'lab', 'price' => 180, 'taxable' => false]);

        if ($withValues) {
            ServiceResultField::create(['company_id' => $this->company->id, 'service_id' => $service->id, 'name' => 'Hemoglobin', 'name_ar' => 'الهيموجلوبين', 'unit' => 'g/dL', 'ref_low' => 12, 'ref_high' => 16, 'sort' => 0]);
            ServiceResultField::create(['company_id' => $this->company->id, 'service_id' => $service->id, 'name' => 'WBC', 'unit' => '10³/µL', 'ref_low' => 4, 'ref_high' => 11, 'sort' => 1]);
        }

        return $service;
    }

    protected function scanService(string $name = 'Chest X-ray'): Service
    {
        return Service::factory()->create(['company_id' => $this->company->id, 'name' => $name, 'category' => 'rad', 'price' => 350, 'taxable' => false]);
    }

    /** A visit that is open with this doctor. */
    protected function openVisit(User $doctor, ?Patient $patient = null): Visit
    {
        $patient ??= $this->patient();

        return Visit::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-02', 'status' => 'open']);
    }

    /** A request for a patient who walked in (no visit), made by the lab. */
    protected function walkIn(Service $service, ?Patient $patient = null): Investigation
    {
        return InvestigationService::create(['patient_id' => ($patient ?? $this->patient())->id, 'service' => $service]);
    }

    protected function supplier(string $name = 'Alpha Lab'): Supplier
    {
        return Supplier::create(['company_id' => $this->company->id, 'name' => $name]);
    }

    /** Clear the "same submission twice" guard, so a test may send the same thing again on purpose. */
    protected function again(): void
    {
        Cache::flush();
    }

    /** The two lines of the lab form, by name: ['Hemoglobin' => result id, 'WBC' => result id]. */
    protected function resultIds(Investigation $inv): array
    {
        return $inv->results()->pluck('id', 'name')->all();
    }
}

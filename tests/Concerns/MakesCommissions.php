<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\DoctorContract;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\User;

/**
 * The stage for the commission tests (use together with BillsPatients): doctors with pay terms, invoices of a doctor that are
 * issued and paid — by the signed-in person, with an open shift — and a way to run commissions as a manager.
 */
trait MakesCommissions
{
    protected function doctor(string $name = 'Dr. Layla Hamdy'): User
    {
        return $this->makeUser(UserRole::Doctor, $this->company, ['name' => $name]);
    }

    /** Pay terms from the start of the year: 40% of consultations, procedures, dental and skin. */
    protected function terms(User $doctor, array $over = []): DoctorContract
    {
        return DoctorContract::create(array_merge([
            'company_id' => $this->company->id, 'user_id' => $doctor->id, 'starts_on' => '2026-01-01', 'percent' => 40, 'categories' => DoctorContract::DEFAULT_CATEGORIES,
        ], $over));
    }

    /** The owner signs in and opens a shift (he may take money), ready for invoices and payments. */
    protected function ownerWithShift(): User
    {
        $owner = $this->signIn(UserRole::Owner);
        $this->openShift(0);

        return $owner;
    }

    /** An issued invoice of this doctor for these services (service, quantity), as the signed-in person. */
    protected function doctorsInvoice(User $doctor, array $services, array $extra = [], ?Patient $patient = null): Invoice
    {
        $invoice = $this->issuedInvoice($services, $extra, $patient);
        $invoice->update(['doctor_id' => $doctor->id]);

        return $invoice->refresh();
    }

    protected function collect(Invoice $invoice, float $amount): void
    {
        $this->pay($invoice, ['method' => 'cash', 'amount' => $amount])->assertSessionHasNoErrors();
    }

    /** Run commissions as the signed-in person, and sign back in as him. */
    protected function runCommissions(?User $as = null, array $body = [])
    {
        $before = auth()->user();
        $this->again();
        $response = $this->actingAs($as ?? $before)->post('/doctors/run', $body);
        $this->actingAs($before);

        return $response;
    }

    protected function again(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
    }
}

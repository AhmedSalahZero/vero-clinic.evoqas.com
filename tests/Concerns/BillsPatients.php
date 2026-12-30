<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\CashierShift;
use App\Models\Company;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\PatientPayer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The stage for the billing tests: "now" is Monday 2 Nov 2026, an organization with its chart of accounts, people who sign in,
 * a shift, an issued invoice and the books to look at. Written once so every billing test sets the stage the same way.
 */
trait BillsPatients
{
    protected Company $company;

    protected function startBilling(array $company = []): void
    {
        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->company = $this->makeCompany(array_merge(['currency' => 'EGP'], $company));
    }

    protected function stopBilling(): void
    {
        Carbon::setTestNow();
    }

    protected function signIn(UserRole $role, array $over = []): User
    {
        $user = $this->makeUser($role, $this->company, $over);
        $this->actingAs($user);

        return $user;
    }

    protected function service(float $price, string $category = 'cons', bool $taxable = false): Service
    {
        return Service::factory()->create(['company_id' => $this->company->id, 'price' => $price, 'category' => $category, 'taxable' => $taxable, 'name' => 'Service '.\Illuminate\Support\Str::random(6)]);
    }

    protected function patient(array $over = []): Patient
    {
        return Patient::factory()->create(array_merge(['company_id' => $this->company->id], $over));
    }

    /** The signed-in person opens a shift. A float is cash the books already hold: what is missing is put in as the owner's capital first. */
    protected function openShift(float $float = 0): CashierShift
    {
        $branch  = auth()->user()->branch_id ?: DB::table('branches')->where('company_id', $this->company->id)->orderBy('id')->value('id');
        $drawers = CashierShift::query()->where('branch_id', $branch)->where('status', 'open')->get()->sum(fn ($s) => \App\Services\PaymentService::totals($s)['expected']);
        $missing = round($float - \App\Services\CashBalance::ledger($this->company->id, $branch) + $drawers, 2);
        if ($float > 0 && $missing > 0) {
            \App\Services\JournalService::post($this->company->id, today(), 'Cash for the drawer', [['account' => '1000', 'debit' => $missing, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => $missing]], null, $branch);
        }

        Cache::flush();
        $this->post('/cashier/shifts', ['opening_float' => $float])->assertSessionHasNoErrors();

        return CashierShift::query()->latest('id')->firstOrFail();
    }

    /** A draft with these services (service, quantity), filled in the way a person fills it, then issued. */
    protected function issuedInvoice(array $services, array $extra = [], ?Patient $patient = null): Invoice
    {
        $patient ??= $this->patient();

        $this->post('/invoices', ['patient_id' => $patient->id])->assertRedirect();
        $invoice = Invoice::query()->latest('id')->firstOrFail();

        $this->putJson("/invoices/{$invoice->id}", array_merge([
            'lines' => collect($services)->map(fn ($s) => ['service_id' => $s[0]->id, 'quantity' => $s[1] ?? 1])->all(),
            'discount_type' => 'percent', 'discount_value' => 0, 'discount_reason' => null, 'notes' => null,
        ], $extra))->assertOk();

        Cache::flush();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();

        return $invoice->refresh();
    }

    /** An insurer with a contract valid this year (co-pay 20%, everything covered at the clinic's own prices). */
    protected function insurer(string $name = 'MedNet', float $copay = 20, int $terms = 30): InsurerContract
    {
        $insurer = Insurer::factory()->create(['company_id' => $this->company->id, 'name' => $name, 'credit_terms_days' => $terms]);

        return InsurerContract::create(['company_id' => $this->company->id, 'insurer_id' => $insurer->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'copay_percent' => $copay, 'unlisted_covered' => true]);
    }

    protected function insuredPatient(InsurerContract $contract): Patient
    {
        $p = $this->patient(['payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'x']);
        PatientPayer::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'x', 'starts_on' => '2026-01-01']);

        return $p;
    }

    /** An issued invoice of an insured patient; the services are (service, quantity) pairs. */
    protected function insuredInvoice(InsurerContract $contract, array $services, array $extra = []): Invoice
    {
        return $this->issuedInvoice($services, $extra, $this->insuredPatient($contract));
    }

    protected function pay(Invoice $invoice, array $data)
    {
        Cache::flush();

        return $this->post("/invoices/{$invoice->id}/payments", $data);
    }

    /** The lines of an entry as [account code, debit, credit], sorted by code and then by side. */
    protected function linesOf(?int $entryId): array
    {
        return JournalEntry::withoutGlobalScopes()->findOrFail($entryId)->lines()->withoutGlobalScopes()->with(['account' => fn ($q) => $q->withoutGlobalScopes()])->get()
            ->map(fn ($l) => [$l->account->code, (float) $l->debit, (float) $l->credit])->sortBy(fn ($r) => $r[0].($r[1] > 0 ? 'D' : 'C'))->values()->all();
    }

    /** Debits minus credits on an account of the books. */
    protected function ledger(string $code): float
    {
        return (float) DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->where('journal_lines.company_id', $this->company->id)
            ->where('accounts.code', $code)->selectRaw('coalesce(sum(debit) - sum(credit), 0) as b')->value('b');
    }
}

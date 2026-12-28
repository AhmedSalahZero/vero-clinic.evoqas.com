<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/**
 * "My clinic's form with another clinic's record number inside". The page may be mine, but the number in the box belongs to a rival:
 * it must be refused, never shown, never saved, never used in a price or a payment.
 */
#[Group('security')]
class ForeignRecordsInFormsSecurityTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function rival(): array
    {
        $b = $this->makeCompany(['name' => 'Rival Clinic']);

        return [
            $b,
            Patient::factory()->create(['company_id' => $b->id, 'name' => 'Rival Patient']),
            Service::factory()->create(['company_id' => $b->id, 'price' => 999, 'name' => 'Rival Service']),
        ];
    }

    public function test_an_invoice_cannot_be_opened_for_another_clinics_patient(): void
    {
        [, $theirPatient] = $this->rival();
        $this->signIn(UserRole::Owner);
        $before = Invoice::withoutGlobalScopes()->count();

        $this->post('/invoices', ['patient_id' => $theirPatient->id]);

        $this->assertSame($before, Invoice::withoutGlobalScopes()->count(), '[SEC-FOREIGN-PATIENT · CRITICAL] An invoice was created for another clinic\'s patient.');
    }

    public function test_another_clinics_service_cannot_be_put_on_my_invoice(): void
    {
        [, , $theirService] = $this->rival();
        $this->signIn(UserRole::Owner);

        $this->post('/invoices', ['patient_id' => $this->patient()->id])->assertRedirect();
        $invoice = Invoice::query()->latest('id')->firstOrFail();

        $this->putJson("/invoices/{$invoice->id}", [
            'lines' => [['service_id' => $theirService->id, 'quantity' => 1]],
            'discount_type' => 'percent', 'discount_value' => 0, 'discount_reason' => null, 'notes' => null,
        ]);

        $this->assertSame(0, InvoiceLine::withoutGlobalScopes()->where('service_id', $theirService->id)->count(), '[SEC-FOREIGN-SERVICE · CRITICAL] Another clinic\'s service (and price) ended up on my invoice.');
    }

    public function test_another_clinics_invoice_cannot_be_paid_changed_cancelled_or_read(): void
    {
        $mine = $this->company;
        $b = $this->makeCompany(['name' => 'Rival Clinic']);

        // the rival clinic makes a real, issued invoice
        $this->company = $b;
        $this->signIn(UserRole::Owner);
        $this->openShift(0);
        $theirInvoice = $this->issuedInvoice([[$this->service(100), 1]]);

        // and now I, from my clinic, reach for it
        $this->company = $mine;
        $this->signIn(UserRole::Owner);

        $this->post("/invoices/{$theirInvoice->id}/payments", ['method' => 'cash', 'amount' => 10])->assertNotFound();
        $this->post("/invoices/{$theirInvoice->id}/cancel")->assertNotFound();
        $this->putJson("/invoices/{$theirInvoice->id}", ['lines' => []])->assertNotFound();
        $this->get("/invoices/{$theirInvoice->id}")->assertNotFound();
    }

    public function test_a_user_cannot_be_given_another_clinics_branch(): void
    {
        $b = $this->makeCompany();
        $theirBranch = Branch::withoutGlobalScopes()->where('company_id', $b->id)->firstOrFail();
        $this->signIn(UserRole::Owner);

        $this->post('/users', ['name' => 'Branch Thief', 'email' => 'thief@example.test', 'role' => 'cashier', 'language' => 'en', 'branch_id' => $theirBranch->id])
            ->assertSessionHasErrors('branch_id');

        $this->assertNull(User::withoutGlobalScopes()->where('email', 'thief@example.test')->first());
    }
}

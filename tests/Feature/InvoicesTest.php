<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\ContractService;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Patient;
use App\Models\PatientPayer;
use App\Models\QueueEntry;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Phase 5, step 2 — invoices: from the visit, issuing and posting, editing through draft, cancelling, discounts, insurance, currency. "Now" is Monday 2 Nov 2026. */
class InvoicesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->company = $this->makeCompany(['currency' => 'EGP']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ────────────────────────────────────────────────────────

    private function as(UserRole $role): User
    {
        $user = $this->makeUser($role, $this->company);
        $this->actingAs($user);

        return $user;
    }

    private function service(float $price, string $category = 'cons', bool $taxable = false, string $name = 'Service'): Service
    {
        return Service::factory()->create(['company_id' => $this->company->id, 'price' => $price, 'category' => $category, 'taxable' => $taxable, 'name' => $name.' '.\Illuminate\Support\Str::random(6)]);
    }

    private function patient(array $over = []): Patient
    {
        return Patient::factory()->create(array_merge(['company_id' => $this->company->id], $over));
    }

    /** A draft with these services (service, quantity) made the way a person makes it: create, then fill in. */
    private function draft(Patient $patient, array $services, array $extra = []): Invoice
    {
        $this->post('/invoices', ['patient_id' => $patient->id])->assertRedirect();
        $invoice = Invoice::query()->latest('id')->firstOrFail();

        $this->fill($invoice, $services, $extra);

        return $invoice->refresh();
    }

    private function fill(Invoice $invoice, array $services, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/invoices/{$invoice->id}", array_merge([
            'lines' => collect($services)->map(fn ($s) => ['service_id' => $s[0]->id, 'quantity' => $s[1] ?? 1] + (isset($s[2]) ? $s[2] : []))->all(),
            'discount_type' => 'percent', 'discount_value' => 0, 'discount_reason' => null, 'notes' => null,
        ], $extra))->assertOk();
    }

    private function issue(Invoice $invoice)
    {
        Cache::flush();

        return $this->post("/invoices/{$invoice->id}/issue");
    }

    private function entryLines(JournalEntry $e): array
    {
        return $e->lines()->withoutGlobalScopes()->with(['account' => fn ($q) => $q->withoutGlobalScopes()])->get()
            ->map(fn ($l) => [$l->account->code, (float) $l->debit, (float) $l->credit])->sortBy(fn ($r) => $r[0])->values()->all();
    }

    /** An insurer with a contract valid this year. */
    private function contract(float $copay = 20, bool $unlisted = true, array $lines = []): InsurerContract
    {
        $insurer = Insurer::factory()->create(['company_id' => $this->company->id, 'name' => 'MedNet']);
        $contract = InsurerContract::create(['company_id' => $this->company->id, 'insurer_id' => $insurer->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'copay_percent' => $copay, 'unlisted_covered' => $unlisted]);
        foreach ($lines as [$service, $price, $covered, $approval]) {
            ContractService::create(['company_id' => $this->company->id, 'contract_id' => $contract->id, 'service_id' => $service->id, 'price' => $price, 'covered' => $covered, 'needs_approval' => $approval]);
        }

        return $contract;
    }

    private function insured(InsurerContract $contract, string $since = '2026-01-01'): Patient
    {
        $p = $this->patient(['payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'MedNet']);
        PatientPayer::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'MedNet', 'starts_on' => $since]);

        return $p;
    }

    // ── who ────────────────────────────────────────────────────────────

    public function test_the_finance_and_front_desk_roles_may_open_invoices_others_may_not(): void
    {
        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Receptionist, UserRole::Cashier, UserRole::Accountant] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get('/invoices')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Invoices/Index'));
        }
        foreach ([UserRole::Doctor, UserRole::Nurse, UserRole::Pharmacist] as $role) {
            $this->actingAs($this->makeUser($role, $this->company))->get('/invoices')->assertForbidden();
        }
    }

    // ── making the draft ───────────────────────────────────────────────

    public function test_finishing_a_visit_makes_a_draft_invoice_from_its_services(): void
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $patient = $this->patient();
        $consult = $this->service(450);
        $ecg = $this->service(300, 'proc');
        $entry = QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'queue_date' => '2026-11-02', 'status' => 'inconsult', 'arrived_at' => '2026-11-02 09:30:00']);
        $visit = Visit::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'queue_entry_id' => $entry->id, 'visit_date' => '2026-11-02']);
        VisitService::create(['company_id' => $this->company->id, 'visit_id' => $visit->id, 'service_id' => $consult->id, 'name' => $consult->name, 'quantity' => 1, 'unit_price' => 450]);
        VisitService::create(['company_id' => $this->company->id, 'visit_id' => $visit->id, 'service_id' => $ecg->id, 'name' => $ecg->name, 'quantity' => 2, 'unit_price' => 300]);

        $this->actingAs($doctor)->post("/visits/{$visit->id}/finish")->assertSessionHasNoErrors();

        $invoice = Invoice::firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->number, 'a draft has no number yet');
        $this->assertNull($invoice->journal_entry_id, 'a draft posts nothing');
        $this->assertSame($visit->id, $invoice->visit_id);
        $this->assertSame($patient->id, $invoice->patient_id);
        $this->assertSame($doctor->id, $invoice->doctor_id);
        $this->assertSame('2026-11-02', $invoice->invoice_date->toDateString());
        $this->assertCount(2, $invoice->lines);
        $this->assertEquals(1050, $invoice->total, '450 + 2 × 300');
        $this->assertEquals(1050, $invoice->patient_share);
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'invoice.created', 'company_id' => $this->company->id]);
    }

    public function test_a_visit_with_no_services_makes_no_invoice_and_finishing_again_makes_no_second_one(): void
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $patient = $this->patient();
        $entry = QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'queue_date' => '2026-11-02', 'status' => 'inconsult', 'arrived_at' => '2026-11-02 09:30:00']);
        $visit = Visit::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'queue_entry_id' => $entry->id, 'visit_date' => '2026-11-02']);
        $this->actingAs($doctor);

        $this->post("/visits/{$visit->id}/finish");
        $this->assertSame(0, Invoice::count());

        $s = $this->service(100);
        $visit->refresh()->update(['status' => 'open']);          // reloaded first: finishing changed them in the database
        $entry->refresh()->update(['status' => 'inconsult']);
        VisitService::create(['company_id' => $this->company->id, 'visit_id' => $visit->id, 'service_id' => $s->id, 'name' => $s->name, 'quantity' => 1, 'unit_price' => 100]);
        Cache::flush();
        $this->post("/visits/{$visit->id}/finish");
        $this->assertSame(1, Invoice::count());

        $visit->refresh()->update(['status' => 'open']);          // reloaded first: finishing changed them in the database
        $entry->refresh()->update(['status' => 'inconsult']);
        Cache::flush();
        $this->post("/visits/{$visit->id}/finish");
        $this->assertSame(1, Invoice::count(), 'one bill per visit');
    }

    public function test_the_queue_card_at_billing_opens_the_invoice(): void
    {
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $patient = $this->patient();
        $s = $this->service(100);
        $entry = QueueEntry::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'queue_date' => '2026-11-02', 'status' => 'inconsult', 'arrived_at' => '2026-11-02 09:30:00']);
        $visit = Visit::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'queue_entry_id' => $entry->id, 'visit_date' => '2026-11-02']);
        VisitService::create(['company_id' => $this->company->id, 'visit_id' => $visit->id, 'service_id' => $s->id, 'name' => $s->name, 'quantity' => 1, 'unit_price' => 100]);
        $this->actingAs($doctor)->post("/visits/{$visit->id}/finish");

        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company))->get('/queue')->assertInertia(fn (Assert $p) => $p
            ->where('can_invoices', true)->where('entries.0.status', 'billing')->where('entries.0.invoice_id', Invoice::firstOrFail()->id));
    }

    public function test_a_manual_invoice_starts_empty_and_is_filled_in(): void
    {
        $this->as(UserRole::Receptionist);
        $consult = $this->service(450);
        $laser = $this->service(1500, 'derm', true);
        $patient = $this->patient();

        $invoice = $this->draft($patient, [[$consult, 1], [$laser, 1]]);

        $this->assertSame('draft', $invoice->status);
        $this->assertCount(2, $invoice->lines);
        $this->assertEquals(1950, $invoice->subtotal);
        $this->assertEquals(210, $invoice->vat_amount, 'VAT only on the taxable laser: 14% of 1,500');
        $this->assertEquals(2160, $invoice->total);
        $this->assertEquals(14, $invoice->vat_rate);
        $this->assertSame('EGP', $invoice->currency);
        $this->assertNull($invoice->total_foreign);
        $this->assertNull($invoice->insurer_id);
    }

    public function test_without_the_vat_module_no_vat_is_added(): void
    {
        $company = $this->makeCompany(['features' => ['vat' => false]]);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company));
        $laser = Service::factory()->create(['company_id' => $company->id, 'price' => 1500, 'category' => 'derm', 'taxable' => true]);
        $patient = Patient::factory()->create(['company_id' => $company->id]);

        $this->post('/invoices', ['patient_id' => $patient->id]);
        $invoice = Invoice::firstOrFail();
        $this->putJson("/invoices/{$invoice->id}", ['lines' => [['service_id' => $laser->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0])->assertOk();

        $this->assertEquals(0, $invoice->fresh()->vat_amount);
        $this->assertEquals(1500, $invoice->fresh()->total);
    }

    public function test_the_draft_rules(): void
    {
        $this->as(UserRole::Receptionist);
        $s = $this->service(100);
        $off = Service::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        $theirs = Service::factory()->create(['company_id' => Company::factory()->create()->id]);
        $invoice = $this->draft($this->patient(), [[$s, 1]]);
        $url = "/invoices/{$invoice->id}";
        $base = ['discount_type' => 'percent', 'discount_value' => 0];

        $this->putJson($url, ['lines' => [['service_id' => $off->id, 'quantity' => 1]]] + $base)->assertStatus(422);
        $this->putJson($url, ['lines' => [['service_id' => $theirs->id, 'quantity' => 1]]] + $base)->assertStatus(422);
        $this->putJson($url, ['lines' => [['service_id' => $s->id, 'quantity' => 0]]] + $base)->assertStatus(422);
        $this->putJson($url, ['lines' => [['service_id' => $s->id, 'quantity' => 100]]] + $base)->assertStatus(422);
        $this->putJson($url, ['lines' => [['service_id' => $s->id, 'quantity' => 1]], 'discount_type' => 'weird', 'discount_value' => 0])->assertStatus(422);
        $this->putJson($url, ['lines' => [['service_id' => $s->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => -5])->assertStatus(422);
        $this->putJson($url, ['lines' => [['service_id' => $s->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0, 'invoice_date' => '2027-01-01'])->assertStatus(422);
        $this->assertEquals(100, $invoice->fresh()->total, 'nothing changed');
    }

    // ── issuing and posting ────────────────────────────────────────────

    public function test_issuing_gives_the_number_and_posts_the_entry(): void
    {
        $user = $this->as(UserRole::Cashier);
        $laser = $this->service(1500, 'derm', true);
        $invoice = $this->draft($this->patient(), [[$laser, 1]]);

        $this->issue($invoice)->assertSessionHasNoErrors()->assertRedirect("/invoices/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame('issued', $invoice->status);
        $this->assertSame('INV-2026-11-00001', $invoice->number);
        $this->assertSame('2026-11-02 10:00:00', $invoice->issued_at->toDateTimeString());
        $this->assertSame($user->id, $invoice->issued_by);

        $entry = JournalEntry::withoutGlobalScopes()->findOrFail($invoice->journal_entry_id);
        $this->assertSame('JV-2026-11-00001', $entry->number);
        $this->assertSame('2026-11-02', $entry->date->toDateString());
        $this->assertSame(Invoice::class, $entry->source_type);
        $this->assertSame($invoice->id, $entry->source_id);
        $this->assertTrue($entry->isBalanced());
        // 1,500 + 14% VAT: the patient owes 1,710; revenue 1,500; VAT 210
        $this->assertEquals([['1100', 1710.0, 0.0], ['2100', 0.0, 210.0], ['4040', 0.0, 1500.0]], $this->entryLines($entry));
        $this->assertDatabaseHas('audit_logs', ['event' => 'invoice.issued', 'subject_id' => $invoice->id]);
    }

    public function test_numbers_run_on_within_a_month_and_start_again_in_the_next_without_gaps(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(100);

        $one = $this->draft($this->patient(), [[$s, 1]]);
        $this->issue($one);
        $two = $this->draft($this->patient(), [[$s, 1]]);
        $this->issue($two);
        $this->assertSame(['INV-2026-11-00001', 'INV-2026-11-00002'], [$one->fresh()->number, $two->fresh()->number]);

        Carbon::setTestNow('2026-12-01 09:00:00');
        $three = $this->draft($this->patient(), [[$s, 1]]);
        $this->issue($three);
        $this->assertSame('INV-2026-12-00001', $three->fresh()->number, 'a new month starts again');

        $draft = $this->draft($this->patient(), [[$s, 1]]);
        $this->assertNull($draft->number, 'a draft takes no number, so nothing is skipped');
        $four = $this->draft($this->patient(), [[$s, 1]]);
        $this->issue($four);
        $this->assertSame('INV-2026-12-00002', $four->fresh()->number);
    }

    public function test_each_organization_numbers_its_own_invoices(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(100);
        $mine = $this->draft($this->patient(), [[$s, 1]]);
        $this->issue($mine);

        $other = $this->makeCompany();
        $this->actingAs($this->makeUser(UserRole::Cashier, $other));
        $os = Service::factory()->create(['company_id' => $other->id, 'price' => 50]);
        $p = Patient::factory()->create(['company_id' => $other->id]);
        $this->post('/invoices', ['patient_id' => $p->id]);
        $theirs = Invoice::withoutGlobalScopes()->where('company_id', $other->id)->firstOrFail();
        $this->putJson("/invoices/{$theirs->id}", ['lines' => [['service_id' => $os->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0]);
        $this->issue($theirs);

        $this->assertSame('INV-2026-11-00001', $theirs->fresh()->number);
    }

    public function test_an_invoice_cannot_be_issued_when_something_is_missing(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(100);

        $empty = $this->draft($this->patient(), []);
        $this->issue($empty)->assertSessionHasErrors('lines');
        $this->assertSame('draft', $empty->fresh()->status);

        $ok = $this->draft($this->patient(), [[$s, 1]]);
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'status' => 'closed']);
        $this->issue($ok)->assertSessionHasErrors('invoice_date');
        $this->assertSame('draft', $ok->fresh()->status);
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_a_free_invoice_is_issued_without_an_entry(): void
    {
        $this->as(UserRole::Cashier);
        $free = $this->service(0);
        $invoice = $this->draft($this->patient(), [[$free, 1]]);

        $this->issue($invoice)->assertSessionHasNoErrors();

        $this->assertSame('issued', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->journal_entry_id);
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    // ── discounts ──────────────────────────────────────────────────────

    public function test_a_discount_is_posted_to_discounts_allowed(): void
    {
        $this->as(UserRole::Cashier);
        $consult = $this->service(450);
        $ecg = $this->service(300, 'proc');
        $invoice = $this->draft($this->patient(), [[$consult, 1], [$ecg, 1]], ['discount_type' => 'percent', 'discount_value' => 10, 'discount_reason' => 'Regular patient']);

        $this->assertEquals(75, $invoice->discount_amount);
        $this->assertEquals(675, $invoice->total);

        $this->issue($invoice)->assertSessionHasNoErrors();
        $entry = JournalEntry::withoutGlobalScopes()->findOrFail($invoice->fresh()->journal_entry_id);
        $this->assertEquals([['1100', 675.0, 0.0], ['4010', 0.0, 450.0], ['4020', 0.0, 300.0], ['4090', 75.0, 0.0]], $this->entryLines($entry));
    }

    public function test_a_discount_needs_a_reason(): void
    {
        $this->as(UserRole::Cashier);
        $invoice = $this->draft($this->patient(), [[$this->service(100), 1]], ['discount_type' => 'percent', 'discount_value' => 5]);

        $this->issue($invoice)->assertSessionHasErrors('discount_reason');
    }

    public function test_a_discount_above_a_persons_limit_needs_someone_with_a_higher_limit_to_approve_it(): void
    {
        $desk = $this->as(UserRole::Receptionist);
        $invoice = $this->draft($this->patient(), [[$this->service(1000), 1]], ['discount_type' => 'percent', 'discount_value' => 15, 'discount_reason' => 'Staff relative']);

        $this->issue($invoice)->assertSessionHasErrors('discount');                       // 15% is above the 10% a receptionist may give
        $this->assertSame('draft', $invoice->fresh()->status);

        Cache::flush();
        $this->post("/invoices/{$invoice->id}/approve-discount")->assertForbidden();      // the receptionist cannot approve her own

        $manager = $this->as(UserRole::BranchManager);                                    // 30% limit
        Cache::flush();
        $this->post("/invoices/{$invoice->id}/approve-discount")->assertSessionHasNoErrors();
        $this->assertSame($manager->id, $invoice->fresh()->discount_approved_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'invoice.discount_approved', 'subject_id' => $invoice->id]);

        $this->actingAs($desk);
        $this->issue($invoice)->assertSessionHasNoErrors();                               // now she may issue it
        $this->assertSame('issued', $invoice->fresh()->status);
    }

    public function test_changing_the_discount_after_it_was_approved_asks_for_approval_again(): void
    {
        $this->as(UserRole::Receptionist);
        $s = $this->service(1000);
        $invoice = $this->draft($this->patient(), [[$s, 1]], ['discount_type' => 'percent', 'discount_value' => 15, 'discount_reason' => 'x']);
        $this->as(UserRole::BranchManager);
        $this->post("/invoices/{$invoice->id}/approve-discount");
        $this->assertNotNull($invoice->fresh()->discount_approved_by);

        $this->fill($invoice, [[$s, 1]], ['discount_type' => 'percent', 'discount_value' => 20, 'discount_reason' => 'x']);

        $this->assertNull($invoice->fresh()->discount_approved_by);
    }

    public function test_the_limits_come_from_settings_and_the_organization_admin_may_give_any_discount(): void
    {
        $this->company->update(['settings' => ['discount_limit_staff' => 5, 'discount_limit_manager' => 20]]);
        $s = $this->service(1000);

        $this->as(UserRole::Receptionist);
        $a = $this->draft($this->patient(), [[$s, 1]], ['discount_type' => 'percent', 'discount_value' => 8, 'discount_reason' => 'x']);
        $this->issue($a)->assertSessionHasErrors('discount');                             // above the 5% set in Settings

        $this->as(UserRole::BranchManager);
        $b = $this->draft($this->patient(), [[$s, 1]], ['discount_type' => 'percent', 'discount_value' => 25, 'discount_reason' => 'x']);
        $this->issue($b)->assertSessionHasErrors('discount');                             // above the manager's 20%

        $this->as(UserRole::Owner);
        $c = $this->draft($this->patient(), [[$s, 1]], ['discount_type' => 'percent', 'discount_value' => 60, 'discount_reason' => 'Goodwill']);
        $this->issue($c)->assertSessionHasNoErrors();
        $this->assertSame('issued', $c->fresh()->status);
    }

    // ── insurance ──────────────────────────────────────────────────────

    public function test_an_insured_invoice_is_split_between_the_patient_and_the_insurer_and_posted_so(): void
    {
        $this->as(UserRole::Cashier);
        $laser = $this->service(1000, 'derm', true);
        $contract = $this->contract(20);
        $invoice = $this->draft($this->insured($contract), [[$laser, 1]]);

        $this->assertSame($contract->insurer_id, $invoice->insurer_id);
        $this->assertSame($contract->id, $invoice->contract_id);
        $this->assertEquals(20, $invoice->copay_percent);
        $this->assertEquals(1140, $invoice->total);
        $this->assertEquals(228, $invoice->patient_share, 'the agreed example: 20% of 1,140');
        $this->assertEquals(912, $invoice->insurer_share);
        $this->assertEquals(1, $invoice->wht_rate, 'the organization default');
        $this->assertEquals(8, $invoice->wht_amount, '1% of the insurer share without its VAT: 800');

        $this->issue($invoice)->assertSessionHasNoErrors();
        $entry = JournalEntry::withoutGlobalScopes()->findOrFail($invoice->fresh()->journal_entry_id);
        $this->assertEquals([['1100', 228.0, 0.0], ['1110', 912.0, 0.0], ['2100', 0.0, 140.0], ['4040', 0.0, 1000.0]], $this->entryLines($entry));
    }

    public function test_the_withholding_rate_can_be_changed_on_the_invoice(): void
    {
        $this->as(UserRole::Cashier);
        $laser = $this->service(1000, 'derm', true);
        $invoice = $this->draft($this->insured($this->contract(20)), [[$laser, 1]], ['wht_rate' => 5]);

        $this->assertEquals(5, $invoice->wht_rate);
        $this->assertEquals(40, $invoice->wht_amount, '5% of 800');
    }

    public function test_the_contract_price_is_used_and_a_service_not_covered_is_paid_by_the_patient(): void
    {
        $this->as(UserRole::Cashier);
        $consult = $this->service(500);
        $cream = $this->service(200, 'derm');
        $contract = $this->contract(20, true, [[$consult, 400, true, false], [$cream, null, false, false]]);
        $invoice = $this->draft($this->insured($contract), [[$consult, 1], [$cream, 1]]);

        $lines = $invoice->lines->keyBy('service_id');
        $this->assertEquals(400, $lines[$consult->id]->unit_price, 'the contract price');
        $this->assertEquals(500, $lines[$consult->id]->standard_price);
        $this->assertFalse($lines[$cream->id]->covered);
        // covered 400 → patient 80 + the cream 200; insurer 320
        $this->assertEquals(600, $invoice->total);
        $this->assertEquals(280, $invoice->patient_share);
        $this->assertEquals(320, $invoice->insurer_share);
    }

    public function test_a_person_can_take_coverage_away_from_a_line_but_never_grant_it(): void
    {
        $this->as(UserRole::Cashier);
        $consult = $this->service(500);
        $cream = $this->service(200, 'derm');
        $contract = $this->contract(20, true, [[$cream, null, false, false]]);
        $invoice = $this->draft($this->insured($contract), [[$consult, 1, ['covered' => false]], [$cream, 1, ['covered' => true]]]);

        $lines = $invoice->lines->keyBy('service_id');
        $this->assertFalse($lines[$consult->id]->covered, 'taken away on purpose');
        $this->assertFalse($lines[$cream->id]->covered, 'the contract does not cover it, whatever was asked');
        $this->assertEquals(700, $invoice->patient_share);
        $this->assertEquals(0, $invoice->insurer_share);
    }

    public function test_a_service_that_needs_the_insurers_approval_cannot_be_issued_without_the_number(): void
    {
        $this->as(UserRole::Cashier);
        $mri = $this->service(3200, 'rad');
        $contract = $this->contract(20, true, [[$mri, 2900, true, true]]);
        $invoice = $this->draft($this->insured($contract), [[$mri, 1]]);

        $this->assertTrue($invoice->lines->first()->needs_approval);
        $this->issue($invoice)->assertSessionHasErrors('approvals');

        $this->fill($invoice, [[$mri, 1, ['approval_number' => 'AP-77123']]]);
        $this->issue($invoice)->assertSessionHasNoErrors();
        $this->assertSame('AP-77123', $invoice->fresh()->lines->first()->approval_number);
    }

    public function test_an_insured_patient_without_a_valid_contract_cannot_be_invoiced(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(100);
        $insurer = Insurer::factory()->create(['company_id' => $this->company->id]);
        $p = $this->patient(['payer_type' => 'insurance', 'insurer_id' => $insurer->id]);
        PatientPayer::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'payer_type' => 'insurance', 'insurer_id' => $insurer->id, 'insurer_name' => $insurer->name, 'starts_on' => '2026-01-01']);

        $invoice = $this->draft($p, [[$s, 1]]);

        $this->assertSame($insurer->id, $invoice->insurer_id);
        $this->assertNull($invoice->contract_id);
        $this->issue($invoice)->assertSessionHasErrors('insurer');
        $this->assertSame('draft', $invoice->fresh()->status);
    }

    public function test_the_payer_of_the_invoice_date_applies_not_the_payer_of_today(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(100);
        $contract = $this->contract(20);

        // paid herself until 31 October, insured from 1 November
        $p = $this->patient(['payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'MedNet']);
        PatientPayer::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'payer_type' => 'cash', 'starts_on' => '2026-01-01', 'ends_on' => '2026-10-31']);
        PatientPayer::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'MedNet', 'starts_on' => '2026-11-01']);

        $today = $this->draft($p, [[$s, 1]]);
        $this->assertNotNull($today->insurer_id, 'today she is insured');

        $this->fill($today, [[$s, 1]], ['invoice_date' => '2026-10-20']);
        $earlier = $today->fresh();
        $this->assertSame('2026-10-20', $earlier->invoice_date->toDateString());
        $this->assertNull($earlier->insurer_id, 'on 20 October she paid herself');
        $this->assertEquals(100, $earlier->patient_share);
        $this->assertEquals(0, $earlier->insurer_share);
    }

    // ── editing through draft, cancelling ──────────────────────────────

    public function test_an_issued_invoice_is_edited_by_setting_it_back_to_draft_which_reverses_its_entry(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(100);
        $extra = $this->service(50, 'proc');
        $invoice = $this->draft($this->patient(), [[$s, 1]]);
        $this->issue($invoice);
        $first = $invoice->fresh()->journal_entry_id;
        $number = $invoice->fresh()->number;

        $this->as(UserRole::Accountant);
        Cache::flush();
        $this->post("/invoices/{$invoice->id}/draft")->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->journal_entry_id);
        $this->assertSame($number, $invoice->number, 'the number stays with the invoice');
        $reversal = JournalEntry::withoutGlobalScopes()->where('reverses_id', $first)->firstOrFail();
        $this->assertSame('2026-11-02', $reversal->date->toDateString(), 'set back on the same day it was issued, so the same date');
        $this->assertDatabaseHas('audit_logs', ['event' => 'invoice.reopened', 'subject_id' => $invoice->id]);

        // edit it, then issue it again: a new entry, the same number
        $this->fill($invoice, [[$s, 1], [$extra, 1]]);
        $this->issue($invoice)->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame('issued', $invoice->status);
        $this->assertSame($number, $invoice->number);
        $this->assertEquals(150, $invoice->total);
        $this->assertNotSame($first, $invoice->journal_entry_id);
        $this->assertSame(3, $invoice->entries()->count(), 'the original, its reversal and the new entry are all kept');

        $balance = DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->where('journal_lines.company_id', $this->company->id)
            ->where('accounts.code', '1100')->selectRaw('sum(debit) - sum(credit) as b')->value('b');
        $this->assertEquals(150, $balance, 'the books show the edited invoice only');
    }

    /** November is over and its VAT may be filed: the invoice stays there as it was, and the corrected one is of the day of the correction. */
    public function test_an_invoice_of_an_earlier_month_is_corrected_on_a_new_one_dated_today(): void
    {
        $this->company->update(['features' => ['vat' => true], 'settings' => ['vat_rate' => 14]]);
        $this->as(UserRole::Owner);
        $s = $this->service(1000, 'cons', true);
        $invoice = $this->draft($this->patient(), [[$s, 1]]);
        $this->issue($invoice);
        $this->assertEquals(1140, $invoice->fresh()->total);

        $asks = fn (bool $yes) => $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->where('invoice.number', $invoice->fresh()->number)->where('can.makes_new', $yes));
        $asks(false);
        Carbon::setTestNow('2026-12-03 10:00:00');
        $asks(true);
        Cache::flush();
        $this->post("/invoices/{$invoice->id}/draft")->assertSessionHasNoErrors();

        $old = $invoice->fresh();
        $new = Invoice::query()->latest('id')->firstOrFail();
        $this->assertSame(['cancelled', 'draft'], [$old->status, $new->status]);
        $this->assertNotSame($old->id, $new->id);
        $this->assertNull($new->number);
        $this->assertSame('2026-12-03', $new->invoice_date->toDateString());
        $this->assertEquals(1140, $new->total);
        $this->issue($new)->assertSessionHasNoErrors();

        $vat = fn (int $month) => \App\Services\TaxService::vatMonth($this->company->id, 2026, $month);
        $this->assertEqualsWithDelta(140, $vat(11)['charged'] - $vat(11)['given_back'], 0.001, 'November was sold once');
        $this->assertEqualsWithDelta(0, $vat(12)['charged'] - $vat(12)['given_back'], 0.001, 'December gives it back and sells it again');
        $this->assertEqualsWithDelta(1000, $vat(11)['taxable_sales'], 0.001);
        $this->assertEqualsWithDelta(1000, $vat(12)['taxable_sales'], 0.001);
        $this->assertEqualsWithDelta(1000, $vat(12)['credit_notes_base'], 0.001);
    }

    /** Set back to draft at the end of November and issued in December: November may be filed by then, so it is corrected in December as well. */
    public function test_a_draft_left_over_from_an_earlier_month_is_issued_as_a_new_invoice_of_today(): void
    {
        $this->company->update(['features' => ['vat' => true], 'settings' => ['vat_rate' => 14]]);
        $this->as(UserRole::Owner);
        $invoice = $this->draft($this->patient(), [[$this->service(1000, 'cons', true), 1]]);
        $this->issue($invoice);
        Carbon::setTestNow('2026-11-30 10:00:00');
        Cache::flush();
        $this->post("/invoices/{$invoice->id}/draft")->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-03 10:00:00');
        Cache::flush();
        $this->post('/tax/file', ['month' => '2026-11'])->assertSessionHasNoErrors();

        $this->issue($invoice)->assertSessionHasNoErrors();

        $new = Invoice::query()->latest('id')->firstOrFail();
        $this->assertSame(['cancelled', 'issued', '2026-12-03'], [$invoice->fresh()->status, $new->status, $new->invoice_date->toDateString()]);
        $vat = fn (int $month) => \App\Services\TaxService::vatMonth($this->company->id, 2026, $month);
        $this->assertEqualsWithDelta(0, $vat(11)['charged'] - $vat(11)['given_back'], 0.001);
        $this->assertEqualsWithDelta(140, $vat(12)['charged'] - $vat(12)['given_back'], 0.001);
        $this->assertEqualsWithDelta(0, $vat(11)['taxable_sales'], 0.001);
        $this->assertEqualsWithDelta(1000, $vat(12)['taxable_sales'], 0.001);
    }

    public function test_a_correction_made_on_a_later_day_is_dated_that_day_and_the_original_stays_put(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(100);
        $invoice = $this->draft($this->patient(), [[$s, 1]]);
        $this->issue($invoice);
        $first = $invoice->fresh()->journal_entry_id;

        Carbon::setTestNow('2026-11-05 10:00:00');                                                  // found three days later
        $this->as(UserRole::Accountant);
        Cache::flush();
        $this->post("/invoices/{$invoice->id}/cancel", ['reason' => 'Wrong patient'])->assertSessionHasNoErrors();

        $original = JournalEntry::withoutGlobalScopes()->findOrFail($first);
        $reversal = JournalEntry::withoutGlobalScopes()->where('reverses_id', $first)->firstOrFail();
        $this->assertSame('2026-11-02', $original->date->toDateString(), 'the original stays on the day it was issued');
        $this->assertSame('2026-11-05', $reversal->date->toDateString(), 'the correction shows on the day it was made (decision D-1)');
    }

    public function test_only_the_admin_manager_and_accountant_may_set_an_issued_invoice_back_or_cancel_it(): void
    {
        $this->as(UserRole::Cashier);
        $invoice = $this->draft($this->patient(), [[$this->service(100), 1]]);
        $this->issue($invoice);

        foreach ([UserRole::Cashier, UserRole::Receptionist] as $role) {
            $this->as($role);
            Cache::flush();
            $this->post("/invoices/{$invoice->id}/draft")->assertForbidden();
            $this->post("/invoices/{$invoice->id}/cancel", ['reason' => 'x'])->assertForbidden();
        }
        $this->assertSame('issued', $invoice->fresh()->status);

        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Accountant] as $role) {
            $inv = $this->draft($this->patient(), [[$this->service(100), 1]]);
            $this->issue($inv);
            $this->as($role);
            Cache::flush();
            $this->post("/invoices/{$inv->id}/draft")->assertSessionHasNoErrors();
            $this->assertSame('draft', $inv->fresh()->status, $role->value);
        }
    }

    public function test_a_closed_month_cannot_be_edited_or_cancelled(): void
    {
        $this->as(UserRole::Owner);
        $invoice = $this->draft($this->patient(), [[$this->service(100), 1]]);
        $this->issue($invoice);
        $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count();

        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'status' => 'closed']);
        Cache::flush();

        $this->post("/invoices/{$invoice->id}/draft")->assertSessionHasErrors('invoice_date');
        Cache::flush();
        $this->post("/invoices/{$invoice->id}/cancel", ['reason' => 'Mistake'])->assertSessionHasErrors('invoice_date');

        $this->assertSame('issued', $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->journal_entry_id);
        $this->assertSame($entries, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count(), 'the books did not move');
    }

    public function test_cancelling_reverses_the_entry_and_keeps_the_invoice_with_its_number_and_reason(): void
    {
        $this->as(UserRole::Owner);
        $invoice = $this->draft($this->patient(), [[$this->service(100), 1]]);
        $this->issue($invoice);
        $entryId = $invoice->fresh()->journal_entry_id;
        Cache::flush();

        $this->post("/invoices/{$invoice->id}/cancel", [])->assertSessionHasErrors('reason');
        $this->post("/invoices/{$invoice->id}/cancel", ['reason' => 'Patient left'])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame('cancelled', $invoice->status);
        $this->assertSame('INV-2026-11-00001', $invoice->number);
        $this->assertSame('Patient left', $invoice->cancel_reason);
        $this->assertNotNull($invoice->cancelled_at);
        $this->assertTrue(JournalEntry::withoutGlobalScopes()->findOrFail($entryId)->isReversed());
        $this->assertDatabaseHas('audit_logs', ['event' => 'invoice.cancelled', 'subject_id' => $invoice->id]);

        Cache::flush();
        $this->post("/invoices/{$invoice->id}/cancel", ['reason' => 'Again'])->assertStatus(422);
        $this->put("/invoices/{$invoice->id}", ['lines' => [], 'discount_type' => 'percent'])->assertStatus(422);   // a cancelled invoice cannot be changed
    }

    public function test_a_draft_is_deleted_but_an_invoice_that_has_a_number_never_is(): void
    {
        $this->as(UserRole::Owner);
        $fresh = $this->draft($this->patient(), [[$this->service(100), 1]]);
        $issued = $this->draft($this->patient(), [[$this->service(100), 1]]);
        $this->issue($issued);

        Cache::flush();
        $this->delete("/invoices/{$fresh->id}")->assertRedirect('/invoices');
        $this->assertNull(Invoice::find($fresh->id));
        $this->assertDatabaseHas('audit_logs', ['event' => 'invoice.deleted']);

        Cache::flush();
        $this->delete("/invoices/{$issued->id}")->assertStatus(422);
        $this->assertNotNull(Invoice::find($issued->id));

        // set back to draft it keeps its number, so it is cancelled rather than erased — and there is nothing to reverse
        $this->post("/invoices/{$issued->id}/draft");
        Cache::flush();
        $this->delete("/invoices/{$issued->id}")->assertStatus(422);
        Cache::flush();
        $this->post("/invoices/{$issued->id}/cancel", ['reason' => 'Not needed'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $issued->fresh()->status);
    }

    // ── currency ───────────────────────────────────────────────────────

    public function test_an_invoice_in_another_currency_keeps_the_rate_and_both_amounts(): void
    {
        $this->company->update(['settings' => ['extra_currencies' => ['USD']]]);
        $this->as(UserRole::Cashier);
        $s = $this->service(1000);

        $invoice = $this->draft($this->patient(), [[$s, 1]], ['currency' => 'USD', 'exchange_rate' => 50]);

        $this->assertSame('USD', $invoice->currency);
        $this->assertEquals(50, $invoice->exchange_rate);
        $this->assertEquals(1000, $invoice->total, 'the books stay in the main currency');
        $this->assertEquals(20, $invoice->total_foreign, '1,000 at 50 is USD 20');

        $this->issue($invoice)->assertSessionHasNoErrors();
        $this->assertEquals(50, $this->company->fresh()->setting('currency_rates')['USD'], 'the last rate is remembered for the next invoice');
        $entry = JournalEntry::withoutGlobalScopes()->findOrFail($invoice->fresh()->journal_entry_id);
        $this->assertEquals([['1100', 1000.0, 0.0], ['4010', 0.0, 1000.0]], $this->entryLines($entry));
    }

    public function test_a_currency_the_organization_has_not_switched_on_is_refused_and_a_foreign_invoice_needs_its_rate(): void
    {
        $this->company->update(['settings' => ['extra_currencies' => ['USD']]]);
        $this->as(UserRole::Cashier);
        $s = $this->service(1000);
        $invoice = $this->draft($this->patient(), [[$s, 1]]);
        $base = ['lines' => [['service_id' => $s->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0];

        $this->putJson("/invoices/{$invoice->id}", $base + ['currency' => 'EUR', 'exchange_rate' => 55])->assertStatus(422)->assertJsonValidationErrors('currency');
        $this->putJson("/invoices/{$invoice->id}", $base + ['currency' => 'USD'])->assertStatus(422)->assertJsonValidationErrors('exchange_rate');
        $this->putJson("/invoices/{$invoice->id}", $base + ['currency' => 'USD', 'exchange_rate' => 0])->assertStatus(422);
        $this->assertSame('EGP', $invoice->fresh()->currency);

        // with a rate remembered from last time it is filled in
        $this->company->update(['settings' => ['extra_currencies' => ['USD'], 'currency_rates' => ['USD' => 49.5]]]);
        auth()->user()->unsetRelation('company');   // the signed-in person's copy of the organization is read again
        $this->putJson("/invoices/{$invoice->id}", $base + ['currency' => 'USD'])->assertOk();
        $this->assertEquals(49.5, $invoice->fresh()->exchange_rate);
    }

    // ── the list, the page and the profile ─────────────────────────────

    public function test_the_list_filters_searches_and_adds_up(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(1000);
        $a = $this->patient(['name' => 'Salma Adel']);
        $issued = $this->draft($a, [[$s, 1]]);
        $this->issue($issued);
        $this->draft($this->patient(['name' => 'Omar Nabil']), [[$s, 1]]);

        $this->get('/invoices')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 2)->where('counts.all', 2)->where('counts.draft', 1)->where('counts.issued', 1)
            ->where('tiles.invoiced', 1000)->where('tiles.drafts', 1)->where('tiles.patients', 1000)->where('tiles.insurers', 0));
        $this->get('/invoices?status=issued')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 1)->where('invoices.data.0.number', 'INV-2026-11-00001'));
        $this->get('/invoices?q=Omar')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 1));
        $this->get('/invoices?q=INV-2026-11-00001')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 1)->where('invoices.data.0.patient.name', 'Salma Adel'));
    }

    public function test_the_invoice_page_carries_its_lines_entries_and_what_the_person_may_do(): void
    {
        $this->as(UserRole::Owner);
        $s = $this->service(450);
        $invoice = $this->draft($this->patient(), [[$s, 1]]);

        $this->get("/invoices/{$invoice->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Invoices/Show')
            ->where('invoice.status', 'draft')->has('lines', 1)->where('lines.0.total', 450)->has('entries', 0)
            ->where('can.edit', true)->where('can.delete', true)->where('can.change_issued', false)->has('catalog')->where('currencies.main', 'EGP'));

        $this->issue($invoice);
        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->where('invoice.status', 'issued')->where('invoice.number', 'INV-2026-11-00001')
            ->has('entries', 1)->where('entries.0.lines.0.code', '1100')->where('can.edit', false)->where('can.change_issued', true));
    }

    public function test_the_patient_profile_lists_the_invoices_to_those_who_may_see_them(): void
    {
        $this->as(UserRole::Cashier);
        $p = $this->patient();
        $invoice = $this->draft($p, [[$this->service(300), 1]]);
        $this->issue($invoice);

        $this->as(UserRole::Receptionist);                                                    // the cashier has no patients screen; the front desk has both
        $this->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page->where('can_invoices', true)->has('invoices', 1)->where('invoices.0.number', 'INV-2026-11-00001'));
        $this->actingAs($this->makeUser(UserRole::Nurse, $this->company))->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page->where('can_invoices', false)->has('invoices', 0));
    }

    public function test_another_organizations_invoices_do_not_exist_for_me(): void
    {
        $other = $this->makeCompany();
        $theirs = Invoice::create(['company_id' => $other->id, 'patient_id' => Patient::factory()->create(['company_id' => $other->id])->id, 'invoice_date' => '2026-11-02', 'currency' => 'EGP']);
        $this->as(UserRole::Owner);

        $this->get('/invoices')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 0));
        $this->get("/invoices/{$theirs->id}")->assertNotFound();
        $this->putJson("/invoices/{$theirs->id}", ['lines' => [], 'discount_type' => 'percent'])->assertNotFound();
        $this->post("/invoices/{$theirs->id}/issue")->assertNotFound();
        $this->post('/invoices', ['patient_id' => Patient::factory()->create(['company_id' => $other->id])->id])->assertSessionHasErrors('patient_id');
    }

    // ── settings ───────────────────────────────────────────────────────

    public function test_the_discount_limits_and_extra_currencies_are_saved_tidily(): void
    {
        $owner = $this->as(UserRole::Owner);

        $this->patch('/settings/accounting', [
            'vat_rate' => 14, 'wht_sales' => 1, 'wht_purchases' => 1, 'rounding' => 'two', 'fiscal_year_start' => 1, 'posting_mode' => 'auto', 'period_lock' => 'monthly',
            'discount_limit_staff' => 5, 'discount_limit_manager' => 25, 'refund_limit_staff' => 750, 'extra_currencies' => ['usd', 'EUR', 'usd', 'egp'], 'currency' => 'EGP',
        ])->assertSessionHasNoErrors();

        $company = $this->company->fresh();
        $this->assertEquals(5, $company->setting('discount_limit_staff'));
        $this->assertEquals(25, $company->setting('discount_limit_manager'));
        $this->assertEquals(750, $company->setting('refund_limit_staff'));
        $this->assertSame(['USD', 'EUR'], $company->setting('extra_currencies'), 'upper case, no repeats, never the main currency');
        $this->assertDatabaseHas('audit_logs', ['event' => 'settings.updated', 'company_id' => $this->company->id]);
    }

    public function test_deleting_an_organization_removes_its_invoices_entries_and_periods(): void
    {
        $this->company->update(['name' => 'Doomed']);
        $this->as(UserRole::Owner);
        $invoice = $this->draft($this->patient(), [[$this->service(100), 1]]);
        $this->issue($invoice);
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 9, 'status' => 'closed']);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$this->company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        foreach (['invoices', 'invoice_lines', 'journal_entries', 'journal_lines', 'accounting_periods'] as $table) {
            $this->assertSame(0, DB::table($table)->where('company_id', $this->company->id)->count(), $table);
        }
    }

    // ── what the draft page sends ──────────────────────────────────────

    /** What the page sends with a change: every box, and in `touched` the boxes changed on it. */
    private function save(Invoice $invoice, array $lines, array $touched, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/invoices/{$invoice->id}", array_merge(['lines' => $lines, 'touched' => $touched, 'discount_type' => 'percent', 'discount_value' => 0], $extra));
    }

    private function linesOnBill(Invoice $invoice): array
    {
        return $invoice->lines()->orderBy('sort')->get()->map(fn ($l) => [$l->service_id ?? $l->package_id, $l->quantity, (float) $l->unit_price])->all();
    }

    public function test_a_service_switched_off_after_it_was_put_on_the_draft_does_not_stop_the_draft(): void
    {
        $this->as(UserRole::Cashier);
        [$on, $off] = [$this->service(100), $this->service(250)];
        $invoice = $this->draft($this->patient(), [[$on, 1], [$off, 1]]);
        $off->update(['is_active' => false, 'price' => 300]);

        $rows = fn (int $n) => [['service_id' => $on->id, 'quantity' => $n], ['service_id' => $off->id, 'quantity' => 1]];
        $this->save($invoice, $rows(2), ["s{$on->id}.quantity"])->assertOk();
        $this->assertSame([[$on->id, 2, 100.0], [$off->id, 1, 250.0]], $this->linesOnBill($invoice), 'it keeps the price it had');
        $this->fill($invoice, [[$on, 3], [$off, 1]]);                                                  // a page opened before the update

        // on a bill that does not have it, it is refused with a reason under its line, and nothing is saved
        $other = $this->draft($this->patient(), [[$on, 1]]);
        $this->save($other, $rows(5), ["s{$on->id}.quantity", "s{$off->id}.quantity"])->assertStatus(422)->assertJsonValidationErrors('lines.1.service_id');
        $this->assertSame([[$on->id, 1, 100.0]], $this->linesOnBill($other));

        // somebody else took it off meanwhile: the page that still shows it is not stopped, and it does not come back
        $this->fill($invoice, [[$on, 3]]);
        $this->save($invoice, $rows(4), ["s{$on->id}.quantity"])->assertOk();
        $this->assertSame([[$on->id, 4, 100.0]], $this->linesOnBill($invoice));
    }

    public function test_a_package_switched_off_after_it_was_put_on_the_draft_does_not_stop_the_draft(): void
    {
        $this->company->update(['features' => ['packages' => true, 'vat' => false]]);
        $this->as(UserRole::Cashier);
        $pack = \App\Models\Package::create(['company_id' => $this->company->id, 'name' => 'Laser 6', 'service_id' => $this->service(300, 'derm')->id, 'sessions' => 6, 'price' => 1500, 'is_active' => true]);
        $invoice = $this->draft($this->patient(), []);
        $row = fn (int $n) => [['package_id' => $pack->id, 'quantity' => $n]];
        $this->save($invoice, $row(1), ["p{$pack->id}.quantity"])->assertOk();
        $pack->update(['is_active' => false]);

        $this->save($invoice, $row(2), ["p{$pack->id}.quantity"])->assertOk();
        $this->assertEquals(3000, $invoice->fresh()->total);
        $this->save($this->draft($this->patient(), []), $row(1), ["p{$pack->id}.quantity"])->assertStatus(422)->assertJsonValidationErrors('lines.0.package_id');
    }

    public function test_only_the_boxes_changed_on_the_page_are_written_on_a_line(): void
    {
        $this->as(UserRole::Cashier);
        [$cbc, $xray] = [$this->service(180, 'lab'), $this->service(350, 'rad')];
        $contract = $this->contract(20, true, [[$cbc, 180, true, true]]);
        $patient = $this->patient(['payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'MedNet']);
        PatientPayer::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'MedNet', 'starts_on' => '2026-01-01']);
        $invoice = $this->draft($patient, [[$cbc, 1], [$xray, 1]]);

        // another person makes it 2 and takes the cover off the X-ray; the older page types the approval number only
        $this->fill($invoice, [[$cbc, 2], [$xray, 1, ['covered' => false]]]);
        $old = [['service_id' => $cbc->id, 'quantity' => 1, 'covered' => true, 'approval_number' => 'AP-7'], ['service_id' => $xray->id, 'quantity' => 1, 'covered' => true, 'approval_number' => null]];
        $this->save($invoice, $old, ["s{$cbc->id}.approval_number"])->assertOk();

        $line = fn (Service $s) => $invoice->lines()->where('service_id', $s->id)->firstOrFail();
        $this->assertSame([2, 'AP-7'], [$line($cbc)->quantity, $line($cbc)->approval_number]);
        $this->assertFalse($line($xray)->covered);

        // the same page sends its own quantity, and the number typed by the other stays
        $old[0] = ['quantity' => 3, 'approval_number' => null] + $old[0];
        $this->save($invoice, $old, ["s{$cbc->id}.quantity"])->assertOk();
        $this->assertSame([3, 'AP-7'], [$line($cbc)->quantity, $line($cbc)->approval_number]);
    }

    public function test_an_approval_number_that_is_emptied_is_gone_and_a_refresh_keeps_a_typed_one(): void
    {
        $this->as(UserRole::Cashier);
        $mri     = $this->service(900, 'rad');
        $invoice = $this->draft($this->insured($this->contract(20, true, [[$mri, 900, true, true]])), [[$mri, 1]]);
        $type    = fn (?string $number, ?array $touched) => $this->save($invoice, [['service_id' => $mri->id, 'quantity' => 1, 'covered' => true, 'approval_number' => $number]], $touched ?? [])->assertOk();
        $number  = fn () => $invoice->lines()->firstOrFail()->approval_number;

        $type('AP-OF-ANOTHER-PATIENT', ["s{$mri->id}.approval_number"]);
        $type(null, []);                                                                               // a page that did not touch it
        $this->assertSame('AP-OF-ANOTHER-PATIENT', $number());
        $this->fill($invoice, [[$mri, 1]]);                                                            // a list that says nothing about it
        $this->assertSame('AP-OF-ANOTHER-PATIENT', $number());

        $type(null, ["s{$mri->id}.approval_number"]);
        $this->assertNull($number());
        $this->issue($invoice)->assertSessionHasErrors();
        $this->assertSame('draft', $invoice->fresh()->status);
    }

    public function test_an_emptied_exchange_rate_is_refused_and_a_page_opened_before_the_update_still_gets_the_last_rate(): void
    {
        $this->company->update(['settings' => ['extra_currencies' => ['USD'], 'currency_rates' => ['USD' => 49.5]]]);
        $this->as(UserRole::Cashier);
        $s = $this->service(1000);
        $invoice = $this->draft($this->patient(), [[$s, 1]]);
        $rows = [['service_id' => $s->id, 'quantity' => 1]];

        $this->save($invoice, $rows, ['currency'], ['currency' => 'USD', 'exchange_rate' => 48])->assertOk();
        $this->save($invoice, $rows, ['currency'], ['currency' => 'USD', 'exchange_rate' => null])->assertStatus(422)->assertJsonValidationErrors('exchange_rate');
        $this->assertEquals(48, $invoice->fresh()->exchange_rate);

        $this->fill($invoice, [[$s, 1]], ['currency' => 'USD', 'exchange_rate' => null]);
        $this->assertEquals(49.5, $invoice->fresh()->exchange_rate);
    }

    // ── the price when the payer changes ───────────────────────────────

    private function insuredFrom(InsurerContract $contract, string $day): Patient
    {
        $p = $this->patient(['payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'MedNet']);
        PatientPayer::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'payer_type' => 'cash', 'starts_on' => '2026-01-01', 'ends_on' => Carbon::parse($day)->subDay()->toDateString()]);
        PatientPayer::create(['company_id' => $this->company->id, 'patient_id' => $p->id, 'payer_type' => 'insurance', 'insurer_id' => $contract->insurer_id, 'insurer_name' => 'MedNet', 'starts_on' => $day]);

        return $p;
    }

    public function test_a_bill_moved_to_a_day_without_insurance_takes_the_clinic_price_and_back(): void
    {
        $this->as(UserRole::Cashier);
        [$consult, $unlisted] = [$this->service(450), $this->service(100)];
        $contract = $this->contract(20, true, [[$consult, 405, true, false]]);
        $invoice = $this->draft($this->insuredFrom($contract, '2026-11-02'), [[$consult, 2], [$unlisted, 1]]);
        $this->assertSame([[$consult->id, 2, 405.0], [$unlisted->id, 1, 100.0]], $this->linesOnBill($invoice));

        // the price list changes meanwhile: the bill goes by the price of the day the line was put on it
        $consult->update(['price' => 500]);
        $this->fill($invoice, [[$consult, 2], [$unlisted, 1]], ['invoice_date' => '2026-11-01']);
        $this->assertSame([[$consult->id, 2, 450.0], [$unlisted->id, 1, 100.0]], $this->linesOnBill($invoice));
        $this->assertEquals([1000, 1000, 0], [$invoice->fresh()->total, $invoice->fresh()->patient_share, $invoice->fresh()->insurer_share]);

        $this->fill($invoice, [[$consult, 2], [$unlisted, 1]], ['invoice_date' => '2026-11-02']);
        $this->assertSame([[$consult->id, 2, 405.0], [$unlisted->id, 1, 100.0]], $this->linesOnBill($invoice));
        // 2 x 405 + 100 = 910, of which 20% is 182
        $this->assertEquals([910, 182, 728], [$invoice->fresh()->total, $invoice->fresh()->patient_share, $invoice->fresh()->insurer_share]);
    }

    public function test_a_bill_moved_to_a_day_of_another_contract_takes_its_price_and_a_package_keeps_its_own(): void
    {
        $this->company->update(['features' => ['packages' => true, 'vat' => false, 'insurance' => true]]);
        $this->as(UserRole::Cashier);
        $consult = $this->service(450);
        $pack = \App\Models\Package::create(['company_id' => $this->company->id, 'name' => 'Laser 6', 'service_id' => $this->service(300, 'derm')->id, 'sessions' => 6, 'price' => 1500, 'is_active' => true]);
        $first = $this->contract(20, true, [[$consult, 405, true, false]]);
        $first->update(['ends_on' => '2026-11-01']);
        $second = InsurerContract::create(['company_id' => $this->company->id, 'insurer_id' => $first->insurer_id, 'name' => 'New', 'starts_on' => '2026-11-02', 'copay_percent' => 10, 'unlisted_covered' => true]);
        ContractService::create(['company_id' => $this->company->id, 'contract_id' => $second->id, 'service_id' => $consult->id, 'price' => 390, 'covered' => true, 'needs_approval' => false]);
        $p = $this->insuredFrom($first, '2026-01-02');

        $invoice = $this->draft($p, []);
        $rows = [['service_id' => $consult->id, 'quantity' => 1], ['package_id' => $pack->id, 'quantity' => 1]];
        $this->save($invoice, $rows, ["s{$consult->id}.quantity", "p{$pack->id}.quantity"])->assertOk();
        $this->assertEquals(1890, $invoice->fresh()->total);                                          // 390 + 1,500
        $pack->update(['price' => 1700]);

        $this->save($invoice, $rows, ['invoice_date'], ['invoice_date' => '2026-11-01'])->assertOk();
        $this->assertEquals(1905, $invoice->fresh()->total);                                          // 405 + 1,500
    }

    // ── the doctor of a bill made by hand ──────────────────────────────

    public function test_the_doctor_of_a_manual_bill_is_chosen_on_the_draft(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(450);
        $dentist = $this->makeUser(UserRole::Doctor, $this->company, ['name' => 'Dr. Dentist']);
        $second = $this->makeUser(UserRole::Doctor, $this->company, ['name' => 'Dr. Second']);
        $invoice = $this->draft($this->patient(), [[$s, 1]]);
        $rows = [['service_id' => $s->id, 'quantity' => 1]];
        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->where('doctors.0.id', $dentist->id)->where('invoice.doctor', null)->where('invoice.doctor_fixed', false));

        $this->save($invoice, $rows, ['doctor'], ['doctor_id' => $dentist->id])->assertOk()->assertJsonPath('invoice.doctor.id', $dentist->id);
        $this->save($invoice, $rows, [])->assertOk();
        $this->assertSame($dentist->id, $invoice->fresh()->doctor_id, 'not sent: no change');
        $this->save($invoice, $rows, [], ['doctor_id' => null])->assertOk();
        $this->assertSame($dentist->id, $invoice->fresh()->doctor_id, 'an older page that did not touch the box');

        // an inactive doctor who is on the bill stops nothing, and is still in the list
        $dentist->update(['is_active' => false]);
        $this->save($invoice, $rows, ['doctor'], ['doctor_id' => $dentist->id])->assertOk();
        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->has('doctors', 2)->where('doctors', fn ($d) => collect($d)->pluck('id')->sort()->values()->all() === [$dentist->id, $second->id]));

        $theirs = $this->makeUser(UserRole::Doctor, Company::factory()->create());
        foreach ([$theirs->id, auth()->id(), 999999] as $wrong) {
            $this->save($invoice, $rows, ['doctor'], ['doctor_id' => $wrong])->assertStatus(422)->assertJsonValidationErrors('doctor_id');
        }
        $this->save($invoice, $rows, ['doctor'], ['doctor_id' => null])->assertOk();
        $this->assertNull($invoice->fresh()->doctor_id);
    }

    public function test_somebody_of_one_branch_cannot_put_a_doctor_of_another_branch_on_the_bill(): void
    {
        [$here, $there] = [1, 2];
        $branches = collect([$here, $there])->map(fn ($n) => \App\Models\Branch::create(['company_id' => $this->company->id, 'name' => "Branch {$n}", 'code' => "B{$n}", 'is_active' => true]));
        $cashier = $this->makeUser(UserRole::Cashier, $this->company, ['branch_id' => $branches[0]->id]);
        $this->actingAs($cashier);
        $mine = $this->makeUser(UserRole::Doctor, $this->company, ['branch_id' => $branches[0]->id]);
        $other = $this->makeUser(UserRole::Doctor, $this->company, ['branch_id' => $branches[1]->id]);
        $s = $this->service(450);
        $invoice = $this->draft($this->patient(['branch_id' => $branches[0]->id]), [[$s, 1]]);
        $rows = [['service_id' => $s->id, 'quantity' => 1]];

        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->has('doctors', 1)->where('doctors.0.id', $mine->id));
        $this->save($invoice, $rows, ['doctor'], ['doctor_id' => $other->id])->assertStatus(422)->assertJsonValidationErrors('doctor_id');
        $this->save($invoice, $rows, ['doctor'], ['doctor_id' => $mine->id])->assertOk();
    }

    public function test_the_doctor_of_a_visit_bill_cannot_be_changed(): void
    {
        $this->as(UserRole::Owner);
        $s = $this->service(450);
        [$his, $other] = [$this->makeUser(UserRole::Doctor, $this->company), $this->makeUser(UserRole::Doctor, $this->company)];
        $patient = $this->patient();
        $visit = Visit::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $his->id, 'visit_date' => '2026-11-02', 'status' => 'open']);
        $rows = [['service_id' => $s->id, 'quantity' => 1]];

        foreach (['visit_id', 'later_visit_id'] as $link) {
            $invoice = $this->draft($patient, [[$s, 1]]);
            $invoice->forceFill([$link => $visit->id, 'doctor_id' => $his->id])->save();
            $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->where('invoice.doctor_fixed', true));
            $this->save($invoice, $rows, ['doctor'], ['doctor_id' => $other->id])->assertStatus(422)->assertJsonValidationErrors('doctor_id');
            $this->assertSame($his->id, $invoice->fresh()->doctor_id);
            $this->save($invoice, $rows, [])->assertOk();
            $invoice->forceFill([$link => null])->save();
        }
    }

    // ── finding a bill by the phone ────────────────────────────────────

    public function test_a_bill_is_found_by_the_phone_of_the_patient_however_it_is_typed(): void
    {
        $this->as(UserRole::Cashier);
        $s = $this->service(100);
        $bill = $this->draft($this->patient(['name' => 'Salma Adel', 'phone' => '0122 558 1001', 'phone_normal' => Patient::normalizePhone('0122 558 1001')]), [[$s, 1]]);
        $this->draft($this->patient(['name' => 'Omar Nabil', 'phone' => '0100 777 8888', 'phone_normal' => Patient::normalizePhone('0100 777 8888')]), [[$s, 1]]);

        foreach (['01225581001', '0122 558 1001', '+20 122 558 1001', '٠١٢٢٥٥٨١٠٠١'] as $typed) {
            $this->get('/invoices?q='.urlencode($typed))->assertInertia(fn (Assert $p) => $p->has('invoices.data', 1)->where('invoices.data.0.id', $bill->id));
        }
        $this->get('/invoices?q=01225581009')->assertInertia(fn (Assert $p) => $p->has('invoices.data', 0));
    }

    /** Two people have one draft open. The second one, on a page opened before the first saved, changes only a quantity. */
    public function test_what_somebody_else_chose_on_the_draft_stays_when_only_a_quantity_is_changed(): void
    {
        $this->company->update(['settings' => ['extra_currencies' => ['USD'], 'currency_rates' => ['USD' => 50]] + (array) $this->company->settings]);
        $this->as(UserRole::Owner);
        $s = $this->service(100);
        $old  = ['discount_reason' => null, 'notes' => null, 'currency' => 'EGP', 'exchange_rate' => null, 'invoice_date' => '2026-11-02', 'wht_rate' => null];
        $rows = fn (int $n) => [['service_id' => $s->id, 'quantity' => $n]];
        $i    = $this->draft($this->patient(), [[$s, 1]]);

        $theirs = ['discount_value' => 10, 'discount_reason' => 'Family', 'notes' => 'Call first', 'currency' => 'USD', 'exchange_rate' => 48, 'invoice_date' => '2026-11-01'];
        $this->save($i, $rows(1), ['discount', 'notes', 'currency', 'invoice_date'], $theirs + $old)->assertOk();
        $this->save($i, $rows(3), ["s{$s->id}.quantity"], $old)->assertOk()->assertJsonPath('invoice.discount_reason', 'Family');

        $i->refresh();
        $this->assertSame([10.0, 'Family', 'Call first', 'USD', 48.0, '2026-11-01', 270.0], [(float) $i->discount_value, $i->discount_reason, $i->notes, $i->currency, (float) $i->exchange_rate, $i->invoice_date->toDateString(), (float) $i->total]);

        // both wrote a discount: the later one stays
        $this->save($i, $rows(3), ['discount'], ['discount_value' => 5, 'discount_reason' => 'Staff'] + $old)->assertOk();
        $this->assertSame([5.0, 'Staff', 'USD'], [(float) $i->refresh()->discount_value, $i->discount_reason, $i->currency]);

        // a page opened before the update names nothing and writes everything, as before
        $this->fill($i, [[$s, 3]], $old);
        $this->assertSame([0.0, null, 'EGP'], [(float) $i->refresh()->discount_value, $i->discount_reason, $i->currency]);
    }

    public function test_the_withholding_rate_somebody_else_typed_stays(): void
    {
        $this->as(UserRole::Owner);
        $s = $this->service(100);
        $i = $this->draft($this->insured($this->contract(20)), [[$s, 1]], ['wht_rate' => 5]);
        $this->save($i, [['service_id' => $s->id, 'quantity' => 2, 'covered' => true]], ["s{$s->id}.quantity"], ['wht_rate' => 1])->assertOk();
        $this->assertEquals(5, $i->refresh()->wht_rate);
        $this->save($i, [['service_id' => $s->id, 'quantity' => 2, 'covered' => true]], ['wht_rate'], ['wht_rate' => 3])->assertOk();
        $this->assertEquals(3, $i->refresh()->wht_rate);
    }
}

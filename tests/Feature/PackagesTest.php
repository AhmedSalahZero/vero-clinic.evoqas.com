<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Package;
use App\Models\PackageSession;
use App\Models\Patient;
use App\Models\PatientPackage;
use App\Models\Service;
use App\Services\PatientCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/**
 * Phase 5, step 5 — prepaid packages. "Now" is Monday 2 Nov 2026. The package used here: 6 laser sessions for 1,800 + 14% VAT
 * (each session is worth 300), valid 180 days. Until a session is given its share of the value is NOT revenue: it waits in 2300.
 */
class PackagesTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    private Service $laser;
    private Package $pack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->laser = $this->service(300, 'derm', true);
        $this->pack = $this->template($this->laser, 'Laser — 6 sessions', 6, 1800, 180);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    // ── helpers ────────────────────────────────────────────────────────

    private function template(Service $service, string $name, int $sessions, float $price, ?int $days = null): Package
    {
        return Package::create(['company_id' => $this->company->id, 'name' => $name, 'name_ar' => 'باقة', 'service_id' => $service->id, 'sessions' => $sessions, 'price' => $price, 'validity_days' => $days, 'is_active' => true]);
    }

    private function post_(string $url, array $body = [])
    {
        Cache::flush();

        return $this->post($url, $body);
    }

    /** A package put on a draft invoice (the way a person does it), optionally filled in, then issued. */
    private function sold(?Patient $patient = null, array $extra = [], int $quantity = 1, ?Package $package = null, bool $issue = true): Invoice
    {
        $package ??= $this->pack;
        $patient ??= $this->patient();

        $this->post_('/packages/sell', ['patient_id' => $patient->id, 'package_id' => $package->id, 'quantity' => $quantity])->assertSessionHasNoErrors();
        $invoice = Invoice::query()->latest('id')->firstOrFail();

        if ($extra) {
            $this->putJson("/invoices/{$invoice->id}", array_merge(['lines' => [['package_id' => $package->id, 'quantity' => $quantity]], 'discount_type' => 'percent', 'discount_value' => 0], $extra))->assertOk();
        }
        if ($issue) {
            $this->post_("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        }

        return $invoice->refresh();
    }

    private function pp(?Invoice $invoice = null): PatientPackage
    {
        return PatientPackage::query()->when($invoice, fn ($q) => $q->where('invoice_id', $invoice->id))->orderBy('id')->firstOrFail();
    }

    private function giveSession(PatientPackage $pp, array $body = [])
    {
        return $this->post_("/packages/{$pp->id}/sessions", $body);
    }

    /** Sessions need no payment first: for tests about the accounting, not about the cash. */
    private function withoutPaymentRule(): void
    {
        $this->company->update(['settings' => ['packages_need_payment' => false]]);
    }

    private function unearned(): float
    {
        return round(PatientPackage::query()->get()->sum(fn (PatientPackage $p) => $p->unearned()), 2);
    }

    // ── who ────────────────────────────────────────────────────────────

    public function test_the_front_desk_and_managers_open_packages_others_do_not(): void
    {
        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Receptionist, UserRole::Cashier] as $role) {
            $this->signIn($role);
            $this->get('/packages')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Packages/Index'));
        }
        foreach ([UserRole::Accountant, UserRole::Doctor, UserRole::Nurse] as $role) {
            $this->signIn($role);
            $this->get('/packages')->assertForbidden();
        }
    }

    public function test_it_needs_the_packages_module(): void
    {
        $company = $this->makeCompany(['features' => ['packages' => false]]);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/packages')->assertForbidden();
    }

    public function test_counter_staff_can_find_a_patient_to_bill_without_the_appointments_screen(): void
    {
        $p = $this->patient(['name' => 'Salma Adel', 'phone' => '01001234567']);

        foreach ([UserRole::Cashier, UserRole::Accountant, UserRole::Receptionist] as $role) {
            $this->signIn($role);
            $r = $this->getJson('/billing/patients?q=Salma')->assertOk();
            $this->assertSame([$p->id], collect($r->json('patients'))->pluck('id')->all());
            $this->assertSame('Salma Adel', $r->json('patients.0.name'));
        }

        $this->getJson('/billing/patients?q=0100123')->assertOk()->assertJsonCount(1, 'patients');           // by phone
        $this->getJson('/billing/patients?q=S')->assertOk()->assertJson(['patients' => []]);                  // too short
        $other = Patient::factory()->create(['company_id' => Company::factory()->create()->id, 'name' => 'Salma Elsewhere']);
        $this->assertNotContains($other->id, collect($this->getJson('/billing/patients?q=Salma')->json('patients'))->pluck('id')->all(), 'only my own organization');

        $this->signIn(UserRole::Doctor);
        $this->getJson('/billing/patients?q=Salma')->assertForbidden();
    }

    // ── what is for sale ───────────────────────────────────────────────

    public function test_the_admin_and_manager_add_and_change_what_is_for_sale(): void
    {
        $this->signIn(UserRole::BranchManager);
        $peel = $this->service(500, 'derm');

        $this->post_('/package-templates', ['name' => 'Peel — 4', 'name_ar' => 'تقشير', 'service_id' => $peel->id, 'sessions' => 4, 'price' => 1600, 'validity_days' => 90, 'is_active' => true])->assertSessionHasNoErrors();

        $k = Package::where('name', 'Peel — 4')->firstOrFail();
        $this->assertSame(4, $k->sessions);
        $this->assertEquals(1600, $k->price);
        $this->assertSame(90, $k->validity_days);
        $this->assertDatabaseHas('audit_logs', ['event' => 'package.template_created', 'subject_id' => $k->id]);

        $this->put("/package-templates/{$k->id}", ['name' => 'Peel — 4', 'service_id' => $peel->id, 'sessions' => 4, 'price' => 1500, 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertEquals(1500, $k->fresh()->price);
        $this->assertFalse($k->fresh()->is_active);
        $this->assertNull($k->fresh()->validity_days);

        $this->get('/packages?tab=catalog')->assertInertia(fn (Assert $p) => $p->where('tab', 'catalog')->has('templates', 2)->where('can_manage', true)->has('services'));
    }

    public function test_the_front_desk_cannot_change_what_is_for_sale(): void
    {
        $this->signIn(UserRole::Receptionist);

        $this->post_('/package-templates', ['name' => 'X', 'service_id' => $this->laser->id, 'sessions' => 3, 'price' => 100])->assertForbidden();
        $this->put("/package-templates/{$this->pack->id}", ['name' => 'X', 'service_id' => $this->laser->id, 'sessions' => 3, 'price' => 1])->assertForbidden();
        $this->assertEquals(1800, $this->pack->fresh()->price);
        $this->get('/packages')->assertInertia(fn (Assert $p) => $p->where('can_manage', false));
    }

    public function test_a_package_needs_a_real_service_a_sensible_number_of_sessions_and_a_price(): void
    {
        $this->signIn(UserRole::Owner);
        $off = Service::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        $theirs = Service::factory()->create(['company_id' => Company::factory()->create()->id]);
        $ok = ['name' => 'X', 'service_id' => $this->laser->id, 'sessions' => 3, 'price' => 100];

        $this->post_('/package-templates', array_merge($ok, ['name' => '']))->assertSessionHasErrors('name');
        $this->post_('/package-templates', array_merge($ok, ['service_id' => $off->id]))->assertSessionHasErrors('service_id');
        $this->post_('/package-templates', array_merge($ok, ['service_id' => $theirs->id]))->assertSessionHasErrors('service_id');
        $this->post_('/package-templates', array_merge($ok, ['sessions' => 0]))->assertSessionHasErrors('sessions');
        $this->post_('/package-templates', array_merge($ok, ['sessions' => 201]))->assertSessionHasErrors('sessions');
        $this->post_('/package-templates', array_merge($ok, ['price' => -1]))->assertSessionHasErrors('price');
        $this->post_('/package-templates', array_merge($ok, ['validity_days' => 0]))->assertSessionHasErrors('validity_days');
        $this->assertSame(1, Package::count());
    }

    // ── selling ────────────────────────────────────────────────────────

    public function test_selling_a_package_puts_it_on_a_draft_invoice(): void
    {
        $this->signIn(UserRole::Cashier);
        $patient = $this->patient();

        $this->post_('/packages/sell', ['patient_id' => $patient->id, 'package_id' => $this->pack->id])->assertRedirect('/invoices/'.(Invoice::firstOrFail()->id));

        $invoice = Invoice::firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertSame($patient->id, $invoice->patient_id);
        $line = $invoice->lines()->firstOrFail();
        $this->assertSame($this->pack->id, $line->package_id);
        $this->assertSame($this->laser->id, $line->service_id, 'the service each session is');
        $this->assertSame('pkg', $line->category);
        $this->assertSame('derm', $line->package_category);
        $this->assertSame(6, $line->package_sessions);
        $this->assertSame(180, $line->package_validity_days);
        $this->assertEquals(1800, $line->unit_price);
        $this->assertFalse($line->covered, 'a package is always paid by the patient');
        $this->assertTrue($line->taxable);
        $this->assertEquals(2052, $invoice->total, '1,800 + 14% VAT');
        $this->assertSame(0, PatientPackage::count(), 'nothing is sold until the invoice is issued');
        $this->assertDatabaseHas('audit_logs', ['event' => 'package.sell', 'subject_id' => $invoice->id]);
    }

    public function test_several_packages_at_once(): void
    {
        $this->signIn(UserRole::Owner);

        $invoice = $this->sold(null, [], 2);

        $this->assertEquals(4104, $invoice->total);
        $this->assertSame(['PK-2026-11-00001', 'PK-2026-11-00002'], PatientPackage::orderBy('id')->pluck('number')->all());
        $this->assertSame([1800.0, 1800.0], PatientPackage::orderBy('id')->get()->map(fn ($p) => (float) $p->value)->all());
        $this->assertSame([252.0, 252.0], PatientPackage::orderBy('id')->get()->map(fn ($p) => (float) $p->vat)->all());
        $this->assertSame(-3600.0, $this->ledger('2300'));
    }

    public function test_a_package_that_is_not_for_sale_cannot_be_sold(): void
    {
        $this->signIn(UserRole::Owner);
        $patient = $this->patient();
        $this->pack->update(['is_active' => false]);
        $theirs = Package::create(['company_id' => Company::factory()->create()->id, 'name' => 'T', 'service_id' => Service::factory()->create()->id, 'sessions' => 2, 'price' => 10]);

        $this->post_('/packages/sell', ['patient_id' => $patient->id, 'package_id' => $this->pack->id])->assertSessionHasErrors('package_id');
        $this->post_('/packages/sell', ['patient_id' => $patient->id, 'package_id' => $theirs->id])->assertSessionHasErrors('package_id');
        $this->post_('/packages/sell', ['patient_id' => 999999, 'package_id' => $this->pack->id])->assertSessionHasErrors('patient_id');
        $this->pack->update(['is_active' => true]);
        $this->post_('/packages/sell', ['patient_id' => $patient->id, 'package_id' => $this->pack->id, 'quantity' => 21])->assertSessionHasErrors('quantity');
        $this->assertSame(0, Invoice::count());
    }

    public function test_an_insured_patient_pays_a_package_himself(): void
    {
        $this->signIn(UserRole::Owner);
        $contract = $this->insurer();
        $patient = $this->insuredPatient($contract);

        $invoice = $this->sold($patient);

        $this->assertNotNull($invoice->insurer_id);
        $this->assertEquals(2052, $invoice->patient_share);
        $this->assertEquals(0, $invoice->insurer_share, 'the insurer is not asked to pay for a package');
    }

    public function test_the_invoice_page_offers_the_packages_and_takes_them_on_a_draft(): void
    {
        $this->signIn(UserRole::Owner);
        $invoice = $this->sold(null, [], 1, null, false);
        $consult = $this->service(450);

        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->has('packages', 1)->where('packages.0.id', $this->pack->id)->where('packages.0.sessions', 6)->where('packages.0.price', 1800)->where('packages.0.taxable', true)
            ->where('lines.0.package_id', $this->pack->id)->where('lines.0.package_sessions', 6)->where('lines.0.service_id', null));

        $this->putJson("/invoices/{$invoice->id}", ['lines' => [['package_id' => $this->pack->id, 'quantity' => 1], ['service_id' => $consult->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0])->assertOk();
        $this->assertSame(2, $invoice->lines()->count());
        $this->assertEquals(2502, $invoice->fresh()->total);

        $both = ['lines' => [['package_id' => $this->pack->id, 'service_id' => $consult->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0];
        $this->putJson("/invoices/{$invoice->id}", $both)->assertStatus(422)->assertJsonValidationErrors('lines.0.service_id');
        $this->putJson("/invoices/{$invoice->id}", ['lines' => [['quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0])->assertStatus(422);
        $theirs = Package::create(['company_id' => Company::factory()->create()->id, 'name' => 'T', 'service_id' => Service::factory()->create()->id, 'sessions' => 2, 'price' => 10]);
        $this->putJson("/invoices/{$invoice->id}", ['lines' => [['package_id' => $theirs->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0])->assertStatus(422);

        $this->putJson("/invoices/{$invoice->id}", ['lines' => [['package_id' => $this->pack->id, 'quantity' => 25]], 'discount_type' => 'percent', 'discount_value' => 0])->assertOk();
        $this->assertSame(20, $invoice->lines()->firstOrFail()->quantity, 'no more than 20 packages at once');
    }

    // ── the sale in the books ──────────────────────────────────────────

    public function test_issuing_the_invoice_makes_the_patients_package_and_holds_its_value_as_unearned(): void
    {
        $this->signIn(UserRole::Owner);
        $patient = $this->patient();

        $invoice = $this->sold($patient);

        $this->assertEquals([['1100', 2052.0, 0.0], ['2100', 0.0, 252.0], ['2300', 0.0, 1800.0]], $this->linesOf($invoice->journal_entry_id));
        $this->assertSame(-1800.0, $this->ledger('2300'), 'held as a liability');
        $this->assertSame(0.0, $this->ledger('4040'), 'not revenue yet');

        $pp = $this->pp($invoice);
        $this->assertSame('PK-2026-11-00001', $pp->number);
        $this->assertSame($patient->id, $pp->patient_id);
        $this->assertSame('Laser — 6 sessions', $pp->name);
        $this->assertSame('derm', $pp->category);
        $this->assertSame(6, $pp->sessions_total);
        $this->assertSame(0, $pp->sessions_used);
        $this->assertEquals(1800, $pp->value);
        $this->assertEquals(252, $pp->vat);
        $this->assertEquals(0, $pp->discount);
        $this->assertEquals(0, $pp->recognized);
        $this->assertSame('active', $pp->status);
        $this->assertSame('2026-11-02', $pp->sold_on->toDateString());
        $this->assertSame('2027-05-01', $pp->expires_on->toDateString(), '180 days later');
        $this->assertSame(1800.0, $pp->unearned());
        $this->assertDatabaseHas('audit_logs', ['event' => 'package.created', 'subject_id' => $pp->id]);
    }

    public function test_a_discount_on_a_package_is_booked_when_it_is_sold(): void
    {
        $this->signIn(UserRole::Owner);

        $invoice = $this->sold(null, ['discount_type' => 'percent', 'discount_value' => 10, 'discount_reason' => 'Opening offer']);

        $this->assertEquals([['1100', 1846.8, 0.0], ['2100', 0.0, 226.8], ['2300', 0.0, 1800.0], ['4090', 180.0, 0.0]], $this->linesOf($invoice->journal_entry_id));
        $pp = $this->pp($invoice);
        $this->assertEquals(180, $pp->discount);
        $this->assertEquals(226.8, $pp->vat);
        $this->assertSame(1846.8, $pp->price(), 'what the patient pays');
    }

    // ── sessions ───────────────────────────────────────────────────────

    public function test_each_session_moves_its_share_of_the_unearned_value_to_revenue(): void
    {
        $this->signIn(UserRole::Owner);
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $pp = $this->pp($this->sold());

        $this->giveSession($pp, ['doctor_id' => $doctor->id, 'notes' => 'First pass'])->assertSessionHasNoErrors();

        $s = PackageSession::firstOrFail();
        $this->assertSame(1, $s->number);
        $this->assertEquals(300, $s->value);
        $this->assertSame($doctor->id, $s->doctor_id);
        $this->assertSame('First pass', $s->notes);
        $this->assertSame('2026-11-02', $s->performed_on->toDateString());
        $this->assertSame('given', $s->status);
        $this->assertEquals([['2300', 300.0, 0.0], ['4040', 0.0, 300.0]], $this->linesOf($s->journal_entry_id));

        $pp->refresh();
        $this->assertSame(1, $pp->sessions_used);
        $this->assertEquals(300, $pp->recognized);
        $this->assertSame(1500.0, $pp->unearned());
        $this->assertSame(-1500.0, $this->ledger('2300'));
        $this->assertSame(-300.0, $this->ledger('4040'), 'now it is revenue');
        $this->assertDatabaseHas('audit_logs', ['event' => 'package.session', 'subject_id' => $s->id]);
    }

    public function test_giving_every_session_completes_the_package_and_leaves_nothing_unearned(): void
    {
        $this->signIn(UserRole::Owner);
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $pp = $this->pp($this->sold());

        foreach (range(1, 6) as $n) {
            $this->giveSession($pp)->assertSessionHasNoErrors();
        }

        $pp->refresh();
        $this->assertSame('completed', $pp->status);
        $this->assertSame(6, $pp->sessions_used);
        $this->assertEquals(1800, $pp->recognized);
        $this->assertNotNull($pp->closed_at);
        $this->assertSame(0.0, $pp->unearned());
        $this->assertSame(0.0, $this->ledger('2300'));
        $this->assertSame(-1800.0, $this->ledger('4040'));
        $this->assertSame([1, 2, 3, 4, 5, 6], PackageSession::orderBy('id')->pluck('number')->all());

        $this->giveSession($pp)->assertSessionHasErrors('package');                                                    // nothing left
        $this->assertSame(6, PackageSession::count());
    }

    public function test_the_shares_always_add_up_to_the_value_even_when_it_does_not_divide(): void
    {
        $this->signIn(UserRole::Owner);
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $peel = $this->template($this->service(400, 'derm'), 'Peel — 3', 3, 1000);
        $pp = $this->pp($this->sold(null, [], 1, $peel));

        foreach (range(1, 3) as $n) {
            $this->giveSession($pp);
        }

        $this->assertSame([333.33, 333.34, 333.33], PackageSession::orderBy('id')->get()->map(fn ($s) => (float) $s->value)->all());
        $this->assertSame(0.0, $this->ledger('2300'));
        $this->assertSame(-1000.0, $this->ledger('4040'));
    }

    public function test_sessions_follow_payments_when_the_rule_is_on(): void
    {
        $this->signIn(UserRole::Owner);
        $this->openShift();
        $invoice = $this->sold();
        $pp = $this->pp($invoice);

        $this->giveSession($pp)->assertSessionHasErrors('package');                                                    // nothing paid yet
        $this->assertStringContainsString('0 of the 6', session('errors')->first('package'));

        $this->pay($invoice, ['method' => 'cash', 'amount' => 1026])->assertSessionHasNoErrors();                  // half
        foreach ([1, 2, 3] as $n) {
            $this->giveSession($pp)->assertSessionHasNoErrors();
        }
        $this->giveSession($pp)->assertSessionHasErrors('package');                                                    // the 4th is not paid for yet
        $this->assertSame(3, $pp->fresh()->sessions_used);

        $this->pay($invoice, ['method' => 'cash', 'amount' => 1026])->assertSessionHasNoErrors();
        $this->giveSession($pp)->assertSessionHasNoErrors();
        $this->assertSame(4, $pp->fresh()->sessions_used);
    }

    public function test_sessions_may_be_given_before_payment_when_the_rule_is_off(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $pp = $this->pp($this->sold());

        $this->giveSession($pp)->assertSessionHasNoErrors();
        $this->assertSame(1, $pp->fresh()->sessions_used);
    }

    public function test_a_session_has_a_valid_date_doctor_and_month(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $pp = $this->pp($this->sold());
        $nurse = $this->makeUser(UserRole::Nurse, $this->company);
        $stranger = $this->makeUser(UserRole::Doctor, $this->makeCompany());

        $this->giveSession($pp, ['performed_on' => '2026-12-01'])->assertSessionHasErrors('performed_on');             // not in the future
        $this->giveSession($pp, ['performed_on' => '2026-10-01'])->assertSessionHasErrors('performed_on');             // not before it was sold
        $this->giveSession($pp, ['doctor_id' => $nurse->id])->assertSessionHasErrors('doctor_id');
        $this->giveSession($pp, ['doctor_id' => $stranger->id])->assertSessionHasErrors('doctor_id');
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 11, 'status' => 'closed']);
        $this->giveSession($pp)->assertSessionHasErrors('performed_on');                                                // the month is closed

        $this->assertSame(0, PackageSession::count());
        $this->assertSame(0, $pp->fresh()->sessions_used);
    }

    public function test_a_package_that_ran_out_of_time_gives_no_more_sessions(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $pp = $this->pp($this->sold());
        $pp->update(['expires_on' => '2026-11-01']);

        $this->giveSession($pp)->assertSessionHasErrors('package');

        $this->get('/packages')->assertInertia(fn (Assert $p) => $p->where('packages.data.0.time_up', true)->where('packages.data.0.can_session', false));
    }

    public function test_the_front_desk_records_sessions_and_a_doctor_cannot_open_the_screen(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $pp = $this->pp($this->sold());

        foreach ([UserRole::Receptionist, UserRole::Cashier] as $role) {
            $this->signIn($role);
            $this->giveSession($pp)->assertSessionHasNoErrors();
        }
        $this->signIn(UserRole::Doctor);
        $this->giveSession($pp)->assertForbidden();
        $this->assertSame(2, $pp->fresh()->sessions_used);
    }

    // ── undoing a session ──────────────────────────────────────────────

    public function test_a_session_given_by_mistake_is_undone_and_its_entry_reversed(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $pp = $this->pp($this->sold());
        foreach (range(1, 6) as $n) {
            $this->giveSession($pp);
        }
        $this->assertSame('completed', $pp->fresh()->status);
        $s = PackageSession::orderBy('id')->get()[5];

        $this->signIn(UserRole::BranchManager);
        $this->post_("/package-sessions/{$s->id}/void", [])->assertSessionHasErrors('reason');
        $this->post_("/package-sessions/{$s->id}/void", ['reason' => 'Patient did not come'])->assertSessionHasNoErrors();

        $s->refresh();
        $this->assertSame('voided', $s->status);
        $this->assertSame('Patient did not come', $s->void_reason);
        $this->assertTrue(JournalEntry::withoutGlobalScopes()->findOrFail($s->journal_entry_id)->isReversed());
        $pp->refresh();
        $this->assertSame('active', $pp->status, 'a completed package is open again');
        $this->assertSame(5, $pp->sessions_used);
        $this->assertEquals(1500, $pp->recognized);
        $this->assertNull($pp->closed_at);
        $this->assertSame(-300.0, $this->ledger('2300'));
        $this->assertSame(-1500.0, $this->ledger('4040'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'package.session_voided', 'subject_id' => $s->id]);

        $this->post_("/package-sessions/{$s->id}/void", ['reason' => 'Again'])->assertStatus(422);
        $this->giveSession($pp)->assertSessionHasNoErrors();                                                            // and it can be given again
        $this->assertSame('completed', $pp->fresh()->status);
    }

    public function test_only_the_admin_and_the_manager_undo_a_session(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $pp = $this->pp($this->sold());
        $this->giveSession($pp);
        $s = PackageSession::firstOrFail();

        foreach ([UserRole::Receptionist, UserRole::Cashier] as $role) {
            $this->signIn($role);
            $this->post_("/package-sessions/{$s->id}/void", ['reason' => 'x'])->assertForbidden();
        }
        $this->assertSame('given', $s->fresh()->status);
    }

    public function test_the_package_still_ends_at_exactly_its_value_after_a_session_in_the_middle_was_undone(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $peel = $this->template($this->service(400, 'derm'), 'Peel — 3', 3, 1000);
        $pp = $this->pp($this->sold(null, [], 1, $peel));
        $this->giveSession($pp);
        $this->giveSession($pp);
        $first = PackageSession::orderBy('id')->firstOrFail();

        $this->post_("/package-sessions/{$first->id}/void", ['reason' => 'Wrong patient'])->assertSessionHasNoErrors();
        $this->giveSession($pp);
        $this->giveSession($pp);

        $pp->refresh();
        $this->assertSame('completed', $pp->status);
        $this->assertEquals(1000, $pp->recognized, 'exactly its value');
        $this->assertSame(0.0, $this->ledger('2300'));
        $this->assertSame(-1000.0, $this->ledger('4040'));
        $this->assertSame([1, 2, 3, 4], PackageSession::orderBy('id')->pluck('number')->all());
    }

    // ── cancelling and expiring ────────────────────────────────────────

    public function test_cancelling_gives_back_what_was_paid_for_the_sessions_not_given(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $patient = $this->patient();
        $invoice = $this->sold($patient, ['discount_type' => 'percent', 'discount_value' => 10, 'discount_reason' => 'Opening offer']);
        $pp = $this->pp($invoice);
        $this->giveSession($pp);
        $this->giveSession($pp);                                                                                         // 600 of the 1,800 earned

        $this->post_("/packages/{$pp->id}/cancel", ['reason' => 'Moving abroad'])->assertSessionHasNoErrors();

        $pp->refresh();
        $this->assertSame('cancelled', $pp->status);
        $this->assertEquals(1231.2, $pp->released, 'two thirds of the 1,846.80 he paid');
        $this->assertSame('Moving abroad', $pp->cancel_reason);
        $this->assertNotNull($pp->closed_at);
        $this->assertSame(0.0, $pp->unearned());
        $this->assertSame(1231.2, PatientCredit::balance($patient->id));
        $this->assertSame(-1231.2, $this->ledger('2300'), 'the liability is now his credit');
        $this->assertSame(60.0, $this->ledger('4090'), 'the discount of the sessions given stays: 180 less the 120 given back');
        $this->assertSame(-75.6, $this->ledger('2100'), 'the VAT of the sessions given stays: 226.80 less the 151.20 given back');
        $this->assertDatabaseHas('audit_logs', ['event' => 'package.cancelled', 'subject_id' => $pp->id]);

        // he can use that credit on his next invoice, or have it refunded, with the usual rules
        $next = $this->issuedInvoice([[$this->service(500), 1]], [], $patient);
        $this->post_("/invoices/{$next->id}/payments", ['credit_amount' => 500])->assertSessionHasNoErrors();
        $this->assertSame(731.2, PatientCredit::balance($patient->id));
    }

    public function test_cancelling_an_unused_package_with_no_vat_posts_nothing(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $plain = $this->template($this->service(200, 'proc'), 'Physio — 5', 5, 1000);
        $patient = $this->patient();
        $pp = $this->pp($this->sold($patient, [], 1, $plain));
        $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count();

        $this->post_("/packages/{$pp->id}/cancel", ['reason' => 'Changed his mind'])->assertSessionHasNoErrors();

        $this->assertSame($entries, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count(), 'the value was already held with the patient credits');
        $this->assertSame(1000.0, PatientCredit::balance($patient->id));
        $this->assertSame(-1000.0, $this->ledger('2300'));
    }

    public function test_a_package_that_is_done_or_already_cancelled_cannot_be_cancelled(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $done = $this->pp($this->sold());
        foreach (range(1, 6) as $n) {
            $this->giveSession($done);
        }
        $other = $this->pp($this->sold());

        $this->post_("/packages/{$done->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('package');
        $this->post_("/packages/{$other->id}/cancel", [])->assertSessionHasErrors('reason');
        $this->post_("/packages/{$other->id}/cancel", ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->post_("/packages/{$other->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('package');

        $this->signIn(UserRole::Receptionist);
        $this->post_("/packages/{$done->id}/cancel", ['reason' => 'x'])->assertForbidden();
    }

    public function test_a_cancelled_package_locks_its_invoice(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $invoice = $this->sold();
        $this->post_("/packages/{$this->pp($invoice)->id}/cancel", ['reason' => 'x']);

        $this->post_("/invoices/{$invoice->id}/draft")->assertSessionHasErrors('invoice');
        $this->post_("/invoices/{$invoice->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('invoice');
        $this->assertSame('issued', $invoice->fresh()->status);
    }

    public function test_what_was_never_used_becomes_revenue_when_the_package_runs_out_of_time(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $pp = $this->pp($this->sold());
        $this->giveSession($pp);

        $this->post_("/packages/{$pp->id}/expire")->assertSessionHasErrors('package');                              // still has time
        $pp->update(['expires_on' => '2026-11-01']);
        $this->post_("/packages/{$pp->id}/expire")->assertSessionHasNoErrors();

        $pp->refresh();
        $this->assertSame('expired', $pp->status);
        $this->assertEquals(1800, $pp->recognized);
        $this->assertSame(0.0, $pp->unearned());
        $this->assertSame(0.0, $this->ledger('2300'));
        $this->assertSame(-1800.0, $this->ledger('4040'), '300 from the session and 1,500 that was never used');
        $this->assertDatabaseHas('audit_logs', ['event' => 'package.expired', 'subject_id' => $pp->id]);

        $this->post_("/packages/{$pp->id}/expire")->assertSessionHasErrors('package');
        $this->giveSession($pp)->assertSessionHasErrors('package');
    }

    // ── the invoice and its packages ───────────────────────────────────

    public function test_before_any_session_the_invoice_can_be_set_back_to_draft_and_issued_again(): void
    {
        $this->signIn(UserRole::Owner);
        $invoice = $this->sold();
        $this->assertSame(1, PatientPackage::count());

        $this->post_("/invoices/{$invoice->id}/draft")->assertSessionHasNoErrors();

        $this->assertSame(0, PatientPackage::count(), 'the package goes with the sale');
        $this->assertSame(0.0, $this->ledger('2300'));

        $this->post_("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame(1, PatientPackage::count());
        $this->assertSame(-1800.0, $this->ledger('2300'));
    }

    public function test_once_a_session_was_given_the_invoice_cannot_be_changed_and_a_credit_note_is_refused(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $invoice = $this->sold();
        $this->giveSession($this->pp($invoice));

        $this->post_("/invoices/{$invoice->id}/draft")->assertSessionHasErrors('invoice');
        $this->post_("/invoices/{$invoice->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('invoice');
        $this->post_("/invoices/{$invoice->id}/credit-notes", ['lines' => [['invoice_line_id' => $invoice->lines()->firstOrFail()->id, 'quantity' => 1]], 'reason' => 'x'])->assertSessionHasErrors('lines.0.quantity');
        $this->assertSame('issued', $invoice->fresh()->status);
        $this->assertSame(1, PatientPackage::count());
        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->where('can.change_issued', false));
    }

    // ── the screens ────────────────────────────────────────────────────

    public function test_the_list_adds_up_filters_and_searches(): void
    {
        $this->signIn(UserRole::Owner);
        $this->openShift();
        $ann = $this->patient(['name' => 'Zyzzx Mostafa']);
        $a = $this->sold($ann);                                                       // paid in full, nothing given
        $this->pay($a, ['method' => 'cash', 'amount' => 2052]);
        $b = $this->sold();                                                           // half paid
        $this->pay($b, ['method' => 'cash', 'amount' => 1026]);
        $c = $this->sold();                                                           // done
        $this->pay($c, ['method' => 'cash', 'amount' => 2052]);
        foreach (range(1, 6) as $n) {
            $this->giveSession($this->pp($c));
        }

        $this->get('/packages')->assertInertia(fn (Assert $p) => $p->where('counts.all', 3)->where('counts.active', 1)->where('counts.partial', 1)->where('counts.completed', 1)->where('counts.expired', 0)->where('counts.cancelled', 0)
            ->where('tiles.active', 2)->where('tiles.sessions', 12)->where('tiles.unearned', 3600)->where('need_payment', true));
        $this->get('/packages?status=partial')->assertInertia(fn (Assert $p) => $p->has('packages.data', 1)->where('packages.data.0.state', 'partial')->where('packages.data.0.paid', 1026)->where('packages.data.0.price', 2052)
            ->where('packages.data.0.allowed', 3)->where('packages.data.0.can_session', true)->where('packages.data.0.next_value', 300));
        $this->get('/packages?status=active')->assertInertia(fn (Assert $p) => $p->has('packages.data', 1)->where('packages.data.0.patient.name', 'Zyzzx Mostafa')->where('packages.data.0.paid', 2052)->where('packages.data.0.used', 0)->where('packages.data.0.total', 6));
        $this->get('/packages?status=completed')->assertInertia(fn (Assert $p) => $p->has('packages.data', 1)->where('packages.data.0.used', 6)->where('packages.data.0.can_session', false));
        $this->get('/packages?q=Zyzzx')->assertInertia(fn (Assert $p) => $p->has('packages.data', 1));
        $this->get('/packages?q=PK-2026-11-00002')->assertInertia(fn (Assert $p) => $p->has('packages.data', 1)->where('packages.data.0.state', 'partial'));
    }

    public function test_the_package_page_shows_its_sessions_entries_and_the_invoice(): void
    {
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $invoice = $this->sold();
        $pp = $this->pp($invoice);
        $this->giveSession($pp);

        $this->get("/packages/{$pp->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Packages/Show')
            ->where('package.number', 'PK-2026-11-00001')->where('package.used', 1)->where('package.recognized', 300)->where('package.unearned', 1500)->where('package.value', 1800)->where('package.vat', 252)
            ->has('sessions', 1)->where('sessions.0.value', 300)->where('invoice.number', $invoice->number)->has('entries', 1)->where('entries.0.lines.0.code', '2300')
            ->where('can.session', true)->where('can.manage', true));

        $this->signIn(UserRole::Receptionist);
        $this->get("/packages/{$pp->id}")->assertInertia(fn (Assert $p) => $p->where('can.manage', false));
    }

    public function test_the_patient_profile_lists_the_packages(): void
    {
        $this->signIn(UserRole::Owner);
        $patient = $this->patient();
        $this->sold($patient);

        $this->get("/patients/{$patient->id}?tab=bill")->assertInertia(fn (Assert $p) => $p->has('packages', 1)->where('packages.0.number', 'PK-2026-11-00001')->where('packages.0.used', 0)->where('packages.0.total', 6));

        $this->signIn(UserRole::Nurse);                                                                              // no packages screen: no list
        $this->get("/patients/{$patient->id}")->assertInertia(fn (Assert $p) => $p->has('packages', 0));
    }

    // ── the books agree ────────────────────────────────────────────────

    public function test_what_the_books_hold_in_patient_credits_is_the_credit_plus_the_unearned_value_of_packages(): void
    {
        $this->signIn(UserRole::Owner);
        $this->openShift();
        $this->withoutPaymentRule();
        $this->signIn(UserRole::Owner);
        $this->openShift(0);
        $one = $this->patient();
        $two = $this->patient();

        $this->post_("/patients/{$one->id}/advances", ['method' => 'cash', 'amount' => 500])->assertSessionHasNoErrors();      // credit 500
        $p1 = $this->pp($this->sold($one));
        $this->giveSession($p1);
        $this->giveSession($p1);                                                                                                      // 1,200 left unearned
        $p2 = $this->pp($this->sold($two));
        $this->post_("/packages/{$p2->id}/cancel", ['reason' => 'x']);                                                            // 2,052 back as credit (1,800 + the VAT)

        $credits = PatientCredit::balance($one->id) + PatientCredit::balance($two->id);

        $this->assertSame(2552.0, $credits);
        $this->assertSame(1200.0, $this->unearned());
        $this->assertSame(3752.0, -$this->ledger('2300'), 'the books: 500 + 1,200 + 2,052');
        $this->assertSame(round($credits + $this->unearned(), 2), -$this->ledger('2300'));
    }

    // ── the setting, isolation and deletion ────────────────────────────

    public function test_sessions_following_payments_is_a_setting(): void
    {
        $this->signIn(UserRole::Owner);

        $this->assertTrue((bool) $this->company->fresh()->setting('packages_need_payment'), 'on from the start');

        $this->patch('/settings/accounting', [
            'vat_rate' => 14, 'wht_sales' => 1, 'wht_purchases' => 1, 'rounding' => 'two', 'fiscal_year_start' => 1, 'posting_mode' => 'auto', 'period_lock' => 'monthly',
            'packages_need_payment' => false, 'currency' => 'EGP',
        ])->assertSessionHasNoErrors();

        $this->assertFalse((bool) $this->company->fresh()->setting('packages_need_payment'));
    }

    public function test_another_organizations_packages_do_not_exist_for_me(): void
    {
        $other = Company::factory()->create();
        $patient = Patient::factory()->create(['company_id' => $other->id]);
        $invoice = Invoice::create(['company_id' => $other->id, 'patient_id' => $patient->id, 'invoice_date' => '2026-11-02', 'currency' => 'EGP', 'status' => 'issued']);
        $pp = PatientPackage::create(['company_id' => $other->id, 'number' => 'PK-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'patient_id' => $patient->id, 'invoice_id' => $invoice->id,
            'name' => 'Theirs', 'sessions_total' => 3, 'value' => 100, 'sold_on' => '2026-11-02']);
        $template = Package::create(['company_id' => $other->id, 'name' => 'T', 'service_id' => Service::factory()->create(['company_id' => $other->id])->id, 'sessions' => 2, 'price' => 10]);

        $this->signIn(UserRole::Owner);
        $this->get('/packages')->assertInertia(fn (Assert $p) => $p->has('packages.data', 0)->has('templates', 1));
        $this->get("/packages/{$pp->id}")->assertNotFound();
        $this->giveSession($pp)->assertNotFound();
        $this->post_("/packages/{$pp->id}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->post_("/packages/{$pp->id}/expire")->assertNotFound();
        $this->put("/package-templates/{$template->id}", ['name' => 'x', 'service_id' => $this->laser->id, 'sessions' => 1, 'price' => 1])->assertNotFound();
    }

    public function test_deleting_an_organization_removes_its_packages_and_sessions(): void
    {
        $this->company->update(['name' => 'Doomed']);
        $this->withoutPaymentRule();
        $this->company->update(['name' => 'Doomed']);
        $this->signIn(UserRole::Owner);
        $this->giveSession($this->pp($this->sold()));

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$this->company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        foreach (['packages', 'patient_packages', 'package_sessions'] as $table) {
            $this->assertSame(0, DB::table($table)->where('company_id', $this->company->id)->count(), $table);
        }
    }

    public function test_the_note_of_a_package_for_sale_is_kept_and_shown(): void
    {
        $this->signIn(UserRole::Owner);
        $this->post_('/package-templates', ['name' => 'Peel', 'service_id' => $this->laser->id, 'sessions' => 4, 'price' => 900, 'notes' => 'Winter only'])->assertSessionHasNoErrors();

        $this->get('/packages?tab=catalog')->assertInertia(fn (Assert $p) => $p->where('templates', fn ($t) => collect($t)->firstWhere('name', 'Peel')['notes'] === 'Winter only'));
    }

    public function test_a_package_is_found_by_the_phone_of_the_patient(): void
    {
        $this->signIn(UserRole::Owner);
        $this->sold($this->patient(['name' => 'Salma Adel', 'phone' => '0122 558 1001', 'phone_normal' => Patient::normalizePhone('0122 558 1001')]));
        $this->sold($this->patient(['name' => 'Omar Nabil', 'phone' => '0100 777 8888', 'phone_normal' => Patient::normalizePhone('0100 777 8888')]));

        foreach (['01225581001', '0122 558 1001', '٠١٢٢٥٥٨١٠٠١'] as $typed) {
            $this->get('/packages?q='.urlencode($typed))->assertInertia(fn (Assert $p) => $p->has('packages.data', 1)->where('packages.data.0.patient.name', 'Salma Adel'));
        }
    }
}

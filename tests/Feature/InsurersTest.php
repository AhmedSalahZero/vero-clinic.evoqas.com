<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ContractService;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\Patient;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Phase 5, step 1 — insurers, corporate clients and their contracts. "Now" is frozen at 1 Nov 2026. */
class InsurersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-01 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function company(): \App\Models\Company
    {
        return $this->makeCompany(['features' => ['insurance' => true]]);
    }

    private function insurerData(array $over = []): array
    {
        return array_merge(['name' => 'MedNet Insurance', 'name_ar' => 'ميدنت', 'type' => 'insurance', 'credit_terms_days' => 45, 'credit_limit' => 500000], $over);
    }

    private function contractData(array $over = []): array
    {
        return array_merge(['name' => '2026 contract', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'copay_percent' => 20, 'unlisted_covered' => true, 'items' => []], $over);
    }

    // ── who ────────────────────────────────────────────────────────────

    public function test_the_admin_manager_and_accountant_may_open_insurers_others_may_not(): void
    {
        $company = $this->company();

        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Accountant] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/insurers')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Insurers/Index'));
        }
        foreach ([UserRole::Receptionist, UserRole::Doctor, UserRole::Nurse, UserRole::Cashier] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/insurers')->assertForbidden();
        }
    }

    public function test_without_the_insurance_module_there_is_no_insurers_screen(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => false]]);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/insurers')->assertForbidden();
    }

    // ── insurers ───────────────────────────────────────────────────────

    public function test_an_insurer_is_added_and_recorded(): void
    {
        $company = $this->company();
        $owner = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/insurers', $this->insurerData())->assertSessionHasNoErrors();

        $i = Insurer::firstOrFail();
        $this->assertSame($company->id, $i->company_id);
        $this->assertSame('MedNet Insurance', $i->name);
        $this->assertSame(45, $i->credit_terms_days);
        $this->assertEquals(500000, $i->credit_limit);
        $this->assertTrue($i->is_active);
        $this->assertSame($owner->id, $i->created_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'insurer.created', 'company_id' => $company->id, 'subject_id' => $i->id]);
    }

    public function test_the_insurer_rules(): void
    {
        $company = $this->company();
        Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Existing']);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->post('/insurers', $this->insurerData(['name' => '']))->assertSessionHasErrors('name');
        $this->post('/insurers', $this->insurerData(['name' => 'Existing']))->assertSessionHasErrors('name');
        $this->post('/insurers', $this->insurerData(['type' => 'charity']))->assertSessionHasErrors('type');
        $this->post('/insurers', $this->insurerData(['credit_terms_days' => 400]))->assertSessionHasErrors('credit_terms_days');
        $this->post('/insurers', $this->insurerData(['credit_limit' => -1]))->assertSessionHasErrors('credit_limit');
        $this->post('/insurers', $this->insurerData(['email' => 'not-an-email']))->assertSessionHasErrors('email');
        $this->assertSame(1, Insurer::count());

        $this->post('/insurers', $this->insurerData(['name' => 'No limit', 'credit_limit' => '']))->assertSessionHasNoErrors();
        $this->assertNull(Insurer::where('name', 'No limit')->firstOrFail()->credit_limit, 'no limit');
    }

    public function test_two_organizations_may_have_an_insurer_of_the_same_name(): void
    {
        $a = $this->company();
        $b = $this->company();
        Insurer::factory()->create(['company_id' => $a->id, 'name' => 'MedNet']);

        $this->actingAs($this->makeUser(UserRole::Owner, $b))->post('/insurers', $this->insurerData(['name' => 'MedNet']))->assertSessionHasNoErrors();
    }

    public function test_an_insurer_is_edited_and_switched_off_never_deleted(): void
    {
        $company = $this->company();
        $i = Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Old name']);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->patch("/insurers/{$i->id}", $this->insurerData(['name' => 'New name']))->assertSessionHasNoErrors()->assertRedirect("/insurers/{$i->id}");
        $this->assertSame('New name', $i->fresh()->name);
        $this->assertDatabaseHas('audit_logs', ['event' => 'insurer.updated', 'subject_id' => $i->id]);

        $this->patch("/insurers/{$i->id}/toggle-active")->assertSessionHas('success');
        $this->assertFalse($i->fresh()->is_active);
        \Illuminate\Support\Facades\Cache::flush();
        $this->patch("/insurers/{$i->id}/toggle-active");
        $this->assertTrue($i->fresh()->is_active);
        $this->assertNotNull(Insurer::find($i->id));
    }

    public function test_the_list_shows_the_co_pay_of_the_contract_valid_today_and_warns_when_there_is_none(): void
    {
        $company = $this->company();
        $with = Insurer::factory()->create(['company_id' => $company->id, 'name' => 'With contract']);
        $without = Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Without contract']);
        $expired = Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Expired contract']);
        InsurerContract::create(['company_id' => $company->id, 'insurer_id' => $with->id, 'name' => 'Now', 'starts_on' => '2026-01-01', 'copay_percent' => 20]);
        InsurerContract::create(['company_id' => $company->id, 'insurer_id' => $expired->id, 'name' => 'Old', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'copay_percent' => 10]);
        Patient::factory()->create(['company_id' => $company->id, 'payer_type' => 'insurance', 'insurer_id' => $with->id, 'insurer_name' => 'With contract']);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/insurers')->assertInertia(function (Assert $p) {
            $rows = collect($p->toArray()['props']['insurers'])->keyBy('name');
            $this->assertEquals(20, $rows['With contract']['copay']);
            $this->assertSame(1, $rows['With contract']['patients']);
            $this->assertNull($rows['Without contract']['copay'], 'no contract: nothing to show');
            $this->assertNull($rows['Expired contract']['copay'], 'the contract ended last year');
        });
    }

    public function test_another_organizations_insurers_do_not_exist_for_me(): void
    {
        $theirs = Insurer::factory()->create(['company_id' => $this->company()->id, 'name' => 'Secret']);
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company()));

        $this->get('/insurers')->assertInertia(fn (Assert $p) => $p->has('insurers', 0));
        $this->get("/insurers/{$theirs->id}")->assertNotFound();
        $this->get("/insurers/{$theirs->id}/edit")->assertNotFound();
        $this->patch("/insurers/{$theirs->id}", $this->insurerData())->assertNotFound();
        $this->get("/insurers/{$theirs->id}/contracts/create")->assertNotFound();
        $this->assertSame('Secret', $theirs->fresh()->name);
    }

    // ── contracts ──────────────────────────────────────────────────────

    public function test_a_contract_is_added_with_its_price_list(): void
    {
        $company = $this->company();
        $insurer = Insurer::factory()->create(['company_id' => $company->id]);
        $consult = Service::factory()->create(['company_id' => $company->id, 'price' => 450]);
        $mri = Service::factory()->create(['company_id' => $company->id, 'price' => 3200, 'category' => 'rad']);
        $cream = Service::factory()->create(['company_id' => $company->id, 'price' => 800, 'category' => 'derm']);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->post("/insurers/{$insurer->id}/contracts", $this->contractData(['items' => [
            ['service_id' => $consult->id, 'price' => 400, 'covered' => true, 'needs_approval' => false],
            ['service_id' => $mri->id, 'price' => '', 'covered' => true, 'needs_approval' => true],
            ['service_id' => $cream->id, 'covered' => false, 'needs_approval' => true],
        ]]))->assertSessionHasNoErrors()->assertRedirect("/insurers/{$insurer->id}");

        $c = InsurerContract::firstOrFail();
        $this->assertSame($insurer->id, $c->insurer_id);
        $this->assertSame($company->id, $c->company_id);
        $this->assertEquals(20, $c->copay_percent);
        $this->assertSame('2026-01-01', $c->starts_on->toDateString());
        $this->assertSame('2026-12-31', $c->ends_on->toDateString());
        $this->assertSame(3, ContractService::count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'contract.created', 'subject_id' => $c->id]);

        // what the contract says about each service
        $this->assertEquals(['price' => 400, 'covered' => true, 'needs_approval' => false, 'listed' => true], $c->termsFor($consult));
        $this->assertEquals(['price' => 3200, 'covered' => true, 'needs_approval' => true, 'listed' => true], $c->termsFor($mri), 'no contract price: the standard price');
        $this->assertEquals(['price' => 800, 'covered' => false, 'needs_approval' => false, 'listed' => true], $c->termsFor($cream), 'excluded: nothing to approve');
    }

    public function test_a_service_that_is_not_on_the_list_follows_the_contracts_rule(): void
    {
        $company = $this->company();
        $insurer = Insurer::factory()->create(['company_id' => $company->id]);
        $unlisted = Service::factory()->create(['company_id' => $company->id, 'price' => 600]);
        $owner = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post("/insurers/{$insurer->id}/contracts", $this->contractData(['unlisted_covered' => true]));
        $open = InsurerContract::firstOrFail();
        $this->assertEquals(['price' => 600, 'covered' => true, 'needs_approval' => false, 'listed' => false], $open->termsFor($unlisted));

        $open->update(['unlisted_covered' => false]);
        $this->assertFalse($open->fresh()->termsFor($unlisted)['covered']);
    }

    public function test_the_contract_rules(): void
    {
        $company = $this->company();
        $insurer = Insurer::factory()->create(['company_id' => $company->id]);
        $theirs = Service::factory()->create(['company_id' => $this->company()->id]);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $url = "/insurers/{$insurer->id}/contracts";

        $this->post($url, $this->contractData(['name' => '']))->assertSessionHasErrors('name');
        $this->post($url, $this->contractData(['starts_on' => '']))->assertSessionHasErrors('starts_on');
        $this->post($url, $this->contractData(['ends_on' => '2025-12-31']))->assertSessionHasErrors('ends_on');
        $this->post($url, $this->contractData(['copay_percent' => 101]))->assertSessionHasErrors('copay_percent');
        $this->post($url, $this->contractData(['copay_percent' => -1]))->assertSessionHasErrors('copay_percent');
        $this->post($url, $this->contractData(['items' => [['service_id' => $theirs->id, 'price' => 10]]]))->assertSessionHasErrors('items.0.service_id');
        $this->post($url, $this->contractData(['items' => [['service_id' => 999999, 'price' => 10]]]))->assertSessionHasErrors('items.0.service_id');
        $this->assertSame(0, InsurerContract::count());

        $this->post($url, $this->contractData(['copay_percent' => 0, 'ends_on' => '']))->assertSessionHasNoErrors();   // a corporate client that pays everything, no end date
        $this->assertNull(InsurerContract::firstOrFail()->ends_on);
    }

    public function test_two_active_contracts_of_one_insurer_cannot_overlap(): void
    {
        $company = $this->company();
        $insurer = Insurer::factory()->create(['company_id' => $company->id]);
        $other = Insurer::factory()->create(['company_id' => $company->id]);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $url = "/insurers/{$insurer->id}/contracts";

        $this->post($url, $this->contractData())->assertSessionHasNoErrors();   // 2026

        $this->post($url, $this->contractData(['name' => 'Overlap', 'starts_on' => '2026-12-31', 'ends_on' => '2027-12-31']))->assertSessionHasErrors('starts_on');   // shares 31 December
        $this->post($url, $this->contractData(['name' => 'Inside', 'starts_on' => '2026-03-01', 'ends_on' => '2026-03-31']))->assertSessionHasErrors('starts_on');
        $this->post($url, $this->contractData(['name' => 'Open', 'starts_on' => '2026-06-01', 'ends_on' => '']))->assertSessionHasErrors('starts_on');
        $this->post($url, $this->contractData(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']))->assertSessionHasNoErrors();   // the next day is fine
        $this->assertSame(2, InsurerContract::count());

        // another insurer is free to use the same dates
        $this->post("/insurers/{$other->id}/contracts", $this->contractData(['name' => 'Same dates, another insurer']))->assertSessionHasNoErrors();

        // a switched-off contract does not block anything
        $this->post($url, $this->contractData(['name' => 'Draft', 'starts_on' => '2026-02-01', 'ends_on' => '2026-02-28', 'is_active' => false]))->assertSessionHasNoErrors();
    }

    public function test_editing_a_contract_does_not_clash_with_itself_and_replaces_the_price_list(): void
    {
        $company = $this->company();
        $insurer = Insurer::factory()->create(['company_id' => $company->id]);
        $a = Service::factory()->create(['company_id' => $company->id]);
        $b = Service::factory()->create(['company_id' => $company->id]);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $this->post("/insurers/{$insurer->id}/contracts", $this->contractData(['items' => [['service_id' => $a->id, 'price' => 100]]]));
        $c = InsurerContract::firstOrFail();

        $this->get("/contracts/{$c->id}/edit")->assertOk()->assertInertia(function (Assert $p) use ($a, $b) {
            $rows = collect($p->toArray()['props']['services'])->keyBy('id');
            $this->assertTrue($rows[$a->id]['listed']);
            $this->assertEquals(100, $rows[$a->id]['price']);
            $this->assertFalse($rows[$b->id]['listed']);
            $this->assertEquals(20, $p->toArray()['props']['contract']['copay_percent']);
        });

        $this->patch("/contracts/{$c->id}", $this->contractData(['copay_percent' => 15, 'items' => [['service_id' => $b->id, 'price' => 90]]]))->assertSessionHasNoErrors();

        $this->assertEquals(15, $c->fresh()->copay_percent);
        $this->assertSame([$b->id], ContractService::pluck('service_id')->all(), 'the list was replaced');
        $this->assertDatabaseHas('audit_logs', ['event' => 'contract.updated', 'subject_id' => $c->id]);
    }

    public function test_the_contract_valid_on_a_day_is_found(): void
    {
        $company = $this->company();
        $insurer = Insurer::factory()->create(['company_id' => $company->id]);
        $make = fn (string $name, string $from, ?string $to, bool $on = true) => InsurerContract::create(['company_id' => $company->id, 'insurer_id' => $insurer->id, 'name' => $name, 'starts_on' => $from, 'ends_on' => $to, 'copay_percent' => 10, 'is_active' => $on]);
        $make('2025', '2025-01-01', '2025-12-31');
        $make('2026', '2026-01-01', '2026-12-31');
        $make('2027 open', '2027-01-01', null);
        $make('Off', '2028-01-01', null, false);

        $this->assertSame('2025', $insurer->contractOn('2025-06-15')->name);
        $this->assertSame('2026', $insurer->contractOn('2026-01-01')->name, 'the first day');
        $this->assertSame('2026', $insurer->contractOn('2026-12-31')->name, 'the last day');
        $this->assertSame('2027 open', $insurer->contractOn('2027-01-01')->name);
        $this->assertSame('2027 open', $insurer->contractOn('2040-01-01')->name, 'no end date');
        $this->assertNull($insurer->contractOn('2024-12-31'), 'before any contract');
    }

    public function test_the_insurer_page_shows_the_contracts_and_warns_when_none_is_active(): void
    {
        $company = $this->company();
        $insurer = Insurer::factory()->create(['company_id' => $company->id]);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->get("/insurers/{$insurer->id}")->assertInertia(fn (Assert $p) => $p->has('contracts', 0));

        InsurerContract::create(['company_id' => $company->id, 'insurer_id' => $insurer->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'copay_percent' => 20]);
        InsurerContract::create(['company_id' => $company->id, 'insurer_id' => $insurer->id, 'name' => '2027', 'starts_on' => '2027-01-01', 'copay_percent' => 25]);

        $this->get("/insurers/{$insurer->id}")->assertInertia(fn (Assert $p) => $p->has('contracts', 2)->where('contracts.0.name', '2027')->where('contracts.0.state', 'upcoming')->where('contracts.1.state', 'active'));
    }

    public function test_another_organizations_contract_does_not_exist_for_me(): void
    {
        $other = $this->company();
        $theirInsurer = Insurer::factory()->create(['company_id' => $other->id]);
        $theirs = InsurerContract::create(['company_id' => $other->id, 'insurer_id' => $theirInsurer->id, 'name' => 'Theirs', 'starts_on' => '2026-01-01', 'copay_percent' => 10]);
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company()));

        $this->get("/contracts/{$theirs->id}/edit")->assertNotFound();
        $this->patch("/contracts/{$theirs->id}", $this->contractData())->assertNotFound();
        $this->post("/insurers/{$theirInsurer->id}/contracts", $this->contractData())->assertNotFound();
    }

    // ── the patient is linked to a real insurer ────────────────────────

    public function test_the_patients_payer_history_points_to_the_insurer(): void
    {
        $company = $this->company();
        $insurer = Insurer::factory()->create(['company_id' => $company->id, 'name' => 'MedNet']);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->post('/patients', [
            'name' => 'Salma', 'gender' => 'F', 'phone' => '0100 123 4567', 'payer_type' => 'insurance', 'insurer_id' => $insurer->id, 'member_number' => 'MN-1',
        ])->assertSessionHasNoErrors();

        $p = Patient::firstOrFail();
        $this->assertSame($insurer->id, $p->insurer_id);
        $this->assertSame($insurer->id, $p->payers()->firstOrFail()->insurer_id);
        $this->assertSame('MedNet', $p->payers()->firstOrFail()->insurer_name);

        // renaming the insurer later does not rewrite what the history said that day
        $insurer->update(['name' => 'MedNet Egypt']);
        $this->assertSame('MedNet', $p->payers()->firstOrFail()->insurer_name);
        $this->assertSame('MedNet Egypt', $insurer->fresh()->name);
    }

    public function test_deleting_an_organization_removes_its_insurers_and_contracts(): void
    {
        $company = $this->company();
        $company->update(['name' => 'Doomed']);
        $insurer = Insurer::factory()->create(['company_id' => $company->id]);
        $service = Service::factory()->create(['company_id' => $company->id]);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $this->post("/insurers/{$insurer->id}/contracts", $this->contractData(['items' => [['service_id' => $service->id, 'price' => 100]]]));

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        foreach (['insurers', 'insurer_contracts', 'contract_services'] as $table) {
            $this->assertSame(0, DB::table($table)->where('company_id', $company->id)->count(), $table);
        }
    }

    public function test_the_billing_accounts_are_in_the_standard_chart(): void
    {
        $codes = collect(\App\Services\ChartOfAccounts::STANDARD)->pluck(0)->all();

        foreach (['5910' => 'Cash over/short', '5920' => 'Bad debts & claim rejections', '4100' => 'Foreign exchange gains', '5930' => 'Foreign exchange losses'] as $code => $name) {
            $code = (string) $code;                                   // a numeric array key comes back as a number; the chart's codes are text
            $this->assertContains($code, $codes);
            $this->assertSame($name, collect(\App\Services\ChartOfAccounts::STANDARD)->firstWhere(0, $code)[1]);
        }
    }

    // ── what an insurer still owes ─────────────────────────────────────

    /** An issued bill of this insurer, by its share and what was taken off it. */
    private function owes(Insurer $insurer, float $share, array $over = []): \App\Models\Invoice
    {
        return \App\Models\Invoice::withoutGlobalScopes()->forceCreate(array_merge(['company_id' => $insurer->company_id, 'insurer_id' => $insurer->id, 'status' => 'issued', 'invoice_date' => '2026-10-20', 'currency' => 'EGP', 'exchange_rate' => 1,
            'total' => $share, 'patient_share' => 0, 'insurer_share' => $share, 'patient_id' => \App\Models\Patient::factory()->create(['company_id' => $insurer->company_id])->id], $over));
    }

    private function listed(): \Illuminate\Support\Collection
    {
        $rows = null;
        $this->get('/insurers')->assertOk()->assertInertia(function (Assert $p) use (&$rows) {
            $rows = $p->toArray()['props'];

            return $p;
        });

        return collect($rows['insurers'])->keyBy('name');
    }

    public function test_the_list_shows_what_each_insurer_still_owes_as_the_aging_tab_does(): void
    {
        $company = $this->company();
        $owner = $this->makeUser(UserRole::Owner, $company);
        $nada = Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Al Nada', 'credit_limit' => 1000]);
        $quiet = Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Quiet']);
        $this->owes($nada, 612);
        $this->owes($nada, 350);
        $this->owes($nada, 500, ['status' => 'draft']);
        $this->owes($nada, 500, ['status' => 'cancelled']);
        $this->owes($nada, 400, ['insurer_paid_amount' => 300, 'insurer_written_off_amount' => 100]);
        $this->owes(Insurer::factory()->create(['company_id' => \App\Models\Company::factory()->create()->id]), 77);

        $this->actingAs($owner);
        $this->assertEquals([962, 0], [$this->listed()['Al Nada']['outstanding'], $this->listed()['Quiet']['outstanding']]);
        $this->get('/claims?tab=aging')->assertInertia(fn (Assert $p) => $p->where('aging.total', 962));

        // an opening balance counts, and what was credited does not: 962 + 6,000 + (200 - 50)
        $this->owes($nada, 6000, ['is_opening' => true, 'patient_id' => null]);
        $this->owes($nada, 200, ['insurer_credited_amount' => 50]);
        $this->assertEquals(7112, $this->listed()['Al Nada']['outstanding']);
    }

    public function test_somebody_of_one_branch_sees_what_his_branch_is_owed_and_no_bar_of_the_whole_limit(): void
    {
        $company = $this->company();
        [$a, $b] = [\App\Models\Branch::create(['company_id' => $company->id, 'name' => 'A', 'code' => 'AA', 'is_active' => true]), \App\Models\Branch::create(['company_id' => $company->id, 'name' => 'B', 'code' => 'BB', 'is_active' => true])];
        $nada = Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Al Nada', 'credit_limit' => 1000]);
        $this->owes($nada, 612, ['branch_id' => $a->id]);
        $this->owes($nada, 350, ['branch_id' => $b->id]);

        $this->actingAs($this->makeUser(UserRole::BranchManager, $company, ['branch_id' => $a->id]));
        $this->assertEquals(612, $this->listed()['Al Nada']['outstanding']);
        $this->get('/insurers')->assertInertia(fn (Assert $p) => $p->where('one_branch', true));

        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $this->get('/insurers')->assertInertia(fn (Assert $p) => $p->where('one_branch', false));
    }

    public function test_the_list_of_insurers_asks_the_database_the_same_number_of_times_however_long_it_is(): void
    {
        $company = $this->company();
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $count = function (): int {
            $n = 0;
            \Illuminate\Support\Facades\DB::listen(function () use (&$n) { $n++; });
            $this->get('/insurers')->assertOk();

            return $n;
        };
        $this->owes(Insurer::factory()->create(['company_id' => $company->id]), 10);
        $count();
        $one = $count();
        foreach (range(1, 6) as $i) {
            $this->owes(Insurer::factory()->create(['company_id' => $company->id]), 10);
        }
        $this->assertLessThanOrEqual($one, $count());
    }

    public function test_the_patients_of_an_insurer_follow_its_kind(): void
    {
        $company = $this->company();
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        [$nile, $other] = [Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Nile', 'type' => 'insurance']), Insurer::factory()->create(['company_id' => $company->id, 'name' => 'Other', 'type' => 'insurance'])];
        $linked = function (Insurer $insurer, string $kind) use ($company): array {
            $p = \App\Models\Patient::factory()->create(['company_id' => $company->id, 'payer_type' => $kind, 'insurer_id' => $insurer->id, 'insurer_name' => 'x']);
            $cash = \App\Models\PatientPayer::create(['company_id' => $company->id, 'patient_id' => $p->id, 'payer_type' => 'cash', 'starts_on' => '2026-01-01', 'ends_on' => '2026-05-31']);
            $mine = \App\Models\PatientPayer::create(['company_id' => $company->id, 'patient_id' => $p->id, 'payer_type' => $kind, 'insurer_id' => $insurer->id, 'insurer_name' => 'x', 'member_number' => 'M-1', 'starts_on' => '2026-06-01']);

            return [$p, $cash, $mine];
        };
        [$p, $cash, $mine] = $linked($nile, 'insurance');
        [$q, , $theirs] = $linked($other, 'insurance');

        $this->patch("/insurers/{$nile->id}", $this->insurerData(['name' => 'Nile', 'type' => 'corporate']))->assertSessionHasNoErrors();
        $this->assertSame(['corporate', 'cash', 'corporate', 'M-1', '2026-06-01'], [$p->fresh()->payer_type, $cash->fresh()->payer_type, $mine->fresh()->payer_type, $mine->fresh()->member_number, $mine->fresh()->starts_on->toDateString()]);
        $this->assertSame(['insurance', 'insurance'], [$q->fresh()->payer_type, $theirs->fresh()->payer_type]);

        // saving without a change also puts right what was left wrong before
        $p->forceFill(['payer_type' => 'insurance'])->save();
        \Illuminate\Support\Facades\Cache::flush();
        $this->patch("/insurers/{$nile->id}", $this->insurerData(['name' => 'Nile', 'type' => 'corporate']))->assertSessionHasNoErrors();
        $this->assertSame('corporate', $p->fresh()->payer_type);
    }
}

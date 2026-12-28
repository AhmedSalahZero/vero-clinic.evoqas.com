<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Phase 4, step 2 — the starter list of services and prices. */
class ServicesTest extends TestCase
{
    use RefreshDatabase;

    private function data(array $over = []): array
    {
        return array_merge(['name' => 'General consultation', 'name_ar' => 'كشف عام', 'category' => 'cons', 'price' => 450, 'cost' => null, 'duration_minutes' => 20], $over);
    }

    private function service($company, array $over = []): Service
    {
        return Service::factory()->create(array_merge(['company_id' => $company->id], $over));
    }

    public function test_the_owner_branch_manager_and_accountant_may_open_services_others_may_not(): void
    {
        $company = $this->makeCompany();

        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Accountant] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/services')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Services/Index'));
        }
        foreach ([UserRole::Receptionist, UserRole::Doctor, UserRole::Nurse, UserRole::Cashier] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/services')->assertForbidden();
        }
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/services')->assertForbidden();
    }

    public function test_adding_a_service_gives_it_a_running_code_and_is_recorded(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/services', $this->data())->assertSessionHasNoErrors()->assertRedirect('/services');
        $this->post('/services', $this->data(['name' => 'ECG', 'category' => 'proc', 'price' => 300, 'cost' => 40, 'duration_minutes' => 15]))->assertSessionHasNoErrors();

        $first = Service::where('name', 'General consultation')->firstOrFail();
        $this->assertSame('S01', $first->code);
        $this->assertSame($company->id, $first->company_id);
        $this->assertSame($owner->id, $first->created_by);
        $this->assertTrue($first->is_active);
        $this->assertSame('S02', Service::where('name', 'ECG')->firstOrFail()->code);
        $this->assertDatabaseHas('audit_logs', ['event' => 'service.created', 'company_id' => $company->id, 'subject_id' => $first->id]);
    }

    public function test_each_organization_numbers_its_own_services(): void
    {
        $a = $this->makeCompany();
        $b = $this->makeCompany();

        $this->actingAs($this->makeUser(UserRole::Owner, $a))->post('/services', $this->data());
        $this->actingAs($this->makeUser(UserRole::Owner, $b))->post('/services', $this->data(['name' => 'Other']));

        $this->assertSame(['S01'], Service::withoutGlobalScopes()->where('company_id', $a->id)->pluck('code')->all());
        $this->assertSame(['S01'], Service::withoutGlobalScopes()->where('company_id', $b->id)->pluck('code')->all());
    }

    public function test_the_rules_of_the_form(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner));

        $this->post('/services', $this->data(['name' => '']))->assertSessionHasErrors('name');
        $this->post('/services', $this->data(['category' => 'magic']))->assertSessionHasErrors('category');
        $this->post('/services', $this->data(['price' => -1]))->assertSessionHasErrors('price');
        $this->post('/services', $this->data(['price' => 'abc']))->assertSessionHasErrors('price');
        $this->post('/services', $this->data(['cost' => -5]))->assertSessionHasErrors('cost');
        $this->post('/services', $this->data(['duration_minutes' => 2]))->assertSessionHasErrors('duration_minutes');
        $this->post('/services', $this->data(['duration_minutes' => 9999]))->assertSessionHasErrors('duration_minutes');
        $this->assertSame(0, Service::count());
    }

    public function test_a_free_service_and_a_blank_arabic_name_are_fine(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner))->post('/services', $this->data(['price' => 0, 'name_ar' => '', 'cost' => '']))->assertSessionHasNoErrors();

        $s = Service::firstOrFail();
        $this->assertEquals(0, $s->price);
        $this->assertNull($s->name_ar);
        $this->assertNull($s->cost);
    }

    public function test_vat_is_kept_only_when_the_organization_has_the_vat_module(): void
    {
        $with    = $this->makeCompany(['features' => ['vat' => true]]);
        $without = $this->makeCompany(['features' => ['vat' => false]]);

        $this->actingAs($this->makeUser(UserRole::Owner, $with))->post('/services', $this->data(['taxable' => true]));
        $this->actingAs($this->makeUser(UserRole::Owner, $without))->post('/services', $this->data(['taxable' => true]));

        $this->assertTrue(Service::withoutGlobalScopes()->where('company_id', $with->id)->first()->taxable);
        $this->assertFalse(Service::withoutGlobalScopes()->where('company_id', $without->id)->first()->taxable);
    }

    public function test_editing_changes_the_service_but_never_its_code_and_is_recorded(): void
    {
        $company = $this->makeCompany();
        $s = $this->service($company, ['seq' => 1, 'code' => 'S01', 'name' => 'Old', 'price' => 100]);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get("/services/{$s->id}/edit")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Services/Form')->where('service.code', 'S01')->where('service.price', 100));

        $this->patch("/services/{$s->id}", $this->data(['name' => 'New', 'price' => 250, 'code' => 'HACK']))->assertSessionHasNoErrors()->assertRedirect('/services');

        $this->assertSame('New', $s->fresh()->name);
        $this->assertEquals(250, $s->fresh()->price);
        $this->assertSame('S01', $s->fresh()->code);
        $this->assertDatabaseHas('audit_logs', ['event' => 'service.updated', 'subject_id' => $s->id]);
    }

    public function test_a_service_is_switched_off_and_on_never_deleted(): void
    {
        $company = $this->makeCompany();
        $s = $this->service($company);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->patch("/services/{$s->id}/toggle-active")->assertSessionHas('success');
        $this->assertFalse($s->fresh()->is_active);

        \Illuminate\Support\Facades\Cache::flush();
        $this->patch("/services/{$s->id}/toggle-active")->assertSessionHas('success');
        $this->assertTrue($s->fresh()->is_active);
        $this->assertNotNull(Service::find($s->id));
    }

    public function test_the_list_searches_filters_counts_and_shows_the_margin(): void
    {
        $company = $this->makeCompany();
        $this->service($company, ['seq' => 1, 'code' => 'S01', 'name' => 'General consultation', 'name_ar' => 'كشف عام', 'category' => 'cons', 'price' => 450]);
        $this->service($company, ['seq' => 2, 'code' => 'S02', 'name' => 'Botulinum treatment', 'name_ar' => 'علاج بالبوتوكس', 'category' => 'derm', 'price' => 3500, 'cost' => 1400]);
        $this->service($company, ['seq' => 3, 'code' => 'S03', 'name' => 'CBC', 'category' => 'lab', 'price' => 180]);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        $this->get('/services')->assertInertia(fn (Assert $p) => $p->has('services.data', 3)->where('counts.all', 3)->where('counts.derm', 1)->where('counts.rad', 0));
        $this->get('/services?category=derm')->assertInertia(fn (Assert $p) => $p->has('services.data', 1)->where('services.data.0.code', 'S02')->where('services.data.0.margin', 60));
        $this->get('/services?q=botul')->assertInertia(fn (Assert $p) => $p->has('services.data', 1));
        $this->get('/services?q='.urlencode('كشف'))->assertInertia(fn (Assert $p) => $p->has('services.data', 1)->where('services.data.0.code', 'S01'));
        $this->get('/services?q=S03')->assertInertia(fn (Assert $p) => $p->has('services.data', 1)->where('services.data.0.name', 'CBC'));
    }

    public function test_another_organizations_services_do_not_exist_for_me(): void
    {
        $theirs = $this->service($this->makeCompany(), ['name' => 'Secret']);
        $this->actingAs($this->makeUser(UserRole::Owner));

        $this->get('/services')->assertInertia(fn (Assert $p) => $p->has('services.data', 0));
        $this->get("/services/{$theirs->id}/edit")->assertNotFound();
        $this->patch("/services/{$theirs->id}", $this->data())->assertNotFound();
        $this->patch("/services/{$theirs->id}/toggle-active")->assertNotFound();
        $this->assertSame('Secret', $theirs->fresh()->name);
    }

    public function test_a_person_can_be_given_services_by_ticking_the_screen(): void
    {
        $company = $this->makeCompany();
        $desk = $this->makeUser(UserRole::Receptionist, $company);
        $this->actingAs($desk)->get('/services')->assertForbidden();

        $ticked = $this->makeUser(UserRole::Receptionist, $company, ['permissions' => ['patients', 'services']]);
        $this->actingAs($ticked)->get('/services')->assertOk();
    }
}

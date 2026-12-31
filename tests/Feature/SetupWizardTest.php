<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SetupWizardTest extends TestCase
{
    use RefreshDatabase;

    private function step1(array $over = []): array
    {
        return array_merge([
            'name' => 'Nile Clinics', 'name_ar' => 'عيادات النيل', 'clinic_type' => 'dental',
            'country' => 'EG', 'currency' => 'EGP', 'default_language' => 'ar',
        ], $over);
    }

    private function step3(array $over = []): array
    {
        return array_merge([
            'vat_rate' => 14, 'wht_sales' => 1, 'wht_purchases' => 1,
        ], $over);
    }

    public function test_the_owner_sees_their_own_clinic_in_the_wizard(): void
    {
        $company = $this->makeCompany(['name' => 'Mine']);
        $this->makeCompany(['name' => 'Not mine']);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/setup')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Setup/Wizard')
                ->where('company.name', 'Mine')->where('company.completed', false)->has('catalog', 13));
    }

    public function test_other_roles_are_kept_out(): void
    {
        $company = $this->makeCompany();
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->get('/setup')->assertForbidden();
        $this->post('/setup/step/1', $this->step1())->assertForbidden();
    }

    public function test_step_one_saves_the_details(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/setup/step/1', $this->step1())->assertSessionHasNoErrors();

        $company->refresh();
        $this->assertSame('Nile Clinics', $company->name);
        $this->assertSame('dental', $company->clinic_type);
        $this->assertSame('ar', $company->setting('default_language'));
        $this->assertNull($company->setup_completed_at);
    }

    public function test_step_two_switches_modules_and_keeps_dispensing_tied_to_stock(): void
    {
        $company = $this->makeCompany();
        $all     = array_fill_keys(array_keys(config('clinic.features')), false);

        // Dispense on, inventory off → inventory is switched on for them.
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))
            ->post('/setup/step/2', ['company' => $company->id, 'features' => array_merge($all, ['dispense' => true, 'lab' => true])]);
        $f = $company->fresh()->features;
        $this->assertTrue($f['dispense']);
        $this->assertTrue($f['inventory']);
        $this->assertTrue($f['lab']);
        $this->assertFalse($f['radiology']);
    }

    public function test_every_module_can_be_switched_off(): void
    {
        $company = $this->makeCompany();
        $all     = array_fill_keys(array_keys(config('clinic.features')), false);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->post('/setup/step/2', ['company' => $company->id, 'features' => $all]);
        $f = $company->fresh()->features;
        $this->assertFalse($f['inventory']);
        $this->assertFalse($f['dispense']);
    }

    public function test_the_menu_follows_the_modules_chosen(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $all     = array_fill_keys(array_keys(config('clinic.features')), false);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->post('/setup/step/2', ['company' => $company->id, 'features' => $all]);

        $this->actingAs($owner)->get('/m/lab')->assertForbidden();
    }

    public function test_unknown_module_names_are_ignored(): void
    {
        $company = $this->makeCompany();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))
            ->post('/setup/step/2', ['company' => $company->id, 'features' => ['lab' => true, 'time_machine' => true]]);

        $this->assertArrayNotHasKey('time_machine', $company->fresh()->features);
    }

    public function test_an_organization_admin_cannot_change_the_modules(): void
    {
        $company = $this->makeCompany(['features' => ['lab' => false, 'radiology' => false, 'inventory' => true]]);
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $all     = array_fill_keys(array_keys(config('clinic.features')), true);

        $this->actingAs($owner)->post('/setup/step/2', ['features' => $all])->assertSessionHas('error');

        $f = $company->fresh()->features;
        $this->assertFalse($f['lab'], 'a module the platform did not assign stays off');
        $this->assertFalse($f['radiology']);
        $this->actingAs($owner)->get('/m/lab')->assertForbidden();
    }

    public function test_the_modules_step_is_read_only_for_the_organization_admin_and_open_for_the_super_admin(): void
    {
        $company = $this->makeCompany();

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/setup?step=2')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('for_platform', false)->where('start_step', 2));

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/setup?company='.$company->id.'&step=2')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('for_platform', true)->where('start_step', 2));
    }

    public function test_the_super_admin_inside_an_organization_cannot_change_its_modules_either(): void
    {
        $company = $this->makeCompany(['features' => ['lab' => false, 'inventory' => true]]);
        $this->makeUser(UserRole::Owner, $company);
        $super = $this->makeUser(UserRole::SuperAdmin);

        $this->actingAs($super)->post("/platform/organizations/{$company->id}/enter");
        $this->post('/setup/step/2', ['features' => ['lab' => true, 'inventory' => true]])->assertSessionHas('error');

        $this->assertFalse($company->fresh()->features['lab'], 'modules are changed from outside, as Super Admin');

        // Back outside, the same change works.
        $this->post('/exit-organization');
        $this->post('/setup/step/2', ['company' => $company->id, 'features' => ['lab' => true, 'inventory' => true]])->assertSessionHasNoErrors();
        $this->assertTrue($company->fresh()->features['lab']);
    }

    public function test_step_three_saves_the_books_and_completes_the_setup(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/setup/step/3', $this->step3(['vat_rate' => 5, 'posting_mode' => 'manual', 'fiscal_year_start' => 4]))
            ->assertRedirect(route('dashboard'));

        $company->refresh();
        $this->assertNotNull($company->setup_completed_at);
        $this->assertEquals(5, $company->setting('vat_rate'));
        $this->assertArrayNotHasKey('posting_mode', $company->settings, 'a page opened before the change still sends it: it is not kept');
        $this->assertArrayNotHasKey('fiscal_year_start', $company->settings);
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'event' => 'setup.updated']);
    }

    public function test_bad_values_are_refused_and_do_not_complete_the_setup(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/setup/step/3', $this->step3(['vat_rate' => -5]))->assertSessionHasErrors('vat_rate');
        $this->assertNull($company->fresh()->setup_completed_at);

        $this->post('/setup/step/1', $this->step1(['clinic_type' => 'spa']))->assertSessionHasErrors('clinic_type');
        $this->post('/setup/step/9', [])->assertNotFound();
    }

    public function test_the_owner_banner_disappears_once_setup_is_done(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('auth.user.company.setup_done', false));

        $owner->company->forceFill(['setup_completed_at' => now()])->save();

        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('auth.user.company.setup_done', true));
    }

    public function test_an_owner_cannot_set_up_someone_elses_clinic(): void
    {
        $mine  = $this->makeCompany(['name' => 'Mine']);
        $other = $this->makeCompany(['name' => 'Other']);
        $owner = $this->makeUser(UserRole::Owner, $mine);

        $this->actingAs($owner)->post('/setup/step/1?company='.$other->id, $this->step1(['name' => 'Taken Over']) + ['company' => $other->id]);

        $this->assertSame('Other', $other->fresh()->name);
        $this->assertSame('Taken Over', $mine->fresh()->name);   // it went to their own clinic, nowhere else
    }

    // ── platform owner ──────────────────────────────────────────

    public function test_the_platform_owner_is_sent_to_pick_a_clinic_first(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/setup')
            ->assertRedirect(route('platform.organizations.index'));
    }

    public function test_the_platform_owner_can_set_up_any_clinic(): void
    {
        $company = $this->makeCompany(['name' => 'Smile']);

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/setup?company='.$company->id)
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('company.name', 'Smile')->where('for_platform', true));

        $this->post('/setup/step/1', $this->step1(['name' => 'Smile Dental']) + ['company' => $company->id])->assertSessionHasNoErrors();
        $this->assertSame('Smile Dental', $company->fresh()->name);

        $this->post('/setup/step/3', $this->step3() + ['company' => $company->id])->assertRedirect(route('platform.organizations.index'));
        $this->assertNotNull($company->fresh()->setup_completed_at);
    }

    public function test_a_step_without_a_clinic_is_not_found_for_the_platform_owner(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->post('/setup/step/1', $this->step1())->assertNotFound();
    }

    public function test_the_main_currency_is_three_letters_in_the_wizard_too(): void
    {
        $company = $this->makeCompany(['currency' => 'EGP']);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));

        foreach (['EURO', 'E1R'] as $code) {
            $this->post('/setup/step/1', $this->step1(['currency' => $code]))->assertSessionHasErrors(['currency' => __('ui.currency_code_hint')]);
        }
        $this->post('/setup/step/1', $this->step1(['currency' => ' sar ']))->assertSessionHasNoErrors();
        $this->assertSame('SAR', $company->fresh()->currency);

        // Locked: the old code travels with the form and does not stop it.
        $company->fresh()->forceFill(['currency' => 'EURO'])->save();
        \App\Models\JournalEntry::create(['company_id' => $company->id, 'date' => now()->toDateString(), 'memo' => 'First entry']);
        $this->post('/setup/step/1', $this->step1(['currency' => 'EURO', 'name' => 'New name']))->assertSessionHasNoErrors();
        $this->assertSame('New name', $company->fresh()->name);
        $this->assertSame('EURO', $company->fresh()->currency);
    }
}

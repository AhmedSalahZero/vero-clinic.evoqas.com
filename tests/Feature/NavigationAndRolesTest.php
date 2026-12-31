<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NavigationAndRolesTest extends TestCase
{
    use RefreshDatabase;

    private function ids(UserRole $role, array $companyOverrides = []): array
    {
        $company = $role === UserRole::SuperAdmin ? null : $this->makeCompany($companyOverrides);
        $user = $this->makeUser($role, $company);

        return collect(Navigation::for($user))->flatMap(fn ($g) => collect($g['items'])->pluck('id'))->all();
    }

    public function test_every_role_has_a_dashboard(): void
    {
        foreach (UserRole::cases() as $role) {
            $this->assertContains('home', $this->ids($role), "{$role->value} has no dashboard");
        }
    }

    public function test_there_are_twelve_roles_each_with_a_label_in_both_languages(): void
    {
        $this->assertCount(12, UserRole::cases());
        foreach (UserRole::cases() as $role) {
            $this->assertNotEmpty($role->label('en'));
            $this->assertNotEmpty($role->label('ar'));
        }
    }

    public function test_receptionist_sees_front_desk_but_never_the_ledger(): void
    {
        $ids = $this->ids(UserRole::Receptionist);

        $this->assertContains('patients', $ids);
        $this->assertContains('queue', $ids);
        $this->assertNotContains('journal', $ids);
        $this->assertNotContains('payroll', $ids);
        $this->assertNotContains('orgs', $ids);
    }

    public function test_accountant_sees_the_accounting_menu_but_not_patients(): void
    {
        $ids = $this->ids(UserRole::Accountant);

        foreach (['journal', 'ledger', 'coa', 'trial', 'is', 'bs', 'cf'] as $id) {
            $this->assertContains($id, $ids);
        }
        $this->assertNotContains('patients', $ids);
        $this->assertNotContains('queue', $ids);
    }

    public function test_only_the_platform_owner_sees_platform_pages(): void
    {
        $this->assertContains('orgs', $this->ids(UserRole::SuperAdmin));
        $this->assertContains('subs', $this->ids(UserRole::SuperAdmin));

        foreach (UserRole::clinicRoles() as $value) {
            $this->assertNotContains('orgs', $this->ids(UserRole::from($value)));
        }
    }

    public function test_switching_a_module_off_hides_its_menu_items(): void
    {
        $with = $this->ids(UserRole::Owner);
        $this->assertContains('items', $with);
        $this->assertContains('lab', $with);

        $without = $this->ids(UserRole::Owner, ['features' => array_merge(
            array_fill_keys(array_keys(config('clinic.features')), true),
            ['inventory' => false, 'dispense' => false, 'lab' => false]
        )]);

        foreach (['items', 'purchases', 'pos', 'lab'] as $id) {
            $this->assertNotContains($id, $without);
        }
        $this->assertContains('patients', $without);
    }

    public function test_small_clinic_has_no_pharmacy_lab_or_imaging(): void
    {
        $company = $this->makeCompany();
        $company->update(['features' => array_fill_keys(array_keys(config('clinic.features')), false)]);
        $ids = collect(Navigation::for($this->makeUser(UserRole::Owner, $company->fresh())))->flatMap(fn ($g) => collect($g['items'])->pluck('id'))->all();

        foreach (['pos', 'items', 'purchases', 'lab', 'radiology', 'claims', 'doctors'] as $id) {
            $this->assertNotContains($id, $ids);
        }
    }

    public function test_the_tax_screen_stays_while_vat_or_withholding_is_on(): void
    {
        $all = array_fill_keys(array_keys(config('clinic.features')), true);

        foreach ([[true, true, true], [true, false, true], [false, true, true], [false, false, false]] as [$vat, $wht, $shown]) {
            $company = $this->makeCompany(['features' => array_merge($all, ['vat' => $vat, 'wht' => $wht])]);
            $owner   = $this->makeUser(UserRole::Owner, $company);
            $case    = 'VAT '.($vat ? 'on' : 'off').', withholding '.($wht ? 'on' : 'off');

            $this->assertSame($shown, Navigation::allows($owner, 'tax'), $case);
            $this->assertSame($shown, in_array('tax', Navigation::assignableIds($company), true), $case);
            $this->actingAs($owner)->get('/roles')->assertInertia(fn (Assert $p) => $p->where('groups',
                fn ($groups) => collect($groups)->flatMap(fn ($g) => $g['items'])->firstWhere('id', 'tax')['off'] === ! $shown));
        }
    }

    public function test_the_cash_and_bank_screen_is_for_the_owner_the_accountant_and_the_branch_manager(): void
    {
        foreach (UserRole::clinicRoles() as $role) {
            $this->assertSame(in_array($role, ['owner', 'accountant', 'branch_manager'], true), in_array('money', $this->ids(UserRole::from($role)), true), $role);
        }
        $this->assertSame('/money', Navigation::href('money'));
    }

    public function test_module_url_is_blocked_when_role_may_not_open_it(): void
    {
        $receptionist = $this->makeUser(UserRole::Receptionist);

        $this->actingAs($receptionist)->get('/m/journal')->assertForbidden();
        $this->get('/m/payroll')->assertForbidden();
        $this->get('/m/patients')->assertRedirect('/patients');                       // a built screen
        $this->actingAs($this->makeUser(UserRole::Owner))->get('/m/payroll')->assertRedirect('/payroll');                       // a built screen now
        $this->get('/m/items')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Module')->where('module.id', 'items'));   // still waiting for its phase (stock)
    }

    public function test_module_url_is_blocked_when_the_clinic_switched_the_module_off(): void
    {
        $company = $this->makeCompany(['features' => array_merge(array_fill_keys(array_keys(config('clinic.features')), true), ['lab' => false])]);
        $owner = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->get('/m/lab')->assertForbidden();
        $this->get('/m/radiology')->assertRedirect('/radiology');                          // a built screen now
    }

    public function test_menu_is_shared_with_every_page(): void
    {
        $this->actingAs($this->makeUser(UserRole::Cashier))->get('/dashboard')
            ->assertInertia(fn (Assert $p) => $p
                ->has('nav')
                ->where('locale', 'en')
                ->where('dir', 'ltr')
                ->where('auth.user.role', 'cashier'));
    }

    public function test_auditor_is_read_only(): void
    {
        $this->assertTrue($this->makeUser(UserRole::Auditor)->isReadOnly());
        $this->assertFalse($this->makeUser(UserRole::Owner)->isReadOnly());
    }
}

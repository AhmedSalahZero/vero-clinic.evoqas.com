<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SettingsAndBranchesTest extends TestCase
{
    use RefreshDatabase;

    private function accounting(array $over = []): array
    {
        return array_merge([
            'vat_rate' => 14, 'wht_sales' => 1, 'wht_purchases' => 3, 'rounding' => 'two',
            'fiscal_year_start' => 7, 'posting_mode' => 'manual', 'period_lock' => 'quarterly', 'currency' => 'EGP',
        ], $over);
    }

    public function test_only_the_clinic_owner_may_open_settings(): void
    {
        $company = $this->makeCompany();
        foreach ([UserRole::Accountant, UserRole::BranchManager, UserRole::Receptionist] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/settings')->assertForbidden();
        }
        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/settings')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Settings/Index')->has('settings.vat_rate')->has('branch_list', 1)->has('branches.list'));
    }

    public function test_organization_details_are_saved_and_recorded(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->patch('/settings/organization', [
            'name' => 'Nile Clinics', 'name_ar' => 'عيادات النيل', 'commercial_register' => 'CR-55',
            'tax_number' => '123-456-789', 'phone' => '0222', 'email' => 'info@nile.test',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $company->refresh();
        $this->assertSame('Nile Clinics', $company->name);
        $this->assertSame('123-456-789', $company->tax_number);
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'event' => 'settings.updated']);
    }

    public function test_a_name_is_required(): void
    {
        $owner = $this->makeUser(UserRole::Owner);
        $this->actingAs($owner)->patch('/settings/organization', ['name' => ''])->assertSessionHasErrors('name');
    }

    public function test_tax_and_accounting_choices_are_saved(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->patch('/settings/accounting', $this->accounting())->assertSessionHasNoErrors();

        $company->refresh();
        $this->assertEquals(14, $company->setting('vat_rate'));
        $this->assertSame('manual', $company->setting('posting_mode'));
        $this->assertSame('quarterly', $company->setting('period_lock'));
        $this->assertEquals(7, $company->setting('fiscal_year_start'));
    }

    public function test_untouched_settings_fall_back_to_the_starting_values(): void
    {
        $company = $this->makeCompany();
        $this->assertSame('auto', $company->setting('posting_mode'));
        $this->assertSame('monthly', $company->allSettings()['period_lock']);
    }

    public function test_nonsense_rates_are_refused(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->patch('/settings/accounting', $this->accounting(['vat_rate' => 140]))->assertSessionHasErrors('vat_rate');
        $this->patch('/settings/accounting', $this->accounting(['fiscal_year_start' => 13]))->assertSessionHasErrors('fiscal_year_start');
        $this->patch('/settings/accounting', $this->accounting(['posting_mode' => 'whenever']))->assertSessionHasErrors('posting_mode');
    }

    public function test_currency_can_change_until_something_is_posted_then_it_is_locked(): void
    {
        $company = $this->makeCompany(['currency' => 'EGP']);
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->patch('/settings/accounting', $this->accounting(['currency' => 'sar']))->assertSessionHasNoErrors();
        $this->assertSame('SAR', $company->fresh()->currency);

        JournalEntry::create(['company_id' => $company->id, 'date' => now()->toDateString(), 'memo' => 'First entry']);

        $this->patch('/settings/accounting', $this->accounting(['currency' => 'USD', 'vat_rate' => 5]))->assertSessionHasNoErrors();
        $this->assertSame('SAR', $company->fresh()->currency);          // locked
        $this->assertEquals(5, $company->fresh()->setting('vat_rate'));   // the rest still saves
    }

    // ── branches ────────────────────────────────────────────────

    public function test_a_branch_can_be_added_when_multiple_branches_is_on(): void
    {
        $company = $this->makeCompany();   // factory: every module on
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/settings/branches', ['name' => 'Heliopolis', 'name_ar' => 'مصر الجديدة', 'code' => 'HELI'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertDatabaseHas('branches', ['company_id' => $company->id, 'name' => 'Heliopolis']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'branch.created']);
    }

    public function test_a_single_branch_clinic_cannot_add_more(): void
    {
        $company = $this->makeCompany(['features' => array_merge(array_fill_keys(array_keys(config('clinic.features')), true), ['branches' => false])]);
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner)->post('/settings/branches', ['name' => 'Extra'])->assertSessionHas('error');
        $this->assertSame(1, Branch::withoutGlobalScopes()->where('company_id', $company->id)->count());
    }

    public function test_the_last_active_branch_cannot_be_switched_off(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $only    = Branch::withoutGlobalScopes()->where('company_id', $company->id)->first();

        $this->actingAs($owner)->patch("/settings/branches/{$only->id}/toggle-active")->assertSessionHas('error');
        $this->assertTrue($only->fresh()->is_active);
    }

    public function test_a_branch_can_be_switched_off_and_on_when_another_remains(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $second  = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Second']);

        $this->actingAs($owner)->patch("/settings/branches/{$second->id}/toggle-active")->assertSessionHas('success');
        $this->assertFalse($second->fresh()->is_active);

        Cache::flush();   // the double-click guard would otherwise treat the second press as a repeat
        $this->patch("/settings/branches/{$second->id}/toggle-active")->assertSessionHas('success');
        $this->assertTrue($second->fresh()->is_active);
    }

    public function test_another_clinics_branch_is_out_of_reach(): void
    {
        $owner   = $this->makeUser(UserRole::Owner);
        $foreign = Branch::withoutGlobalScopes()->where('company_id', $this->makeCompany()->id)->first();

        $this->actingAs($owner)->patch("/settings/branches/{$foreign->id}", ['name' => 'Hijacked'])->assertNotFound();
        $this->assertNotSame('Hijacked', $foreign->fresh()->name);
    }

    public function test_editing_a_branch(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $branch  = Branch::withoutGlobalScopes()->where('company_id', $company->id)->first();

        $this->actingAs($owner)->patch("/settings/branches/{$branch->id}", ['name' => 'Maadi', 'phone' => '0100'])->assertSessionHasNoErrors();
        $this->assertSame('Maadi', $branch->fresh()->name);
    }
}

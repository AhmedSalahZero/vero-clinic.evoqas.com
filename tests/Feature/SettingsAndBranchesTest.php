<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\Patient;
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
            'vat_rate' => 14, 'wht_sales' => 1, 'wht_purchases' => 3, 'currency' => 'EGP',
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
        $this->assertEquals(3, $company->setting('wht_purchases'));
    }

    public function test_untouched_settings_fall_back_to_the_starting_values(): void
    {
        $company = $this->makeCompany();
        $this->assertSame(10, $company->setting('discount_limit_staff'));
        $this->assertTrue($company->allSettings()['packages_need_payment']);
    }

    public function test_nonsense_rates_are_refused(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->patch('/settings/accounting', $this->accounting(['vat_rate' => 140]))->assertSessionHasErrors('vat_rate');
        $this->patch('/settings/accounting', $this->accounting(['wht_sales' => -1]))->assertSessionHasErrors('wht_sales');
    }

    public function test_the_four_choices_that_did_nothing_are_gone(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $four    = ['rounding' => 'whole', 'fiscal_year_start' => 7, 'posting_mode' => 'manual', 'period_lock' => 'quarterly'];

        // A page opened before the change still sends them: no error, and nothing of them is kept.
        $this->actingAs($owner)->patch('/settings/accounting', $this->accounting($four + ['vat_rate' => 5]))->assertSessionHasNoErrors();
        $this->assertEquals(5, $company->fresh()->setting('vat_rate'));
        $this->assertSame([], array_intersect_key($company->fresh()->settings, $four));

        // An organization that saved them long ago keeps its other settings.
        $company->fresh()->forceFill(['settings' => ['rounding' => 'whole', 'default_language' => 'ar', 'currency_rates' => ['USD' => 50]]])->save();
        Cache::flush();
        $this->actingAs($owner->fresh())->patch('/settings/accounting', $this->accounting(['vat_rate' => 9]))->assertSessionHasNoErrors();
        $this->assertEquals(9, $company->fresh()->setting('vat_rate'));
        $this->assertSame('ar', $company->fresh()->setting('default_language'));
        $this->assertEquals(['USD' => 50], $company->fresh()->setting('currency_rates'));
    }

    public function test_a_currency_that_is_not_three_letters_is_refused_with_a_reason(): void
    {
        $company = $this->makeCompany(['currency' => 'EGP']);
        $this->actingAs($this->makeUser(UserRole::Owner, $company));
        $say = __('ui.currency_code_hint');

        foreach (['EURO', 'E1R', 'جنيه', 'EU'] as $code) {
            $this->patch('/settings/accounting', $this->accounting(['currency' => $code, 'vat_rate' => 5]))->assertSessionHasErrors(['currency' => $say]);
        }
        foreach (['EURO', 'E1R', 'EU'] as $code) {
            $this->patch('/settings/accounting', $this->accounting(['extra_currencies' => ['USD', $code], 'vat_rate' => 5]))->assertSessionHasErrors(['extra_currencies.1' => $say]);
        }
        $this->assertSame('EGP', $company->fresh()->currency);
        $this->assertEquals(14, $company->fresh()->setting('vat_rate'), 'nothing of the refused form is kept');

        $this->patch('/settings/accounting', $this->accounting(['currency' => 'eur', 'extra_currencies' => ['usd', 'USD', 'eur']]))->assertSessionHasNoErrors();
        $this->assertSame('EUR', $company->fresh()->currency);
        $this->assertSame(['USD'], $company->fresh()->setting('extra_currencies'));
    }

    public function test_a_locked_organization_with_an_old_wrong_code_can_still_save_its_rates(): void
    {
        $company = $this->makeCompany(['currency' => 'EURO']);
        JournalEntry::create(['company_id' => $company->id, 'date' => now()->toDateString(), 'memo' => 'First entry']);

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->patch('/settings/accounting', $this->accounting(['currency' => 'EURO', 'vat_rate' => 5]))->assertSessionHasNoErrors();
        $this->assertEquals(5, $company->fresh()->setting('vat_rate'));
        $this->assertSame('EURO', $company->fresh()->currency);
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

    public function test_switching_a_branch_off_says_how_many_patients_are_still_booked_there(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $doctor  = $this->makeUser(UserRole::Doctor, $company);
        $first   = Branch::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $second  = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Second']);
        $book    = fn (Branch $branch, string $at, string $status = 'booked') => Appointment::factory()->at($at, 20)->status($status)->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'doctor_id' => $doctor->id,
            'patient_id' => Patient::factory()->create(['company_id' => $company->id])->id,
        ]);
        $book($second, now()->addDays(2)->format('Y-m-d').' 10:00');
        $book($second, now()->addDays(3)->format('Y-m-d').' 11:00');
        $book($second, now()->addDays(3)->format('Y-m-d').' 12:00', 'cancelled');   // these three are not counted
        $book($second, now()->subDays(3)->format('Y-m-d').' 10:00');
        $book($first, now()->addDays(2)->format('Y-m-d').' 12:00');

        $this->actingAs($owner)->patch("/settings/branches/{$second->id}/toggle-active")
            ->assertSessionHas('warning', __('ui.branch_deactivated').' '.__('ui.branch_still_booked', ['n' => 2]));
        $this->assertFalse($second->fresh()->is_active);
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

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Branch;
use App\Services\ChartOfAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TenantIsolationAndBranchesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_clinic_only_ever_sees_its_own_accounts_and_branches(): void
    {
        $a = $this->makeCompany(['name' => 'Clinic A']);
        $b = $this->makeCompany(['name' => 'Clinic B']);
        $userA = $this->makeUser(UserRole::Accountant, $a);

        $this->actingAs($userA);

        $this->assertSame(count(ChartOfAccounts::STANDARD), Account::count());
        $this->assertSame(0, Account::where('company_id', $b->id)->count());
        $this->assertSame(1, Branch::count());
        $this->assertNull(Branch::where('company_id', $b->id)->first());
    }

    public function test_platform_owner_sees_every_clinic(): void
    {
        $this->makeCompany();
        $this->makeCompany();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin));

        $this->assertSame(2 * count(ChartOfAccounts::STANDARD), Account::count());
        $this->assertSame(2, Branch::count());
    }

    public function test_user_with_no_clinic_sees_nothing(): void
    {
        $company = $this->makeCompany();
        $orphan = $this->makeUser(UserRole::Doctor, $company);
        $orphan->forceFill(['company_id' => null])->save();

        $this->actingAs($orphan->fresh());

        $this->assertSame(0, Account::count());
    }

    public function test_chart_of_accounts_seeding_is_repeatable(): void
    {
        $company = $this->makeCompany();

        $this->assertSame(0, app(ChartOfAccounts::class)->seed($company), 'second run adds nothing');
        $this->assertSame(count(ChartOfAccounts::STANDARD), Account::withoutGlobalScopes()->where('company_id', $company->id)->count());
    }

    public function test_chart_of_accounts_has_arabic_names_and_the_codes_the_engine_needs(): void
    {
        $codes = array_column(ChartOfAccounts::STANDARD, 0);

        foreach ([Account::CASH, Account::BANK, Account::PATIENT_RECEIVABLES, Account::INSURER_RECEIVABLES, Account::VAT_PAYABLE,
                  Account::DOCTOR_COMMISSIONS_PAYABLE, Account::SALARIES_PAYABLE, Account::RETAINED_EARNINGS, Account::DISCOUNTS_ALLOWED] as $code) {
            $this->assertContains($code, $codes);
        }
        foreach (ChartOfAccounts::STANDARD as [$code, $en, $ar, $type]) {
            $this->assertNotEmpty($ar, "$code has no Arabic name");
            $this->assertContains($type, ['asset', 'liability', 'equity', 'income', 'expense']);
        }
        $this->assertSame(count($codes), count(array_unique($codes)), 'duplicate account codes');
    }

    public function test_branch_switcher_only_appears_when_the_clinic_has_branches_on(): void
    {
        $company = $this->makeCompany();
        Branch::factory()->create(['company_id' => $company->id]);
        $user = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('branches.switchable', true));

        $company->update(['features' => array_merge($company->features, ['branches' => false])]);
        $this->actingAs($user->fresh())->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('branches.switchable', false));
    }

    public function test_user_can_pick_a_branch_of_their_own_clinic(): void
    {
        $company = $this->makeCompany();
        $second = Branch::factory()->create(['company_id' => $company->id]);
        $user = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($user)->post('/branch', ['branch_id' => $second->id])->assertRedirect();
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('branches.current', $second->id));

        $this->post('/branch', ['branch_id' => 0])->assertRedirect();
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('branches.current', 0));
    }

    public function test_user_cannot_pick_another_clinics_branch(): void
    {
        $other = Branch::factory()->create(['company_id' => $this->makeCompany()->id]);

        $this->actingAs($this->makeUser(UserRole::Owner))->post('/branch', ['branch_id' => $other->id])->assertNotFound();
    }

    public function test_user_pinned_to_one_branch_cannot_look_at_others(): void
    {
        $company = $this->makeCompany();
        $mine = Branch::query()->withoutGlobalScopes()->where('company_id', $company->id)->first();
        $second = Branch::factory()->create(['company_id' => $company->id]);
        $nurse = $this->makeUser(UserRole::Nurse, $company, ['branch_id' => $mine->id]);

        $this->actingAs($nurse)->post('/branch', ['branch_id' => $second->id])->assertForbidden();
        $this->post('/branch', ['branch_id' => 0])->assertForbidden();
    }
}

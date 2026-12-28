<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Inside one clinic group with several branches: a person pinned to one branch.
 *
 * Tested here: the lists are limited to the person's branch and the branch switcher is closed to them.
 */
#[Group('security')]
class BranchIsolationSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function twoBranches(): array
    {
        $company = $this->makeCompany();
        $main = Branch::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
        $second = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Second']);

        return [$company, $main, $second];
    }

    public function test_the_patient_list_of_a_pinned_person_shows_only_their_branch(): void
    {
        [$company, $main, $second] = $this->twoBranches();
        Patient::factory()->create(['company_id' => $company->id, 'branch_id' => $main->id, 'name' => 'ZZMainBranchPatientQQ']);
        Patient::factory()->create(['company_id' => $company->id, 'branch_id' => $second->id, 'name' => 'ZZSecondBranchPatientQQ']);
        $desk = $this->makeUser(UserRole::Receptionist, $company, ['branch_id' => $main->id]);

        $r = $this->actingAs($desk)->get('/patients');

        $r->assertOk();
        $this->assertStringContainsString('ZZMainBranchPatientQQ', $r->getContent());
        $this->assertStringNotContainsString('ZZSecondBranchPatientQQ', $r->getContent(), '[SEC-BRANCH-LIST · HIGH] A person pinned to one branch sees the patients of another branch.');
    }

    public function test_a_pinned_person_cannot_switch_to_another_branch_or_to_all(): void
    {
        [$company, $main, $second] = $this->twoBranches();
        $desk = $this->makeUser(UserRole::Cashier, $company, ['branch_id' => $main->id]);

        $this->actingAs($desk)->post('/branch', ['branch_id' => $second->id])->assertForbidden();
        $this->post('/branch', ['branch_id' => 0])->assertForbidden();
    }
}

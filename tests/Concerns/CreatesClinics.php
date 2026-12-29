<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\ChartOfAccounts;

/**
 * Shortcuts that build a clinic group and its people for a test.
 * Written once here so every test sets the stage the same way.
 */
trait CreatesClinics
{
    /** A clinic group with one branch and its chart of accounts. */
    protected function makeCompany(array $overrides = [], bool $withChart = true): Company
    {
        $company = Company::factory()->create($overrides);
        Branch::factory()->create(['company_id' => $company->id, 'name' => 'Main', 'code' => 'MAIN']);

        if ($withChart) {
            app(ChartOfAccounts::class)->seed($company);
        }

        return $company;
    }

    /** A user with the given role (the platform owner belongs to no clinic). */
    protected function makeUser(UserRole $role, ?Company $company = null, array $overrides = []): User
    {
        if ($role === UserRole::SuperAdmin) {
            return User::factory()->superAdmin()->create($overrides);
        }

        // the made-up addresses of the factory can repeat, and what TogetherTest saves stays saved
        return User::factory()->role($role, $company ?? $this->makeCompany())->create($overrides + ['email' => uniqid('person', true).'@clinic.test']);
    }

    /** One user for every role, all in the same clinic (platform owner aside). */
    protected function makeTeam(?Company $company = null): array
    {
        $company ??= $this->makeCompany();
        $team = [];

        foreach (UserRole::cases() as $role) {
            $team[$role->value] = $this->makeUser($role, $company);
        }

        return $team;
    }
}

<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Support\Navigation;

/**
 * "Sign in as a cashier", "what does a nurse see in the menu" — in one line.
 */
trait SignsInAsRole
{
    use CreatesClinics;

    /** Create a user with this role, sign in as them and hand them back. */
    protected function signInAs(UserRole $role, ?Company $company = null, array $overrides = []): User
    {
        $user = $this->makeUser($role, $company, $overrides);
        $this->actingAs($user);

        return $user;
    }

    /** Every menu item id this user would see. */
    protected function menuIds(User $user): array
    {
        return collect(Navigation::for($user))
            ->flatMap(fn ($group) => collect($group['items'])->pluck('id'))
            ->all();
    }
}

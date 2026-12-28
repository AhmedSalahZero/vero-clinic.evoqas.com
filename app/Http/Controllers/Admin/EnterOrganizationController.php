<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use App\Services\Audit;
use App\Support\Impersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The "Enter" button. The Super Admin steps into any organization and works
 * there with the full rights of its Organization Admin; the banner at the top
 * of every screen has an "Exit" button that brings them straight back.
 *
 * Both steps are written to the organization's activity record, and everything
 * done inside is recorded in the Super Admin's own name (see Audit).
 */
class EnterOrganizationController extends Controller
{
    public function enter(Request $request, Company $company): RedirectResponse
    {
        $super = $request->user();

        // Whose seat to sit in: the organization's admin (an active one if there is one).
        $admin = User::query()
            ->where('company_id', $company->id)
            ->where('role', UserRole::Owner->value)
            ->orderByDesc('is_active')->orderBy('id')
            ->first();

        if (! $admin) {
            return back()->with('error', __('ui.org_has_no_admin'));
        }

        Audit::record('org.entered', "Platform admin {$super->name} entered {$company->name}", $company, ['admin' => $super->name], $company->id);

        $request->session()->put(Impersonation::SESSION_KEY, $super->id);
        $this->switchTo($request, $admin);

        return redirect()->route('dashboard');
    }

    public function exit(Request $request): RedirectResponse
    {
        $super = Impersonation::impersonator();

        if (! $super) {
            return redirect()->route('dashboard');
        }

        $company = auth()->user()->company;

        Audit::record('org.exited', "Platform admin {$super->name} left {$company?->name}", $company, ['admin' => $super->name], $company?->id);

        $request->session()->forget(Impersonation::SESSION_KEY);
        $this->switchTo($request, $super);

        return redirect()->route('platform.organizations.index');
    }

    /**
     * Change who this session belongs to — without a new "sign-in": the clinic admin's
     * sign-in count and last-login date stay exactly as they were.
     */
    private function switchTo(Request $request, User $user): void
    {
        $guard = auth()->guard();

        $request->session()->put($guard->getName(), $user->getAuthIdentifier());
        // The session guard compares a stored password marker with the signed-in person's;
        // forgetting it makes it store the new person's marker instead of signing them out.
        $request->session()->forget('password_hash_'.auth()->getDefaultDriver());
        $request->session()->forget('branch_id');
        $request->session()->regenerate();

        $guard->setUser($user);
    }
}

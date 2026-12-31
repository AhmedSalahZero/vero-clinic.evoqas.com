<?php

namespace App\Http\Middleware;

use App\Support\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// ══════════════════════════════════════════════════════════════════
//  Vero Clinics — EnsureMember Middleware
//  (kept its InPractice filename/alias — 'member' — to avoid touching
//  bootstrap/app.php; in this app it means "company user": a
//  company_admin or employee, i.e. anyone who works inside a company's
//  books, as opposed to the platform's super_admin.)
//
//  Protects every /app/* route. Applied AFTER 'auth' and 'verified'.
//
//  Checks:
//    1. The account is active (a company_admin can deactivate an
//       employee; a super_admin can deactivate a whole company's
//       users). Inactive users are logged out immediately.
//    2. The user actually belongs to a company (company_id is set).
//       The platform owner (super_admin) has no company_id and is let
//       through; they work in the Platform part of the menu.
// ══════════════════════════════════════════════════════════════════

class EnsureMember
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! auth()->check()) {
            return redirect()->route('login');
        }

        $user = auth()->user();

        // Checked on every request, not just at login, so revoking a
        // user or deactivating their company takes effect immediately
        // for anyone already holding a session. Same rule as
        // LoginRequest — see User::accessDenialReason().
        // The Super Admin working inside an organization ("Enter") is let in even when
        // that organization is suspended or its subscription has ended — checking it
        // before renewing is exactly what the button is for.
        if (! Impersonation::active() && ($denialReason = $user->accessDenialReason())) {
            auth()->logout();

            $locale = app()->getLocale();                           // the sign-in page stays in their language
            $request->session()->invalidate();
            $request->session()->put('locale', $locale);
            $request->session()->regenerateToken();
            \Inertia\Inertia::clearHistory();

            return redirect()->route('login')
                ->withErrors([
                    'email' => __($denialReason),
                ]);
        }

        // The platform owner has no clinic and goes straight on: they see the
        // same shell, with the Platform menu (organizations, subscriptions).
        if ($user->isSuperAdmin()) {
            return $next($request);
        }

        // Everyone else must belong to a clinic. No clinic is a broken
        // account state (shouldn't normally happen) — fail safe.
        if (! $user->company_id) {
            abort(403, __('errors.forbidden'));
        }

        return $next($request);
    }
}

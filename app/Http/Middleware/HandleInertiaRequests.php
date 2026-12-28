<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use App\Models\User;
use App\Support\Impersonation;
use App\Support\Navigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Inertia\Middleware;

/**
 * Data every page receives: who is signed in, their menu, their clinic
 * switches, the language strings, flash messages.
 */
class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),

            'csrf_token' => fn () => csrf_token(),
            'auth'       => fn () => $this->resolveAuth($request),
            'nav'        => fn () => $request->user() ? Navigation::menu($request->user()) : [],
            'branches'   => fn () => $this->resolveBranches($request),

            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error'   => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
                'info'    => $request->session()->get('info'),
            ],

            // Closures, because SetLocale runs after this middleware: they are read when the page is built.
            'locale' => fn () => app()->getLocale(),
            'dir'    => fn () => app()->getLocale() === 'ar' ? 'rtl' : 'ltr',

            // UI strings for the current language (lang/{en,ar}/ui.php + auth.php)
            'ui'   => fn () => Lang::get('ui'),
            'auth_t' => fn () => Lang::get('auth'),

            // People waiting in today's queue: the number on the "Today's queue" menu item.
            'queue_waiting' => fn () => $this->queueWaiting($request),

            // Set while the Super Admin works inside an organization ("Enter"): drives the bar with the Exit button.
            'impersonating' => fn () => $this->resolveImpersonation($request),

            'support' => [
                'email' => config('subscription.support_email'),
                'phone' => config('subscription.support_phone'),
            ],
        ];
    }

    private function resolveAuth(Request $request): array
    {
        $user = $request->user();

        if (! $user) {
            return ['user' => null];
        }

        $role = config("clinic.roles.{$user->role}");

        return [
            'user' => [
                'id'        => $user->id,
                'name'      => $user->name,
                'email'     => $user->email,
                'role'      => $user->role,
                'role_en'   => $role['en'] ?? $user->role,
                'role_ar'   => $role['ar'] ?? $user->role,
                'branch_id' => $user->branch_id,
                'theme'     => $user->theme ?? 'light',
                'language'  => $user->language,
                'is_super'  => $user->isSuperAdmin(),
                'read_only' => $user->isReadOnly(),
                'company'   => $user->company ? [
                    'id'       => $user->company->id,
                    'name'     => $user->company->name,
                    'name_ar'  => $user->company->name_ar,
                    'currency' => $user->company->currency,
                    'features' => Navigation::features($user),
                    // The end-of-subscription warning is for the Organization Admin (and the Super Admin standing in for them).
                    'sub_days_left'   => $user->company->daysUntilExpiry(),
                    'sub_expiring'    => $user->isOwner() && $user->company->isExpiringSoon(),
                    'sub_ends_at'     => $user->company->subscription_ends_at?->toDateString(),
                    'setup_done'      => $user->company->setup_completed_at !== null,
                ] : null,
            ],
        ];
    }

    private function queueWaiting(Request $request): int
    {
        $user = $request->user();

        if (! $user || ! $user->company_id || ! Navigation::allows($user, 'queue')) {
            return 0;
        }

        $branch = \App\Support\Branches::current();

        return \App\Models\QueueEntry::query()->today()->where('status', 'waiting')->when($branch, fn ($q) => $q->where('branch_id', $branch))->count();
    }

    private function resolveImpersonation(Request $request): ?array
    {
        $platform = Impersonation::impersonator();
        $company  = $platform ? $request->user()?->company : null;

        if (! $platform || ! $company) {
            return null;
        }

        return [
            'by'       => $platform->name,
            'company'  => $company->name,
            'company_ar' => $company->name_ar,
            'expired'  => $company->hasLapsed(),
            'suspended' => ! $company->is_active,
        ];
    }

    /** Branch list + the one currently selected (0 = all). */
    private function resolveBranches(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user || ! $user->company_id) {
            return ['list' => [], 'current' => 0, 'switchable' => false];
        }

        $list = Branch::query()->where('is_active', true)->orderBy('id')
            ->get(['id', 'name', 'name_ar', 'code']);

        $pinned  = $user->branch_id ? (int) $user->branch_id : null;
        $current = $pinned ?? (int) $request->session()->get('branch_id', 0);

        return [
            'list'       => $pinned ? $list->where('id', $pinned)->values() : $list,
            'current'    => $current,
            'switchable' => $pinned === null && $list->count() > 1
                            && (bool) ($user->company->features['branches'] ?? false),
        ];
    }
}

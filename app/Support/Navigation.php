<?php

namespace App\Support;

use App\Models\User;

/**
 * Builds the side menu for one user: only the items their role may see,
 * and only for the modules their clinic has switched on.
 */
class Navigation
{
    /** @return array<int, array{en:string, ar:string, items: array<int, array<string,mixed>>}> */
    public static function for(User $user): array
    {
        $features = self::features($user);
        $groups   = [];

        foreach (config('clinic.navigation') as $group) {
            $items = [];

            foreach ($group['items'] as $item) {
                if (! self::itemAllowed($item, $user)) {
                    continue;
                }
                if (self::isOff($item, $features)) {
                    continue;
                }
                // "Branches" off means a single-branch clinic: nothing to switch.
                $items[] = [
                    'id'    => $item['id'],
                    'icon'  => $item['icon'],
                    'en'    => $item['en'],
                    'ar'    => $item['ar'],
                    'count' => $item['count'] ?? null,
                    'href'  => self::href($item['id']),
                    'hidden' => (bool) ($item['hidden'] ?? false),
                ];
            }

            // A group that opens as ONE menu entry (the auditor area): the entry goes to the first screen the person may open.
            if ($items && isset($group['collapse'])) {
                $c = $group['collapse'];
                array_unshift($items, ['id' => $c['id'], 'icon' => $c['icon'], 'en' => $c['en'], 'ar' => $c['ar'], 'count' => null, 'href' => $items[0]['href'], 'hidden' => false]);
            }

            if ($items) {
                $groups[] = ['en' => $group['en'], 'ar' => $group['ar'], 'items' => $items];
            }
        }

        return $groups;
    }

    /** Is this item hidden by the module switches? An item with several modules needs one of them on. */
    public static function isOff(array $item, array $features): bool
    {
        return isset($item['feature']) && array_filter(array_intersect_key($features, array_flip((array) $item['feature']))) === [];
    }

    /** What the side menu shows: the same, without the screens that live inside another entry (the auditor's tabs). */
    public static function menu(User $user): array
    {
        return collect(self::for($user))->map(fn ($g) => ['en' => $g['en'], 'ar' => $g['ar'], 'items' => collect($g['items'])->reject(fn ($i) => $i['hidden'] ?? false)->values()->all()])
            ->filter(fn ($g) => $g['items'] !== [])->values()->all();
    }

    // ── Who may open a screen ────────────────────────────────────
    //
    //  · The platform owner and the organization admin follow the menu
    //    table in config/clinic.php (the admin gets every screen).
    //  · Everyone else gets the screens that were ticked for THAT PERSON
    //    when they were created or edited (users.permissions). A person
    //    with nothing stored yet follows the starting set of their role.
    //  · The dashboard is always there. Platform screens and the
    //    administration screens (users, settings …) can never be handed out.

    /** May this person open this menu item (before the clinic's module switches are applied)? */
    private static function itemAllowed(array $item, User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return in_array('super_admin', $item['roles'], true);
        }

        if ($user->isOwner()) {
            return in_array('owner', $item['roles'], true);
        }

        if (is_array($user->permissions)) {
            return $item['id'] === 'home'
                || (self::isAssignable($item) && in_array($item['id'], $user->permissions, true));
        }

        return in_array($user->role, $item['roles'], true);
    }

    /** Can this screen be ticked for a person? Not the platform screens, not the admin-only ones. */
    private static function isAssignable(array $item): bool
    {
        return $item['id'] !== 'home' && array_diff($item['roles'], ['super_admin', 'owner']) !== [];
    }

    /** The screens ticked by default for a role — the starting point when creating a person. */
    public static function defaultsFor(string $role): array
    {
        $ids = [];

        foreach (config('clinic.navigation') as $group) {
            foreach ($group['items'] as $item) {
                if (self::isAssignable($item) && in_array($role, $item['roles'], true)) {
                    $ids[] = $item['id'];
                }
            }
        }

        foreach (config('clinic.permissions', []) as $perm) {
            if (in_array($role, $perm['roles'], true)) {
                $ids[] = $perm['id'];
            }
        }

        return $ids;
    }

    /** Starting set for every clinic role: [role => [screen ids]]. */
    public static function allDefaults(): array
    {
        $out = [];
        foreach (\App\Enums\UserRole::clinicRoles() as $role) {
            $out[$role] = self::defaultsFor($role);
        }

        return $out;
    }

    /**
     * Every screen that can be ticked for a person, grouped as in the menu.
     * `off` = the organization has that module switched off, so it cannot be ticked.
     *
     * @return array<int, array{en:string, ar:string, items: array<int, array<string,mixed>>}>
     */
    public static function assignableGroups(?\App\Models\Company $company): array
    {
        $features = array_replace(array_fill_keys(array_keys(config('clinic.features')), false), $company?->features ?? []);
        $groups   = [];

        foreach (config('clinic.navigation') as $group) {
            $items = [];

            foreach ($group['items'] as $item) {
                if (! self::isAssignable($item)) {
                    continue;
                }
                $items[] = [
                    'id'   => $item['id'],
                    'icon' => $item['icon'],
                    'en'   => $item['en'],
                    'ar'   => $item['ar'],
                    'off'  => self::isOff($item, $features),
                ];
            }

            foreach (config('clinic.permissions', []) as $perm) {
                if ($perm['group'] === $group['en']) {
                    $items[] = ['id' => $perm['id'], 'icon' => $perm['icon'], 'en' => $perm['en'], 'ar' => $perm['ar'], 'off' => false];
                }
            }

            if ($items) {
                $groups[] = ['en' => $group['en'], 'ar' => $group['ar'], 'items' => $items];
            }
        }

        return $groups;
    }

    /** The screen ids that may really be ticked for a person of this organization (module on, assignable). */
    public static function assignableIds(?\App\Models\Company $company): array
    {
        return collect(self::assignableGroups($company))
            ->flatMap(fn ($g) => $g['items'])
            ->reject(fn ($i) => $i['off'])
            ->pluck('id')->all();
    }

    /**
     * May this person use a non-menu permission (for example "clinical": notes, history,
     * prescriptions, documents)? The organization admin always may; everyone else only if it
     * is ticked for them (or their role starts with it and nothing is stored yet).
     */
    public static function can(User $user, string $permission): bool
    {
        if ($user->isOwner()) {
            return true;
        }

        if ($user->isSuperAdmin()) {
            return false;
        }

        return in_array($permission, self::effectivePermissions($user), true);
    }

    /** What a person can open right now: their stored list, or their role's starting set. */
    public static function effectivePermissions(User $user): array
    {
        return is_array($user->permissions) ? $user->permissions : self::defaultsFor($user->role);
    }

    /** Where a menu item points. Built screens have their own address; the rest open the placeholder. */
    public static function href(string $id): string
    {
        return self::BUILT[$id] ?? '/m/'.$id;
    }

    /** Screens that are built, and the address each one lives at. Everything else still opens the placeholder. */
    public const BUILT = [
        'home'     => '/dashboard',
        'patients' => '/patients',
        'appointments' => '/appointments',
        'queue' => '/queue',
        'services' => '/services',
        'lab'      => '/lab',
        'doctors'  => '/doctors',
        'hr'       => '/employees',
        'attendance' => '/attendance',
        'payroll'  => '/payroll',
        'assets'   => '/assets',
        'reports'  => '/reports',
        'radiology' => '/radiology',
        'contracts' => '/insurers',
        'invoices' => '/invoices',
        'cashier' => '/cashier',
        'claims' => '/claims',
        'packages' => '/packages',
        'opening'  => '/opening-balances',
        'journal'  => '/auditor/journal',
        'ledger'   => '/auditor/ledger',
        'coa'      => '/auditor/chart',
        'trial'    => '/auditor/trial',
        'bookscheck' => '/auditor/checks',
        'auditor'  => '/auditor',
        'periods'  => '/month-end',
        'closing'  => '/auditor/closing',
        'aging'    => '/aging',
        'tax'      => '/tax',
        'is'       => '/statements',
        'bs'       => '/statements?tab=bs',
        'cf'       => '/statements?tab=cf',
        'expenses' => '/expenses',
        'money'    => '/money',
        'payables' => '/bills',
        'orgs'     => '/platform/organizations',
        'subs'     => '/platform/subscriptions',
        'audit'    => '/platform/activity',
        'setup'    => '/setup',
        'users'    => '/users',
        'roles'    => '/roles',
        'settings' => '/settings',
        'auditlog' => '/audit-log',
    ];

    public static function isBuilt(string $id): bool
    {
        return isset(self::BUILT[$id]);
    }

    /** Every module the clinic has on (platform owner: all of them). */
    public static function features(User $user): array
    {
        $all = array_fill_keys(array_keys(config('clinic.features')), true);

        if ($user->isSuperAdmin() || ! $user->company) {
            return $all;
        }

        return array_replace(array_fill_keys(array_keys($all), false), $user->company->features ?? []);
    }

    /** Is this module id allowed for this user (role + feature)? */
    public static function allows(User $user, string $id): bool
    {
        foreach (self::for($user) as $group) {
            foreach ($group['items'] as $item) {
                if ($item['id'] === $id) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Which delivery phase builds a module (numbering of the Scope of Work, section 14). Shown on the placeholder page. */
    public static function phase(string $id): int
    {
        return match (true) {
            in_array($id, ['subs', 'setup', 'audit', 'users', 'roles', 'settings', 'auditlog'], true)                  => 3,
            in_array($id, ['patients', 'appointments', 'queue', 'services'], true)                                       => 4,
            in_array($id, ['contracts', 'invoices', 'cashier', 'claims', 'packages'], true)                 => 5,
            in_array($id, ['lab', 'radiology', 'pos', 'items', 'purchases'], true)                                      => 7,
            in_array($id, ['doctors', 'hr', 'attendance', 'payroll', 'assets'], true)                                   => 8,
            in_array($id, ['reports', 'analysis'], true)                                                                => 9,
            default                                                                                                       => 6, // accounting
        };
    }
}

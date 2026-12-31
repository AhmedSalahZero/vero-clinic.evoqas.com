<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCompanyRequest;
use App\Http\Requests\Admin\UpdateCompanyRequest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Services\Audit;
use App\Services\ChartOfAccounts;
use App\Services\SubscriptionService;
use App\Services\UserInvitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Platform owner (Super Admin): create, list and switch off organizations.
 *
 * Creating one sets up everything it needs in one step: its module switches,
 * first branch, the commercial terms (users, price per user, end date),
 * the Organization Admin account and the chart of accounts.
 */
class CompanyController extends Controller
{
    public function __construct(private readonly ChartOfAccounts $chart) {}

    public function index(): Response
    {
        $companies = Company::query()
            ->withCount([
                'users as users_count' => fn ($q) => $q->where('is_active', true),
                'branches',
            ])
            ->orderByDesc('id')
            ->paginate(30)->withQueryString()
            ->through(fn (Company $c) => [
                'id'             => $c->id,
                'name'           => $c->name,
                'name_ar'        => $c->name_ar,
                'currency'       => $c->currency,
                'clinic_type'    => $c->clinic_type,
                'is_active'      => $c->is_active,
                'users_count'    => $c->users_count,
                'max_users'      => $c->max_users,
                'price_per_user' => (float) $c->price_per_user,
                'monthly_total'  => $c->monthlyTotal(),
                'ends_at'        => $c->subscription_ends_at?->toDateString(),
                'days_left'      => $c->daysUntilExpiry(),
                'lapsed'         => $c->hasLapsed(),
                'branches_count' => $c->branches_count,
                'features_on'    => collect($c->features ?? [])->filter()->count(),
                'created_at'     => $c->created_at->toDateString(),
                'setup_done'     => $c->setup_completed_at !== null,
            ]);

        // What a delete would remove, so the confirmation can say it plainly (one query each, not one per row).
        $people  = User::query()->whereNotNull('company_id')->selectRaw('company_id, count(*) as n')->groupBy('company_id')->pluck('n', 'company_id');
        $entries = DB::table('journal_entries')->selectRaw('company_id, count(*) as n')->groupBy('company_id')->pluck('n', 'company_id');

        $companies->through(fn (array $row) => $row + [
            'delete_info' => [
                'users'    => (int) ($people[$row['id']] ?? 0),
                'branches' => $row['branches_count'],
                'entries'  => (int) ($entries[$row['id']] ?? 0),
            ],
        ]);

        return Inertia::render('Platform/Organizations', [
            'companies'   => $companies,
            'warn_days'   => (int) config('subscription.notify_days_before', 7),
        ]);
    }

    /** The "new organization" page (a full page, not a pop-up). */
    public function create(): Response
    {
        return Inertia::render('Platform/OrganizationCreate', [
            'features' => collect(config('clinic.features'))->map(fn ($f, $k) => [
                'key' => $k, 'icon' => $f['icon'], 'en' => $f['en'], 'ar' => $f['ar'],
                'desc_en' => $f['desc_en'], 'desc_ar' => $f['desc_ar'],
            ])->values(),
            'presets'       => config('clinic.presets'),
            'default_end'   => now()->addMonthNoOverflow()->toDateString(),
            'needs_password' => UserInvitations::creatorTypesPassword(),
            'company'       => null,
        ]);
    }

    /** The same page as "new organization", filled in with what was typed before. */
    public function edit(Company $company): Response
    {
        $admin = User::query()->where('company_id', $company->id)->where('role', UserRole::Owner->value)->orderBy('id')->first();

        return Inertia::render('Platform/OrganizationEdit', [
            'company' => [
                'id'                   => $company->id,
                'name'                 => $company->name,
                'name_ar'              => $company->name_ar,
                'clinic_type'          => $company->clinic_type,
                'currency'             => $company->currency,
                'features'             => array_replace(array_fill_keys(array_keys(config('clinic.features')), false), $company->features ?? []),
                'max_users'            => $company->max_users,
                'price_per_user'       => (float) $company->price_per_user,
                'subscription_ends_at' => $company->subscription_ends_at?->toDateString(),
            ],
            'admin'           => $admin ? ['name' => $admin->name, 'email' => $admin->email] : null,
            'active_users'    => User::query()->where('company_id', $company->id)->where('is_active', true)->count(),
            'currency_locked' => DB::table('journal_entries')->where('company_id', $company->id)->exists(),
            'features'        => collect(config('clinic.features'))->map(fn ($f, $k) => [
                'key' => $k, 'icon' => $f['icon'], 'en' => $f['en'], 'ar' => $f['ar'],
                'desc_en' => $f['desc_en'], 'desc_ar' => $f['desc_ar'],
            ])->values(),
            'presets'        => (object) [],
            'default_end'    => now()->addMonthNoOverflow()->toDateString(),
            'needs_password' => UserInvitations::creatorTypesPassword(),
        ]);
    }

    public function update(UpdateCompanyRequest $request, Company $company): RedirectResponse
    {
        $data  = $request->validated();
        $admin = $request->admin();

        $active = User::query()->where('company_id', $company->id)->where('is_active', true)->count();
        if ((int) $data['max_users'] < $active) {
            return back()->withErrors(['max_users' => __('ui.users_below_active', ['n' => $active])]);
        }

        // Moving to a different end date: it must be today or later (an expired organization can
        // still be edited while keeping its date; to cut access use Suspend).
        $newEnd = Carbon::parse($data['subscription_ends_at'])->startOfDay();
        $cur    = $company->subscription_ends_at;
        if (($cur === null || ! $newEnd->equalTo($cur)) && $newEnd->lt(today())) {
            return back()->withErrors(['subscription_ends_at' => __('ui.end_date_past')]);
        }

        $features = array_fill_keys(array_keys(config('clinic.features')), false);
        foreach ($data['features'] ?? [] as $key => $on) {
            if (array_key_exists($key, $features)) {
                $features[$key] = (bool) $on;
            }
        }
        if ($features['dispense']) {
            $features['inventory'] = true;     // dispensing medicine needs stock
        }
        if (! $features['inventory']) {
            $features['dispense'] = false;
        }

        $typesPassword = UserInvitations::creatorTypesPassword();
        $changed       = [];
        $invite        = null;

        DB::transaction(function () use ($company, $data, $features, $admin, $typesPassword, &$changed, &$invite) {
            // The currency cannot change once something has been posted to the books.
            $locked   = DB::table('journal_entries')->where('company_id', $company->id)->exists();
            $currency = $locked || empty($data['currency']) ? $company->currency : strtoupper(trim($data['currency']));

            $company->fill([
                'name'        => $data['name'],
                'name_ar'     => $data['name_ar'] ?? null,
                'clinic_type' => $data['clinic_type'],
                'currency'    => $currency,
            ]);
            foreach (['name', 'name_ar', 'clinic_type', 'currency'] as $field) {
                if ($company->isDirty($field)) {
                    $changed[] = $field;
                }
            }
            if (($company->features ?? []) != $features) {
                $changed[] = 'modules';
            }
            $company->features = $features;
            $company->save();

            if ($admin) {
                $admin->name = $data['owner_name'];
                if ($admin->email !== $data['owner_email']) {
                    $admin->email = $data['owner_email'];
                    $changed[] = 'admin_email';
                    if (! $typesPassword) {
                        $invite = $admin;   // production: the new address receives a link to choose a password
                    }
                }
                if ($admin->isDirty('name')) {
                    $changed[] = 'admin_name';
                }
                if ($typesPassword && ! empty($data['owner_password'])) {
                    $admin->password = $data['owner_password'];
                    $changed[] = 'admin_password';
                }
                $admin->save();
            } else {
                $new = new User([
                    'name' => $data['owner_name'], 'email' => $data['owner_email'],
                    'password' => $typesPassword ? $data['owner_password'] : Str::random(40),
                    'role' => UserRole::Owner->value, 'company_id' => $company->id, 'created_by' => auth()->id(),
                    'language' => $company->setting('default_language'),
                    'invited_at' => $typesPassword ? null : now(),
                ]);
                $new->forceFill(['email_verified_at' => now()])->save();
                $changed[] = 'admin_created';
                if (! $typesPassword) {
                    $invite = $new;
                }
            }
        });

        $kind = SubscriptionService::apply($company, (int) $data['max_users'], $data['price_per_user'], $data['subscription_ends_at'], $request->user());
        if ($kind) {
            $changed[] = 'subscription';
        }

        if ($changed) {
            Audit::record('org.updated', "Edited organization {$company->name} (".implode(', ', $changed).')', $company, ['changed' => $changed], $company->id);
        }

        if ($invite) {
            $invite->forceFill(['invited_at' => now()])->save();
            if (! UserInvitations::send($invite)) {
                return redirect()->route('platform.organizations.index')->with('warning', __('ui.invitation_mail_failed'));
            }
        }

        return redirect()->route('platform.organizations.index')->with('success', __('ui.org_saved'));
    }

    public function store(StoreCompanyRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $features = array_fill_keys(array_keys(config('clinic.features')), false);
        foreach ($data['features'] ?? [] as $key => $on) {
            if (array_key_exists($key, $features)) {
                $features[$key] = (bool) $on;
            }
        }
        // Dispensing medicine needs stock.
        if ($features['dispense']) {
            $features['inventory'] = true;
        }

        $typesPassword = UserInvitations::creatorTypesPassword();

        $created = DB::transaction(function () use ($data, $features, $typesPassword) {
            $company = Company::create([
                'name'                 => $data['name'],
                'name_ar'              => $data['name_ar'] ?? null,
                'currency'             => strtoupper(trim($data['currency'] ?? '')) ?: 'EGP',
                'clinic_type'          => $data['clinic_type'] ?? 'general',
                'features'             => $features,
                'max_users'            => (int) $data['max_users'],
                'price_per_user'       => $data['price_per_user'],
                'subscription_ends_at' => $data['subscription_ends_at'],
            ]);

            Branch::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'name'       => $data['branch_name'] ?? 'Main branch',
                'name_ar'    => $data['branch_name_ar'] ?? 'الفرع الرئيسي',
                'code'       => 'MAIN',
            ]);

            $owner = new User([
                'name'       => $data['owner_name'],
                'email'      => $data['owner_email'],
                'password'   => $typesPassword ? $data['owner_password'] : Str::random(40),   // invited: they choose their own
                'role'       => UserRole::Owner->value,
                'company_id' => $company->id,
                'created_by' => auth()->id(),
                'invited_at' => $typesPassword ? null : now(),
            ]);
            $owner->forceFill(['email_verified_at' => now()])->save();   // not mass-assignable, so set explicitly

            $company->forceFill(['created_by' => $owner->id])->save();

            $this->chart->seed($company);

            SubscriptionRenewal::create([
                'company_id'     => $company->id,
                'kind'           => 'created',
                'ends_at'        => $company->subscription_ends_at,
                'max_users'      => $company->max_users,
                'price_per_user' => $company->price_per_user,
                'recorded_by'    => auth()->id(),
                'created_at'     => now(),
            ]);

            return [$company, $owner];
        });

        [$company, $owner] = $created;

        Audit::record('org.created', "Created organization {$company->name}", $company, [
            'name' => $company->name, 'users' => $company->max_users, 'price_per_user' => (float) $company->price_per_user,
            'ends_at' => $company->subscription_ends_at->toDateString(),
        ], $company->id);

        // Production mode: the organization admin receives an invitation to choose a password.
        if (! $typesPassword && ! UserInvitations::send($owner)) {
            return redirect()->route('platform.organizations.index')->with('warning', __('ui.invitation_mail_failed'));
        }

        return redirect()->route('platform.organizations.index')->with('success', __('ui.org_created'));
    }

    public function toggleActive(Company $company): RedirectResponse
    {
        $company->update(['is_active' => ! $company->is_active]);

        Audit::record(
            $company->is_active ? 'org.reactivated' : 'org.suspended',
            ($company->is_active ? 'Reactivated ' : 'Suspended ').$company->name,
            $company, [], $company->id
        );

        return back()->with('success', $company->is_active ? __('ui.org_reactivated') : __('ui.org_suspended'));
    }

    /**
     * Delete an organization and EVERYTHING that belongs to it. Permanent.
     *
     * Only the Super Admin from outside an organization can reach this (an organization admin,
     * or the Super Admin while "inside" one, is refused by the route). The Super Admin must also
     * type the organization's name. What goes: its users (and their sign-in records and sessions),
     * branches, chart of accounts, journal entries and lines, deletion log, subscription history
     * and its activity record. One line stays: a platform-level note that it was deleted, and by whom.
     */
    public function destroy(Request $request, Company $company): RedirectResponse
    {
        $request->validate(['confirm_name' => ['required', 'string']]);

        if (trim((string) $request->input('confirm_name')) !== trim($company->name)) {
            return back()->withErrors(['confirm_name' => __('ui.delete_confirm_mismatch')]);
        }

        $facts = [
            'name'     => $company->name,
            'users'    => User::query()->where('company_id', $company->id)->count(),
            'branches' => Branch::withoutGlobalScopes()->where('company_id', $company->id)->count(),
            'entries'  => DB::table('journal_entries')->where('company_id', $company->id)->count(),
        ];

        $deleted = DB::transaction(function () use ($company) {
            if (! Company::query()->whereKey($company->id)->lockForUpdate()->exists()) {
                return false;                                       // the button was pressed twice: it is gone already
            }

            $users  = User::query()->where('company_id', $company->id);
            $ids    = (clone $users)->pluck('id');
            $emails = (clone $users)->pluck('email');

            DB::table('sessions')->whereIn('user_id', $ids)->delete();
            DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
            DB::table('audit_logs')->where('company_id', $company->id)->delete();

            // People are not removed by the database when their organization goes (their link is only
            // cleared), so they are deleted here — otherwise they would be left behind as orphans.
            $users->delete();

            // Everything else carries the organization's id and goes with it (branches, accounts,
            // journal entries and lines, deletion log, subscription history).
            $company->delete();

            return true;
        });

        if (! $deleted) {
            return redirect()->route('platform.organizations.index')->with('success', __('ui.org_deleted'));
        }

        // Uploaded files (patient documents, import files …) live on disk, outside the database: remove them too.
        Storage::disk('local')->deleteDirectory("companies/{$company->id}");
        Storage::disk('local')->deleteDirectory("imports/{$company->id}");

        Audit::record('org.deleted', "Deleted organization {$facts['name']}", null, $facts, null);

        return redirect()->route('platform.organizations.index')->with('success', __('ui.org_deleted'));
    }
}

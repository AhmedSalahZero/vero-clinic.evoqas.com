<?php

namespace App\Http\Controllers\App;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DoctorLeave;
use App\Models\DoctorProfile;
use App\Models\User;
use App\Services\AppointmentBooking;
use App\Services\CommissionService;
use App\Services\Audit;
use App\Services\UserInvitations;
use App\Support\Navigation;
use App\Support\PasswordRules;
use App\Support\Schedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Organization Admin's people list: add someone, choose their role, tick
 * the screens THEY may open (rights are set per person, not per role — a
 * three-person clinic gives each of the three exactly what they need), change
 * their role or branch, switch them off (never delete — their history must
 * stay). Everything is limited to the admin's own organization, and to the
 * number of users the organization has bought.
 */
class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $company = auth()->user()->company;

        $q      = trim((string) $request->query('q', ''));
        $role   = (string) $request->query('role', '');
        $status = (string) $request->query('status', '');

        $users = User::query()
            ->where('company_id', $company->id)
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")))
            ->when(in_array($role, UserRole::clinicRoles(), true), fn ($b) => $b->where('role', $role))
            ->when($status === 'active', fn ($b) => $b->where('is_active', true))
            ->when($status === 'inactive', fn ($b) => $b->where('is_active', false))
            ->orderByDesc('is_active')->orderBy('name')
            ->paginate(25)->withQueryString()
            ->through(fn (User $u) => [
                'id'            => $u->id,
                'name'          => $u->name,
                'email'         => $u->email,
                'phone'         => $u->phone,
                'role'          => $u->role,
                'branch_id'     => $u->branch_id,
                'language'      => $u->language,
                'is_active'     => $u->is_active,
                'sees_patients' => (bool) $u->sees_patients,
                'screens'       => $u->isOwner() ? null : count(Navigation::effectivePermissions($u)),
                'pending'       => $u->invited_at !== null && $u->last_login_at === null,
                'last_login_at' => $u->last_login_at?->diffForHumans(),
                'is_me'         => $u->id === auth()->id(),
            ]);

        return Inertia::render('Users/Index', [
            'users'       => $users,
            'filters'     => ['q' => $q, 'role' => $role, 'status' => $status],
            'roles'       => $this->roleList(),
            'branch_list' => Branch::query()->orderBy('id')->get(['id', 'name', 'name_ar']),   // for the names: also of a branch that is switched off
            'limit'       => $this->limit($company),
        ]);
    }

    /** The "new user" page (a full page, not a pop-up). */
    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(User $user): Response
    {
        $this->mine($user);

        return $this->form($user);
    }

    public function store(Request $request): RedirectResponse
    {
        $company = auth()->user()->company;
        $typesPassword = UserInvitations::creatorTypesPassword();

        $data = $request->validate([
            'name'      => ['required', 'string', 'min:2', 'max:100'],
            'email'     => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'role'      => ['required', Rule::in(UserRole::clinicRoles())],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $company->id)],
            'language'  => ['required', Rule::in(['en', 'ar'])],
            'phone'     => ['nullable', 'string', 'max:40'],
            'sees_patients' => ['nullable', 'boolean'],
            'password'  => $typesPassword ? ['required', 'confirmed', PasswordRules::defaults()] : ['nullable'],
        ] + $this->permissionRules($company) + $this->doctorRules($request));

        $doctor = $this->doctorInput($request, $this->practises($data['role'], (bool) ($data['sees_patients'] ?? false)));

        if ($this->atUserLimit($company)) {
            return back()->with('error', __('ui.user_limit_reached', ['max' => $company->max_users]));
        }

        $user = new User([
            ...Arr::only($data, ['name', 'email', 'role', 'branch_id', 'language', 'phone']),
            'permissions' => $this->permissionsFor($data['role'], $data['permissions'] ?? null),
            'sees_patients' => $this->canSeePatients($data['role']) && (bool) ($data['sees_patients'] ?? false),
            'password'    => $typesPassword ? $data['password'] : Str::random(40),   // invited: the person chooses their own
            'company_id'  => $company->id,
            'created_by'  => auth()->id(),
            'invited_at'  => $typesPassword ? null : now(),
            'is_active'   => true,
        ]);
        // Not mass-assignable on purpose, so it is set explicitly: the creator vouches for the address while verification is off, and the invitation itself proves it once it is on.
        $user->forceFill(['email_verified_at' => now()])->save();

        if ($doctor) {
            $this->saveDoctor($user, $doctor);
        }

        Audit::record('user.invited', "Added {$user->name} ({$user->email}) as {$user->role}", $user, [
            'role' => $user->role, 'email' => $user->email, 'screens' => is_array($user->permissions) ? count($user->permissions) : null,
        ]);

        if ($typesPassword) {
            return redirect()->route('users.index')->with('success', __('ui.user_added'));
        }

        $sent = UserInvitations::send($user);

        return redirect()->route('users.index')->with(
            $sent ? 'success' : 'warning',
            __($sent ? 'ui.user_invited' : 'ui.invitation_mail_failed')
        );
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->mine($user);
        $company = auth()->user()->company;
        $typesPassword = UserInvitations::creatorTypesPassword();

        $data = $request->validate([
            'name'      => ['required', 'string', 'min:2', 'max:100'],
            'role'      => ['required', Rule::in(UserRole::clinicRoles())],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $company->id)],
            'language'  => ['required', Rule::in(['en', 'ar'])],
            'phone'     => ['nullable', 'string', 'max:40'],
            'sees_patients' => ['nullable', 'boolean'],
            'password'  => $typesPassword ? ['nullable', 'confirmed', PasswordRules::defaults()] : ['nullable'],
        ] + $this->permissionRules($company) + $this->doctorRules($request));

        $doctor = $this->doctorInput($request, $this->practises($data['role'], (bool) ($data['sees_patients'] ?? false)));

        if ($data['role'] !== $user->role) {
            if ($user->id === auth()->id()) {
                return back()->with('error', __('ui.cannot_change_own_role'));
            }
            if ($user->role === UserRole::Owner->value && $user->is_active && ! $this->otherActiveOwner($user)) {
                return back()->with('error', __('ui.last_owner'));
            }
        }

        $before = Arr::only($user->getAttributes(), ['name', 'role', 'branch_id', 'language', 'phone']);
        $beforePermissions = $user->permissions;
        $practised = $user->isPracticing();
        $week = Schedule::normalize($user->doctorProfile?->schedule ?? Schedule::defaults());

        $user->fill(Arr::only($data, ['name', 'role', 'branch_id', 'language', 'phone']));
        $user->permissions = $this->permissionsFor($data['role'], $data['permissions'] ?? Navigation::effectivePermissions($user));
        $user->sees_patients = $this->canSeePatients($data['role']) && (bool) ($data['sees_patients'] ?? false);
        if ($typesPassword && ! empty($data['password'])) {
            $user->password = $data['password'];
        }
        $user->save();
        if ($user->is(auth()->user())) {
            auth()->setUser($user);                 // a new password signs the other devices out, not this one
        }

        if ($doctor) {
            $this->saveDoctor($user, $doctor);
        }

        $changed = array_keys(array_filter($before, fn ($v, $k) => $v != ($data[$k] ?? null), ARRAY_FILTER_USE_BOTH));
        if ($beforePermissions !== $user->permissions) {
            $changed[] = 'permissions';
        }
        if ($typesPassword && ! empty($data['password'])) {
            $changed[] = 'password';
        }

        Audit::record('user.updated', "Updated {$user->name}".($changed ? ' ('.implode(', ', $changed).')' : ''), $user, [
            'changed' => $changed, 'role_from' => $before['role'], 'role_to' => $user->role,
        ]);

        if ($practised && ! $user->isPracticing()) {
            $booked = AppointmentBooking::stillBooked($user->id);
            $notes  = array_filter([
                $booked ? __('ui.user_still_booked', ['n' => $booked]) : null,
                CommissionService::stillInSalary($user) ? __('ui.user_still_in_salary') : null,
            ]);
            if ($notes) {
                return redirect()->route('users.index')->with('warning', implode(' ', [__('ui.user_saved'), ...$notes]));
            }
        }

        if ($practised && $doctor && $doctor['schedule'] !== $week && ($booked = AppointmentBooking::outsideWeek($user->unsetRelation('doctorProfile')))) {
            return redirect()->route('users.index')->with('warning', __('ui.user_saved').' '.__('ui.ds_week_booked', ['n' => $booked]));
        }

        return redirect()->route('users.index')->with('success', __('ui.user_saved'));
    }

    public function toggleActive(User $user): RedirectResponse
    {
        $this->mine($user);
        $company = auth()->user()->company;

        if ($user->is_active) {
            if ($user->id === auth()->id()) {
                return back()->with('error', __('ui.cannot_deactivate_self'));
            }
            if ($user->role === UserRole::Owner->value && ! $this->otherActiveOwner($user)) {
                return back()->with('error', __('ui.last_owner'));
            }
            $user->update(['is_active' => false]);
            Audit::record('user.deactivated', "Deactivated {$user->name}", $user);

            $booked = $user->isPracticing() ? AppointmentBooking::stillBooked($user->id) : 0;

            return $booked ? back()->with('warning', __('ui.user_deactivated').' '.__('ui.user_still_booked', ['n' => $booked])) : back()->with('success', __('ui.user_deactivated'));
        }

        if ($this->atUserLimit($company)) {
            return back()->with('error', __('ui.user_limit_reached', ['max' => $company->max_users]));
        }

        $user->update(['is_active' => true]);
        Audit::record('user.reactivated', "Reactivated {$user->name}", $user);

        return back()->with('success', __('ui.user_reactivated'));
    }

    public function resendInvitation(User $user): RedirectResponse
    {
        $this->mine($user);

        // Once someone has signed in they have a password; the "forgot password" link is the right tool then.
        if ($user->last_login_at !== null || ! $user->is_active) {
            return back()->with('error', __('ui.invitation_not_needed'));
        }

        $user->forceFill(['invited_at' => now()])->save();
        Audit::record('user.invitation_resent', "Resent invitation to {$user->name}", $user);

        return UserInvitations::send($user)
            ? back()->with('success', __('ui.invitation_resent'))
            : back()->with('warning', __('ui.invitation_mail_failed'));
    }

    // ── helpers ─────────────────────────────────────────────────

    private function form(?User $user): Response
    {
        $company = auth()->user()->company;

        return Inertia::render('Users/Form', [
            'user' => $user ? [
                'id'          => $user->id,
                'name'        => $user->name,
                'sees_patients' => (bool) $user->sees_patients,
                'email'       => $user->email,
                'phone'       => $user->phone,
                'role'        => $user->role,
                'branch_id'   => $user->branch_id,
                'language'    => $user->language,
                'permissions' => Navigation::effectivePermissions($user),
                'is_me'       => $user->id === auth()->id(),
            ] : null,
            'roles'          => $this->roleList(),
            'can_see_patients_roles' => User::CAN_SEE_PATIENTS,
            'branch_list'    => Branch::query()->where(fn ($q) => $q->where('is_active', true)->when($user?->branch_id, fn ($w, $id) => $w->orWhere('id', $id)))->orderBy('id')->get(['id', 'name', 'name_ar', 'is_active']),
            'groups'         => Navigation::assignableGroups($company),
            'role_defaults'  => Navigation::allDefaults(),
            'limit'          => $this->limit($company),
            'needs_password' => UserInvitations::creatorTypesPassword(),
            'default_language' => $company->setting('default_language'),
            'doctor'         => $this->doctorForForm($user),
            'leaves'         => $user && $user->isPracticing()
                ? DoctorLeave::query()->where('user_id', $user->id)->orderByDesc('starts_on')->get()->map(fn (DoctorLeave $l) => [
                    'id' => $l->id, 'starts_on' => $l->starts_on->toDateString(), 'ends_on' => $l->ends_on->toDateString(), 'reason' => $l->reason,
                    'booked' => $l->ends_on->gte(today()) ? AppointmentBooking::stillBooked($user->id, $l->starts_on->toDateString(), $l->ends_on->toDateString()) : 0,
                ])->values() : [],
            'slot_choices'   => Schedule::SLOT_CHOICES,
        ]);
    }

    // ── doctor schedule ─────────────────────────────────────────

    /** The calendar settings shown on the user page (the default week for someone not yet a doctor). */
    private function doctorForForm(?User $user): array
    {
        $profile = $user?->doctorProfile;

        return [
            'specialty'    => $profile?->specialty,
            'specialty_ar' => $profile?->specialty_ar,
            'color'        => $profile?->color ?? 'c'.((DoctorProfile::query()->count() % 8) + 1),
            'slot_minutes' => $profile?->slot_minutes ?? 20,
            'schedule'     => Schedule::normalize($profile?->schedule ?? Schedule::defaults()),
        ];
    }

    /** Rules for the doctor part of the form; it only matters when the role is Doctor. */
    private function doctorRules(Request $request): array
    {
        if (! $this->practises(is_string($request->input('role')) ? $request->input('role') : '', (bool) $request->input('sees_patients'))) {
            return [];
        }

        return [
            'doctor'                        => ['required', 'array'],
            'doctor.specialty'              => ['nullable', 'string', 'max:150'],
            'doctor.specialty_ar'           => ['nullable', 'string', 'max:150'],
            'doctor.color'                  => ['required', Rule::in(['c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7', 'c8'])],
            'doctor.slot_minutes'           => ['required', 'integer', Rule::in(Schedule::SLOT_CHOICES)],
            'doctor.schedule'               => ['required', 'array', 'size:7'],
            'doctor.schedule.*.day'         => ['required', 'integer', 'between:0,6'],
            'doctor.schedule.*.on'          => ['required', 'boolean'],
            'doctor.schedule.*.from'        => ['nullable', 'date_format:H:i'],
            'doctor.schedule.*.to'          => ['nullable', 'date_format:H:i'],
            'doctor.schedule.*.break_from'  => ['nullable', 'date_format:H:i'],
            'doctor.schedule.*.break_to'    => ['nullable', 'date_format:H:i'],
        ];
    }

    /** The cleaned doctor settings, or null when the person is not a doctor. Refuses an impossible week. */
    private function doctorInput(Request $request, bool $practises): ?array
    {
        if (! $practises) {
            return null;
        }

        $week = Schedule::normalize($request->input('doctor.schedule'));

        $messages = [];
        foreach (Schedule::problems($week) as $i => $reason) {
            $messages["doctor.schedule.{$i}.to"] = __('ui.ds_problem_'.$reason);
        }
        if ($messages) {
            throw ValidationException::withMessages($messages);
        }

        $input = (array) $request->input('doctor');

        return [
            'specialty'    => ($input['specialty'] ?? '') === '' ? null : $input['specialty'],
            'specialty_ar' => ($input['specialty_ar'] ?? '') === '' ? null : $input['specialty_ar'],
            'color'        => $input['color'],
            'slot_minutes' => (int) $input['slot_minutes'],
            'schedule'     => $week,
        ];
    }

    /** Only an Organization Admin or a Branch Manager can be marked "sees patients" (a doctor always sees patients). */
    private function canSeePatients(string $role): bool
    {
        return in_array($role, User::CAN_SEE_PATIENTS, true);
    }

    /** Takes appointments and appears in the queue: a doctor, or an admin / manager marked as seeing patients. */
    private function practises(string $role, bool $seesPatients): bool
    {
        return $role === UserRole::Doctor->value || ($seesPatients && $this->canSeePatients($role));
    }

    private function saveDoctor(User $user, array $doctor): void
    {
        $profile = DoctorProfile::query()->firstOrNew(['user_id' => $user->id]);
        $profile->fill($doctor + ['company_id' => $user->company_id])->save();

        if ($profile->wasRecentlyCreated || $profile->wasChanged()) {
            Audit::record('doctor.schedule_updated', "Schedule of {$user->name} saved", $user, ['slot' => $profile->slot_minutes]);
        }
    }

    /** Rules for the ticked screens: only real, assignable screens of modules this organization has. */
    private function permissionRules(Company $company): array
    {
        return [
            'permissions'   => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(Navigation::assignableIds($company))],
        ];
    }

    /** What to store: the organization admin has every screen, so nothing is stored for them. */
    private function permissionsFor(string $role, ?array $ticked): ?array
    {
        if ($role === UserRole::Owner->value) {
            return null;
        }

        $company = auth()->user()->company;
        $allowed = Navigation::assignableIds($company);
        $ticked ??= Navigation::defaultsFor($role);

        return array_values(array_intersect($allowed, array_unique($ticked)));
    }

    private function limit(Company $company): array
    {
        return ['used' => $this->activeCount($company->id), 'max' => $company->max_users];
    }

    /** The person must belong to the signed-in admin's organization, and never be the platform owner. */
    private function mine(User $user): void
    {
        abort_unless(
            $user->company_id === auth()->user()->company_id && $user->role !== UserRole::SuperAdmin->value,
            404
        );
    }

    private function activeCount(int $companyId): int
    {
        return User::query()->where('company_id', $companyId)->where('is_active', true)->count();
    }

    private function atUserLimit(Company $company): bool
    {
        $max = $company->max_users;

        return $max !== null && $this->activeCount($company->id) >= $max;
    }

    private function otherActiveOwner(User $user): bool
    {
        return User::query()
            ->where('company_id', $user->company_id)
            ->where('role', UserRole::Owner->value)
            ->where('is_active', true)
            ->whereKeyNot($user->id)
            ->exists();
    }

    /** @return array<int, array{value:string,en:string,ar:string}> */
    private function roleList(): array
    {
        return collect(UserRole::clinicRoles())->map(fn ($r) => [
            'value' => $r,
            'en'    => config("clinic.roles.$r.en"),
            'ar'    => config("clinic.roles.$r.ar"),
        ])->all();
    }
}

<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Rules\Day;
use App\Services\UserInvitations;
use App\Support\PasswordRules;
use App\Support\SettingsRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Super Admin edits an organization he created: details, modules, users, price, end date and its admin. */
class UpdateCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    /** The organization's admin account (the first one), or null when it has none. */
    public function admin(): ?User
    {
        /** @var Company $company */
        $company = $this->route('company');

        return User::query()->where('company_id', $company->id)->where('role', UserRole::Owner->value)->orderBy('id')->first();
    }

    public function messages(): array
    {
        return SettingsRules::currencyMessages();
    }

    public function rules(): array
    {
        $admin         = $this->admin();
        $typesPassword = UserInvitations::creatorTypesPassword();

        return [
            'name'        => ['required', 'string', 'max:150'],
            'name_ar'     => ['nullable', 'string', 'max:150'],
            'currency'    => SettingsRules::currency(DB::table('journal_entries')->where('company_id', $this->route('company')->id)->exists()),
            'clinic_type' => ['required', 'string', 'in:general,dental,pediatrics,dermatology,physio,other'],
            'features'    => ['nullable', 'array'],
            'features.*'  => ['boolean'],

            'max_users'            => ['required', 'integer', 'min:1', 'max:100000'],
            'price_per_user'       => ['required', 'numeric', 'min:0', 'max:9999999'],
            'subscription_ends_at' => ['required', 'date', new Day],   // a different date must not be in the past: checked in the controller

            // The admin account. When the organization has none, one is created here.
            'owner_name'  => ['required', 'string', 'min:2', 'max:100'],
            'owner_email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($admin?->id)],
            'owner_password' => $typesPassword
                ? [$admin ? 'nullable' : 'required', 'confirmed:owner_password_confirmation', PasswordRules::defaults()]
                : ['nullable'],
        ];
    }
}

<?php

namespace App\Http\Requests\Admin;

use App\Rules\Day;
use App\Services\UserInvitations;
use App\Support\PasswordRules;
use App\Support\SettingsRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    public function messages(): array
    {
        return SettingsRules::currencyMessages();
    }

    public function rules(): array
    {
        return [
            'name'           => ['required', 'string', 'max:150'],
            'name_ar'        => ['nullable', 'string', 'max:150'],
            'currency'       => SettingsRules::currency(),
            'clinic_type'    => ['nullable', 'string', 'in:general,dental,pediatrics,dermatology,physio,other'],
            'branch_name'    => ['nullable', 'string', 'max:150'],
            'branch_name_ar' => ['nullable', 'string', 'max:150'],
            'features'       => ['nullable', 'array'],
            'features.*'     => ['boolean'],

            // The commercial terms: how many users, what one user costs per month, until when.
            'max_users'            => ['required', 'integer', 'min:1', 'max:100000'],
            'price_per_user'       => ['required', 'numeric', 'min:0', 'max:9999999'],
            'subscription_ends_at' => ['required', 'date', new Day, 'after_or_equal:today'],

            // The Organization Admin. The password is typed here only while e-mail
            // verification is off; once it is on, the admin gets an invitation instead.
            'owner_name'     => ['required', 'string', 'min:2', 'max:100'],
            'owner_email'    => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'owner_password' => UserInvitations::creatorTypesPassword()
                ? ['required', 'confirmed:owner_password_confirmation', PasswordRules::defaults()]
                : ['nullable'],
        ];
    }
}

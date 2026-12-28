<?php

namespace App\Enums;

/**
 * Vero Clinics — user roles (12 as agreed in the prototype).
 *
 * super_admin is the platform owner and sits above every clinic group.
 * All other roles belong to one clinic group (company) and see only
 * the menu that config/clinic.php gives them.
 */
enum UserRole: string
{
    case SuperAdmin    = 'super_admin';
    case Owner         = 'owner';
    case BranchManager = 'branch_manager';
    case Doctor        = 'doctor';
    case Nurse         = 'nurse';
    case Receptionist  = 'receptionist';
    case Cashier       = 'cashier';
    case Pharmacist    = 'pharmacist';
    case LabTech       = 'lab_tech';
    case Accountant    = 'accountant';
    case HrOfficer     = 'hr_officer';
    case Auditor       = 'auditor';

    public function label(string $locale = 'en'): string
    {
        return config("clinic.roles.{$this->value}.".($locale === 'ar' ? 'ar' : 'en'));
    }

    /** Roles a clinic owner may hand out (everything except the platform owner). */
    public static function clinicRoles(): array
    {
        return array_values(array_filter(
            array_column(self::cases(), 'value'),
            fn ($v) => $v !== self::SuperAdmin->value
        ));
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** Read-only roles can look but never change anything. */
    public function isReadOnly(): bool
    {
        return $this === self::Auditor;
    }
}

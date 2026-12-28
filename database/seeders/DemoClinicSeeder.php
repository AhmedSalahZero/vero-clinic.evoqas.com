<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\ContractService;
use App\Models\DoctorProfile;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\Service;
use App\Models\Company;
use App\Models\User;
use App\Services\ChartOfAccounts;
use App\Support\Schedule;
use Illuminate\Database\Seeder;

/**
 * A ready-to-click demo: "Vero Clinic Group" with 3 branches, every clinic
 * module switched on, the standard chart of accounts, and one person for
 * each of the 12 roles (same names as the prototype). All use the
 * DEFAULT_PASSWORD from .env. Local development only.
 */
class DemoClinicSeeder extends Seeder
{
    public function run(): void
    {
        $password = config('app.default_password');

        $company = Company::firstOrCreate(
            ['name' => 'Vero Clinic Group'],
            [
                'name_ar'     => 'مجموعة فيرو الطبية',
                'currency'    => 'EGP',
                'clinic_type' => 'general',
                'features'    => array_fill_keys(array_keys(config('clinic.features')), true),
            ]
        );

        // The demo organization's subscription: 30 users at 150 a month, running for a year.
        // Only filled in when empty, so a re-run never overwrites what the Super Admin set.
        $company->forceFill([
            'max_users'            => $company->max_users ?? 30,
            'price_per_user'       => (float) $company->price_per_user > 0 ? $company->price_per_user : 150,
            'subscription_ends_at' => $company->subscription_ends_at ?? now()->addYear()->toDateString(),
        ])->save();

        $branches = [];
        foreach ([['Maadi', 'المعادي', 'MAADI'], ['Heliopolis', 'مصر الجديدة', 'HELI'], ['6th of October', 'السادس من أكتوبر', 'OCT']] as [$en, $ar, $code]) {
            $branches[$code] = Branch::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                ['name' => $en, 'name_ar' => $ar]
            );
        }

        app(ChartOfAccounts::class)->seed($company);

        $people = [
            [UserRole::Owner,         'owner@veroclinics.test',     'Dr. Karim Nassar',  'د. كريم نصار',    null],
            [UserRole::BranchManager, 'branch@veroclinics.test',    'Sherine Maher',     'شيرين ماهر',      'MAADI'],
            [UserRole::Doctor,        'doctor@veroclinics.test',    'Dr. Layla Hamdy',   'د. ليلى حمدي',    'MAADI'],
            [UserRole::Doctor,        'cardio@veroclinics.test',    'Dr. Ahmed Fahmy',   'د. أحمد فهمي',    'MAADI'],
            [UserRole::Doctor,        'derma@veroclinics.test',     'Dr. Mona Sabry',    'د. منى صبري',     'MAADI'],
            [UserRole::Nurse,         'nurse@veroclinics.test',     'Nadia Fathy',       'نادية فتحي',      'MAADI'],
            [UserRole::Receptionist,  'reception@veroclinics.test', 'Salma Adel',        'سلمى عادل',       'MAADI'],
            [UserRole::Cashier,       'cashier@veroclinics.test',   'Hany Ragab',        'هاني رجب',        'MAADI'],
            [UserRole::Pharmacist,    'pharmacy@veroclinics.test',  'Dr. Omar Zaki',     'د. عمر زكي',      'MAADI'],
            [UserRole::LabTech,       'lab@veroclinics.test',       'Mina Gerges',       'مينا جرجس',       'MAADI'],
            [UserRole::Accountant,    'accountant@veroclinics.test', 'Walid Tawfik',     'وليد توفيق',      null],
            [UserRole::HrOfficer,     'hr@veroclinics.test',        'Rasha Kamel',       'رشا كامل',        null],
            [UserRole::Auditor,       'auditor@veroclinics.test',   'Tamer Selim',       'تامر سليم',       null],
        ];

        foreach ($people as [$role, $email, $name, $nameAr, $branch]) {
            $user = User::firstOrNew(['email' => $email]);
            $user->fill([
                'name'       => $name,
                'role'       => $role->value,
                'company_id' => $company->id,
                'branch_id'  => $branch ? $branches[$branch]->id : null,
                'language'   => 'en',
                'is_active'  => true,
            ]);
            $user->email_verified_at ??= now();
            if (! $user->exists) {
                $user->password = $password;
            }
            $user->save();
        }

        // Each demo doctor gets a specialty, a calendar colour and the default week (Saturday–Thursday, 09:00–17:00).
        foreach ([
            ['doctor@veroclinics.test', 'Internal medicine', 'الباطنة', 'c1', 20],
            ['cardio@veroclinics.test', 'Cardiology', 'القلب', 'c2', 30],
            ['derma@veroclinics.test', 'Dermatology', 'الجلدية', 'c3', 20],
        ] as [$email, $specialty, $specialtyAr, $color, $slot]) {
            DoctorProfile::withoutGlobalScopes()->firstOrCreate(
                ['user_id' => User::where('email', $email)->value('id')],
                ['company_id' => $company->id, 'specialty' => $specialty, 'specialty_ar' => $specialtyAr, 'color' => $color, 'slot_minutes' => $slot, 'schedule' => Schedule::defaults()]
            );
        }

        // The services of the prototype, with its prices (category, English, Arabic, price, direct cost, minutes, VAT).
        $services = [
            ['cons', 'General consultation', 'كشف عام', 450, 0, 20, 0], ['cons', 'Specialist consultation', 'كشف أخصائي', 700, 0, 30, 0],
            ['cons', 'Follow-up visit (14 days)', 'إعادة كشف (١٤ يوماً)', 250, 0, 15, 0], ['cons', 'Consultant consultation', 'كشف استشاري', 900, 0, 30, 0],
            ['proc', 'ECG', 'رسم قلب', 300, 40, 15, 0], ['proc', 'Echocardiography', 'إيكو على القلب', 1200, 150, 30, 0], ['proc', 'IV infusion', 'محلول وريدي', 180, 70, 45, 0],
            ['proc', 'Injection', 'حقنة', 80, 25, 10, 0], ['proc', 'Physiotherapy session', 'جلسة علاج طبيعي', 400, 90, 45, 0], ['proc', 'Wound dressing', 'تغيير على جرح', 150, 35, 15, 0],
            ['dent', 'Scaling & polishing', 'تنظيف وتلميع الأسنان', 600, 80, 30, 0], ['dent', 'Composite filling', 'حشو تجميلي', 900, 180, 45, 0],
            ['dent', 'Root canal treatment', 'علاج عصب', 2800, 520, 60, 0], ['dent', 'Tooth extraction', 'خلع سن', 500, 60, 30, 0],
            ['derm', 'Laser session', 'جلسة ليزر', 1500, 280, 30, 1], ['derm', 'Chemical peel', 'تقشير كيميائي', 1100, 220, 30, 1], ['derm', 'Botulinum treatment', 'علاج بالبوتوكس', 3500, 1400, 30, 1],
            ['lab', 'CBC', 'صورة دم كاملة', 180, 60, 10, 0], ['lab', 'HbA1c', 'سكر تراكمي', 260, 110, 10, 0], ['lab', 'Lipid profile', 'دهون الدم', 420, 170, 10, 0],
            ['lab', 'Vitamin D', 'فيتامين د', 600, 280, 10, 0], ['lab', 'TSH', 'هرمون الغدة الدرقية', 320, 130, 10, 0],
            ['rad', 'Chest X-ray', 'أشعة على الصدر', 350, 70, 15, 0], ['rad', 'Abdominal ultrasound', 'سونار على البطن', 500, 90, 20, 0],
            ['rad', 'MRI knee', 'رنين على الركبة', 3200, 1500, 45, 0], ['rad', 'CT chest', 'مقطعية على الصدر', 2400, 1100, 30, 0],
            ['vac', 'Influenza vaccine', 'تطعيم الأنفلونزا', 350, 210, 10, 0], ['vac', 'Pediatric vaccine visit', 'زيارة تطعيمات الأطفال', 300, 180, 15, 0],
        ];
        foreach ($services as $i => [$cat, $en, $ar, $price, $cost, $minutes, $vat]) {
            Service::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'seq' => $i + 1],
                ['code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT), 'category' => $cat, 'name' => $en, 'name_ar' => $ar,
                 'price' => $price, 'cost' => $cost ?: null, 'duration_minutes' => $minutes, 'taxable' => (bool) $vat]
            );
        }

        // Demo only: what two lab tests report, so the lab screen can be tried at once. A real clinic writes its own list
        // (Laboratory → Tests & normal ranges); these ranges are examples for the demo, not medical advice.
        foreach ([
            'CBC'   => [['Hemoglobin', 'الهيموجلوبين', 'g/dL', 12, 16], ['WBC', 'الكرات البيضاء', '10³/µL', 4, 11], ['Platelets', 'الصفائح', '10³/µL', 150, 400]],
            'HbA1c' => [['HbA1c', 'السكر التراكمي', '%', 4, 5.7]],
        ] as $test => $fields) {
            $svc = Service::withoutGlobalScopes()->where('company_id', $company->id)->where('category', 'lab')->where('name', $test)->first();
            if ($svc && ! \App\Models\ServiceResultField::withoutGlobalScopes()->where('service_id', $svc->id)->exists()) {
                foreach ($fields as $i => [$en, $ar, $unit, $low, $high]) {
                    \App\Models\ServiceResultField::withoutGlobalScopes()->create(['company_id' => $company->id, 'service_id' => $svc->id, 'name' => $en, 'name_ar' => $ar, 'unit' => $unit, 'ref_low' => $low, 'ref_high' => $high, 'sort' => $i]);
                }
            }
        }

        // Three insurers and corporate clients with a contract each (the price list is the standard price less a discount).
        $year = now()->startOfYear()->toDateString();
        foreach ([
            ['MedNet Insurance', 'ميدنت للتأمين', 'insurance', 45, 500000, 'MedNet contract', 20, true, 10],
            ['Delta Health', 'دلتا هيلث', 'insurance', 30, 250000, 'Delta Health contract', 10, false, 15],
            ['Acme Industries', 'شركة أكمي', 'corporate', 30, 150000, 'Acme staff cover', 0, true, 0],
        ] as [$name, $nameAr, $type, $terms, $limit, $contractName, $copay, $unlistedCovered, $discount]) {
            $insurer = Insurer::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'name' => $name],
                ['name_ar' => $nameAr, 'type' => $type, 'credit_terms_days' => $terms, 'credit_limit' => $limit, 'is_active' => true]
            );

            $contract = InsurerContract::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'insurer_id' => $insurer->id, 'name' => $contractName],
                ['starts_on' => $year, 'ends_on' => null, 'copay_percent' => $copay, 'unlisted_covered' => $unlistedCovered, 'is_active' => true]
            );

            foreach (Service::withoutGlobalScopes()->where('company_id', $company->id)->get() as $service) {
                // the "closed" contract lists consultations and laboratory only
                if (! $unlistedCovered && ! in_array($service->category, ['cons', 'lab'], true)) {
                    continue;
                }

                ContractService::withoutGlobalScopes()->firstOrCreate(
                    ['contract_id' => $contract->id, 'service_id' => $service->id],
                    ['company_id' => $company->id, 'price' => round((float) $service->price * (100 - $discount) / 100, 2), 'covered' => true,
                     'needs_approval' => in_array($service->category, ['rad'], true) && (float) $service->price >= 2000]
                );
            }
        }

        $this->command?->info('Demo clinic ready: Vero Clinic Group (3 branches, 13 demo users incl. 3 doctors with schedules, 28 services, chart of accounts).');
    }
}

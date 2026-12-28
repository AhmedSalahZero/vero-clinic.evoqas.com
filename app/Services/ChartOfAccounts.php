<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Company;

/**
 * The standard clinic chart of accounts (same codes as the prototype).
 * Seeded once when a clinic group is created; accountants can add more.
 */
class ChartOfAccounts
{
    /** Each row: code, English name, Arabic name, type. */
    public const STANDARD = [
        ['1000', 'Petty cash', 'النقدية بالخزينة', 'asset'],
        ['1010', 'Bank accounts', 'الحسابات البنكية', 'asset'],
        ['1100', 'Patient receivables', 'مدينو المرضى', 'asset'],
        ['1110', 'Insurer & corporate receivables', 'مدينو التأمين والشركات', 'asset'],
        ['1150', 'VAT receivable', 'ضريبة القيمة المضافة المدينة', 'asset'],
        ['1160', 'Withholding tax receivable', 'ضريبة الخصم والإضافة المدينة', 'asset'],
        ['1200', 'Pharmacy inventory', 'مخزون الصيدلية', 'asset'],
        ['1210', 'Medical consumables', 'مستهلكات طبية', 'asset'],
        ['1250', 'Prepaid expenses', 'مصروفات مدفوعة مقدماً', 'asset'],
        ['1300', 'Medical equipment (cost)', 'أجهزة طبية (التكلفة)', 'asset'],
        ['1310', 'Furniture & IT (cost)', 'أثاث وأجهزة حاسب (التكلفة)', 'asset'],
        ['1390', 'Accumulated depreciation', 'مجمع الإهلاك', 'asset'],
        ['1400', 'Staff custody advances', 'عُهد الموظفين', 'asset'],
        ['2000', 'Suppliers payable', 'الموردون', 'liability'],
        ['2010', 'Doctors’ commissions payable', 'عمولات الأطباء المستحقة', 'liability'],
        ['2100', 'VAT payable', 'ضريبة القيمة المضافة الدائنة', 'liability'],
        ['2150', 'Withholding tax payable', 'ضريبة الخصم والإضافة الدائنة', 'liability'],
        ['2200', 'Salaries & payroll payable', 'رواتب مستحقة', 'liability'],
        ['2210', 'Social insurance payable', 'التأمينات الاجتماعية المستحقة', 'liability'],
        ['2220', 'Salary tax payable', 'ضريبة كسب العمل المستحقة', 'liability'],
        ['2230', 'Other payroll deductions held', 'استقطاعات رواتب أخرى محتجزة', 'liability'],
        ['2300', 'Patient credits & advances', 'أرصدة وسلف المرضى', 'liability'],
        ['2400', 'Accrued expenses', 'مصروفات مستحقة', 'liability'],
        ['2500', 'Bank loan', 'قرض بنكي', 'liability'],
        ['3000', 'Owners’ capital', 'رأس المال', 'equity'],
        ['3100', 'Owner contributions', 'مساهمات الملاك', 'equity'],
        ['3200', 'Owner distributions', 'توزيعات الملاك', 'equity'],
        ['3900', 'Retained earnings (prior years)', 'أرباح مرحّلة (سنوات سابقة)', 'equity'],
        ['4010', 'Consultation revenue', 'إيراد الكشوفات', 'income'],
        ['4020', 'Procedures revenue', 'إيراد الإجراءات', 'income'],
        ['4030', 'Dental revenue', 'إيراد الأسنان', 'income'],
        ['4040', 'Dermatology & aesthetics', 'إيراد الجلدية والتجميل', 'income'],
        ['4050', 'Laboratory revenue', 'إيراد المعمل', 'income'],
        ['4060', 'Radiology revenue', 'إيراد الأشعة', 'income'],
        ['4070', 'Pharmacy sales', 'مبيعات الصيدلية', 'income'],
        ['4090', 'Discounts allowed', 'خصومات مسموح بها', 'income'],
        ['4100', 'Foreign exchange gains', 'أرباح فروق العملة', 'income'],
        ['4110', 'Gain on disposal of assets', 'أرباح استبعاد الأصول', 'income'],
        ['5000', 'Cost of pharmacy goods sold', 'تكلفة البضاعة المباعة — صيدلية', 'expense'],
        ['5010', 'Medical consumables used', 'مستهلكات طبية مستخدمة', 'expense'],
        ['5020', 'Outsourced lab & imaging', 'تحاليل وأشعة خارجية', 'expense'],
        ['5100', 'Doctors’ commissions', 'عمولات الأطباء', 'expense'],
        ['5200', 'Salaries & wages', 'الرواتب والأجور', 'expense'],
        ['5210', 'Staff insurance & benefits', 'تأمينات ومزايا الموظفين', 'expense'],
        ['5300', 'Rent', 'الإيجارات', 'expense'],
        ['5310', 'Utilities', 'المرافق', 'expense'],
        ['5320', 'Marketing & advertising', 'التسويق والإعلان', 'expense'],
        ['5330', 'Repairs & maintenance', 'الصيانة', 'expense'],
        ['5340', 'Cleaning & supplies', 'النظافة والمستلزمات', 'expense'],
        ['5350', 'Professional fees', 'أتعاب مهنية', 'expense'],
        ['5360', 'Bank & card fees', 'عمولات بنكية وبطاقات', 'expense'],
        ['5370', 'Loan interest', 'فوائد القروض', 'expense'],
        ['5400', 'Depreciation expense', 'مصروف الإهلاك', 'expense'],
        ['5900', 'Miscellaneous expenses', 'مصروفات متنوعة', 'expense'],
        ['5910', 'Cash over/short', 'عجز وزيادة الصندوق', 'expense'],
        ['5920', 'Bad debts & claim rejections', 'ديون معدومة ومطالبات مرفوضة', 'expense'],
        ['5930', 'Foreign exchange losses', 'خسائر فروق العملة', 'expense'],
        ['5940', 'Loss on disposal of assets', 'خسائر استبعاد الأصول', 'expense'],
    ];

    public function seed(Company $company): int
    {
        $created = 0;

        foreach (self::STANDARD as [$code, $en, $ar, $type]) {
            $account = Account::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                ['name' => $en, 'name_ar' => $ar, 'type' => $type]
            );

            $created += $account->wasRecentlyCreated ? 1 : 0;
        }

        return $created;
    }
}

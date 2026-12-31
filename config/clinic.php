<?php

// ──────────────────────────────────────────────────────────────
//  Vero Clinics — roles, menus and clinic feature switches.
//  One place that says who sees what. Agreed in the prototype;
//  change it here and the menu of every role follows.
// ──────────────────────────────────────────────────────────────

return [

    // Feature switches chosen when a clinic is created.
    'features' => [
        'inventory' => ['icon' => 'box', 'en' => 'Inventory & pharmacy stock', 'ar' => 'المخزون ومخزن الصيدلية', 'desc_en' => 'Item master, stock, purchasing and moving-average costing. Off: these menus and accounts are hidden.', 'desc_ar' => 'الأصناف والمخزون والمشتريات والتكلفة المتوسطة. عند الإيقاف تختفي هذه القوائم والحسابات.'],
        'dispense' => ['icon' => 'pill', 'en' => 'Dispense medicine to patients', 'ar' => 'صرف الأدوية للمرضى', 'desc_en' => 'Pharmacy point-of-sale and prescription fulfilment. Needs inventory.', 'desc_ar' => 'نقطة بيع الصيدلية وصرف الوصفات. تتطلب المخزون.'],
        'lab' => ['icon' => 'flask', 'en' => 'Laboratory', 'ar' => 'المعمل', 'desc_en' => 'Lab orders, results, reports and external lab send-outs.', 'desc_ar' => 'طلبات التحاليل والنتائج والتقارير والمعامل الخارجية.'],
        'radiology' => ['icon' => 'scan', 'en' => 'Radiology / imaging', 'ar' => 'الأشعة / التصوير', 'desc_en' => 'Imaging orders, worklist and reporting.', 'desc_ar' => 'طلبات الأشعة وقائمة العمل والتقارير.'],
        'branches' => ['icon' => 'building', 'en' => 'Multiple branches', 'ar' => 'فروع متعددة', 'desc_en' => 'Branch dimension on everything, branch switcher and consolidated reports.', 'desc_ar' => 'بُعد الفرع في كل شيء ومبدّل الفروع والتقارير المجمّعة.'],
        'insurance' => ['icon' => 'shield', 'en' => 'Insurance & corporate contracts', 'ar' => 'التأمين وعقود الشركات', 'desc_en' => 'Insurers, contract price lists, co-pay, claims and insurer receivables aging.', 'desc_ar' => 'شركات التأمين وقوائم الأسعار والمشاركة والمطالبات وأعمار مديونيات التأمين.'],
        'commission' => ['icon' => 'briefcase', 'en' => 'Doctor commissions / revenue share', 'ar' => 'عمولات الأطباء / نسب الأرباح', 'desc_en' => 'Contracts, automatic commission calculation and doctor statements.', 'desc_ar' => 'العقود والحساب التلقائي للعمولات وكشوف الأطباء.'],
        'packages' => ['icon' => 'layers', 'en' => 'Packages & prepaid sessions', 'ar' => 'الباقات والجلسات المدفوعة مسبقاً', 'desc_en' => 'Physio, laser, dental plans with session balance tracking.', 'desc_ar' => 'باقات العلاج الطبيعي والليزر والأسنان مع تتبع رصيد الجلسات.'],
        'fx' => ['icon' => 'dollar', 'en' => 'Multi-currency', 'ar' => 'عملات متعددة', 'desc_en' => 'Foreign-currency invoices, payments, rates and revaluation.', 'desc_ar' => 'فواتير ومدفوعات بعملات أجنبية وأسعار الصرف وإعادة التقييم.'],
        'vat' => ['icon' => 'percent', 'en' => 'VAT registered', 'ar' => 'مسجّل في ضريبة القيمة المضافة', 'desc_en' => 'VAT on invoices and purchases, VAT return report.', 'desc_ar' => 'ضريبة على الفواتير والمشتريات وتقرير الإقرار الضريبي.'],
        'wht' => ['icon' => 'receipt', 'en' => 'Withholding tax', 'ar' => 'ضريبة الخصم والإضافة', 'desc_en' => 'Withholding on sales and purchases, certificates.', 'desc_ar' => 'الخصم على المبيعات والمشتريات والشهادات.'],
        'costc' => ['icon' => 'layers', 'en' => 'Cost centres', 'ar' => 'مراكز التكلفة', 'desc_en' => 'Departments and doctors as cost centres on revenue and expenses.', 'desc_ar' => 'الأقسام والأطباء كمراكز تكلفة للإيرادات والمصروفات.'],
        'assets' => ['icon' => 'building', 'en' => 'Fixed assets & depreciation', 'ar' => 'الأصول الثابتة والإهلاك', 'desc_en' => 'Equipment register, depreciation schedules and disposal.', 'desc_ar' => 'سجل الأجهزة وجداول الإهلاك والاستبعاد.'],
    ],

    // Ready-made profiles for the setup wizard.
    'presets' => [
        'group' => ['name' => 'Vero Clinic Group', 'name_ar' => 'مجموعة فيرو الطبية', 'features' => ['inventory' => true, 'lab' => true, 'branches' => true, 'insurance' => true, 'dispense' => true, 'packages' => true, 'wht' => true, 'fx' => true, 'radiology' => true, 'assets' => true, 'vat' => true, 'commission' => true, 'costc' => true]],
        'dental' => ['name' => 'Smile Dental Studio', 'name_ar' => 'ستوديو سمايل للأسنان', 'features' => ['inventory' => true, 'dispense' => false, 'lab' => false, 'radiology' => false, 'branches' => false, 'insurance' => true, 'commission' => true, 'packages' => true, 'fx' => false, 'vat' => false, 'wht' => false, 'costc' => false, 'assets' => true]],
        'peds' => ['name' => 'Little Stars Pediatrics', 'name_ar' => 'ليتل ستارز للأطفال', 'features' => ['inventory' => false, 'dispense' => false, 'lab' => true, 'radiology' => false, 'branches' => false, 'insurance' => false, 'commission' => false, 'packages' => true, 'fx' => false, 'vat' => false, 'wht' => false, 'costc' => false, 'assets' => false]],
    ],

    // Role value stored in users.role => label + landing page.
    'roles' => [
        'super_admin' => ['key' => 'super', 'en' => 'Super Admin', 'ar' => 'مدير المنصة', 'home' => 'dash-super'],
        'owner' => ['key' => 'owner', 'en' => 'Organization Owner', 'ar' => 'مالك المنشأة', 'home' => 'dash-owner'],
        'branch_manager' => ['key' => 'branch', 'en' => 'Branch Manager', 'ar' => 'مدير الفرع', 'home' => 'dash-branch'],
        'doctor' => ['key' => 'doctor', 'en' => 'Doctor', 'ar' => 'طبيب', 'home' => 'dash-doctor'],
        'nurse' => ['key' => 'nurse', 'en' => 'Nurse / Assistant', 'ar' => 'ممرض / مساعد', 'home' => 'queue'],
        'receptionist' => ['key' => 'reception', 'en' => 'Receptionist', 'ar' => 'موظف استقبال', 'home' => 'dash-reception'],
        'cashier' => ['key' => 'cashier', 'en' => 'Cashier', 'ar' => 'أمين الصندوق', 'home' => 'cashier'],
        'pharmacist' => ['key' => 'pharm', 'en' => 'Pharmacist', 'ar' => 'صيدلي', 'home' => 'dash-pharm'],
        'lab_tech' => ['key' => 'lab', 'en' => 'Lab / Radiology Tech', 'ar' => 'فني معمل / أشعة', 'home' => 'lab'],
        'accountant' => ['key' => 'acct', 'en' => 'Accountant', 'ar' => 'محاسب', 'home' => 'dash-acct'],
        'hr_officer' => ['key' => 'hr', 'en' => 'HR / Payroll Officer', 'ar' => 'موارد بشرية / رواتب', 'home' => 'hr'],
        'auditor' => ['key' => 'audit', 'en' => 'Auditor (read-only)', 'ar' => 'مراجع (قراءة فقط)', 'home' => 'is'],
    ],

    // Permissions that are not a menu screen but can be ticked for a person like one.
    // 'group' is the menu group they are listed under on the user page.
    'permissions' => [
        ['id' => 'clinical', 'icon' => 'steth', 'group' => 'Front desk',
         'en' => 'Clinical record (notes, history, prescriptions, documents)', 'ar' => 'السجل الطبي (الملاحظات والتاريخ المرضي والوصفات والمستندات)',
         'roles' => ['owner', 'branch_manager', 'doctor', 'nurse']],
        ['id' => 'payer', 'icon' => 'wallet', 'group' => 'Front desk',
         'en' => 'Change a patient’s payer (self-pay / insurance / corporate)', 'ar' => 'تغيير جهة سداد المريض (ذاتي / تأمين / شركة)',
         'roles' => ['owner', 'branch_manager', 'receptionist']],
    ],

    // Menu groups. 'roles' uses role values; 'feature' hides the item when the clinic has that switch off (a list: when all of them are off).
    'navigation' => [
        ['en' => 'Overview', 'ar' => 'نظرة عامة', 'items' => [
            ['id' => 'home', 'icon' => 'grid', 'en' => 'Dashboard', 'ar' => 'لوحة التحكم', 'roles' => ['super_admin', 'owner', 'branch_manager', 'doctor', 'nurse', 'receptionist', 'cashier', 'pharmacist', 'lab_tech', 'accountant', 'hr_officer', 'auditor']],
        ]],
        ['en' => 'Platform', 'ar' => 'المنصة', 'items' => [
            ['id' => 'orgs', 'icon' => 'building', 'en' => 'Organizations', 'ar' => 'المنشآت', 'roles' => ['super_admin']],
            ['id' => 'subs', 'icon' => 'wallet', 'en' => 'Subscriptions', 'ar' => 'الاشتراكات', 'roles' => ['super_admin']],
            ['id' => 'setup', 'icon' => 'sliders', 'en' => 'Clinic setup wizard', 'ar' => 'معالج إعداد العيادة', 'roles' => ['super_admin', 'owner']],
            ['id' => 'audit', 'icon' => 'lock', 'en' => 'Platform activity', 'ar' => 'نشاط المنصة', 'roles' => ['super_admin']],
        ]],
        ['en' => 'Front desk', 'ar' => 'الاستقبال', 'items' => [
            ['id' => 'patients', 'icon' => 'users', 'en' => 'Patients', 'ar' => 'المرضى', 'roles' => ['owner', 'branch_manager', 'doctor', 'nurse', 'receptionist']],
            ['id' => 'appointments', 'icon' => 'calendar', 'en' => 'Appointments', 'ar' => 'المواعيد', 'roles' => ['owner', 'branch_manager', 'doctor', 'nurse', 'receptionist']],
            ['id' => 'queue', 'icon' => 'clock', 'en' => 'Today’s queue', 'ar' => 'قائمة اليوم', 'roles' => ['owner', 'branch_manager', 'doctor', 'nurse', 'receptionist'], 'count' => 'queue'],
        ]],
        ['en' => 'Billing', 'ar' => 'الفواتير', 'items' => [
            ['id' => 'invoices', 'icon' => 'receipt', 'en' => 'Invoices', 'ar' => 'الفواتير', 'roles' => ['owner', 'branch_manager', 'receptionist', 'cashier', 'accountant']],
            ['id' => 'cashier', 'icon' => 'cash', 'en' => 'Cashier & shifts', 'ar' => 'الخزينة والورديات', 'roles' => ['owner', 'branch_manager', 'receptionist', 'cashier']],
            ['id' => 'claims', 'icon' => 'shield', 'en' => 'Insurance claims', 'ar' => 'مطالبات التأمين', 'roles' => ['owner', 'branch_manager', 'receptionist', 'accountant'], 'feature' => 'insurance', 'count' => 'claims'],
            ['id' => 'contracts', 'icon' => 'id', 'en' => 'Insurers & contracts', 'ar' => 'شركات التأمين والعقود', 'roles' => ['owner', 'branch_manager', 'accountant'], 'feature' => 'insurance'],
            ['id' => 'packages', 'icon' => 'layers', 'en' => 'Packages & sessions', 'ar' => 'الباقات والجلسات', 'roles' => ['owner', 'branch_manager', 'receptionist', 'cashier'], 'feature' => 'packages'],
            ['id' => 'services', 'icon' => 'tag', 'en' => 'Services & prices', 'ar' => 'الخدمات والأسعار', 'roles' => ['owner', 'branch_manager', 'accountant']],
        ]],
        ['en' => 'Diagnostics', 'ar' => 'التشخيص', 'items' => [
            ['id' => 'lab', 'icon' => 'flask', 'en' => 'Laboratory', 'ar' => 'المعمل', 'roles' => ['owner', 'branch_manager', 'doctor', 'nurse', 'lab_tech'], 'feature' => 'lab', 'count' => 'lab'],
            ['id' => 'radiology', 'icon' => 'scan', 'en' => 'Radiology', 'ar' => 'الأشعة', 'roles' => ['owner', 'branch_manager', 'doctor', 'nurse', 'lab_tech'], 'feature' => 'radiology'],
        ]],
        ['en' => 'Pharmacy & stock', 'ar' => 'الصيدلية والمخزون', 'items' => [
            ['id' => 'pos', 'icon' => 'pill', 'en' => 'Pharmacy sales', 'ar' => 'مبيعات الصيدلية', 'roles' => ['owner', 'branch_manager', 'pharmacist', 'cashier'], 'feature' => 'dispense'],
            ['id' => 'items', 'icon' => 'box', 'en' => 'Items & stock', 'ar' => 'الأصناف والمخزون', 'roles' => ['owner', 'branch_manager', 'pharmacist', 'accountant'], 'feature' => 'inventory', 'count' => 'stock'],
            ['id' => 'purchases', 'icon' => 'truck', 'en' => 'Purchasing', 'ar' => 'المشتريات', 'roles' => ['owner', 'branch_manager', 'pharmacist', 'accountant'], 'feature' => 'inventory'],
        ]],
        ['en' => 'People', 'ar' => 'الأفراد', 'items' => [
            ['id' => 'doctors', 'icon' => 'briefcase', 'en' => 'Doctors & commissions', 'ar' => 'الأطباء والعمولات', 'roles' => ['owner', 'branch_manager', 'accountant'], 'feature' => 'commission'],
            ['id' => 'hr', 'icon' => 'users', 'en' => 'Employees', 'ar' => 'الموظفون', 'roles' => ['owner', 'branch_manager', 'hr_officer']],
            ['id' => 'attendance', 'icon' => 'clock', 'en' => 'Attendance & leave', 'ar' => 'الحضور والإجازات', 'roles' => ['owner', 'branch_manager', 'hr_officer']],
            ['id' => 'payroll', 'icon' => 'wallet', 'en' => 'Payroll', 'ar' => 'الرواتب', 'roles' => ['owner', 'hr_officer', 'accountant']],
        ]],
        // Everyday money screens, in the words of the business.
        ['en' => 'Money', 'ar' => 'الأموال', 'items' => [
            ['id' => 'expenses', 'icon' => 'receipt', 'en' => 'Expenses', 'ar' => 'المصروفات', 'roles' => ['owner', 'accountant', 'branch_manager']],
            ['id' => 'money', 'icon' => 'cash', 'en' => 'Cash & bank', 'ar' => 'النقدية والبنك', 'roles' => ['owner', 'accountant', 'branch_manager']],
            ['id' => 'payables', 'icon' => 'truck', 'en' => 'Suppliers & bills', 'ar' => 'الموردون والفواتير', 'roles' => ['owner', 'accountant', 'branch_manager', 'pharmacist']],
            ['id' => 'aging', 'icon' => 'clock', 'en' => 'Who owes us / we owe', 'ar' => 'المدينون والدائنون', 'roles' => ['owner', 'accountant', 'auditor']],
            ['id' => 'is', 'icon' => 'trend', 'en' => 'Profit & loss', 'ar' => 'قائمة الدخل', 'roles' => ['owner', 'accountant', 'auditor']],
            ['id' => 'bs', 'icon' => 'pie', 'en' => 'What we own and owe', 'ar' => 'المركز المالي', 'roles' => ['owner', 'accountant', 'auditor']],
            ['id' => 'cf', 'icon' => 'refresh', 'en' => 'Cash flow', 'ar' => 'التدفقات النقدية', 'roles' => ['owner', 'accountant', 'auditor']],
            ['id' => 'tax', 'icon' => 'percent', 'en' => 'VAT & withholding', 'ar' => 'ضريبة القيمة المضافة والخصم', 'roles' => ['owner', 'accountant', 'auditor'], 'feature' => ['vat', 'wht']],
            ['id' => 'periods', 'icon' => 'lock', 'en' => 'Month-end', 'ar' => 'إقفال الشهر', 'roles' => ['owner', 'accountant', 'auditor']],
            ['id' => 'opening', 'icon' => 'cash', 'en' => 'Opening balances', 'ar' => 'الأرصدة الافتتاحية', 'roles' => ['owner', 'accountant']],
            ['id' => 'assets', 'icon' => 'building', 'en' => 'Fixed assets', 'ar' => 'الأصول الثابتة', 'roles' => ['owner', 'accountant'], 'feature' => 'assets'],
        ]],
        // The accountant's tools: one entry in the menu that opens a tabbed page. Each tab is still its own permission.
        ['en' => 'For the auditor', 'ar' => 'للمراجع', 'collapse' => ['id' => 'auditor', 'icon' => 'book', 'en' => 'For the auditor', 'ar' => 'للمراجع'], 'items' => [
            ['id' => 'journal', 'icon' => 'book', 'en' => 'Journal entries', 'ar' => 'قيود اليومية', 'roles' => ['owner', 'accountant', 'auditor'], 'hidden' => true],
            ['id' => 'ledger', 'icon' => 'folder', 'en' => 'General ledger', 'ar' => 'الأستاذ العام', 'roles' => ['owner', 'accountant', 'auditor'], 'hidden' => true],
            ['id' => 'coa', 'icon' => 'layers', 'en' => 'Chart of accounts', 'ar' => 'دليل الحسابات', 'roles' => ['owner', 'accountant', 'auditor'], 'hidden' => true],
            ['id' => 'trial', 'icon' => 'scale', 'en' => 'Trial balance', 'ar' => 'ميزان المراجعة', 'roles' => ['owner', 'accountant', 'auditor'], 'hidden' => true],
            ['id' => 'bookscheck', 'icon' => 'shield', 'en' => 'Books check', 'ar' => 'فحص الدفاتر', 'roles' => ['owner', 'accountant', 'auditor'], 'hidden' => true],
            ['id' => 'closing', 'icon' => 'book', 'en' => 'Closing entries', 'ar' => 'قيود الإقفال والتسوية', 'roles' => ['owner', 'accountant', 'auditor'], 'hidden' => true],
        ]],
        ['en' => 'Insights', 'ar' => 'التحليلات', 'items' => [
            ['id' => 'reports', 'icon' => 'bar', 'en' => 'Reports centre', 'ar' => 'مركز التقارير', 'roles' => ['owner', 'branch_manager', 'accountant', 'auditor', 'doctor']],
            ['id' => 'analysis', 'icon' => 'activity', 'en' => 'Clinic analysis', 'ar' => 'تحليل العيادة', 'roles' => ['owner', 'branch_manager']],
        ]],
        ['en' => 'Administration', 'ar' => 'الإدارة', 'items' => [
            ['id' => 'users', 'icon' => 'user', 'en' => 'Users', 'ar' => 'المستخدمون', 'roles' => ['owner']],
            ['id' => 'roles', 'icon' => 'shield', 'en' => 'Roles & permissions', 'ar' => 'الأدوار والصلاحيات', 'roles' => ['owner']],
            ['id' => 'settings', 'icon' => 'gear', 'en' => 'Settings', 'ar' => 'الإعدادات', 'roles' => ['owner']],
            ['id' => 'auditlog', 'icon' => 'lock', 'en' => 'Audit log', 'ar' => 'سجل التدقيق', 'roles' => ['owner', 'auditor']],
        ]],
    ],
];

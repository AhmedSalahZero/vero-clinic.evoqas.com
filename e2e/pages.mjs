// What there is to try: every address of the app, who may open it, and the records it needs.
// The addresses are read from the routes and the screens from resources/js/Pages, so a new one that is missing here fails (see missing()).
import { execFileSync } from 'node:child_process';
import { readFileSync, readdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

export const ROOT = fileURLToPath(new URL('..', import.meta.url));
const php = (args, input) => execFileSync('php', args, { cwd: ROOT, input, maxBuffer: 1 << 28 }).toString();
const PDO_LINE = '$db = new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE").";charset=utf8mb4", "root", "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);';

/** Rows of the journey database (env.sh names it). */
export const db = (sql) => JSON.parse(php(['-r', `${PDO_LINE} $s = $db->query($argv[1]); echo json_encode($s->columnCount() ? $s->fetchAll(PDO::FETCH_ASSOC) : []);`, sql]));
const one = (sql) => Number(Object.values(db(sql)[0] ?? { x: 0 })[0]);

// ── who ─────────────────────────────────────────────────────────────
// The cashier has the screens the owner ticks for her on the users screen (e2e/seed.php): patients too, no pharmacy.
export const PEOPLE = {
    super_admin: 'admin@veroclinics.app', owner: 'owner@veroclinics.test', branch_manager: 'branch@veroclinics.test', doctor: 'doctor@veroclinics.test', nurse: 'nurse@veroclinics.test',
    receptionist: 'reception@veroclinics.test', cashier: 'cashier@veroclinics.test', pharmacist: 'pharmacy@veroclinics.test', lab_tech: 'lab@veroclinics.test', accountant: 'accountant@veroclinics.test',
    hr_officer: 'hr@veroclinics.test', auditor: 'auditor@veroclinics.test',
};
const [A, O, B, D, N, R, C, P, L, F, H, U] = Object.keys(PEOPLE);
const ALL = Object.keys(PEOPLE);
const CLINIC = ALL.slice(1);
// Typed on purpose, not read from config/clinic.php: a right that changes there has to change here too.
const MAY = {
    patients: [O, B, D, N, R, C], appointments: [O, B, D, N, R], clinical: [O, B, D, N], invoices: [O, B, R, C, F], cashier: [O, B, R, C], claims: [O, B, R, F], contracts: [O, B, F], packages: [O, B, R, C], services: [O, B, F],
    lab: [O, B, D, N, L], pos: [O, B, P], items: [O, B, P, F], doctors: [O, B, F], hr: [O, B, H], staff: [O, H], payroll: [O, H, F], expenses: [O, F, B], money: [O, F, B], payables: [O, F, B, P], books: [O, F, U], opening: [O, F],
    reports: [O, B, F, U, D], full: [O, F, U], analysis: [O, B], admin: [O], platform: [A], auditlog: [O, U],
};

// ── the records the addresses need ──────────────────────────────────
const maadi = (table, more = '') => one(`select id from ${table} where branch_id = (select id from branches where code = 'MAADI' limit 1) ${more} order by id limit 1`);
export function records() {
    return {
        patient: maadi('patients', 'and exists (select 1 from invoices i where i.patient_id = patients.id)'), visit: maadi('visits'), invoice: maadi('invoices', "and status = 'issued'"), draft: maadi('invoices', "and status = 'draft'"), payment: maadi('payments'), credit: maadi('credit_notes'),
        insured: maadi('invoices', 'and insurer_id is not null'), claim: one('select min(claim_id) from claim_invoices'), package: maadi('patient_packages'), insurer: one('select min(insurer_id) from insurer_contracts'), contract: one('select min(id) from insurer_contracts'), service: one('select min(id) from services'),
        done: maadi('investigations', "and status = 'released'"), open: maadi('investigations', "and status <> 'released'"), rad: maadi('investigations', "and kind = 'rad'"), doctor: one("select id from users where email = 'doctor@veroclinics.test'"), busy: maadi('commission_statements') && one(`select user_id from commission_statements where id = ${maadi('commission_statements')}`), statement: maadi('commission_statements'),
        employee: maadi('employees'), run: one("select min(id) from payroll_runs where status not in ('draft', 'cancelled')"), draftrun: one("select min(id) from payroll_runs where status = 'draft'"), bill: maadi('supplier_bills'), supplier: one('select min(id) from suppliers'), asset: maadi('fixed_assets'),
        issue: one('select min(id) from statement_issues'), entry: one('select min(id) from journal_entries'), adjustment: one('select min(id) from adjustment_entries'), user: one("select id from users where email = 'doctor@veroclinics.test'"), company: one('select min(id) from companies'),
        attachment: one('select min(id) from adjustment_attachments'), patientdoc: one("select max(id) from patient_documents"), employeedoc: one("select id from employee_documents where path like 'companies/%' order by id limit 1"), testfile: one("select id from investigation_files where path like 'companies/%' order by id limit 1"),
        paperexpense: one("select id from expenses where receipt_path like 'companies/%' order by id limit 1"), paperbill: one("select id from supplier_bills where receipt_path like 'companies/%' order by id limit 1"),
    };
}

/** Every screen: [name, address of the route, address to open, screen file, who may open it]. Addresses with ? are further faces of the same screen. */
export const pages = (r) => [
    ['dashboard', 'dashboard', '/dashboard', 'Dashboard', ALL],
    ['patients', 'patients', '/patients', 'Patients/Index', MAY.patients],
    ['patient-new', 'patients/create', '/patients/create', 'Patients/Form', MAY.patients],
    ['patient', 'patients/{patient}', `/patients/${r.patient}`, 'Patients/Show', MAY.patients],
    ['patient-bill', 'patients/{patient}', `/patients/${r.patient}?tab=bill`, 'Patients/Show', MAY.patients],
    ['patient-edit', 'patients/{patient}/edit', `/patients/${r.patient}/edit`, 'Patients/Form', MAY.patients],
    ['appointments', 'appointments', '/appointments', 'Appointments/Index', MAY.appointments],
    ['appointments-week', 'appointments', '/appointments?view=week', 'Appointments/Index', MAY.appointments],
    ['queue', 'queue', '/queue', 'Queue/Index', MAY.appointments],
    ['visit', 'visits/{visit}', `/visits/${r.visit}`, 'Visits/Show', MAY.clinical],
    ['invoices', 'invoices', '/invoices', 'Invoices/Index', MAY.invoices],
    ['invoice', 'invoices/{invoice}', `/invoices/${r.invoice}`, 'Invoices/Show', MAY.invoices],
    ['invoice-insured', 'invoices/{invoice}', `/invoices/${r.insured}`, 'Invoices/Show', MAY.invoices],
    ['invoice-draft', 'invoices/{invoice}', `/invoices/${r.draft}`, 'Invoices/Show', MAY.invoices],
    ['receipt', 'payments/{payment}', `/payments/${r.payment}`, 'Payments/Receipt', MAY.invoices],
    ['credit-note', 'credit-notes/{creditNote}', `/credit-notes/${r.credit}`, 'CreditNotes/Show', MAY.invoices],
    ['cashier', 'cashier', '/cashier', 'Cashier/Index', MAY.cashier],
    ['claims', 'claims', '/claims', 'Claims/Index', MAY.claims],
    ['claims-aging', 'claims', '/claims?tab=aging', 'Claims/Index', MAY.claims],
    ['claim', 'claims/{claim}', `/claims/${r.claim}`, 'Claims/Show', MAY.claims],
    ['insurers', 'insurers', '/insurers', 'Insurers/Index', MAY.contracts],
    ['insurer-new', 'insurers/create', '/insurers/create', 'Insurers/Form', MAY.contracts],
    ['insurer', 'insurers/{insurer}', `/insurers/${r.insurer}`, 'Insurers/Show', MAY.contracts],
    ['insurer-edit', 'insurers/{insurer}/edit', `/insurers/${r.insurer}/edit`, 'Insurers/Form', MAY.contracts],
    ['contract-new', 'insurers/{insurer}/contracts/create', `/insurers/${r.insurer}/contracts/create`, 'Insurers/ContractForm', MAY.contracts],
    ['contract-edit', 'contracts/{contract}/edit', `/contracts/${r.contract}/edit`, 'Insurers/ContractForm', MAY.contracts],
    ['packages', 'packages', '/packages', 'Packages/Index', MAY.packages],
    ['packages-catalog', 'packages', '/packages?tab=catalog', 'Packages/Index', MAY.packages],
    ['package', 'packages/{patientPackage}', `/packages/${r.package}`, 'Packages/Show', MAY.packages],
    ['services', 'services', '/services', 'Services/Index', MAY.services],
    ['service-new', 'services/create', '/services/create', 'Services/Form', MAY.services],
    ['service-edit', 'services/{service}/edit', `/services/${r.service}/edit`, 'Services/Form', MAY.services],
    ['lab', 'lab', '/lab', 'Investigations/Index', MAY.lab],
    ['lab-tests', 'lab/tests', '/lab/tests', 'Investigations/Tests', MAY.lab.filter((x) => !['nurse', 'doctor'].includes(x))],
    ['radiology', 'radiology', '/radiology', 'Investigations/Index', MAY.lab],
    ['test-open', 'investigations/{investigation}', `/investigations/${r.open}`, 'Investigations/Show', MAY.lab],
    ['test-done', 'investigations/{investigation}', `/investigations/${r.done}`, 'Investigations/Show', MAY.lab],
    ['test-rad', 'investigations/{investigation}', `/investigations/${r.rad}`, 'Investigations/Show', MAY.lab],
    ['test-report', 'investigations/{investigation}/report', `/investigations/${r.done}/report`, 'Investigations/Report', MAY.lab],
    ['soon-pos', 'm/{module}', '/m/pos', 'Module', MAY.pos],
    ['soon-items', 'm/{module}', '/m/items', 'Module', MAY.items],
    ['soon-purchases', 'm/{module}', '/m/purchases', 'Module', MAY.items],
    ['soon-analysis', 'm/{module}', '/m/analysis', 'Module', MAY.analysis],
    ['doctors', 'doctors', '/doctors', 'Doctors/Index', MAY.doctors],
    ['doctor', 'doctors/{doctor}', `/doctors/${r.busy}`, 'Doctors/Show', MAY.doctors],
    ['commission', 'commissions/{statement}', `/commissions/${r.statement}`, 'Doctors/Statement', MAY.doctors],
    ['employees', 'employees', '/employees', 'Employees/Index', MAY.hr],
    ['employee-new', 'employees/create', '/employees/create', 'Employees/Form', MAY.staff],
    ['employee', 'employees/{employee}', `/employees/${r.employee}`, 'Employees/Show', MAY.hr],
    ['employee-edit', 'employees/{employee}/edit', `/employees/${r.employee}/edit`, 'Employees/Form', MAY.staff],
    ['attendance', 'attendance', '/attendance', 'Attendance/Index', MAY.hr],
    ['payroll', 'payroll', '/payroll', 'Payroll/Index', MAY.payroll],
    ['payroll-run', 'payroll/{run}', `/payroll/${r.run}`, 'Payroll/Show', MAY.payroll],
    ['payroll-draft', 'payroll/{run}', `/payroll/${r.draftrun}`, 'Payroll/Show', MAY.payroll],
    ['payslips', 'payroll/{run}/slips', `/payroll/${r.run}/slips`, 'Payroll/Slips', MAY.payroll],
    ['expenses', 'expenses', '/expenses', 'Expenses/Index', MAY.expenses],
    ['money', 'money', '/money', 'Money/Index', MAY.money],
    ['bills', 'bills', '/bills', 'Bills/Index', MAY.payables],
    ['bill-new', 'bills/new', '/bills/new', 'Bills/Form', MAY.payables],
    ['bill', 'bills/{bill}', `/bills/${r.bill}`, 'Bills/Show', MAY.payables],
    ['supplier', 'suppliers/{supplier}', `/suppliers/${r.supplier}`, 'Bills/Supplier', MAY.payables],
    ...['patients', 'insurers', 'suppliers'].map((k) => [`aging-${k}`, 'aging', `/aging?tab=${k}`, 'Aging/Index', MAY.books]),
    ['tax', 'tax', '/tax', 'Tax/Index', MAY.books],
    ['tax-wht', 'tax', '/tax?tab=wht', 'Tax/Index', MAY.books],
    ...['pl', 'bs', 'cf'].map((k) => [`statements-${k}`, 'statements', `/statements?tab=${k}`, 'Statements/Index', MAY.books]),
    ['statement-issue', 'statements/issue', '/statements/issue', 'Statements/Issue', MAY.books],
    ['statement-pack', 'statements/issued/{issue}', `/statements/issued/${r.issue}`, 'Statements/Pack', MAY.books],
    ['month-end', 'month-end', '/month-end', 'MonthEnd/Index', MAY.books],
    ['opening', 'opening-balances', '/opening-balances', 'OpeningBalance/Index', MAY.opening],
    ['assets', 'assets', '/assets', 'Assets/Index', MAY.opening],
    ['asset-new', 'assets/create', '/assets/create', 'Assets/Form', MAY.opening],
    ['asset', 'assets/{asset}', `/assets/${r.asset}`, 'Assets/Show', MAY.opening],
    ['asset-edit', 'assets/{asset}/edit', `/assets/${r.asset}/edit`, 'Assets/Form', MAY.opening],
    ['journal', 'auditor/journal', '/auditor/journal', 'Auditor/Journal', MAY.books],
    ['entry', 'auditor/journal/{entry}', `/auditor/journal/${r.entry}`, 'Auditor/Entry', MAY.books],
    ['ledger', 'auditor/ledger', '/auditor/ledger', 'Auditor/Ledger', MAY.books],
    ['ledger-account', 'auditor/ledger/{code}', '/auditor/ledger/1000', 'Auditor/Statement', MAY.books],
    ['chart', 'auditor/chart', '/auditor/chart', 'Auditor/Chart', MAY.books],
    ['trial', 'auditor/trial', '/auditor/trial', 'Auditor/Trial', MAY.books],
    ['checks', 'auditor/checks', '/auditor/checks', 'Auditor/Checks', MAY.books],
    ['closing', 'auditor/closing', '/auditor/closing', 'Auditor/Closing', MAY.books],
    ['adjustment-new', 'auditor/closing/new', '/auditor/closing/new', 'Auditor/AdjustmentForm', [F, U]],
    ['adjustment', 'auditor/closing/adjustments/{adjustment}', `/auditor/closing/adjustments/${r.adjustment}`, 'Auditor/Adjustment', MAY.books],
    ['reports', 'reports', '/reports', 'Reports/Index', MAY.reports],
    ...['revenue', 'visits', 'patients', 'insurance', 'lab', 'cash'].map((k) => [`report-${k}`, 'reports/{tab}', `/reports/${k}`, 'Reports/Analysis', MAY.reports.filter((x) => x !== D)]),
    ['report-doctors', 'reports/{tab}', '/reports/doctors', 'Reports/Analysis', MAY.reports],
    ['report-people', 'reports/{tab}', '/reports/people', 'Reports/Analysis', MAY.full],
    ['users', 'users', '/users', 'Users/Index', MAY.admin],
    ['user-new', 'users/create', '/users/create', 'Users/Form', MAY.admin],
    ['user-edit', 'users/{user}/edit', `/users/${r.user}/edit`, 'Users/Form', MAY.admin],
    ['roles', 'roles', '/roles', 'Roles/Index', MAY.admin],
    ['settings', 'settings', '/settings', 'Settings/Index', MAY.admin],
    ['setup', 'setup', '/setup', 'Setup/Wizard', MAY.admin],
    ['setup-platform', 'setup', `/setup?company=${r.company}`, 'Setup/Wizard', [A, O]],
    ['audit-log', 'audit-log', '/audit-log', 'Audit/Index', MAY.auditlog],
    ['data-export', 'data-export', '/data-export', 'DataExport/Index', MAY.admin],
    ['import-patients', 'imports/{type}', '/imports/patients', 'Imports/Show', MAY.patients],
    ['import-services', 'imports/{type}', '/imports/services', 'Imports/Show', MAY.services],
    ['import-opening', 'imports/{type}', '/imports/opening', 'Imports/Show', MAY.opening],
    ['organizations', 'platform/organizations', '/platform/organizations', 'Platform/Organizations', MAY.platform],
    ['organization-new', 'platform/organizations/create', '/platform/organizations/create', 'Platform/OrganizationCreate', MAY.platform],
    ['organization-edit', 'platform/organizations/{company}/edit', `/platform/organizations/${r.company}/edit`, 'Platform/OrganizationEdit', MAY.platform],
    ['subscriptions', 'platform/subscriptions', '/platform/subscriptions', 'Platform/Subscriptions', MAY.platform],
    ['activity', 'platform/activity', '/platform/activity', 'Audit/Index', MAY.platform],
].map(([name, uri, path, screen, who]) => ({ name, uri, path, screen, who }));

/** Screens before signing in: they are tried as a guest. */
export const GUEST = [
    { name: 'login', uri: 'login', path: '/login', screen: 'Auth/Login' }, { name: 'forgot', uri: 'forgot-password', path: '/forgot-password', screen: 'Auth/ForgotPassword' },
    { name: 'reset', uri: 'reset-password/{token}', path: '/reset-password/abc?email=x@y.test', screen: 'Auth/ResetPassword' }, { name: 'verify', uri: 'verify-email', path: '/verify-email', screen: 'Auth/VerifyEmail' },
];

const XLSX = 'spreadsheetml', J = 'application/json';
/** Addresses that answer with a file or with data: [address of the route, address to ask, kind of answer, who may]. */
export const files = (r) => [
    ['patients/check-duplicate', '/patients/check-duplicate?phone=01001234567', J, MAY.patients], ['patients/{patient}/documents/{document}', `/patients/${r.patient}/documents/${r.patientdoc}`, 'pdf', MAY.clinical],
    ['appointments/availability', `/appointments/availability?doctor_id=${r.doctor}&date=${new Date().toISOString().slice(0, 10)}&duration=20`, J, MAY.appointments], ['appointments/patients', '/appointments/patients?q=pat', J, MAY.appointments],
    ['diagnoses/search', '/diagnoses/search?q=fl', J, MAY.clinical], ['drugs/search', '/drugs/search?q=pa', J, MAY.clinical], ['billing/patients', '/billing/patients?q=pat', J, [O, B, R, C, F]],
    ['lab/patients', '/lab/patients?q=pat', J, MAY.lab], ['radiology/patients', '/radiology/patients?q=pat', J, MAY.lab], ['investigations/{investigation}/files/{file}', `/investigations/${r.open}/files/${r.testfile}`, 'pdf', MAY.lab],
    ['claims/claimable', `/claims/claimable?insurer_id=${r.insurer}`, J, MAY.claims], ['employees/{employee}/documents/{document}', `/employees/${r.employee}/documents/${r.employeedoc}`, 'pdf', MAY.staff],
    ['expenses/{expense}/receipt', `/expenses/${r.paperexpense}/receipt`, 'pdf', MAY.expenses], ['bills/{bill}/receipt', `/bills/${r.paperbill}/receipt`, 'pdf', MAY.payables],
    ['tax/vat.xlsx', '/tax/vat.xlsx', XLSX, MAY.books], ['statements/issued/{issue}/excel', `/statements/issued/${r.issue}/excel`, XLSX, MAY.books], ['auditor/closing/files/{file}', `/auditor/closing/files/${r.attachment}`, 'pdf', MAY.books],
    ['imports/{type}/template', '/imports/patients/template', XLSX, MAY.patients], ['imports/{type}/template', '/imports/services/template', XLSX, MAY.services], ['imports/{type}/template', '/imports/opening/template', XLSX, MAY.opening],
    ['data-export/download', '/data-export/download?groups[]=people', 'zip', MAY.admin], ['audit-log/export', '/audit-log/export', 'csv', MAY.auditlog], ['platform/activity/export', '/platform/activity/export', 'csv', MAY.platform],
].map(([uri, path, kind, who]) => ({ uri, path, kind, who }));

/** Addresses that are neither: [address, why]. */
export const NEITHER = { '/': 'goes to sign in or to the dashboard', auditor: 'goes to the first auditor screen', up: 'health check of the server', 'storage/{path}': 'signed links of the framework, not used by the app', 'verify-email/{id}/{hash}': 'the link in the mail, tried with the e-mails' };

/** What exists in the app and is not in the tables above. Empty = nothing forgotten. */
export function missing(r) {
    const known = [...pages(r), ...GUEST, ...files(r)].map((p) => p.uri).concat(Object.keys(NEITHER));
    const routes = JSON.parse(php(['artisan', 'route:list', '--json', '--method=GET'])).map((x) => x.uri);
    const shown = new Set([...pages(r), ...GUEST].map((p) => p.screen));
    const walk = (dir) => readdirSync(dir, { withFileTypes: true }).flatMap((f) => (f.isDirectory() ? walk(`${dir}/${f.name}`) : [`${dir}/${f.name}`]));
    const screens = walk(`${ROOT}resources/js/Pages`).filter((f) => f.endsWith('.vue')).map((f) => f.split('/js/Pages/')[1].replace('.vue', '')).filter((s) => !s.startsWith('Dashboards/'));   // parts of Dashboard, one per role
    const built = readFileSync(`${ROOT}app/Support/Navigation.php`, 'utf8').match(/BUILT = \[([\s\S]*?)\];/)[1];
    const menu = [...readFileSync(`${ROOT}config/clinic.php`, 'utf8').split("'navigation'")[1].matchAll(/\['id' => '([a-z]+)'/g)].map((m) => m[1]).filter((id) => !built.includes(`'${id}'`)).map((id) => `/m/${id}`);
    const reports = readFileSync(`${ROOT}routes/web.php`, 'utf8').match(/'tab', '([a-z|]+)'/)[1].split('|').map((k) => `/reports/${k}`);
    const paths = pages(r).map((p) => p.path);
    return [...routes.filter((u) => !known.includes(u)).map((u) => `address ${u}`), ...screens.filter((s) => !shown.has(s)).map((s) => `screen ${s}`), ...[...menu, ...reports].filter((p) => !paths.includes(p)).map((p) => `address ${p}`)];
}

// ── enough records to fill the lists ────────────────────────────────
const PDF = '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF';

/** Copies of one row, so each list has a second page: numbers, codes and dates differ, everything else is the row's. */
const COPIES = String.raw`
${PDO_LINE}
$copy = function (string $table, string $where, int $n, array $over = []) use ($db) {
    $row = $db->query("select * from $table where $where order by id limit 1")->fetch(PDO::FETCH_ASSOC);
    if (! $row) { fwrite(STDERR, "nothing to copy in $table\n"); exit(1); }
    unset($row['id']); $ids = [];
    for ($i = 1; $i <= $n; $i++) {
        $new = $row;
        foreach (['number' => "LIST-$table[0]-".str_pad($i, 3, '0', STR_PAD_LEFT), 'code' => "L$table[0]".str_pad($i, 3, '0', STR_PAD_LEFT), 'seq' => 5000 + $i] as $k => $v) if (array_key_exists($k, $new)) $new[$k] = $v;
        foreach ($over as $k => $v) $new[$k] = is_callable($v) ? $v($i) : $v;
        $db->prepare("insert into $table (".implode(',', array_keys($new)).') values ('.implode(',', array_fill(0, count($new), '?')).')')->execute(array_values($new));
        $ids[] = $db->lastInsertId();
    }
    return $ids;
};
$day = fn ($i) => date('Y-m-d', strtotime("-$i days"));
$first = ['Mariam', 'Youssef', 'Abdelrahman', 'Nour', 'Mohamed']; $firstAr = ['مريم', 'يوسف', 'عبد الرحمن', 'نور', 'محمد'];
$last = ['Hassan', 'El Sharkawy', 'Abdelaziz Mohamed Abdelfattah', 'Fouad']; $lastAr = ['حسن', 'الشرقاوي', 'عبد العزيز محمد عبد الفتاح', 'فؤاد'];
$name = fn ($i) => $first[$i % 5].' '.$last[$i % 4]." $i"; $nameAr = fn ($i) => $firstAr[$i % 5].' '.$lastAr[$i % 4]." $i";
$m = "branch_id = (select id from branches where code = 'MAADI' limit 1)";
$patients = $copy('patients', $m, 60, ['name' => $name, 'name_ar' => $nameAr, 'phone' => fn ($i) => '0100555'.str_pad($i, 4, '0', STR_PAD_LEFT), 'phone_normal' => fn ($i) => '100555'.str_pad($i, 4, '0', STR_PAD_LEFT)]);
$pt = fn ($i) => $patients[$i - 1];
$copy('invoices', "$m and status = 'issued' and insurer_id is null", 60, ['patient_id' => $pt, 'invoice_date' => $day, 'total' => fn ($i) => 1000 * $i + 0.75, 'patient_share' => fn ($i) => 1000 * $i + 0.75, 'subtotal' => fn ($i) => 1000 * $i + 0.75]);
$copy('invoices', "$m and status = 'issued' and insurer_id is null", 3, ['number' => null, 'series_ym' => null, 'seq' => null, 'status' => 'draft', 'issued_at' => null, 'paid_amount' => 0, 'invoice_date' => $day]);
$copy('services', "category = 'proc'", 45, ['name' => fn ($i) => "Minor procedure $i", 'name_ar' => fn ($i) => "إجراء بسيط $i"]);
$copy('employees', $m, 40, ['name' => $name, 'name_ar' => $nameAr, 'user_id' => null]);
$copy('supplier_bills', $m, 40, ['bill_date' => $day, 'due_date' => $day, 'receipt_path' => null, 'receipt_name' => null]);
$copy('expenses', $m, 40, ['expense_date' => $day, 'receipt_path' => null, 'receipt_name' => null]);
$copy('money_movements', $m, 40, ['moved_on' => $day]);
$copy('patient_packages', $m, 40, ['patient_id' => $pt, 'sold_on' => $day]);
$copy('investigations', "$m and kind = 'lab'", 40, ['patient_id' => $pt, 'status' => fn ($i) => $i % 2 ? 'requested' : 'released', 'released_at' => fn ($i) => $i % 2 ? null : date('Y-m-d H:i:s')]);
$copy('investigations', "$m and kind = 'lab'", 30, ['number' => fn ($i) => "RD-$i", 'kind' => 'rad', 'name' => 'Chest X-ray', 'name_ar' => 'أشعة على الصدر', 'patient_id' => $pt, 'status' => 'requested', 'released_at' => null]);
$claims = $copy('claims', '1 = 1', 30, ['submitted_on' => $day]);
$from = $db->query('select min(claim_id) from claim_invoices')->fetchColumn();   // the list is of claims with invoices of the branch
foreach ($claims as $id) $copy('claim_invoices', "claim_id = $from", 1, ['claim_id' => $id]);
$copy('fixed_assets', $m, 40, ['name' => fn ($i) => "Examination bed $i", 'name_ar' => fn ($i) => "سرير كشف $i"]);
$entry = $db->query('select max(journal_entry_id) from journal_lines')->fetchColumn();   // the expense paid just now
foreach ($copy('journal_entries', "id = $entry", 45, ['number' => fn ($i) => "JE-LIST-$i", 'number_seq' => fn ($i) => 5000 + $i, 'date' => $day, 'source_type' => null, 'source_id' => null]) as $id) {
    $db->exec("insert into journal_lines (company_id, journal_entry_id, account_id, debit, credit, created_at, updated_at) select company_id, $id, account_id, debit, credit, now(), now() from journal_lines where journal_entry_id = $entry");
}
$copy('users', "email = 'nurse@veroclinics.test'", 20, ['name' => $name, 'email' => fn ($i) => "list-$i@veroclinics.test"]);
$copy('appointments', "$m and status = 'booked' and doctor_id = (select id from users where email = 'doctor@veroclinics.test') or $m and status = 'booked'", 4, ['patient_id' => $pt, 'doctor_id' => $db->query("select id from users where email = 'doctor@veroclinics.test'")->fetchColumn(), 'starts_at' => fn ($i) => date('Y-m-d').' '.(9 + $i).':00', 'ends_at' => fn ($i) => date('Y-m-d').' '.(9 + $i).':20']);
$copy('audit_logs', '1 = 1', 40);
$db->exec("update alerts set data = json_set(data, '$.number', json_unquote(json_extract(data, '$.shift')))");   // as closing a shift writes it
$db->exec("insert into invoice_lines (company_id, invoice_id, name, name_ar, category, quantity, unit_price, standard_price, amount) select company_id, id, 'General consultation', 'كشف عام', 'cons', 1, 300, 300, 300 from invoices i where number in ('T-102', 'T-103') and not exists (select 1 from invoice_lines l where l.invoice_id = i.id)");   // the fixtures have no lines
$db->prepare("update users set password = ? where role = 'super_admin'")->execute([password_hash(getenv('JOURNEY_PASSWORD'), PASSWORD_BCRYPT)]);
`;

/** The owners put money in, so the clinic can pay. */
const MONEY = String.raw`
${PDO_LINE}
$branch = $db->query("select id from branches where code = 'MAADI'")->fetchColumn(); $company = $db->query('select min(id) from companies')->fetchColumn();
$db->exec("insert into journal_entries (company_id, number, number_ym, number_seq, branch_id, date, memo, created_at, updated_at) values ($company, 'JE-MONEY', 0, 1, $branch, '".date('Y-01-01')."', 'Capital paid in', now(), now())");
$entry = $db->lastInsertId();
foreach (['1010' => [2000000, 0], '1000' => [500000, 0], '3100' => [0, 2500000]] as $code => [$debit, $credit]) $db->exec("insert into journal_lines (company_id, journal_entry_id, account_id, debit, credit, created_at, updated_at) select company_id, $entry, id, $debit, $credit, now(), now() from accounts where code = '$code' and company_id = $company");
`;

/** Once after reset.sh: records made through the app itself (papers, payroll, statements), then the copies. */
export async function prepare(as) {
    if (one('select count(*) from statement_issues')) return;
    const today = new Date().toLocaleDateString('en-CA'), month = (n) => { const d = new Date(`${today.slice(0, 8)}01T12:00:00`); d.setMonth(d.getMonth() - n); return d.toLocaleDateString('en-CA').slice(0, 7); };
    const page = await as(PEOPLE.owner, { lang: 'en' });
    const send = (p, url, data = {}, paper = null) => p.evaluate(async ([u, d, f, pdf]) => {
        const body = new FormData();
        const put = (k, v) => (v !== null && typeof v === 'object' ? Object.entries(v).forEach(([i, x]) => put(`${k}[${i}]`, x)) : body.append(k, v));
        Object.entries(d).forEach(([k, v]) => put(k, v));
        if (f) body.append(f, new File([pdf], 'paper.pdf', { type: 'application/pdf' }));
        return window.axios.post(u, body, { headers: { Accept: 'application/json' } }).then(() => null, (e) => (e.response?.status >= 400 ? `${u}: ${e.response.status} ${JSON.stringify(e.response.data).slice(0, 300)}` : null));
    }, [url, data, paper, PDF]).then((e) => { if (e) throw new Error(e); });
    const id = records(), category = one('select min(id) from expense_categories'), branch = one("select id from branches where code = 'MAADI'");
    php(['-r', MONEY]);
    await send(page, `/patients/${id.patient}/documents`, {}, 'file');
    await send(page, `/employees/${id.employee}/documents`, { type: 'contract', name: 'Contract' }, 'file');
    await send(page, '/expenses', { expense_date: today, category_id: category, description: 'Cleaning', net: 350.5, paid_from: 'bank', branch_id: branch }, 'receipt');
    await send(page, '/bills', { supplier_id: id.supplier, bill_date: today, lines: [{ category_id: category, description: 'Gloves', amount: 900 }], branch_id: branch }, 'receipt');
    await send(page, '/package-templates', { name: 'Ten laser sessions', name_ar: 'عشر جلسات ليزر', service_id: id.service, sessions: 10, price: 9000, validity_months: 6 });
    php(['-r', COPIES]);
    await send(page, `/investigations/${records().open}/files`, {}, 'file');
    await send(page, '/payroll', { month: month(2) });
    await send(page, `/payroll/${one('select max(id) from payroll_runs')}/post`);
    await send(page, '/payroll', { month: month(1) });
    await send(page, '/statements/issue', { from: `${today.slice(0, 4)}-01-01`, to: today, compare: 1 });
    const books = await as(PEOPLE.accountant, { lang: 'en' });
    await send(books, '/auditor/closing', { entry_date: today, memo: 'Rent of the last month', lines: [{ account_code: '5300', debit: 500, credit: 0 }, { account_code: '2400', debit: 0, credit: 500 }] }, 'files[]');
    await page.context().close(); await books.context().close();
}

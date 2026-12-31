<?php

use App\Http\Controllers\Admin\CompanyController as PlatformCompanyController;
use App\Http\Controllers\Admin\EnterOrganizationController;
use App\Http\Controllers\App\BranchSwitchController;
use App\Http\Controllers\App\DashboardController;
use App\Http\Controllers\App\AuditLogController;
use App\Http\Controllers\App\AppointmentController;
use App\Http\Controllers\App\CashierController;
use App\Http\Controllers\App\ClaimController;
use App\Http\Controllers\App\CreditNoteController;
use App\Http\Controllers\App\DoctorCommissionController;
use App\Http\Controllers\App\AssetController;
use App\Http\Controllers\App\AttendanceController;
use App\Http\Controllers\App\DoctorLeaveController;
use App\Http\Controllers\App\EmployeeController;
use App\Http\Controllers\App\InsurerContractController;
use App\Http\Controllers\App\InvestigationController;
use App\Http\Controllers\App\PayrollController;
use App\Http\Controllers\App\DataExportController;
use App\Http\Controllers\App\ImportController;
use App\Http\Controllers\App\ReportsController;
use App\Http\Controllers\App\InvoiceController;
use App\Http\Controllers\App\InsurerController;
use App\Http\Controllers\App\ModuleController;
use App\Http\Controllers\App\BillingPatientController;
use App\Http\Controllers\App\AuditorController;
use App\Http\Controllers\App\ClosingEntriesController;
use App\Http\Controllers\App\MoneyController;
use App\Http\Controllers\App\MonthEndController;
use App\Http\Controllers\App\BillController;
use App\Http\Controllers\App\ExpenseController;
use App\Http\Controllers\App\StatementController;
use App\Http\Controllers\App\AgingController;
use App\Http\Controllers\App\TaxController;
use App\Http\Controllers\App\OpeningBalanceController;
use App\Http\Controllers\App\PackageController;
use App\Http\Controllers\App\PatientController;
use App\Http\Controllers\App\PaymentController;
use App\Http\Controllers\App\QueueController;
use App\Http\Controllers\App\ServiceController;
use App\Http\Controllers\App\VisitController;
use App\Http\Controllers\App\PreferencesController;
use App\Http\Controllers\App\RolesController;
use App\Http\Controllers\App\SettingsController;
use App\Http\Controllers\App\SetupController;
use App\Http\Controllers\App\UserController;
use App\Http\Controllers\Admin\SubscriptionController;
use Illuminate\Support\Facades\Route;

// ══════════════════════════════════════════════════════════════════
//  Vero Clinics — routes
//
//  /                       → login or dashboard
//  /dashboard              → home screen for every role
//  /m/{module}             → clinic modules (placeholder pages until
//                            their build phase; role + feature checked)
//  /platform/*             → platform owner only (super_admin): organizations,
//                            "Enter" an organization, subscriptions, activity
//  /exit-organization      → leave an organization the Super Admin entered
//  auth.php                → login, password reset, e-mail verification
// ══════════════════════════════════════════════════════════════════

Route::get('/', function () {
    return auth()->check() ? redirect()->route('dashboard') : redirect()->route('login');
})->name('home');

Route::middleware(['auth', 'auth.session', 'verified', 'member'])->group(function () {

    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/m/{module}', [ModuleController::class, 'show'])
        ->where('module', '[a-z\-]+')
        ->name('module');

    // Language / theme / sidebar preferences (saved on the user)
    Route::post('/preferences', [PreferencesController::class, 'update'])->name('preferences');

    // Branch switcher (session only; "0" = all branches)
    Route::post('/branch', [BranchSwitchController::class, 'update'])->name('branch.switch');

    // ── Clinic administration ────────────────────────────────────
    // (`module:x` = same role + clinic-switch rule that builds the menu)
    Route::middleware(['module:users', 'no-duplicate'])->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::patch('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/leaves', [DoctorLeaveController::class, 'store'])->name('users.leaves.store');
        Route::delete('/users/{user}/leaves/{leave}', [DoctorLeaveController::class, 'destroy'])->name('users.leaves.destroy');
        Route::patch('/users/{user}/toggle-active', [UserController::class, 'toggleActive'])->name('users.toggle-active');
        Route::post('/users/{user}/resend-invitation', [UserController::class, 'resendInvitation'])->name('users.resend');
    });

    // ── Patients (front desk; clinical parts also need the "Clinical record" permission) ──
    Route::middleware(['module:patients', 'no-duplicate'])->group(function () {
        Route::get('/patients', [PatientController::class, 'index'])->name('patients.index');
        Route::get('/patients/create', [PatientController::class, 'create'])->name('patients.create');
        Route::get('/patients/check-duplicate', [PatientController::class, 'duplicates'])->name('patients.duplicates');
        Route::post('/patients', [PatientController::class, 'store'])->name('patients.store');
        Route::get('/patients/{patient}', [PatientController::class, 'show'])->name('patients.show');
        Route::get('/patients/{patient}/edit', [PatientController::class, 'edit'])->name('patients.edit');
        Route::patch('/patients/{patient}', [PatientController::class, 'update'])->name('patients.update');
        Route::post('/patients/{patient}/payer', [PatientController::class, 'changePayer'])->name('patients.payer');
        Route::post('/patients/{patient}/documents', [PatientController::class, 'storeDocument'])->name('patients.documents.store');
        Route::get('/patients/{patient}/documents/{document}', [PatientController::class, 'downloadDocument'])->name('patients.documents.download');
        Route::delete('/patients/{patient}/documents/{document}', [PatientController::class, 'destroyDocument'])->name('patients.documents.destroy');
    });

    // ── Appointments: calendar, booking, waiting list, no-show follow-up ──
    Route::middleware(['module:appointments', 'no-duplicate'])->group(function () {
        Route::get('/appointments', [AppointmentController::class, 'index'])->name('appointments.index');
        Route::get('/appointments/availability', [AppointmentController::class, 'availability'])->name('appointments.availability');
        Route::get('/appointments/patients', [AppointmentController::class, 'patients'])->name('appointments.patients');
        Route::post('/appointments', [AppointmentController::class, 'store'])->name('appointments.store');
        Route::post('/appointments/waiting', [AppointmentController::class, 'addWaiting'])->name('appointments.waiting.store');
        Route::delete('/appointments/waiting/{waiting}', [AppointmentController::class, 'removeWaiting'])->name('appointments.waiting.destroy');
        Route::patch('/appointments/{appointment}', [AppointmentController::class, 'update'])->name('appointments.update');
        Route::post('/appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])->name('appointments.cancel');
        Route::post('/appointments/{appointment}/noshow', [AppointmentController::class, 'noshow'])->name('appointments.noshow');
        Route::post('/appointments/{appointment}/called', [AppointmentController::class, 'called'])->name('appointments.called');
    });

    // ── Today's queue and check-in ──
    Route::middleware(['module:queue', 'no-duplicate'])->group(function () {
        Route::get('/queue', [QueueController::class, 'index'])->name('queue.index');
        Route::post('/queue/checkin', [QueueController::class, 'checkIn'])->name('queue.checkin');
        Route::post('/queue/{entry}/move', [QueueController::class, 'move'])->name('queue.move');
        Route::post('/queue/{entry}/leave', [QueueController::class, 'leave'])->name('queue.leave');
    });

    // ── The visit: vitals, notes, diagnosis, prescription (the "Clinical record" permission is checked inside) ──
    Route::post('/queue/{entry}/visit', [VisitController::class, 'open'])->name('visits.open');
    Route::get('/visits/{visit}', [VisitController::class, 'show'])->name('visits.show');
    Route::patch('/visits/{visit}', [VisitController::class, 'update'])->name('visits.update');
    Route::post('/visits/{visit}/vitals', [VisitController::class, 'vitals'])->middleware('no-duplicate')->name('visits.vitals');
    Route::post('/visits/{visit}/diagnoses', [VisitController::class, 'addDiagnosis'])->middleware('no-duplicate')->name('visits.diagnoses.store');
    Route::delete('/visits/{visit}/diagnoses/{diagnosis}', [VisitController::class, 'removeDiagnosis'])->name('visits.diagnoses.destroy');
    Route::put('/visits/{visit}/prescriptions', [VisitController::class, 'savePrescription'])->name('visits.prescriptions');
    Route::put('/visits/{visit}/services', [VisitController::class, 'saveServices'])->name('visits.services');
    Route::put('/visits/{visit}/orders', [VisitController::class, 'saveOrders'])->name('visits.orders');
    Route::post('/visits/{visit}/prescription/printed', [VisitController::class, 'printed'])->name('visits.printed');
    Route::post('/visits/{visit}/finish', [VisitController::class, 'finish'])->middleware('no-duplicate')->name('visits.finish');
    Route::post('/visits/{visit}/reopen', [VisitController::class, 'reopen'])->middleware('no-duplicate')->name('visits.reopen');
    Route::get('/diagnoses/search', [VisitController::class, 'searchDiagnoses'])->name('diagnoses.search');
    Route::get('/drugs/search', [VisitController::class, 'searchDrugs'])->name('drugs.search');

    // ── Export my data (the clinic owner) ──
    Route::get('/data-export', [DataExportController::class, 'index'])->name('data.index');
    Route::get('/data-export/download', [DataExportController::class, 'download'])->name('data.download');

    // ── Imports from Excel or CSV: patients, services, opening-balance lines ──
    Route::get('/imports/{type}', [ImportController::class, 'show'])->where('type', 'patients|services|opening')->name('imports.show');
    Route::get('/imports/{type}/template', [ImportController::class, 'template'])->where('type', 'patients|services|opening')->name('imports.template');
    Route::post('/imports/{type}/preview', [ImportController::class, 'preview'])->where('type', 'patients|services|opening')->name('imports.preview');
    Route::post('/imports/{type}/commit', [ImportController::class, 'commit'])->where('type', 'patients|services|opening')->name('imports.commit');

    // ── Reports centre and the analysis reports ──
    Route::middleware('module:reports')->group(function () {
        Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');
        Route::get('/reports/{tab}', [ReportsController::class, 'analysis'])->where('tab', 'revenue|visits|patients|doctors|insurance|lab|cash|people')->name('reports.analysis');
    });

    // ── Fixed assets: the register, monthly depreciation, selling and scrapping ──
    Route::middleware(['module:assets', 'no-duplicate'])->group(function () {
        Route::get('/assets', [AssetController::class, 'index'])->name('assets.index');
        Route::get('/assets/create', [AssetController::class, 'create'])->name('assets.create');
        Route::post('/assets', [AssetController::class, 'store'])->name('assets.store');
        Route::post('/loan-installments/{installment}/pay', [AssetController::class, 'payInstallment'])->name('loans.pay');
        Route::post('/loan-installments/{installment}/void', [AssetController::class, 'voidInstallment'])->name('loans.void');
        Route::post('/assets/depreciation', [AssetController::class, 'run'])->name('assets.run');
        Route::post('/assets/depreciation/{run}/cancel', [AssetController::class, 'cancelRun'])->name('assets.run.cancel');
        Route::get('/assets/{asset}', [AssetController::class, 'show'])->name('assets.show');
        Route::get('/assets/{asset}/edit', [AssetController::class, 'edit'])->name('assets.edit');
        Route::patch('/assets/{asset}', [AssetController::class, 'update'])->name('assets.update');
        Route::post('/assets/{asset}/cancel', [AssetController::class, 'cancel'])->name('assets.cancel');
        Route::post('/assets/{asset}/dispose', [AssetController::class, 'dispose'])->name('assets.dispose');
    });

    // ── Payroll: prepare, review, post to the books, pay, payslips ──
    Route::middleware(['module:payroll', 'no-duplicate'])->group(function () {
        Route::get('/payroll', [PayrollController::class, 'index'])->name('payroll.index');
        Route::post('/payroll', [PayrollController::class, 'store'])->name('payroll.store');
        Route::put('/payroll/rules', [PayrollController::class, 'rules'])->name('payroll.rules');
        Route::get('/payroll/{run}', [PayrollController::class, 'show'])->name('payroll.show');
        Route::put('/payroll/{run}/lines/{line}', [PayrollController::class, 'updateLine'])->name('payroll.lines.update');
        Route::post('/payroll/{run}/recalculate', [PayrollController::class, 'recalculate'])->name('payroll.recalculate');
        Route::post('/payroll/{run}/post', [PayrollController::class, 'post'])->name('payroll.post');
        Route::post('/payroll/{run}/cancel', [PayrollController::class, 'cancel'])->name('payroll.cancel');
        Route::post('/payroll/{run}/pay', [PayrollController::class, 'pay'])->name('payroll.pay');
        Route::get('/payroll/{run}/slips', [PayrollController::class, 'slips'])->name('payroll.slips');
        Route::post('/payroll-payments/{payment}/void', [PayrollController::class, 'voidPayment'])->name('payroll.payments.void');
    });

    // ── Employees (the staff file) ──
    Route::middleware(['module:hr', 'no-duplicate'])->group(function () {
        Route::get('/employees', [EmployeeController::class, 'index'])->name('employees.index');
        Route::get('/employees/create', [EmployeeController::class, 'create'])->name('employees.create');
        Route::post('/employees', [EmployeeController::class, 'store'])->name('employees.store');
        Route::get('/employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
        Route::get('/employees/{employee}/edit', [EmployeeController::class, 'edit'])->name('employees.edit');
        Route::patch('/employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
        Route::post('/employees/{employee}/end', [EmployeeController::class, 'end'])->name('employees.end');
        Route::post('/employees/{employee}/reactivate', [EmployeeController::class, 'reactivate'])->name('employees.reactivate');
        Route::post('/employees/{employee}/documents', [EmployeeController::class, 'storeDocument'])->name('employees.documents.store');
        Route::get('/employees/{employee}/documents/{document}', [EmployeeController::class, 'downloadDocument'])->name('employees.documents.download');
        Route::delete('/employees/{employee}/documents/{document}', [EmployeeController::class, 'destroyDocument'])->name('employees.documents.destroy');
    });

    // ── Attendance and leave ──
    Route::middleware(['module:attendance', 'no-duplicate'])->group(function () {
        Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance.index');
        Route::put('/attendance/mark', [AttendanceController::class, 'mark'])->name('attendance.mark');
        Route::put('/attendance/rules', [AttendanceController::class, 'rules'])->name('attendance.rules');
        Route::post('/leave', [AttendanceController::class, 'leaveStore'])->name('leave.store');
        Route::post('/leave/{leave}/approve', [AttendanceController::class, 'leaveApprove'])->name('leave.approve');
        Route::post('/leave/{leave}/decline', [AttendanceController::class, 'leaveDecline'])->name('leave.decline');
        Route::post('/leave/{leave}/cancel', [AttendanceController::class, 'leaveCancel'])->name('leave.cancel');
    });

    // ── Doctors & commissions: pay terms, what each doctor earned, what we owe him, paying him ──
    Route::middleware(['module:doctors', 'no-duplicate'])->group(function () {
        Route::get('/doctors', [DoctorCommissionController::class, 'index'])->name('doctors.index');
        Route::post('/doctors/run', [DoctorCommissionController::class, 'run'])->name('doctors.run');
        Route::get('/doctors/{doctor}', [DoctorCommissionController::class, 'show'])->name('doctors.show');
        Route::put('/doctors/{doctor}/contract', [DoctorCommissionController::class, 'saveContract'])->name('doctors.contract');
        Route::post('/doctors/{doctor}/pay', [DoctorCommissionController::class, 'pay'])->name('doctors.pay');
        Route::post('/doctors/{doctor}/receive', [DoctorCommissionController::class, 'receive'])->name('doctors.receive');
        Route::get('/commissions/{statement}', [DoctorCommissionController::class, 'statement'])->name('commissions.show');
        Route::post('/commissions/{statement}/cancel', [DoctorCommissionController::class, 'cancel'])->name('commissions.cancel');
        Route::post('/doctor-payments/{payment}/void', [DoctorCommissionController::class, 'voidPayment'])->name('doctors.payments.void');
    });

    // ── Laboratory and radiology: the worklist, one request, the printed report, the clinic's own test list ──
    foreach (['lab' => ['lab', '/lab'], 'radiology' => ['rad', '/radiology']] as $module => [$kind, $path]) {
        Route::middleware(["module:{$module}", 'no-duplicate'])->group(function () use ($module, $kind, $path) {
            Route::get($path, [InvestigationController::class, 'index'])->defaults('kind', $kind)->name("{$module}.index");
            Route::get("{$path}/patients", [InvestigationController::class, 'patients'])->defaults('kind', $kind)->name("{$module}.patients");
            Route::post($path, [InvestigationController::class, 'store'])->defaults('kind', $kind)->name("{$module}.store");
        });
    }
    Route::middleware(['module:lab', 'no-duplicate'])->group(function () {
        Route::get('/lab/tests', [InvestigationController::class, 'tests'])->name('lab.tests');
        Route::put('/lab/tests/{service}', [InvestigationController::class, 'saveTest'])->name('lab.tests.save');
    });
    // one request: the menu entry of its own kind (lab or radiology) is checked inside
    Route::middleware('no-duplicate')->group(function () {
        Route::get('/investigations/{investigation}', [InvestigationController::class, 'show'])->name('investigations.show');
        Route::put('/investigations/{investigation}', [InvestigationController::class, 'save'])->name('investigations.save');
        Route::post('/investigations/{investigation}/start', [InvestigationController::class, 'start'])->name('investigations.start');
        Route::post('/investigations/{investigation}/release', [InvestigationController::class, 'release'])->name('investigations.release');
        Route::post('/investigations/{investigation}/reopen', [InvestigationController::class, 'reopen'])->name('investigations.reopen');
        Route::delete('/investigations/{investigation}', [InvestigationController::class, 'destroy'])->name('investigations.destroy');
        Route::post('/investigations/{investigation}/files', [InvestigationController::class, 'storeFile'])->name('investigations.files.store');
        Route::get('/investigations/{investigation}/files/{file}', [InvestigationController::class, 'downloadFile'])->name('investigations.files.download');
        Route::delete('/investigations/{investigation}/files/{file}', [InvestigationController::class, 'destroyFile'])->name('investigations.files.destroy');
        Route::get('/investigations/{investigation}/report', [InvestigationController::class, 'report'])->name('investigations.report');
    });

    // ── The cashier: shifts, payments, advances ──
    Route::middleware(['module:cashier', 'no-duplicate'])->group(function () {
        Route::get('/cashier', [CashierController::class, 'index'])->name('cashier.index');
        Route::post('/cashier/shifts', [CashierController::class, 'open'])->name('cashier.open');
        Route::post('/cashier/shifts/{shift}/close', [CashierController::class, 'close'])->name('cashier.close');
        Route::post('/invoices/{invoice}/payments', [PaymentController::class, 'collect'])->name('payments.collect');
        Route::post('/patients/{patient}/advances', [PaymentController::class, 'advance'])->name('payments.advance');
        Route::post('/patients/{patient}/credit-refunds', [PaymentController::class, 'refundCredit'])->name('payments.refund');
    });
    Route::post('/alerts/{alert}/acknowledge', [CashierController::class, 'acknowledge'])->middleware('no-duplicate')->name('alerts.acknowledge');

    // ── Packages and sessions ──
    Route::get('/billing/patients', [BillingPatientController::class, 'search'])->name('billing.patients');
    Route::middleware(['module:packages', 'no-duplicate'])->group(function () {
        Route::get('/packages', [PackageController::class, 'index'])->name('packages.index');
        Route::get('/packages/{patientPackage}', [PackageController::class, 'show'])->name('packages.show');
        Route::post('/packages/sell', [PackageController::class, 'sell'])->name('packages.sell');
        Route::post('/packages/{patientPackage}/sessions', [PackageController::class, 'session'])->name('packages.session');
        Route::post('/packages/{patientPackage}/cancel', [PackageController::class, 'cancel'])->name('packages.cancel');
        Route::post('/packages/{patientPackage}/expire', [PackageController::class, 'expire'])->name('packages.expire');
        Route::post('/package-sessions/{packageSession}/void', [PackageController::class, 'voidSession'])->name('packages.void');
        Route::post('/package-templates', [PackageController::class, 'storeTemplate'])->name('packages.templates.store');
        Route::put('/package-templates/{template}', [PackageController::class, 'updateTemplate'])->name('packages.templates.update');
    });

    // ── Insurance claims ──
    Route::middleware(['module:claims', 'no-duplicate'])->group(function () {
        Route::get('/claims', [ClaimController::class, 'index'])->name('claims.index');
        Route::get('/claims/claimable', [ClaimController::class, 'claimable'])->name('claims.claimable');
        Route::get('/claims/{claim}', [ClaimController::class, 'show'])->name('claims.show');
        Route::post('/claims', [ClaimController::class, 'store'])->name('claims.store');
        Route::post('/claims/{claim}/add', [ClaimController::class, 'add'])->name('claims.add');
        Route::post('/claims/{claim}/remove', [ClaimController::class, 'remove'])->name('claims.remove');
        Route::delete('/claims/{claim}', [ClaimController::class, 'destroy'])->name('claims.destroy');
        Route::post('/claims/{claim}/submit', [ClaimController::class, 'submit'])->name('claims.submit');
        Route::post('/claims/{claim}/pending', [ClaimController::class, 'pending'])->name('claims.pending');
        Route::post('/claims/{claim}/respond', [ClaimController::class, 'respond'])->name('claims.respond');
        Route::post('/claims/{claim}/resubmit', [ClaimController::class, 'resubmit'])->name('claims.resubmit');
        Route::post('/claims/{claim}/release', [ClaimController::class, 'release'])->name('claims.release');
        Route::post('/claims/{claim}/pay', [ClaimController::class, 'pay'])->name('claims.pay');
        Route::post('/claims/{claim}/writeoff', [ClaimController::class, 'writeOff'])->name('claims.writeoff');
        Route::post('/claim-payments/{claimPayment}/void', [ClaimController::class, 'voidPayment'])->name('claims.void');
    });

    // ── Invoices ──
    Route::middleware('module:invoices')->group(function () {
        Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::put('/invoices/{invoice}', [InvoiceController::class, 'update'])->name('invoices.update');
        Route::get('/payments/{payment}', [PaymentController::class, 'receipt'])->name('payments.receipt');
        Route::get('/credit-notes/{creditNote}', [CreditNoteController::class, 'show'])->name('credit-notes.show');
        Route::middleware('no-duplicate')->group(function () {
            Route::post('/invoices', [InvoiceController::class, 'store'])->name('invoices.store');
            Route::post('/invoices/{invoice}/refresh', [InvoiceController::class, 'refresh'])->name('invoices.refresh');
            Route::post('/invoices/{invoice}/issue', [InvoiceController::class, 'issue'])->name('invoices.issue');
            Route::post('/invoices/{invoice}/draft', [InvoiceController::class, 'backToDraft'])->name('invoices.draft');
            Route::post('/invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->name('invoices.cancel');
            Route::post('/invoices/{invoice}/approve-discount', [InvoiceController::class, 'approveDiscount'])->name('invoices.approve');
            Route::delete('/invoices/{invoice}', [InvoiceController::class, 'destroy'])->name('invoices.destroy');
            Route::post('/payments/{payment}/void', [PaymentController::class, 'void'])->name('payments.void');
            Route::post('/invoices/{invoice}/credit-notes', [CreditNoteController::class, 'store'])->name('credit-notes.store');
        });
    });

    // ── Insurers, corporate clients and their contracts ──
    Route::middleware(['module:contracts', 'no-duplicate'])->group(function () {
        Route::get('/insurers', [InsurerController::class, 'index'])->name('insurers.index');
        Route::get('/insurers/create', [InsurerController::class, 'create'])->name('insurers.create');
        Route::post('/insurers', [InsurerController::class, 'store'])->name('insurers.store');
        Route::get('/insurers/{insurer}', [InsurerController::class, 'show'])->name('insurers.show');
        Route::get('/insurers/{insurer}/edit', [InsurerController::class, 'edit'])->name('insurers.edit');
        Route::patch('/insurers/{insurer}', [InsurerController::class, 'update'])->name('insurers.update');
        Route::patch('/insurers/{insurer}/toggle-active', [InsurerController::class, 'toggleActive'])->name('insurers.toggle');
        Route::get('/insurers/{insurer}/contracts/create', [InsurerContractController::class, 'create'])->name('contracts.create');
        Route::post('/insurers/{insurer}/contracts', [InsurerContractController::class, 'store'])->name('contracts.store');
        Route::get('/contracts/{contract}/edit', [InsurerContractController::class, 'edit'])->name('contracts.edit');
        Route::patch('/contracts/{contract}', [InsurerContractController::class, 'update'])->name('contracts.update');
    });

    // ── Services & prices (the starter list) ──
    Route::middleware(['module:services', 'no-duplicate'])->group(function () {
        Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
        Route::get('/services/create', [ServiceController::class, 'create'])->name('services.create');
        Route::post('/services', [ServiceController::class, 'store'])->name('services.store');
        Route::get('/services/{service}/edit', [ServiceController::class, 'edit'])->name('services.edit');
        Route::patch('/services/{service}', [ServiceController::class, 'update'])->name('services.update');
        Route::patch('/services/{service}/toggle-active', [ServiceController::class, 'toggleActive'])->name('services.toggle');
    });

    // ── Opening balances (Phase 6, step 1) ──
    // ── Money out: expenses, suppliers and their bills ──
    Route::middleware(['module:expenses', 'no-duplicate'])->group(function () {
        Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
        Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
        Route::get('/expenses/{expense}/receipt', [ExpenseController::class, 'receipt'])->name('expenses.receipt');
        Route::post('/expenses/{expense}/void', [ExpenseController::class, 'void'])->name('expenses.void');
        Route::post('/expense-categories', [ExpenseController::class, 'storeCategory'])->name('expenses.categories.store');
    });
    Route::middleware(['module:money', 'no-duplicate'])->group(function () {
        Route::get('/money', [MoneyController::class, 'index'])->name('money.index');
        Route::post('/money', [MoneyController::class, 'store'])->name('money.store');
        Route::post('/money/{movement}/void', [MoneyController::class, 'void'])->name('money.void');
    });
    Route::middleware(['module:payables', 'no-duplicate'])->group(function () {
        Route::get('/bills', [BillController::class, 'index'])->name('bills.index');
        Route::get('/bills/new', [BillController::class, 'create'])->name('bills.create');
        Route::post('/bills', [BillController::class, 'store'])->name('bills.store');
        Route::get('/bills/{bill}', [BillController::class, 'show'])->name('bills.show');
        Route::get('/bills/{bill}/receipt', [BillController::class, 'receipt'])->name('bills.receipt');
        Route::post('/bills/{bill}/pay', [BillController::class, 'pay'])->name('bills.pay');
        Route::post('/bills/{bill}/cancel', [BillController::class, 'cancel'])->name('bills.cancel');
        Route::post('/bill-payments/{payment}/void', [BillController::class, 'voidPayment'])->name('bills.payments.void');
        Route::post('/suppliers', [BillController::class, 'storeSupplier'])->name('suppliers.store');
        Route::get('/suppliers/{supplier}', [BillController::class, 'supplier'])->name('suppliers.show');
        Route::patch('/suppliers/{supplier}', [BillController::class, 'updateSupplier'])->name('suppliers.update');
    });

    // ── Who owes us / who we owe; VAT and withholding ──
    Route::get('/aging', [AgingController::class, 'index'])->middleware('module:aging')->name('aging.index');
    Route::middleware('module:tax')->group(function () {
        Route::get('/tax', [TaxController::class, 'index'])->name('tax.index');
        Route::get('/tax/vat.xlsx', [TaxController::class, 'excel'])->name('tax.excel');
        Route::post('/tax/file', [TaxController::class, 'file'])->middleware('no-duplicate')->name('tax.file');
        Route::post('/tax/reopen', [TaxController::class, 'reopen'])->middleware('no-duplicate')->name('tax.reopen');
        Route::post('/tax/payments', [TaxController::class, 'pay'])->middleware('no-duplicate')->name('tax.pay');
        Route::post('/tax/payments/{payment}/void', [TaxController::class, 'voidPayment'])->middleware('no-duplicate')->name('tax.payments.void');
    });

    // ── Financial statements ──
    Route::middleware('module:is')->group(function () {
        Route::get('/statements', [StatementController::class, 'index'])->name('statements.index');
        Route::get('/statements/issue', [StatementController::class, 'issueForm'])->name('statements.issue');
        Route::post('/statements/issue', [StatementController::class, 'issue'])->middleware('no-duplicate')->name('statements.issue.store');
        Route::get('/statements/issued/{issue}', [StatementController::class, 'show'])->name('statements.show');
        Route::get('/statements/issued/{issue}/excel', [StatementController::class, 'excel'])->name('statements.excel');
    });

    // ── For the auditor: the books, read-only ──
    Route::get('/auditor', function () {
        $user = auth()->user();
        foreach (['journal', 'ledger', 'coa', 'trial', 'bookscheck', 'closing'] as $id) {
            if (\App\Support\Navigation::allows($user, $id)) {
                return redirect(\App\Support\Navigation::href($id));
            }
        }
        abort(403, __('errors.forbidden'));
    })->name('auditor.home');

    Route::middleware('module:journal')->group(function () {
        Route::get('/auditor/journal', [AuditorController::class, 'journal'])->name('auditor.journal');
        Route::get('/auditor/journal/{entry}', [AuditorController::class, 'entry'])->name('auditor.entry');
        Route::post('/auditor/journal/{entry}/reverse', [AuditorController::class, 'reverse'])->middleware('no-duplicate')->name('auditor.reverse');
    });
    Route::get('/auditor/ledger', [AuditorController::class, 'ledger'])->middleware('module:ledger')->name('auditor.ledger');
    Route::get('/auditor/ledger/{code}', [AuditorController::class, 'statement'])->where('code', '[0-9A-Za-z]+')->middleware('module:ledger')->name('auditor.statement');
    Route::get('/auditor/chart', [AuditorController::class, 'chart'])->middleware('module:coa')->name('auditor.chart');
    Route::get('/auditor/trial', [AuditorController::class, 'trial'])->middleware('module:trial')->name('auditor.trial');
    Route::get('/auditor/checks', [AuditorController::class, 'checks'])->middleware('module:bookscheck')->name('auditor.checks');

    // ── Month-end and year-end ──
    Route::middleware('module:periods')->group(function () {
        Route::get('/month-end', [MonthEndController::class, 'index'])->name('monthend.index');
        Route::post('/month-end/close', [MonthEndController::class, 'close'])->middleware('no-duplicate')->name('monthend.close');
        Route::post('/month-end/reopen', [MonthEndController::class, 'reopen'])->middleware('no-duplicate')->name('monthend.reopen');
        Route::post('/month-end/year/close', [MonthEndController::class, 'closeYear'])->middleware('no-duplicate')->name('monthend.year.close');
        Route::post('/month-end/year/reopen', [MonthEndController::class, 'reopenYear'])->middleware('no-duplicate')->name('monthend.year.reopen');
    });

    // ── Closing entries (auditor area): the year-end entries and the adjustment entries ──
    Route::middleware('module:closing')->group(function () {
        Route::get('/auditor/closing', [ClosingEntriesController::class, 'index'])->name('closing.index');
        Route::get('/auditor/closing/new', [ClosingEntriesController::class, 'create'])->name('closing.create');
        Route::post('/auditor/closing', [ClosingEntriesController::class, 'store'])->middleware('no-duplicate')->name('closing.store');
        Route::get('/auditor/closing/adjustments/{adjustment}', [ClosingEntriesController::class, 'show'])->name('closing.show');
        Route::post('/auditor/closing/adjustments/{adjustment}/approve', [ClosingEntriesController::class, 'approve'])->middleware('no-duplicate')->name('closing.approve');
        Route::post('/auditor/closing/adjustments/{adjustment}/reject', [ClosingEntriesController::class, 'reject'])->middleware('no-duplicate')->name('closing.reject');
        Route::get('/auditor/closing/files/{file}', [ClosingEntriesController::class, 'file'])->name('closing.file');
    });

    Route::middleware(['module:opening', 'no-duplicate'])->group(function () {
        Route::get('/opening-balances', [OpeningBalanceController::class, 'index'])->name('opening.index');
        Route::post('/opening-balances', [OpeningBalanceController::class, 'store'])->name('opening.store');
        Route::post('/opening-balances/{openingBalance}/clear', [OpeningBalanceController::class, 'clear'])->name('opening.clear');
    });

    Route::get('/roles', [RolesController::class, 'index'])->middleware('module:roles')->name('roles.index');

    Route::middleware(['module:settings', 'no-duplicate'])->group(function () {
        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::patch('/settings/organization', [SettingsController::class, 'updateOrganization'])->name('settings.organization');
        Route::patch('/settings/accounting', [SettingsController::class, 'updateAccounting'])->name('settings.accounting');
        Route::post('/settings/branches', [SettingsController::class, 'storeBranch'])->name('settings.branches.store');
        Route::patch('/settings/branches/{branch}', [SettingsController::class, 'updateBranch'])->name('settings.branches.update');
        Route::patch('/settings/branches/{branch}/toggle-active', [SettingsController::class, 'toggleBranch'])->name('settings.branches.toggle');
    });

    Route::middleware('module:setup')->group(function () {
        Route::get('/setup', [SetupController::class, 'show'])->name('setup.show');
        Route::post('/setup/step/{step}', [SetupController::class, 'save'])->whereNumber('step')->name('setup.save');
    });

    Route::middleware('module:auditlog')->group(function () {
        Route::get('/audit-log', [AuditLogController::class, 'index'])->name('auditlog.index');
        Route::get('/audit-log/export', [AuditLogController::class, 'export'])->name('auditlog.export');
    });

    // Leave an organization the Super Admin has "entered" (works only inside such a session).
    Route::post('/exit-organization', [EnterOrganizationController::class, 'exit'])->name('organization.exit');

    // ── Platform owner ───────────────────────────────────────────
    // (no-duplicate stops a double-click from creating a clinic twice)
    Route::middleware(['admin', 'no-duplicate'])->prefix('platform')->name('platform.')->group(function () {
        Route::get('/organizations', [PlatformCompanyController::class, 'index'])->name('organizations.index');
        Route::get('/organizations/create', [PlatformCompanyController::class, 'create'])->name('organizations.create');
        Route::post('/organizations', [PlatformCompanyController::class, 'store'])->name('organizations.store');
        Route::get('/organizations/{company}/edit', [PlatformCompanyController::class, 'edit'])->name('organizations.edit');
        Route::patch('/organizations/{company}', [PlatformCompanyController::class, 'update'])->name('organizations.update');
        Route::delete('/organizations/{company}', [PlatformCompanyController::class, 'destroy'])->name('organizations.destroy');
        Route::post('/organizations/{company}/enter', [EnterOrganizationController::class, 'enter'])->name('organizations.enter');
        Route::patch('/organizations/{company}/toggle-active', [PlatformCompanyController::class, 'toggleActive'])
            ->name('organizations.toggle-active');

        Route::get('/subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
        Route::patch('/subscriptions/{company}', [SubscriptionController::class, 'update'])->name('subscriptions.update');

        Route::get('/activity', [AuditLogController::class, 'platform'])->name('activity');
        Route::get('/activity/export', [AuditLogController::class, 'platformExport'])->name('activity.export');
    });
});

require __DIR__.'/auth.php';

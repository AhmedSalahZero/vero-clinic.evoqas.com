<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\AdjustmentEntry;
use App\Models\Alert;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Claim;
use App\Models\ClaimPayment;
use App\Models\CommissionStatement;
use App\Models\CreditNote;
use App\Models\DepreciationRun;
use App\Models\DoctorLeave;
use App\Models\DoctorPayment;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FixedAsset;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\LoanInstallment;
use App\Models\MoneyMovement;
use App\Models\OpeningBalance;
use App\Models\Package;
use App\Models\PackageSession;
use App\Models\Patient;
use App\Models\PatientPackage;
use App\Models\Payment;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\QueueEntry;
use App\Models\Service;
use App\Models\StatementIssue;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\TaxPayment;
use App\Models\User;
use App\Models\Visit;
use App\Models\WaitingEntry;
use App\Services\JournalService;
use App\Services\PeriodClosing;
use App\Support\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/**
 * A clinic with at least one record on every screen, made with the forms of the app (use together with BillsPatients), and one correct
 * request for every address that writes: forms(). An address with no request in the list makes EveryFormTest fail, so a new form
 * cannot be missed. "Now" is Monday 2 Nov 2026.
 */
trait FillsClinic
{
    /** @var array<string, mixed> the people and records of the clinic, by a short name */
    protected array $c = [];

    protected function fillClinic(): void
    {
        Storage::fake('local');
        $this->startBilling(['name' => 'Nile Clinics', 'name_ar' => 'عيادات النيل', 'max_users' => 60, 'price_per_user' => 100, 'subscription_ends_at' => '2027-12-31', 'setup_completed_at' => '2026-01-01 09:00:00']);
        $c = &$this->c;
        $id = $this->company->id;
        $mine = ['company_id' => $id];

        // ── people and lists ──
        $main = $c['branch'] = Branch::withoutGlobalScopes()->where($mine)->firstOrFail();
        $main->update(['name' => 'Maadi', 'name_ar' => 'المعادي', 'address' => 'Road 9', 'phone' => '0225190000']);
        $c['branch2'] = Branch::factory()->create($mine + ['name' => 'Heliopolis', 'name_ar' => 'مصر الجديدة', 'code' => 'HEL']);
        $names = ['company_admin' => ['Dr. Karim Nassar', 'د. كريم نصار'], 'doctor' => ['Dr. Layla Hamdy', 'د. ليلى حمدي']];
        foreach (UserRole::cases() as $role) {
            $c[$role->value] = $this->makeUser($role, $this->company, ['name' => $names[$role->value][0] ?? ucwords(str_replace('_', ' ', $role->value)).' Person', 'email' => $role->value.'@clinic.test']);
        }
        $owner = $c['owner'] = $c[UserRole::Owner->value];
        $doctor = $c['doctor'] = $c[UserRole::Doctor->value];
        $c['doctor2'] = $this->makeUser(UserRole::Doctor, $this->company, ['name' => 'Dr. Ahmed Fahmy', 'email' => 'cardio@clinic.test']);
        $c['idle'] = $this->makeUser(UserRole::Nurse, $this->company, ['name' => 'Nadia Fathy', 'email' => 'nadia@clinic.test']);
        foreach ([[$doctor, 'c1', 'Internal medicine', 'الباطنة'], [$c['doctor2'], 'c2', 'Cardiology', 'القلب']] as [$d, $colour, $en, $ar]) {
            \App\Models\DoctorProfile::create($mine + ['user_id' => $d->id, 'specialty' => $en, 'specialty_ar' => $ar, 'color' => $colour, 'slot_minutes' => 20, 'schedule' => Schedule::defaults()]);
        }
        $this->actingAs($owner);

        $service = fn (string $name, string $ar, string $category, float $price, bool $vat = false) => Service::factory()->create($mine + ['name' => $name, 'name_ar' => $ar, 'category' => $category, 'price' => $price, 'cost' => 40, 'taxable' => $vat]);
        $c['cons'] = $service('General consultation', 'كشف عام', 'cons', 500);
        $c['laser'] = $service('Laser session', 'جلسة ليزر', 'derm', 1000, true);
        $c['lab'] = $service('CBC', 'صورة دم كاملة', 'lab', 180);
        $c['scan'] = $service('Chest X-ray', 'أشعة على الصدر', 'rad', 350);
        \App\Models\ServiceResultField::create($mine + ['service_id' => $c['lab']->id, 'name' => 'Hemoglobin', 'name_ar' => 'الهيموجلوبين', 'unit' => 'g/dL', 'ref_low' => 12, 'ref_high' => 16, 'sort' => 0]);

        $this->send('POST', '/insurers', $this->insurerForm('MedNet'));
        $c['insurer'] = Insurer::query()->latest('id')->first();
        $this->send('POST', "/insurers/{$c['insurer']->id}/contracts", $this->contractForm());
        $c['contract'] = InsurerContract::query()->latest('id')->first();
        $this->send('POST', '/package-templates', $this->templateForm('Laser — 6 sessions'));
        $c['template'] = Package::query()->latest('id')->first();
        $this->send('POST', '/suppliers', ['name' => 'MediSupply', 'name_ar' => 'ميدي سبلاي', 'phone' => '0100', 'tax_number' => '123-456']);
        $supplier = $c['supplier'] = Supplier::query()->latest('id')->first();
        $this->send('POST', '/expense-categories', ['name' => 'Cleaning', 'name_ar' => 'نظافة', 'account_code' => '5300']);
        $c['category'] = ExpenseCategory::query()->latest('id')->first();
        $this->send('POST', "/users/{$doctor->id}/leaves", ['starts_on' => '2026-12-20', 'ends_on' => '2026-12-24', 'reason' => 'Holiday']);
        $c['doctorLeave'] = DoctorLeave::query()->latest('id')->first();

        // ── money to spend, and the opening balances ──
        $c['patient'] = $this->savedPatient('Sara Adel', 'سارة عادل', '01001234567');
        $this->send('POST', '/opening-balances', $this->openingForm($main->id, $c['patient']->id, $c['insurer']->id, $supplier->id, '2026-01-01', 500000));
        $c['opening'] = OpeningBalance::query()->latest('id')->first();

        // ── patients ──
        $c['insured'] = $this->savedPatient('Omar Zaki', 'عمر زكي', '01001234568', ['payer_type' => 'insurance', 'insurer_id' => $c['insurer']->id, 'member_number' => 'M-1', 'card_expiry' => '2027-05-01']);
        $c['patient2'] = $this->savedPatient('Mona Sabry', 'منى صبري', '01001234569');
        $this->send('POST', "/patients/{$c['patient']->id}/documents", ['file' => $this->paper()]);
        $c['patientDocument'] = $c['patient']->documents()->latest('id')->first();

        // ── appointments, the queue, visits ──
        foreach (['09:00' => 'patient', '11:00' => 'patient2', '12:00' => 'insured'] as $time => $who) {
            $this->send('POST', '/appointments', $this->appointmentForm($c[$who]->id, $doctor->id, $time));
            $c["appointment-$who"] = Appointment::query()->latest('id')->first();
        }
        $c['appointment-patient']->update(['starts_at' => '2026-11-02 09:00:00', 'ends_at' => '2026-11-02 09:20:00']);
        $c['appointment-insured']->update(['starts_at' => '2026-11-01 09:00:00', 'ends_at' => '2026-11-01 09:20:00', 'status' => 'noshow']);
        $this->send('POST', '/appointments/waiting', ['patient_id' => $c['patient2']->id, 'doctor_id' => $doctor->id, 'note' => 'Any morning']);
        $c['waiting'] = WaitingEntry::query()->latest('id')->first();
        foreach (['patient' => 'doctor', 'insured' => 'doctor2'] as $who => $with) {
            $this->send('POST', '/queue/checkin', ['patient_id' => $c[$who]->id, 'doctor_id' => $c[$with]->id, 'service_id' => $c['cons']->id]);
            $c["queue-$who"] = QueueEntry::query()->latest('id')->first();
        }
        $this->send('POST', "/queue/{$c['queue-patient']->id}/visit");
        $visit = $c['visit'] = Visit::query()->latest('id')->first();
        $this->send('POST', "/visits/{$visit->id}/vitals", $this->vitalsForm());
        $this->send('POST', "/visits/{$visit->id}/diagnoses", ['name' => 'Influenza', 'code' => 'J11']);
        $c['diagnosis'] = $visit->diagnoses()->first();
        $this->send('PUT', "/visits/{$visit->id}/prescriptions", ['items' => [['drug' => 'Paracetamol', 'dose' => '500 mg', 'frequency' => 'Three times a day', 'duration' => '5 days']]]);
        $this->send('PUT', "/visits/{$visit->id}/orders", ['service_ids' => [$c['lab']->id, $c['scan']->id]]);
        $this->send('PATCH', "/visits/{$visit->id}", ['chief_complaint' => 'Fever', 'examination' => 'Clear chest', 'plan' => 'Rest', 'follow_up_days' => 7, 'sick_leave_days' => 2]);
        $c['finished'] = Visit::create($mine + ['branch_id' => $main->id, 'patient_id' => $c['patient2']->id, 'doctor_id' => $c['doctor2']->id, 'visit_date' => '2026-11-02', 'status' => 'open']);
        $this->send('PUT', "/visits/{$c['finished']->id}/services", ['items' => [['service_id' => $c['cons']->id, 'quantity' => 1]]]);
        $this->send('POST', "/visits/{$c['finished']->id}/finish");
        $c['visitDraft'] = Invoice::query()->where('visit_id', $c['finished']->id)->firstOrFail();
        while ($c['queue-patient']->refresh()->status !== 'inconsult') {
            $this->send('POST', "/queue/{$c['queue-patient']->id}/move");
        }

        // ── the laboratory and radiology ──
        $c['labRequest'] = Investigation::query()->where('kind', 'lab')->firstOrFail();
        $c['scanRequest'] = Investigation::query()->where('kind', 'rad')->firstOrFail();
        $this->send('POST', "/investigations/{$c['scanRequest']->id}/start");
        $this->send('POST', "/investigations/{$c['scanRequest']->id}/files", ['file' => $this->paper()]);
        $c['scanFile'] = $c['scanRequest']->files()->latest('id')->first();
        $this->send('POST', '/lab', ['patient_id' => $c['patient2']->id, 'service_id' => $c['lab']->id]);
        $done = $c['released'] = Investigation::query()->latest('id')->first();
        $this->send('PUT', "/investigations/{$done->id}", $this->resultForm($done));
        $this->send('POST', "/investigations/{$done->id}/release", $this->resultForm($done));
        $this->send('POST', '/lab', ['patient_id' => $c['patient']->id, 'service_id' => $c['lab']->id]);
        $c['spareRequest'] = Investigation::query()->latest('id')->first();

        // ── the cashier, invoices, payments ──
        \App\Services\JournalService::post($this->company->id, today(), 'Cash for the drawers', [['account' => '1000', 'debit' => 1000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 1000]], null,
            \App\Models\Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id'));
        $this->send('POST', '/cashier/shifts', ['opening_float' => 100]);
        $c['shift'] = CashierShift::query()->latest('id')->first();
        $c['draft'] = $this->invoiceOf($c['patient2'], [[$c['cons'], 1]], issue: false, extra: ['doctor_id' => $doctor->id]);
        $c['due'] = $this->invoiceOf($c['patient'], [[$c['laser'], 2], [$c['cons'], 1]], extra: ['doctor_id' => $doctor->id]);
        $c['unpaid'] = $this->invoiceOf($c['patient2'], [[$c['cons'], 1]]);
        $this->send('POST', "/invoices/{$c['due']->id}/payments", ['method' => 'cash', 'amount' => 1000]);
        $c['payment'] = Payment::query()->latest('id')->first();
        $c['paid'] = $this->invoiceOf($c['patient'], [[$c['cons'], 2]], extra: ['doctor_id' => $doctor->id]);
        $this->send('POST', "/invoices/{$c['paid']->id}/payments", ['method' => 'cash', 'amount' => 1000]);
        $this->send('POST', "/invoices/{$c['paid']->id}/credit-notes", ['lines' => [['invoice_line_id' => $c['paid']->lines()->first()->id, 'quantity' => 1]], 'reason' => 'Not given', 'settlement' => 'credit']);
        $c['creditNote'] = CreditNote::query()->latest('id')->first();
        $this->send('POST', "/patients/{$c['patient']->id}/advances", ['method' => 'cash', 'amount' => 300]);

        // a discount above the desk's limit waits for approval
        $desk = $c[UserRole::Receptionist->value];
        $this->actingAs($desk);
        $c['discounted'] = $this->invoiceOf($c['patient2'], [[$c['cons'], 1]], issue: false, extra: []);
        $this->send('PUT', "/invoices/{$c['discounted']->id}", $this->invoiceForm([[$c['cons'], 1]], ['discount_value' => 60, 'discount_reason' => 'Long stay']));
        $this->actingAs($owner);

        // a second drawer was closed short, which leaves an alert
        $this->actingAs($c[UserRole::Cashier->value]);
        $this->send('POST', '/cashier/shifts', ['opening_float' => 200]);
        $short = CashierShift::query()->latest('id')->first();
        $this->send('POST', "/cashier/shifts/{$short->id}/close", ['counts' => [['d' => 50, 'n' => 1]], 'notes' => 'Short']);
        $this->actingAs($owner);
        $c['alert'] = Alert::query()->latest('id')->first();

        // ── packages ──
        foreach (['package', 'package2'] as $as) {
            $this->send('POST', '/packages/sell', ['patient_id' => $c['patient']->id, 'package_id' => $c['template']->id, 'quantity' => 1]);
            $sold = Invoice::query()->latest('id')->first();
            $this->send('POST', "/invoices/{$sold->id}/issue");
            $this->send('POST', "/invoices/{$sold->id}/payments", ['method' => 'cash', 'amount' => $sold->refresh()->patient_share]);
            $c[$as] = PatientPackage::query()->latest('id')->first();
        }
        $this->send('POST', "/packages/{$c['package']->id}/sessions", ['performed_on' => '2026-11-02', 'doctor_id' => $doctor->id, 'notes' => 'First']);
        $c['packageSession'] = PackageSession::query()->latest('id')->first();
        $c['package2']->update(['expires_on' => '2026-10-01']);

        // ── claims: a draft, a sent one, an answered one with a part refused, a paid one ──
        $claimOf = function (int $count, bool $send = true) use (&$c) {
            $ids = [];
            for ($i = 0; $i < $count; $i++) {
                $ids[] = $this->invoiceOf($c['insured'], [[$c['laser'], 1]])->id;
            }
            $this->send('POST', '/claims', ['insurer_id' => $c['insurer']->id, 'invoice_ids' => $ids, 'reference' => 'B-1', 'notes' => 'October']);
            $claim = Claim::query()->latest('id')->first();
            $send && $this->send('POST', "/claims/{$claim->id}/submit", ['submitted_on' => '2026-11-02', 'reference' => 'S-1']);

            return $claim->refresh();
        };
        $c['claimable'] = $this->invoiceOf($c['insured'], [[$c['laser'], 1]]);
        $c['claimDraft'] = $claimOf(2, false);
        $c['claimSent'] = $claimOf(1);
        $c['claimAnswered'] = $claimOf(2);
        $this->send('POST', "/claims/{$c['claimAnswered']->id}/respond", $this->answerForm($c['claimAnswered'], [900, 0]));
        $c['claimPaid'] = $claimOf(1);
        $this->send('POST', "/claims/{$c['claimPaid']->id}/respond", $this->answerForm($c['claimPaid'], [900]));
        $this->send('POST', "/claims/{$c['claimPaid']->id}/pay", ['method' => 'transfer', 'reference' => 'T-1']);
        $c['claimPayment'] = ClaimPayment::query()->latest('id')->first();

        $c['claimRefused'] = $claimOf(1);
        $this->send('POST', "/claims/{$c['claimRefused']->id}/respond", $this->answerForm($c['claimRefused'], [0]));

        // ── doctors' pay ──
        $this->send('PUT', "/doctors/{$doctor->id}/contract", $this->doctorTermsForm());
        $this->send('POST', '/doctors/run', ['doctor_id' => $doctor->id]);
        $c['commission'] = CommissionStatement::query()->latest('id')->first();
        $this->send('POST', "/doctors/{$doctor->id}/pay", ['amount' => 50, 'paid_from' => 'bank', 'paid_on' => '2026-11-02', 'reference' => 'D-1']);
        $c['doctorPayment'] = DoctorPayment::query()->latest('id')->first();

        $other = $this->invoiceOf($c['patient2'], [[$c['cons'], 1]], extra: ['doctor_id' => $c['doctor2']->id]);
        $this->send('POST', "/invoices/{$other->id}/payments", ['method' => 'cash', 'amount' => 500]);
        $this->send('PUT', "/doctors/{$c['doctor2']->id}/contract", $this->doctorTermsForm());
        $this->send('POST', '/doctors/run', ['doctor_id' => $c['doctor2']->id]);
        $c['commission2'] = CommissionStatement::query()->where('user_id', $c['doctor2']->id)->firstOrFail();

        // somebody who owes 100: a refund came after she was paid
        $c['doctorOwes'] = $c[UserRole::Nurse->value];
        $taken = JournalService::post($id, '2026-11-02', 'Refund after she was paid', [['account' => '2010', 'debit' => 100, 'credit' => 0], ['account' => '5100', 'debit' => 0, 'credit' => 100]], null, $main->id);
        CommissionStatement::create($mine + ['branch_id' => $main->id, 'user_id' => $c['doctorOwes']->id, 'number' => 'CM-2026-10-00001', 'series_ym' => '2610', 'seq' => 1, 'period_end' => '2026-10-31', 'base_total' => -250, 'total' => -100, 'status' => 'accrued', 'journal_entry_id' => $taken->id]);

        // ── staff ──
        foreach (['employee' => 'Rasha Kamel', 'employee2' => 'Hany Ragab', 'left' => 'Walid Tawfik'] as $as => $name) {
            $this->send('POST', '/employees', $this->employeeForm($name));
            $c[$as] = Employee::query()->latest('id')->first();
        }
        $this->send('POST', "/employees/{$c['left']->id}/end", ['end_date' => '2026-06-30', 'end_reason' => 'Moved']);
        $this->send('POST', "/employees/{$c['employee']->id}/documents", ['file' => $this->paper(), 'type' => 'contract', 'name' => 'Contract', 'expires_on' => '2026-11-20']);
        $c['employeeDocument'] = $c['employee']->documents()->latest('id')->first();
        $this->send('PUT', '/attendance/mark', ['employee_id' => $c['employee']->id, 'date' => '2026-11-01', 'status' => 'present', 'late_minutes' => 10, 'overtime_hours' => 1, 'note' => 'Traffic']);
        foreach (['leave' => '2026-11-10', 'leave2' => '2026-11-17', 'leave3' => '2026-11-24'] as $as => $from) {
            $this->send('POST', '/leave', ['employee_id' => $c['employee']->id, 'type' => 'annual', 'starts_on' => $from, 'ends_on' => $from, 'reason' => 'Family']);
            $c[$as] = LeaveRequest::query()->latest('id')->first();
        }
        $this->send('POST', "/leave/{$c['leave3']->id}/approve", ['note' => 'Fine']);
        foreach (['payrollPosted' => '2026-08', 'payrollPaid' => '2026-09', 'payroll' => '2026-10'] as $as => $month) {
            $this->send('POST', '/payroll', ['month' => $month]);
            $c[$as] = PayrollRun::query()->latest('id')->first();
            $as !== 'payroll' && $this->send('POST', "/payroll/{$c[$as]->id}/post");
        }
        $this->send('POST', "/payroll/{$c['payrollPaid']->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02', 'reference' => 'P-1', 'line_ids' => [$c['payrollPaid']->lines()->first()->id]]);
        $c['payrollPayment'] = PayrollPayment::query()->latest('id')->first();

        // ── assets ──
        $this->send('POST', '/assets', $this->assetForm('Ultrasound'));
        $c['asset'] = FixedAsset::query()->latest('id')->first();
        $this->send('POST', '/assets', $this->loanAssetForm('Chairs'));
        $c['loanAsset'] = FixedAsset::query()->latest('id')->first();
        [$c['installment'], $c['installment2']] = LoanInstallment::query()->orderBy('id')->take(2)->get()->all();
        $this->send('POST', "/loan-installments/{$c['installment']->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02']);
        $this->send('POST', '/assets', $this->creditAssetForm('Monitor', $supplier->id));
        $this->send('POST', '/assets/depreciation', ['month' => '2026-09']);
        $c['depreciation'] = DepreciationRun::query()->latest('id')->first();
        $this->send('POST', '/assets', $this->assetForm('Printer', ['purchase_date' => '2026-11-01', 'start_month' => '2026-12']));
        $c['newAsset'] = FixedAsset::query()->latest('id')->first();

        // ── expenses, bills, tax ──
        $this->send('POST', '/expenses', $this->expenseForm());
        $c['expense'] = Expense::query()->latest('id')->first();
        foreach (['bill', 'billUnpaid'] as $as) {
            $this->send('POST', '/bills', $this->billForm());
            $c[$as] = SupplierBill::query()->latest('id')->first();
        }
        $this->send('POST', "/bills/{$c['bill']->id}/pay", ['amount' => 100, 'paid_from' => 'bank', 'paid_on' => '2026-11-02', 'reference' => 'C-1']);
        $c['billPayment'] = SupplierPayment::query()->latest('id')->first();
        $vat = JournalService::post($id, '2026-10-05', 'October sales', [['account' => '1010', 'debit' => 11400, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 10000], ['account' => '2100', 'debit' => 0, 'credit' => 1400]], null, $main->id);
        $c['manualEntry'] = JournalEntry::query()->findOrFail($vat->id);
        $this->send('POST', '/tax/payments', $this->taxPaymentForm(400));
        $c['taxPayment'] = TaxPayment::query()->latest('id')->first();
        $this->send('POST', '/tax/file', ['month' => '2026-09']);
        foreach (['movement', 'movementVoided'] as $as) {
            $this->send('POST', '/money', $this->movementForm());
            $c[$as] = MoneyMovement::query()->latest('id')->first();
        }
        $this->send('POST', "/money/{$c['movementVoided']->id}/void", ['reason' => 'Entered twice']);

        // ── statements, adjustments, closed months ──
        $this->send('POST', '/statements/issue', ['from' => '2026-10-01', 'to' => '2026-10-31', 'compare' => true]);
        $c['issue'] = StatementIssue::query()->latest('id')->first();
        $this->actingAs($c[UserRole::Accountant->value]);
        foreach (['adjustment', 'adjustment2'] as $as) {
            $this->send('POST', '/auditor/closing', $this->adjustmentForm());
            $c[$as] = AdjustmentEntry::query()->latest('id')->first();
        }
        $c['adjustmentFile'] = \App\Models\AdjustmentAttachment::query()->latest('id')->first();
        $this->actingAs($c[UserRole::Auditor->value]);
        $this->send('POST', '/month-end/close', ['month' => '2026-01', 'acknowledge' => true]);
        $this->actingAs($owner);

        // ── other clinics, for what can be done once only ──
        $c['super'] = $c[UserRole::SuperAdmin->value];
        foreach (['fresh' => 'New Clinic', 'opened' => 'Opened Clinic', 'yearOpen' => 'Year Clinic', 'yearClosed' => 'Old Clinic'] as $as => $name) {
            $other = $this->makeCompany(['name' => $name, 'name_ar' => null, 'currency' => 'EGP', 'max_users' => 5, 'price_per_user' => 100, 'subscription_ends_at' => '2027-12-31']);
            $boss = $this->makeUser(UserRole::Owner, $other, ['name' => "Owner of {$name}", 'email' => "{$as}@clinic.test"]);
            $c[$as] = $other;
            $c["{$as}Owner"] = $boss;
            $this->actingAs($boss);
            $its = Branch::query()->firstOrFail();
            if ($as === 'opened') {
                $this->send('POST', '/opening-balances', ['as_of' => '2026-11-01', 'cash' => [['branch_id' => $its->id, 'amount' => 1000]], 'bank' => 2000]);
                $c['openedBalance'] = OpeningBalance::query()->latest('id')->first();
            }
            if (str_starts_with($as, 'year')) {
                JournalService::post($other->id, '2025-03-10', 'Sales', [['account' => '1010', 'debit' => 3000, 'credit' => 0], ['account' => '4010', 'debit' => 0, 'credit' => 3000]], null, $its->id);
                foreach (range(1, 11) as $month) {
                    AccountingPeriod::withoutGlobalScopes()->create(['company_id' => $other->id, 'year' => 2025, 'month' => $month, 'status' => 'closed', 'closed_at' => now(), 'closed_by' => $boss->id]);
                }
                $as === 'yearClosed' && PeriodClosing::closeYear($boss, 2025);
            }
        }
        $c['fresh']->update(['setup_completed_at' => null]);
        $this->actingAs($owner);
    }

    // ── the forms ───────────────────────────────────────────────────────

    /**
     * One correct request for every address that writes: route name => [who, address, body]. "who" is null for a guest.
     * The address of a list ("lab.store") may be sent with the same body more than once: nothing here is saved for good.
     *
     * @return array<string, array{0: ?User, 1: string, 2: array}>
     */
    protected function forms(): array
    {
        $c = $this->c;
        $o = $c['owner'];
        $auditor = $c[UserRole::Auditor->value];
        $why = ['reason' => 'Entered by mistake'];
        $token = Password::broker()->createToken($c['idle']);
        $week = Schedule::defaults();
        $doctorPart = ['doctor' => ['specialty' => 'Cardiology', 'specialty_ar' => 'القلب', 'color' => 'c2', 'slot_minutes' => 30, 'schedule' => $week]];
        $person = ['name' => 'Salma Adel', 'role' => 'doctor', 'branch_id' => $c['branch']->id, 'language' => 'en', 'phone' => '0100', 'sees_patients' => true, 'password' => 'Strong#Pass1', 'password_confirmation' => 'Strong#Pass1', 'permissions' => null] + $doctorPart;
        $accounting = ['vat_rate' => 14, 'wht_sales' => 1, 'wht_purchases' => 1,
            'discount_limit_staff' => 10, 'discount_limit_manager' => 50, 'refund_limit_staff' => 500, 'packages_need_payment' => true, 'extra_currencies' => ['USD']];
        $branch = ['name' => 'Zamalek', 'name_ar' => 'الزمالك', 'code' => 'ZAM', 'address' => 'Hassan Sabry', 'phone' => '0227350000'];
        $organization = ['name' => 'Smile Dental', 'name_ar' => 'سمايل', 'currency' => 'EGP', 'clinic_type' => 'dental', 'features' => ['lab' => true, 'insurance' => true], 'max_users' => 5, 'price_per_user' => 150,
            'subscription_ends_at' => '2027-06-30', 'owner_name' => 'Dr. Dina', 'owner_email' => 'dina@smile.test', 'owner_password' => 'Strong#Pass1', 'owner_password_confirmation' => 'Strong#Pass1'];
        $answer = $c['claimAnswered']->lines()->orderBy('sort')->pluck('id')->all();

        $csv = "Name,Arabic name,Gender,Phone\nImported Person,,F,01009998887\n";
        $this->actingAs($o);
        $kept = $this->post('/imports/patients/preview', ['file' => $this->sheet($csv)]);
        preg_match('/token=([a-f0-9]{32})/', (string) $kept->headers->get('Location'), $kept);

        return [
            // sign in
            'guest.locale' => [null, '/locale', ['locale' => 'ar']],
            'POST login' => [null, '/login', ['email' => $c['idle']->email, 'password' => 'password', 'remember' => true, 'locale' => 'en']],
            'password.email' => [null, '/forgot-password', ['email' => $c['idle']->email, 'locale' => 'en']],
            'password.store' => [null, '/reset-password', ['token' => $token, 'email' => $c['idle']->email, 'password' => 'Fresh#Pass99x', 'password_confirmation' => 'Fresh#Pass99x']],
            'verification.verify-code' => [null, '/verify-email', ['email' => $c['idle']->email, 'code' => '123456', 'locale' => 'en']],
            'verification.resend' => [null, '/verify-email/resend', ['email' => $c['idle']->email, 'locale' => 'en']],
            'password.update' => [$o, '/password', ['current_password' => 'password', 'password' => 'Fresh#Pass99x', 'password_confirmation' => 'Fresh#Pass99x']],
            'logout' => [$o, '/logout', []],
            'preferences' => [$o, '/preferences', ['language' => 'ar', 'theme' => 'dark']],
            'branch.switch' => [$o, '/branch', ['branch_id' => $c['branch2']->id]],

            // people
            'users.store' => [$o, '/users', ['email' => 'salma@clinic.test'] + $person],
            'users.update' => [$o, "/users/{$c['doctor2']->id}", $person],
            'users.leaves.store' => [$o, "/users/{$c['doctor']->id}/leaves", ['starts_on' => '2026-12-27', 'ends_on' => '2026-12-28', 'reason' => 'Trip']],
            'users.leaves.destroy' => [$o, "/users/{$c['doctor']->id}/leaves/{$c['doctorLeave']->id}", []],
            'users.toggle-active' => [$o, "/users/{$c['idle']->id}/toggle-active", []],
            'users.resend' => [$o, "/users/{$c['idle']->id}/resend-invitation", []],

            // patients
            'patients.store' => [$o, '/patients', ['payer_type' => 'insurance', 'insurer_id' => $c['insurer']->id, 'member_number' => 'M-7', 'card_expiry' => '2027-01-01'] + $this->patientForm('Hoda Ali', 'هدى علي', '01119998887')],
            'patients.update' => [$o, "/patients/{$c['patient']->id}", array_diff_key($this->patientForm('Sara Adel', 'سارة عادل', '01001234567'), ['payer_type' => 1, 'insurer_id' => 1, 'member_number' => 1, 'card_expiry' => 1])],
            'patients.payer' => [$o, "/patients/{$c['patient']->id}/payer", ['payer_type' => 'insurance', 'insurer_id' => $c['insurer']->id, 'member_number' => 'M-9', 'card_expiry' => '2027-01-01', 'starts_on' => '2026-11-02', 'note' => 'New card', 'correction' => false]],
            'patients.documents.store' => [$o, "/patients/{$c['patient']->id}/documents", ['file' => $this->paper()]],
            'patients.documents.destroy' => [$o, "/patients/{$c['patient']->id}/documents/{$c['patientDocument']->id}", []],

            // appointments and the queue
            'appointments.store' => [$o, '/appointments', $this->appointmentForm($c['patient2']->id, $c['doctor']->id, '14:00') + ['waiting_id' => $c['waiting']->id]],
            'appointments.update' => [$o, "/appointments/{$c['appointment-patient2']->id}", $this->appointmentForm($c['patient2']->id, $c['doctor']->id, '15:00')],
            'appointments.waiting.store' => [$o, '/appointments/waiting', ['patient_id' => $c['patient']->id, 'doctor_id' => $c['doctor2']->id, 'note' => 'Evening']],
            'appointments.waiting.destroy' => [$o, "/appointments/waiting/{$c['waiting']->id}", []],
            'appointments.cancel' => [$o, "/appointments/{$c['appointment-patient2']->id}/cancel", ['reason' => 'Travelling']],
            'appointments.noshow' => [$o, "/appointments/{$c['appointment-patient']->id}/noshow", []],
            'appointments.called' => [$o, "/appointments/{$c['appointment-insured']->id}/called", []],
            'queue.checkin' => [$o, '/queue/checkin', ['patient_id' => $c['patient2']->id, 'doctor_id' => $c['doctor']->id, 'service_id' => $c['cons']->id]],
            'queue.move' => [$o, "/queue/{$c['queue-insured']->id}/move", ['from' => $c['queue-insured']->fresh()->status]],
            'queue.leave' => [$o, "/queue/{$c['queue-insured']->id}/leave", []],

            // visits
            'visits.open' => [$o, "/queue/{$c['queue-insured']->id}/visit", []],
            'visits.update' => [$o, "/visits/{$c['visit']->id}", ['chief_complaint' => 'Cough', 'examination' => 'Clear', 'plan' => 'Rest', 'follow_up_days' => 14, 'sick_leave_days' => 1]],
            'visits.vitals' => [$o, "/visits/{$c['visit']->id}/vitals", $this->vitalsForm()],
            'visits.diagnoses.store' => [$o, "/visits/{$c['visit']->id}/diagnoses", ['name' => 'Migraine', 'code' => 'G43']],
            'visits.diagnoses.destroy' => [$o, "/visits/{$c['visit']->id}/diagnoses/{$c['diagnosis']->id}", []],
            'visits.prescriptions' => [$o, "/visits/{$c['visit']->id}/prescriptions", ['items' => [['drug' => 'Ibuprofen', 'dose' => '400 mg', 'frequency' => 'Twice', 'duration' => '3 days']]]],
            'visits.services' => [$o, "/visits/{$c['visit']->id}/services", ['items' => [['service_id' => $c['cons']->id, 'quantity' => 1]]]],
            'visits.orders' => [$o, "/visits/{$c['visit']->id}/orders", ['service_ids' => [$c['lab']->id, $c['scan']->id]]],
            'visits.printed' => [$o, "/visits/{$c['visit']->id}/prescription/printed", []],
            'visits.finish' => [$o, "/visits/{$c['visit']->id}/finish", []],
            'visits.reopen' => [$o, "/visits/{$c['finished']->id}/reopen", []],

            // the laboratory and radiology
            'lab.store' => [$o, '/lab', ['patient_id' => $c['patient2']->id, 'service_id' => $c['lab']->id]],
            'radiology.store' => [$o, '/radiology', ['patient_id' => $c['patient2']->id, 'service_id' => $c['scan']->id]],
            'lab.tests.save' => [$o, "/lab/tests/{$c['lab']->id}", ['fields' => [['name' => 'WBC', 'name_ar' => 'الكرات البيضاء', 'unit' => 'K/uL', 'ref_low' => 4, 'ref_high' => 11]]]],
            'investigations.save' => [$o, "/investigations/{$c['labRequest']->id}", $this->resultForm($c['labRequest'])],
            'investigations.start' => [$o, "/investigations/{$c['labRequest']->id}/start", []],
            'investigations.release' => [$o, "/investigations/{$c['labRequest']->id}/release", $this->resultForm($c['labRequest'])],
            'investigations.reopen' => [$o, "/investigations/{$c['released']->id}/reopen", []],
            'investigations.destroy' => [$o, "/investigations/{$c['spareRequest']->id}", []],
            'investigations.files.store' => [$o, "/investigations/{$c['scanRequest']->id}/files", ['file' => $this->paper()]],
            'investigations.files.destroy' => [$o, "/investigations/{$c['scanRequest']->id}/files/{$c['scanFile']->id}", []],

            // the cashier and invoices
            'cashier.open' => [$c[UserRole::Cashier->value], '/cashier/shifts', ['opening_float' => 100]],
            'cashier.close' => [$o, "/cashier/shifts/{$c['shift']->id}/close", ['counts' => [['d' => 200, 'n' => 5]], 'counted_cash' => null, 'notes' => 'Done']],
            'alerts.acknowledge' => [$o, "/alerts/{$c['alert']->id}/acknowledge", []],
            'invoices.store' => [$o, '/invoices', ['patient_id' => $c['patient']->id, 'doctor_id' => $c['doctor']->id, 'invoice_date' => '2026-11-02']],
            'invoices.update' => [$o, "/invoices/{$c['draft']->id}", $this->invoiceForm([[$c['cons'], 1]], ['notes' => 'Thanks', 'wht_rate' => 0, 'currency' => 'EGP', 'exchange_rate' => 1, 'invoice_date' => '2026-11-02'])],
            'invoices.refresh' => [$o, "/invoices/{$c['visitDraft']->id}/refresh", []],
            'invoices.issue' => [$o, "/invoices/{$c['draft']->id}/issue", []],
            'invoices.draft' => [$o, "/invoices/{$c['unpaid']->id}/draft", []],
            'invoices.cancel' => [$o, "/invoices/{$c['unpaid']->id}/cancel", $why],
            'invoices.approve' => [$o, "/invoices/{$c['discounted']->id}/approve-discount", []],
            'invoices.destroy' => [$o, "/invoices/{$c['draft']->id}", []],
            'payments.collect' => [$o, "/invoices/{$c['due']->id}/payments", ['method' => 'card', 'amount' => 100, 'credit_amount' => 50, 'currency' => 'EGP', 'exchange_rate' => 1, 'reference' => 'V-1']],
            'payments.advance' => [$o, "/patients/{$c['patient']->id}/advances", ['method' => 'cash', 'amount' => 100, 'currency' => 'EGP', 'exchange_rate' => 1, 'reference' => 'A-1']],
            'payments.refund' => [$o, "/patients/{$c['patient']->id}/credit-refunds", ['method' => 'cash', 'amount' => 50, 'reference' => 'R-1']],
            'payments.void' => [$o, "/payments/{$c['payment']->id}/void", $why],
            'credit-notes.store' => [$o, "/invoices/{$c['due']->id}/credit-notes", ['lines' => [['invoice_line_id' => $c['due']->lines()->first()->id, 'quantity' => 1]], 'reason' => 'Not given', 'settlement' => 'credit']],

            // packages
            'packages.sell' => [$o, '/packages/sell', ['patient_id' => $c['patient2']->id, 'package_id' => $c['template']->id, 'quantity' => 1]],
            'packages.session' => [$o, "/packages/{$c['package']->id}/sessions", ['performed_on' => '2026-11-02', 'doctor_id' => $c['doctor']->id, 'notes' => 'Second']],
            'packages.cancel' => [$o, "/packages/{$c['package']->id}/cancel", $why],
            'packages.expire' => [$o, "/packages/{$c['package2']->id}/expire", []],
            'packages.void' => [$o, "/package-sessions/{$c['packageSession']->id}/void", $why],
            'packages.templates.store' => [$o, '/package-templates', $this->templateForm('Laser — 3 sessions')],
            'packages.templates.update' => [$o, "/package-templates/{$c['template']->id}", $this->templateForm('Laser — six')],

            // claims, insurers, services
            'claims.store' => [$o, '/claims', ['insurer_id' => $c['insurer']->id, 'invoice_ids' => [$c['claimable']->id], 'reference' => 'B-9', 'notes' => 'November']],
            'claims.add' => [$o, "/claims/{$c['claimDraft']->id}/add", ['invoice_ids' => [$c['claimable']->id]]],
            'claims.remove' => [$o, "/claims/{$c['claimDraft']->id}/remove", ['invoice_id' => $c['claimDraft']->lines()->first()->invoice_id]],
            'claims.destroy' => [$o, "/claims/{$c['claimDraft']->id}", []],
            'claims.submit' => [$o, "/claims/{$c['claimDraft']->id}/submit", ['submitted_on' => '2026-11-02', 'reference' => 'S-9']],
            'claims.pending' => [$o, "/claims/{$c['claimSent']->id}/pending", []],
            'claims.respond' => [$o, "/claims/{$c['claimSent']->id}/respond", $this->answerForm($c['claimSent'], [900])],
            'claims.resubmit' => [$o, "/claims/{$c['claimRefused']->id}/resubmit", []],
            'claims.release' => [$o, "/claims/{$c['claimAnswered']->id}/release", ['claim_invoice_id' => $answer[1]]],
            'claims.pay' => [$o, "/claims/{$c['claimAnswered']->id}/pay", ['method' => 'transfer', 'gross' => 500, 'withheld' => 5, 'reference' => 'T-9', 'received_on' => '2026-11-02']],
            'claims.writeoff' => [$o, "/claims/{$c['claimAnswered']->id}/writeoff", ['claim_invoice_id' => $answer[1], 'amount' => 10, 'reason' => 'Refused for good']],
            'claims.void' => [$o, "/claim-payments/{$c['claimPayment']->id}/void", $why],
            'insurers.store' => [$o, '/insurers', $this->insurerForm('Delta Health')],
            'insurers.update' => [$o, "/insurers/{$c['insurer']->id}", $this->insurerForm('MedNet')],
            'insurers.toggle' => [$o, "/insurers/{$c['insurer']->id}/toggle-active", []],
            'contracts.store' => [$o, "/insurers/{$c['insurer']->id}/contracts", ['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31'] + $this->contractForm()],
            'contracts.update' => [$o, "/contracts/{$c['contract']->id}", $this->contractForm()],
            'services.store' => [$o, '/services', $this->serviceForm('ECG')],
            'services.update' => [$o, "/services/{$c['cons']->id}", ['category' => 'cons'] + $this->serviceForm('General consultation')],
            'services.toggle' => [$o, "/services/{$c['cons']->id}/toggle-active", []],

            // doctors' pay
            'doctors.run' => [$o, '/doctors/run', ['doctor_id' => null]],
            'doctors.contract' => [$o, "/doctors/{$c['doctor2']->id}/contract", $this->doctorTermsForm()],
            'doctors.pay' => [$o, "/doctors/{$c['doctor']->id}/pay", ['amount' => 20, 'paid_from' => 'bank', 'paid_on' => '2026-11-02', 'reference' => 'D-2']],
            'doctors.receive' => [$o, "/doctors/{$c['doctorOwes']->id}/receive", ['amount' => 20, 'received_in' => 'bank', 'received_on' => '2026-11-02', 'reference' => 'D-3']],
            'commissions.cancel' => [$o, "/commissions/{$c['commission2']->id}/cancel", $why],
            'doctors.payments.void' => [$o, "/doctor-payments/{$c['doctorPayment']->id}/void", $why],

            // staff and payroll
            'employees.store' => [$o, '/employees', $this->employeeForm('Mina Gerges')],
            'employees.update' => [$o, "/employees/{$c['employee']->id}", $this->employeeForm('Rasha Kamel')],
            'employees.end' => [$o, "/employees/{$c['employee2']->id}/end", ['end_date' => '2026-11-01', 'end_reason' => 'Moved']],
            'employees.reactivate' => [$o, "/employees/{$c['left']->id}/reactivate", ['back_on' => '2026-10-01']],
            'employees.documents.store' => [$o, "/employees/{$c['employee']->id}/documents", ['file' => $this->paper(), 'type' => 'contract', 'name' => 'Contract', 'expires_on' => '2027-01-01']],
            'employees.documents.destroy' => [$o, "/employees/{$c['employee']->id}/documents/{$c['employeeDocument']->id}", []],
            'attendance.mark' => [$o, '/attendance/mark', ['employee_id' => $c['employee2']->id, 'date' => '2026-11-01', 'status' => 'present', 'late_minutes' => 5, 'overtime_hours' => 1, 'note' => 'Rain']],
            'attendance.rules' => [$o, '/attendance/rules', ['weekly_off' => [5], 'holidays' => [['date' => '2027-01-07', 'name' => 'Christmas']], 'annual_days' => 21, 'casual_days' => 6]],
            'leave.store' => [$o, '/leave', ['employee_id' => $c['employee2']->id, 'type' => 'annual', 'starts_on' => '2026-11-08', 'ends_on' => '2026-11-09', 'reason' => 'Trip', 'approve_now' => false]],
            'leave.approve' => [$o, "/leave/{$c['leave']->id}/approve", ['note' => 'Fine']],
            'leave.decline' => [$o, "/leave/{$c['leave2']->id}/decline", ['note' => 'Busy week']],
            'leave.cancel' => [$o, "/leave/{$c['leave3']->id}/cancel", []],
            'payroll.store' => [$o, '/payroll', ['month' => '2026-07']],
            'payroll.rules' => [$o, '/payroll/rules', ['employee_percent' => 11, 'employer_percent' => 18.75, 'divisor' => 30, 'hours_per_day' => 8, 'overtime_multiplier' => 1.5, 'deduct_late' => true]],
            'payroll.lines.update' => [$o, "/payroll/{$c['payroll']->id}/lines/{$c['payroll']->lines()->first()->id}", ['bonus' => 100, 'other_deduction' => 10, 'income_tax' => 50, 'note' => 'Eid', 'excluded' => false]],
            'payroll.recalculate' => [$o, "/payroll/{$c['payroll']->id}/recalculate", []],
            'payroll.post' => [$o, "/payroll/{$c['payroll']->id}/post", []],
            'payroll.cancel' => [$o, "/payroll/{$c['payrollPosted']->id}/cancel", $why],
            'payroll.pay' => [$o, "/payroll/{$c['payrollPosted']->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02', 'reference' => 'P-2', 'line_ids' => [$c['payrollPosted']->lines()->first()->id]]],
            'payroll.payments.void' => [$o, "/payroll-payments/{$c['payrollPayment']->id}/void", $why],

            // assets
            'assets.store' => [$o, '/assets', $this->creditAssetForm('Scanner', $c['supplier']->id)],
            'assets.update' => [$o, "/assets/{$c['newAsset']->id}", $this->assetForm('Printer', ['purchase_date' => '2026-11-01', 'start_month' => '2026-12'])],
            'assets.cancel' => [$o, "/assets/{$c['newAsset']->id}/cancel", $why],
            'assets.dispose' => [$o, "/assets/{$c['asset']->id}/dispose", ['method' => 'sold', 'date' => '2026-11-02', 'proceeds' => 5000, 'proceeds_to' => 'bank', 'note' => 'Sold']],
            'assets.run' => [$o, '/assets/depreciation', ['month' => '2026-10']],
            'assets.run.cancel' => [$o, "/assets/depreciation/{$c['depreciation']->id}/cancel", $why],
            'loans.pay' => [$o, "/loan-installments/{$c['installment2']->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02']],
            'loans.void' => [$o, "/loan-installments/{$c['installment']->id}/void", $why],

            // expenses, bills, tax
            'expenses.store' => [$o, '/expenses', $this->expenseForm()],
            'expenses.void' => [$o, "/expenses/{$c['expense']->id}/void", $why],
            'expenses.categories.store' => [$o, '/expense-categories', ['name' => 'Internet', 'name_ar' => 'إنترنت', 'account_code' => '5300']],
            'bills.store' => [$o, '/bills', $this->billForm()],
            'bills.pay' => [$o, "/bills/{$c['bill']->id}/pay", ['amount' => 50, 'paid_from' => 'bank', 'paid_on' => '2026-11-02', 'reference' => 'C-2']],
            'bills.cancel' => [$o, "/bills/{$c['billUnpaid']->id}/cancel", $why],
            'bills.payments.void' => [$o, "/bill-payments/{$c['billPayment']->id}/void", $why],
            'suppliers.store' => [$o, '/suppliers', ['name' => 'Nile Supplies', 'name_ar' => 'النيل', 'phone' => '0100', 'tax_number' => '99']],
            'suppliers.update' => [$o, "/suppliers/{$c['supplier']->id}", ['name' => 'MediSupply Egypt', 'name_ar' => 'ميدي سبلاي', 'phone' => '0101', 'tax_number' => '123-457']],
            'money.store' => [$o, '/money', $this->movementForm()],
            'money.void' => [$o, "/money/{$c['movement']->id}/void", $why],
            'tax.file' => [$o, '/tax/file', ['month' => '2026-10']],
            'tax.reopen' => [$o, '/tax/reopen', ['month' => '2026-09'] + $why],
            'tax.pay' => [$o, '/tax/payments', $this->taxPaymentForm(100)],
            'tax.payments.void' => [$o, "/tax/payments/{$c['taxPayment']->id}/void", $why],

            // the books
            'statements.issue.store' => [$o, '/statements/issue', ['from' => '2026-09-01', 'to' => '2026-09-30', 'branch_id' => $c['branch']->id, 'compare' => true]],
            'auditor.reverse' => [$o, "/auditor/journal/{$c['manualEntry']->id}/reverse", $why],
            'monthend.close' => [$auditor, '/month-end/close', ['month' => '2026-02', 'acknowledge' => true]],
            'monthend.reopen' => [$auditor, '/month-end/reopen', ['month' => '2026-01'] + $why],
            'monthend.year.close' => [$c['yearOpenOwner'], '/month-end/year/close', ['year' => 2025]],
            'monthend.year.reopen' => [$c['yearClosedOwner'], '/month-end/year/reopen', ['year' => 2025] + $why],
            'closing.store' => [$c[UserRole::Accountant->value], '/auditor/closing', $this->adjustmentForm() + ['branch_id' => $c['branch']->id]],
            'closing.approve' => [$auditor, "/auditor/closing/adjustments/{$c['adjustment']->id}/approve", []],
            'closing.reject' => [$auditor, "/auditor/closing/adjustments/{$c['adjustment2']->id}/reject", ['note' => 'Wrong month']],
            'opening.store' => [$c['freshOwner'], '/opening-balances', ['as_of' => '2026-11-01', 'cash' => [['branch_id' => Branch::withoutGlobalScopes()->where('company_id', $c['fresh']->id)->value('id'), 'amount' => 1000]], 'bank' => 2000, 'stock' => 500, 'equipment' => [['name' => 'Chair', 'group' => 'furniture', 'cost' => 1000, 'accumulated' => 400]]]],
            'opening.clear' => [$c['openedOwner'], "/opening-balances/{$c['openedBalance']->id}/clear", $why],
            'imports.preview' => [$o, '/imports/patients/preview', ['file' => $this->sheet($csv)]],
            'imports.commit' => [$o, '/imports/patients/commit', ['token' => $kept[1] ?? '']],

            // settings and set-up
            'settings.organization' => [$o, '/settings/organization', ['name' => 'Nile Clinics', 'name_ar' => 'عيادات النيل', 'commercial_register' => '1', 'tax_number' => '2', 'phone' => '0100', 'email' => 'info@nile.test']],
            'settings.accounting' => [$o, '/settings/accounting', ['currency' => 'EGP'] + $accounting],
            'settings.branches.store' => [$o, '/settings/branches', $branch],
            'settings.branches.update' => [$o, "/settings/branches/{$c['branch2']->id}", $branch],
            'settings.branches.toggle' => [$o, "/settings/branches/{$c['branch2']->id}/toggle-active", []],
            'setup.save' => [$c['freshOwner'], '/setup/step/1', ['name' => 'New Clinic', 'name_ar' => 'عيادة', 'clinic_type' => 'dental', 'country' => 'EG', 'currency' => 'EGP', 'default_language' => 'ar']],
            'setup.save 2' => [$c['super'], '/setup/step/2', ['company' => $c['fresh']->id, 'features' => ['lab' => true, 'insurance' => false]]],
            'setup.save 3' => [$c['freshOwner'], '/setup/step/3', $accounting],

            // the platform owner
            'organization.exit' => [$o, '/exit-organization', []],
            'platform.organizations.store' => [$c['super'], '/platform/organizations', $organization + ['branch_name' => 'Main', 'branch_name_ar' => 'الرئيسي']],
            'platform.organizations.update' => [$c['super'], "/platform/organizations/{$c['fresh']->id}", $organization],
            'platform.organizations.destroy' => [$c['super'], "/platform/organizations/{$c['fresh']->id}", ['confirm_name' => 'New Clinic']],
            'platform.organizations.enter' => [$c['super'], "/platform/organizations/{$c['fresh']->id}/enter", []],
            'platform.organizations.toggle-active' => [$c['super'], "/platform/organizations/{$c['fresh']->id}/toggle-active", []],
            'platform.subscriptions.update' => [$c['super'], "/platform/subscriptions/{$c['fresh']->id}", ['max_users' => 9, 'price_per_user' => 90, 'subscription_ends_at' => '2027-03-31']],
        ];
    }

    /** Every address that writes, by the name used in forms(): "POST login" for the one without a name. */
    protected function writeRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            $verb = array_values(array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']))[0] ?? null;
            if ($verb && $route->getName() !== 'storage.local.upload') {      // of the framework, for signed links the app never makes
                $out[$route->getName() ?? "{$verb} {$route->uri()}"] = $verb;
            }
        }

        return $out;
    }

    /** The verb of a form of the list ("setup.save 2" is another form of "setup.save"). */
    protected function verbOf(string $form): string
    {
        $verbs = $this->writeRoutes();

        return $verbs[$form] ?? $verbs[explode(' ', $form)[0]];
    }

    /** Send as the signed-in person; the form has to be accepted. */
    protected function send(string $verb, string $url, array $body = []): void
    {
        Cache::flush();
        $r = $this->call($verb, $url, $body, [], $this->filesIn($body));
        $errors = session('errors')?->getMessages() ?? [];
        $flash = session('error');
        session()->forget(['errors', 'error']);
        $this->assertTrue($r->getStatusCode() < 400 && $errors === [] && $flash === null, "{$verb} {$url} was refused while the clinic was filled: ".$r->getStatusCode().' '.json_encode([$errors, $flash], JSON_UNESCAPED_UNICODE).' '.($r->exception?->getMessage() ?? ''));
    }

    private function filesIn(array $body): array
    {
        return array_filter($body, fn ($v) => $v instanceof UploadedFile || (is_array($v) && ($v[0] ?? null) instanceof UploadedFile));
    }

    // ── what the forms hold ─────────────────────────────────────────────

    protected function paper(): UploadedFile
    {
        return UploadedFile::fake()->image('paper.png', 20, 20);
    }

    private function sheet(string $csv): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('patients.csv', $csv);
    }

    private function savedPatient(string $name, string $ar, string $phone, array $over = []): Patient
    {
        $this->send('POST', '/patients', $over + $this->patientForm($name, $ar, $phone));

        return Patient::query()->latest('id')->firstOrFail();
    }

    private function patientForm(string $name, string $ar, string $phone): array
    {
        return ['name' => $name, 'name_ar' => $ar, 'gender' => 'F', 'date_of_birth' => '1990-05-01', 'phone' => $phone, 'email' => 'person@example.test', 'national_id' => '2900501'.substr($phone, -6), 'source' => 'walkin', 'address' => 'Road 9',
            'payer_type' => 'cash', 'insurer_id' => null, 'member_number' => null, 'card_expiry' => null, 'blood_group' => 'O+', 'allergies' => 'Penicillin', 'no_known_allergies' => false, 'chronic_conditions' => 'Diabetes', 'surgeries' => 'None', 'family_history' => 'None', 'emergency_contact' => 'Ali', 'emergency_details' => 'Brother'];
    }

    private function appointmentForm(int $patient, int $doctor, string $time): array
    {
        return ['patient_id' => $patient, 'doctor_id' => $doctor, 'service_id' => $this->c['cons']->id, 'branch_id' => $this->c['branch']->id, 'date' => '2026-11-03', 'time' => $time, 'duration_minutes' => 20, 'notes' => 'First visit', 'reminder' => true];
    }

    private function vitalsForm(): array
    {
        return ['bp_systolic' => 120, 'bp_diastolic' => 80, 'pulse' => 70, 'temperature' => 37.2, 'spo2' => 98, 'weight' => 70.5, 'height' => 170];
    }

    private function resultForm(Investigation $request): array
    {
        return ['values' => $request->results()->pluck('id')->mapWithKeys(fn ($id) => [$id => '13.5'])->all(), 'comment' => 'Normal', 'findings' => 'Clear', 'impression' => 'Normal', 'external' => false, 'supplier_id' => null, 'external_cost' => null, 'external_ref' => null];
    }

    private function invoiceForm(array $services, array $over = []): array
    {
        return array_merge(['lines' => array_map(fn ($s) => ['service_id' => $s[0]->id, 'quantity' => $s[1], 'covered' => true, 'approval_number' => null], $services), 'discount_type' => 'percent', 'discount_value' => 0, 'discount_reason' => null, 'notes' => null], $over);
    }

    private function invoiceOf(Patient $patient, array $services, bool $issue = true, array $extra = []): Invoice
    {
        $this->send('POST', '/invoices', ['patient_id' => $patient->id] + $extra);
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $this->send('PUT', "/invoices/{$invoice->id}", $this->invoiceForm($services));
        $issue && $this->send('POST', "/invoices/{$invoice->id}/issue");

        return $invoice->refresh();
    }

    private function answerForm(Claim $claim, array $approved): array
    {
        return ['answers' => $claim->lines()->orderBy('sort')->pluck('id')->map(fn ($id, $i) => ['claim_invoice_id' => $id, 'approved' => $approved[$i], 'reason' => 'Contract price'])->all()];
    }

    private function templateForm(string $name): array
    {
        return ['name' => $name, 'name_ar' => 'باقة ليزر', 'service_id' => $this->c['laser']->id, 'sessions' => 6, 'price' => 4500, 'validity_days' => 180, 'is_active' => true, 'notes' => 'One area'];
    }

    private function insurerForm(string $name): array
    {
        return ['name' => $name, 'name_ar' => 'شركة تأمين', 'type' => 'insurance', 'credit_terms_days' => 30, 'credit_limit' => 100000, 'tax_number' => '555', 'contact_name' => 'Hala', 'phone' => '0100', 'email' => 'claims@insurer.test', 'notes' => 'Monthly', 'is_active' => true];
    }

    private function contractForm(): array
    {
        return ['name' => 'Contract 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'copay_percent' => 20, 'unlisted_covered' => true, 'notes' => 'Standard', 'is_active' => true,
            'items' => [['service_id' => $this->c['cons']->id, 'price' => 400, 'covered' => true, 'needs_approval' => false]]];
    }

    private function serviceForm(string $name): array
    {
        return ['name' => $name, 'name_ar' => 'خدمة', 'category' => 'proc', 'price' => 300, 'cost' => 40, 'duration_minutes' => 15, 'taxable' => false, 'is_active' => true];
    }

    private function doctorTermsForm(): array
    {
        return ['starts_on' => '2026-01-01', 'percent' => 40, 'categories' => ['cons', 'derm'], 'fixed_monthly' => 1000, 'in_payroll' => false, 'notes' => 'Agreed', 'fees' => [['service_id' => $this->c['scan']->id, 'fee' => 100]]];
    }

    private function employeeForm(string $name): array
    {
        return ['name' => $name, 'name_ar' => 'موظف', 'job_title' => 'Nurse', 'job_title_ar' => 'ممرضة', 'department' => 'medical', 'phone' => '0100', 'national_id' => '290', 'branch_id' => $this->c['branch']->id, 'user_id' => null, 'join_date' => '2026-01-01', 'basic_salary' => 6000,
            'annual_leave_days' => 21, 'notes' => 'Morning', 'insured' => true, 'insurance_salary' => 6000, 'monthly_income_tax' => 100, 'allowances' => [['name' => 'Transport', 'name_ar' => 'مواصلات', 'amount' => 600]], 'deductions' => [['name' => 'Loan', 'name_ar' => 'سلفة', 'amount' => 100]]];
    }

    private function assetForm(string $name, array $over = []): array
    {
        return array_merge(['name' => $name, 'name_ar' => 'جهاز', 'category' => 'medical', 'serial_no' => 'SN-1', 'notes' => 'Room 1', 'branch_id' => $this->c['branch']->id, 'purchase_date' => '2026-08-01', 'cost' => 12000, 'salvage_value' => 0, 'source' => 'purchase', 'life_years' => 2, 'start_month' => '2026-09', 'funding' => 'paid', 'paid_from' => 'bank'], $over);
    }

    private function loanAssetForm(string $name): array
    {
        return $this->assetForm($name, ['purchase_date' => '2026-10-01', 'start_month' => '2026-11', 'cost' => 5000, 'funding' => 'loan', 'down_payment' => 1000, 'lender' => 'National Bank',
            'loan_rows' => [['due_date' => '2026-11-01', 'principal' => 2000, 'interest' => 90], ['due_date' => '2026-12-01', 'principal' => 2000, 'interest' => 90]]]);
    }

    private function creditAssetForm(string $name, int $supplier): array
    {
        return $this->assetForm($name, ['purchase_date' => '2026-10-01', 'start_month' => '2026-11', 'cost' => 3000, 'funding' => 'credit', 'down_payment' => 1000, 'supplier_id' => $supplier,
            'plan' => [['mode' => 'percent', 'value' => 60, 'due_date' => '2026-12-01'], ['mode' => 'amount', 'value' => 800, 'due_date' => '2027-01-01']]]);
    }

    private function expenseForm(): array
    {
        return ['expense_date' => '2026-11-01', 'category_id' => $this->c['category']->id, 'description' => 'Cleaning', 'net' => 200, 'vat' => true, 'paid_from' => 'bank', 'branch_id' => $this->c['branch']->id, 'cash_branch_id' => $this->c['branch']->id, 'receipt' => $this->paper()];
    }

    private function billForm(): array
    {
        return ['supplier_id' => $this->c['supplier']->id, 'supplier_ref' => 'INV-7', 'bill_date' => '2026-11-01', 'due_date' => '2026-12-01', 'lines' => [['category_id' => $this->c['category']->id, 'description' => 'Gloves', 'amount' => 400]],
            'vat' => true, 'wht' => true, 'wht_rate' => 1, 'notes' => 'Monthly', 'branch_id' => $this->c['branch']->id, 'receipt' => $this->paper()];
    }

    private function movementForm(): array
    {
        return ['kind' => 'owner_out', 'amount' => 250, 'moved_on' => '2026-11-02', 'place' => 'cash', 'drawer' => 'safe', 'branch_id' => $this->c['branch']->id, 'reference' => 'M-1', 'note' => 'For the owner'];
    }

    private function taxPaymentForm(float $amount): array
    {
        return ['kind' => 'vat', 'amount' => $amount, 'paid_from' => 'bank', 'paid_on' => '2026-11-02', 'reference' => 'X-1'];
    }

    private function adjustmentForm(): array
    {
        return ['entry_date' => '2026-10-31', 'memo' => 'Accrue October rent', 'lines' => [['account_code' => '5300', 'debit' => 1500, 'credit' => 0], ['account_code' => '2150', 'debit' => 0, 'credit' => 1500]], 'files' => [$this->paper()]];
    }

    private function openingForm(int $branch, int $patient, int $insurer, int $supplier, string $on, float $bank): array
    {
        return ['as_of' => $on, 'cash' => [['branch_id' => $branch, 'amount' => 20000]], 'bank' => $bank, 'stock' => 3000, 'equipment' => [['name' => 'Chair', 'group' => 'furniture', 'cost' => 10000, 'accumulated' => 4000]],
            'owing' => [['patient_id' => $patient, 'amount' => 150]], 'advances' => [['patient_id' => $patient, 'amount' => 80]], 'insurers' => [['insurer_id' => $insurer, 'amount' => 800]], 'suppliers' => [['supplier_id' => $supplier, 'amount' => 300]]];
    }
}

<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Claim;
use App\Models\ClaimInvoice;
use App\Models\ClaimPayment;
use App\Models\CommissionStatement;
use App\Models\CreditNote;
use App\Models\DoctorPayment;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FixedAsset;
use App\Models\Insurer;
use App\Models\Investigation;
use App\Models\InvestigationFile;
use App\Models\Invoice;
use App\Models\LeaveRequest;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\MoneyMovement;
use App\Models\PackageSession;
use App\Models\Patient;
use App\Models\PatientPackage;
use App\Models\Payment;
use App\Models\QueueEntry;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitDiagnosis;
use App\Models\WaitingEntry;
use App\Support\Navigation;
use Illuminate\Database\Eloquent\Model;

/**
 * The stage for the branch tests (use together with BillsPatients): a clinic group with two branches, and one record of every kind
 * in a branch. The rows are written straight to the database, so a branch can be filled without its own staff signing in.
 */
trait FillsBranches
{
    /** every record that carries a paper points at this one */
    protected const FILE = 'branch-paper.pdf';

    protected Branch $maadi;

    protected Branch $helio;

    private int $rowSeq = 100;

    protected function startBranches(): void
    {
        $this->startBilling();
        $this->maadi = Branch::withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
        $this->maadi->update(['name' => 'Maadi']);
        $this->helio = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
    }

    /** Someone who works in one branch only. */
    protected function pinned(UserRole $role, ?Branch $branch = null, array $over = []): User
    {
        return $this->makeUser($role, $this->company, array_merge(['branch_id' => ($branch ?? $this->maadi)->id], $over));
    }

    /** A branch manager the owner gave every screen and permission to. */
    protected function managerWithEverything(?Branch $branch = null): User
    {
        $all = collect(Navigation::allDefaults())->flatten()->unique()->values()->all();

        return $this->pinned(UserRole::BranchManager, $branch, ['permissions' => $all]);
    }

    /** One row of a model, with the numbering columns filled when the model has them. */
    protected function row(string $class, array $data): Model
    {
        $n = ++$this->rowSeq;

        return Model::unguarded(function () use ($class, $data, $n) {
            $table = (new $class())->getTable();
            $base = ['company_id' => $this->company->id];
            foreach (['number' => 'T-'.$n, 'code' => 'T-'.$n, 'series_ym' => '2611', 'seq' => $n] as $column => $value) {
                if (\Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
                    $base[$column] = $value;
                }
            }

            return $class::withoutGlobalScopes()->create(array_merge($base, $data));
        });
    }

    protected function shiftIn(?Branch $branch, User $cashier, array $over = []): CashierShift
    {
        return $this->row(CashierShift::class, array_merge(['branch_id' => $branch?->id, 'cashier_id' => $cashier->id, 'opened_at' => now(), 'status' => 'open'], $over));
    }

    /** An issued invoice, written straight to the database. */
    protected function invoiceIn(?Branch $branch, ?Patient $patient, float $total = 300, array $over = []): Invoice
    {
        return $this->row(Invoice::class, array_merge([
            'branch_id' => $branch?->id, 'patient_id' => $patient?->id, 'status' => 'issued', 'invoice_date' => '2026-11-02', 'currency' => 'EGP', 'exchange_rate' => 1,
            'subtotal' => $total, 'total' => $total, 'patient_share' => $total, 'insurer_share' => 0, 'issued_at' => now(),
        ], $over));
    }

    protected function claimOf(Insurer $insurer, array $invoices, array $over = []): Claim
    {
        $claim = $this->row(Claim::class, array_merge(['insurer_id' => $insurer->id, 'status' => 'submitted', 'submitted_on' => '2026-11-01', 'claimed_amount' => 240], $over));
        foreach ($invoices as $invoice) {
            $this->row(ClaimInvoice::class, ['claim_id' => $claim->id, 'invoice_id' => $invoice->id, 'claimed' => 240]);
        }

        return $claim;
    }

    protected function packageIn(?Branch $branch, Patient $patient, Invoice $invoice, array $over = []): PatientPackage
    {
        return $this->row(PatientPackage::class, array_merge([
            'branch_id' => $branch?->id, 'patient_id' => $patient->id, 'invoice_id' => $invoice->id, 'name' => 'Laser sessions', 'sessions_total' => 6, 'value' => 1800, 'sold_on' => '2026-11-01',
        ], $over));
    }

    /** One record of every kind in this branch: [model class => row]. */
    protected function fillBranch(Branch $branch): array
    {
        $b = ['branch_id' => $branch->id];
        $doctor = $this->pinned(UserRole::Doctor, $branch, ['name' => "Doctor of {$branch->name}"]);
        $cashier = $this->pinned(UserRole::Cashier, $branch, ['name' => "Cashier of {$branch->name}"]);
        $desk = $this->pinned(UserRole::Receptionist, $branch, ['name' => "Desk of {$branch->name}"]);
        $patient = $this->patient($b + ['name' => "Patient of {$branch->name}"]);
        $service = Service::factory()->create(['company_id' => $this->company->id, 'name' => "CBC {$branch->name}", 'category' => 'lab', 'price' => 180]);
        $insurer = Insurer::factory()->create(['company_id' => $this->company->id, 'name' => "Care {$branch->name}"]);
        $supplier = Supplier::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => "Supplier {$branch->name}"]);

        $shift = $this->shiftIn($branch, $cashier);
        $invoice = $this->invoiceIn($branch, $patient, 300, ['doctor_id' => $doctor->id]);
        $insured = $this->invoiceIn($branch, $patient, 300, ['insurer_id' => $insurer->id, 'patient_share' => 60, 'insurer_share' => 240]);
        $claim = $this->claimOf($insurer, [$insured]);
        $visit = $this->row(Visit::class, $b + ['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-02', 'status' => 'open']);
        $investigation = $this->row(Investigation::class, $b + ['patient_id' => $patient->id, 'service_id' => $service->id, 'kind' => 'lab', 'name' => $service->name, 'requested_at' => now(), 'status' => 'released', 'released_at' => now()]);
        $package = $this->packageIn($branch, $patient, $invoice);
        $employee = $this->row(Employee::class, $b + ['name' => "Employee of {$branch->name}", 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-01-01', 'basic_salary' => 9000]);
        $category = ExpenseCategory::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->company->id, 'name' => 'Rent'], ['account_code' => '5200']);
        $loan = $this->row(Loan::class, $b + ['lender' => "Bank {$branch->name}", 'principal' => 1000, 'start_date' => '2026-10-01']);
        $bill = $this->row(SupplierBill::class, $b + ['supplier_id' => $supplier->id, 'bill_date' => '2026-11-01', 'due_date' => '2026-11-01', 'net' => 400, 'payable' => 400, 'receipt_path' => self::FILE]);

        return [
            Patient::class => $patient,
            CashierShift::class => $shift,
            Invoice::class => $invoice,
            Payment::class => $this->row(Payment::class, $b + ['type' => 'payment', 'patient_id' => $patient->id, 'invoice_id' => $invoice->id, 'shift_id' => $shift->id, 'method' => 'cash', 'currency' => 'EGP', 'amount' => 100, 'cleared' => 100, 'paid_at' => now()]),
            CreditNote::class => $this->row(CreditNote::class, $b + ['invoice_id' => $invoice->id, 'patient_id' => $patient->id, 'credit_date' => '2026-11-02', 'total' => 50, 'patient_total' => 50, 'reason' => 'Test']),
            Alert::class => $this->row(Alert::class, $b + ['kind' => 'cash_variance', 'severity' => 'danger', 'data' => ['number' => $shift->number, 'cashier' => $cashier->name, 'variance' => -20]]),
            Claim::class => $claim,
            ClaimPayment::class => $this->row(ClaimPayment::class, ['claim_id' => $claim->id, 'method' => 'transfer', 'received_on' => '2026-11-02', 'gross' => 100, 'net' => 100]),
            Appointment::class => Appointment::factory()->create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id] + $b),
            QueueEntry::class => $this->row(QueueEntry::class, $b + ['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'queue_date' => '2026-11-02', 'arrived_at' => now()]),
            WaitingEntry::class => $this->row(WaitingEntry::class, ['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'created_by' => $desk->id]),
            Visit::class => $visit,
            VisitDiagnosis::class => $this->row(VisitDiagnosis::class, ['visit_id' => $visit->id, 'name' => 'Flu']),
            Investigation::class => $investigation,
            InvestigationFile::class => $this->row(InvestigationFile::class, ['investigation_id' => $investigation->id, 'name' => 'scan.pdf', 'path' => self::FILE]),
            PatientPackage::class => $package,
            PackageSession::class => $this->row(PackageSession::class, ['number' => 1, 'patient_package_id' => $package->id, 'performed_on' => '2026-11-02', 'value' => 300]),
            CommissionStatement::class => $this->row(CommissionStatement::class, $b + ['user_id' => $doctor->id, 'period_end' => '2026-10-31', 'total' => 100, 'base_total' => 250]),
            \App\Models\TaxPayment::class => $this->row(\App\Models\TaxPayment::class, $b + ['kind' => 'vat', 'amount' => 50, 'paid_from' => 'cash', 'paid_on' => '2026-11-01']),
            DoctorPayment::class => $this->row(DoctorPayment::class, $b + ['user_id' => $doctor->id, 'amount' => 50, 'paid_from' => 'cash', 'paid_on' => '2026-11-01']),
            User::class => $doctor,
            Employee::class => $employee,
            EmployeeDocument::class => $this->row(EmployeeDocument::class, ['employee_id' => $employee->id, 'name' => 'id.pdf', 'path' => self::FILE]),
            LeaveRequest::class => $this->row(LeaveRequest::class, ['employee_id' => $employee->id, 'type' => 'annual', 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-11', 'days' => 2]),
            FixedAsset::class => $this->row(FixedAsset::class, $b + ['name' => "Device {$branch->name}", 'purchase_date' => '2026-10-01', 'cost' => 1200, 'life_months' => 12, 'start_month' => '2026-10']),
            LoanInstallment::class => $this->row(LoanInstallment::class, ['loan_id' => $loan->id, 'sequence' => 1, 'due_date' => '2026-11-01', 'principal' => 1000]),
            Expense::class => $this->row(Expense::class, $b + ['expense_date' => '2026-11-02', 'category_id' => $category->id, 'description' => "Rent {$branch->name}", 'net' => 200, 'total' => 200, 'paid_from' => 'cash', 'receipt_path' => self::FILE]),
            MoneyMovement::class => $this->row(MoneyMovement::class, $b + ['kind' => 'to_bank', 'moved_on' => '2026-11-02', 'amount' => 100, 'place' => 'cash', 'status' => 'posted']),
            SupplierBill::class => $bill,
            SupplierPayment::class => $this->row(SupplierPayment::class, $b + ['supplier_bill_id' => $bill->id, 'paid_on' => '2026-11-02', 'amount' => 100, 'paid_from' => 'cash']),
            Supplier::class => $supplier,
            Insurer::class => $insurer,
            Service::class => $service,
        ];
    }
}

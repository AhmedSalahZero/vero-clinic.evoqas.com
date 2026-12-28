<?php

namespace Tests\Concerns;

use App\Models\Employee;
use App\Models\LeaveRequest;
use Illuminate\Support\Facades\Cache;

/** The stage for the staff, attendance and leave tests (use together with BillsPatients): employees made straight in the database, and leave requests. */
trait MakesStaff
{
    protected function employee(array $over = []): Employee
    {
        $company = $over['company_id'] ?? $this->company->id;
        $seq     = ((int) Employee::withoutGlobalScopes()->where('company_id', $company)->max('seq')) + 1;

        return Employee::withoutGlobalScopes()->create(array_merge([
            'company_id' => $company, 'seq' => $seq, 'code' => 'EMP-'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT), 'name' => 'Sara Adel', 'job_title' => 'Nurse',
            'department' => 'medical', 'join_date' => '2026-01-01', 'basic_salary' => 9000, 'status' => 'active',
        ], $over));
    }

    /** A leave in the database, as if it had been asked for (status pending unless said otherwise). */
    protected function leaveFor(Employee $e, string $from, string $to, array $over = []): LeaveRequest
    {
        return LeaveRequest::withoutGlobalScopes()->create(array_merge([
            'company_id' => $e->company_id, 'employee_id' => $e->id, 'type' => 'annual', 'starts_on' => $from, 'ends_on' => $to, 'days' => 1, 'status' => 'pending',
        ], $over));
    }

    protected function again(): void
    {
        Cache::flush();
    }
}

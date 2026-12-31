<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeePayItem;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Rules\Day;
use App\Services\AttendanceService;
use App\Services\Audit;
use App\Services\CommissionService;
use App\Services\LeaveService;
use App\Services\PayrollService;
use App\Support\Branches;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Employees: the staff file. The owner and the HR officer keep it (and see the salary); the branch manager can look, without salaries and
 * without the private documents. Nobody is ever deleted: a person who leaves is marked as left, with the last day.
 */
class EmployeeController extends Controller
{
    // ── the list ────────────────────────────────────────────────────────

    public function index(Request $request): Response
    {
        $branch     = Branches::current();
        $q          = trim((string) $request->query('q', ''));
        $department = (string) $request->query('department', '');
        $status     = in_array($request->query('status'), ['active', 'left', 'all'], true) ? $request->query('status') : 'active';
        $salary     = $this->seesSalary();

        $base   = Employee::query()->when($branch, fn ($b) => $b->where('branch_id', $branch));
        $active = (clone $base)->active();

        $rows = (clone $base)->with('branch:id,name,name_ar')
            ->when($status !== 'all', fn ($b) => $b->where('status', $status))
            ->when(in_array($department, Employee::DEPARTMENTS, true), fn ($b) => $b->where('department', $department))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")->orWhere('job_title', 'like', "%{$q}%")))
            ->orderBy('name')->paginate(25)->withQueryString()
            ->through(fn (Employee $e) => $this->row($e, $salary));

        $byDepartment = (clone $active)->selectRaw('department, count(*) as n')->groupBy('department')->pluck('n', 'department');
        $expiring     = EmployeeDocument::query()->whereNotNull('expires_on')->whereDate('expires_on', '<=', today()->addDays(30)->toDateString())
            ->whereIn('employee_id', (clone $active)->select('id'))->count();

        return Inertia::render('Employees/Index', [
            'rows'    => $rows,
            'filters' => ['q' => $q, 'department' => $department, 'status' => $status],
            'departments' => Employee::DEPARTMENTS,
            'counts'  => ['all' => (int) $byDepartment->sum()] + collect(Employee::DEPARTMENTS)->mapWithKeys(fn ($d) => [$d => (int) ($byDepartment[$d] ?? 0)])->all(),
            'tiles'   => [
                'headcount' => (clone $active)->count(),
                'payroll'   => $salary ? round((float) (clone $active)->sum('basic_salary'), 2) : null,
                'new_hires' => (clone $active)->whereDate('join_date', '>=', today()->subDays(90)->toDateString())->count(),
                'expiring'  => $this->mayEdit() ? $expiring : null,
            ],
            'currency' => auth()->user()->company->currency,
            'can_edit' => $this->mayEdit(),
            'can_salary' => $salary,
        ]);
    }

    // ── one person ──────────────────────────────────────────────────────

    public function show(Employee $employee): Response
    {
        $company = auth()->user()->company;
        $employee->load(['branch:id,name,name_ar', 'user:id,name,email,role', 'documents']);
        $month   = today()->format('Y-m');
        $summary = AttendanceService::month($company, [$employee], $month)[0]['totals'];

        return Inertia::render('Employees/Show', [
            'e'         => $this->detail($employee),
            'documents' => $this->mayEdit() ? $employee->documents->map(fn (EmployeeDocument $d) => $this->documentRow($d))->values() : null,
            'doc_types' => EmployeeDocument::TYPES,
            'balances'  => $employee->isActive() ? LeaveService::balances($employee, (int) today()->year, $company) : null,
            'leaves'    => $employee->leaves()->limit(8)->get()->map(fn (LeaveRequest $l) => [
                'id' => $l->id, 'type' => $l->type, 'starts_on' => $l->starts_on->toDateString(), 'ends_on' => $l->ends_on->toDateString(), 'days' => $l->days, 'status' => $l->status,
            ])->values(),
            'attendance' => ['month' => $month, 'absent' => $summary['absent'], 'leave' => $summary['leave'], 'late_minutes' => $summary['late_minutes'], 'overtime_hours' => $summary['overtime_hours']],
            'currency'  => $company->currency,
            'today'     => today()->toDateString(),
            'can_edit'  => $this->mayEdit(),
            'can_salary' => $this->seesSalary(),
        ]);
    }

    public function create(): Response
    {
        $this->mustEdit();

        return $this->form(null);
    }

    public function edit(Employee $employee): Response
    {
        $this->mustEdit();

        return $this->form($employee);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->mustEdit();
        $user = auth()->user();
        $data = $this->validated($request, null);

        $items = [Arr::pull($data, 'allowances') ?? [], Arr::pull($data, 'deductions') ?? []];

        $employee = DB::transaction(function () use ($data, $user, $items) {
            [$seq, $code] = Employee::nextNumber($user->company_id);

            $employee = Employee::create($data + ['company_id' => $user->company_id, 'seq' => $seq, 'code' => $code, 'status' => 'active', 'created_by' => $user->id]);
            $this->syncPayItems($employee, $items[0], $items[1]);

            return $employee;
        });

        Audit::record('employee.created', "Added employee {$employee->code} {$employee->name}", $employee, ['code' => $employee->code, 'salary' => $employee->basic_salary]);

        return $this->saved($employee, __('ui.em_added', ['code' => $employee->code]));
    }

    public function update(Request $request, Employee $employee): RedirectResponse
    {
        $this->mustEdit();
        $data   = $this->validated($request, $employee);
        $before = $employee->basic_salary;
        $login  = $employee->user;
        $taxBefore = $employee->monthly_income_tax;
        $items = [Arr::pull($data, 'allowances') ?? [], Arr::pull($data, 'deductions') ?? []];

        DB::transaction(function () use ($employee, $data, $items) {
            $employee->update($data);
            $this->syncPayItems($employee, $items[0], $items[1]);
        });

        $props = ['code' => $employee->code];
        if (abs($before - $employee->basic_salary) > 0.004) {
            $props += ['salary_from' => $before, 'salary_to' => $employee->basic_salary];
        }
        if (abs($taxBefore - $employee->monthly_income_tax) > 0.004) {
            $props += ['tax_from' => $taxBefore, 'tax_to' => $employee->monthly_income_tax];
        }
        Audit::record('employee.updated', "Changed employee {$employee->code} {$employee->name}", $employee, $props);

        // his pay terms add a monthly amount through this file, and it is not linked to them any more
        if ($login && $employee->isActive() && $employee->user_id !== $login->id && CommissionService::monthlyInSalary($login->id)) {
            return redirect()->route('employees.show', $employee)->with('warning', __('ui.em_monthly_stops', ['name' => $login->name]));
        }

        return $this->saved($employee, __('ui.em_saved'));
    }

    /** The person has left the clinic: the last day and the reason are kept; waiting and coming leave is cancelled. */
    public function end(Request $request, Employee $employee): RedirectResponse
    {
        $this->mustEdit();
        abort_unless($employee->isActive(), 422, __('ui.em_already_left'));

        // not before he joined, or before the day he last came back; or the last day he had before that, when that return was typed wrong
        $from  = max([$employee->join_date->toDateString(), ...array_map(fn ($a) => Carbon::parse($a['to'])->addDay()->toDateString(), $employee->away ?? [])]);
        $typed = $request->input('end_date');
        $undo  = is_string($typed) && $typed === $employee->leftBefore();
        $wrong = $undo ? Carbon::parse(collect($employee->away)->sortBy('from')->last()['to'])->addDay()->toDateString() : null;      // the day he was said to be back

        $data = $request->validate([
            'end_date' => ['required', 'date', new Day, ...($undo ? [] : ['after_or_equal:'.$from]), 'before_or_equal:'.today()->toDateString()],
            'end_reason' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($employee, $data, $undo) {
            // the wrong return goes, and "Back at work" records the right day
            $away = $undo ? collect($employee->away)->sortBy('from')->slice(0, -1)->values()->all() : $employee->away;
            $employee->update(['status' => 'left', 'end_date' => $data['end_date'], 'end_reason' => $data['end_reason'] ?? null, 'away' => $away ?: null]);

            // he is coming back on another day, so his leave stays
            foreach ($undo ? [] : $employee->leaves()->whereIn('status', ['pending', 'approved'])->whereDate('ends_on', '>=', today()->toDateString())->get() as $leave) {
                LeaveService::cancel($leave, auth()->user());
            }
        });

        Audit::record('employee.left', "{$employee->code} {$employee->name} left on {$data['end_date']}".($undo ? ", the return on {$wrong} was taken back" : ''), $employee,
            ['end_date' => $data['end_date'], 'reason' => $data['end_reason'] ?? null] + ($undo ? ['return_taken_back' => $wrong] : []));

        return $this->afterDays(__($undo ? 'ui.em_return_undone' : 'ui.em_left_saved'), $employee, $wrong ?? Carbon::parse($data['end_date'])->addDay()->toDateString());
    }

    /** The person works here again from a day. The days between are kept: they are not paid and not his in the attendance. */
    public function reactivate(Request $request, Employee $employee): RedirectResponse
    {
        $this->mustEdit();
        abort_if($employee->isActive(), 422, __('ui.em_not_left'));

        $last = ($employee->end_date ?? $employee->join_date)->toDateString();
        $bad  = __('ui.em_back_on_bad', ['date' => $last]);
        $data = $request->validate(['back_on' => ['required', 'date', new Day, 'after:'.$last, 'before_or_equal:'.today()->toDateString()]],
            ['back_on.after' => $bad, 'back_on.before_or_equal' => $bad], ['back_on' => __('ui.em_back_on')]);

        $away = ['from' => Carbon::parse($last)->addDay()->toDateString(), 'to' => Carbon::parse($data['back_on'])->subDay()->toDateString()];
        $employee->update(['status' => 'active', 'end_date' => null, 'end_reason' => null] + ($away['from'] <= $away['to'] ? ['away' => [...($employee->away ?? []), $away]] : []));
        Audit::record('employee.rejoined', "{$employee->code} {$employee->name} is back", $employee, ['back_on' => $data['back_on'], 'last_day' => $last]);

        return $this->afterDays(__('ui.em_rejoined'), $employee, $data['back_on']);
    }

    /** What to say when his days with the clinic changed from this day on, and a payroll of those days was already made. */
    private function afterDays(string $message, Employee $employee, string $from): RedirectResponse
    {
        $made = PayrollService::alreadyMade($employee, $from, today()->toDateString(), $employee->isActive());

        return back()->with($made ? 'warning' : 'success', implode(' ', [$made ? rtrim($message, '.').'.' : $message, ...$made]));
    }

    // ── documents ───────────────────────────────────────────────────────

    public function storeDocument(Request $request, Employee $employee): RedirectResponse
    {
        $this->mustEdit();

        $data = $request->validate([
            'file'       => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', \App\Support\UploadRules::documents()],
            'type'       => ['required', Rule::in(EmployeeDocument::TYPES)],
            'name'       => ['nullable', 'string', 'max:150'],
            'expires_on' => ['nullable', 'date', new Day],
        ]);

        abort_if($employee->documents()->count() >= 40, 422, __('ui.em_too_many_docs'));

        $file = $request->file('file');
        $path = $file->store("companies/{$employee->company_id}/employees/{$employee->id}", 'local');

        EmployeeDocument::create([
            'company_id' => $employee->company_id, 'employee_id' => $employee->id, 'type' => $data['type'], 'name' => ($data['name'] ?? null) ?: $file->getClientOriginalName(),
            'path' => $path, 'mime' => $file->getClientMimeType(), 'size' => $file->getSize(), 'expires_on' => $data['expires_on'] ?? null, 'uploaded_by' => auth()->id(),
        ]);

        Audit::record('employee.document_added', "Added a document to {$employee->code}", $employee, ['type' => $data['type']]);

        return back()->with('success', __('ui.em_doc_added'));
    }

    public function downloadDocument(Employee $employee, EmployeeDocument $document): StreamedResponse
    {
        $this->mustEdit();
        abort_unless($document->employee_id === $employee->id, 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->download($document->path, $document->name);
    }

    public function destroyDocument(Employee $employee, EmployeeDocument $document): RedirectResponse
    {
        $this->mustEdit();
        abort_unless($document->employee_id === $employee->id, 404);

        abort_unless(EmployeeDocument::query()->whereKey($document->id)->delete(), 404);   // two presses at once: only one removes it
        Storage::disk('local')->delete($document->path);
        Audit::record('employee.document_removed', "Removed a document of {$employee->code}", $employee, ['name' => $document->name]);

        return back()->with('success', __('ui.em_doc_removed'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function mayEdit(): bool
    {
        return in_array(auth()->user()->role, Employee::EDITORS, true);
    }

    private function seesSalary(): bool
    {
        return in_array(auth()->user()->role, Employee::SALARY_ROLES, true);
    }

    private function mustEdit(): void
    {
        abort_unless($this->mayEdit(), 403, __('errors.forbidden'));
    }

    private function validated(Request $request, ?Employee $employee): array
    {
        $companyId = auth()->user()->company_id;

        $data = $request->validate([
            'name'          => ['required', 'string', 'max:255'],
            'name_ar'       => ['nullable', 'string', 'max:255'],
            'job_title'     => ['required', 'string', 'max:255'],
            'job_title_ar'  => ['nullable', 'string', 'max:255'],
            'department'    => ['required', Rule::in(Employee::DEPARTMENTS)],
            'phone'         => ['nullable', 'string', 'max:40'],
            'national_id'   => ['nullable', 'string', 'max:30'],
            'branch_id'     => ['nullable', 'integer', ...Branches::rule($companyId)],
            'user_id'       => ['nullable', 'integer', Rule::exists('users', 'id')->where('company_id', $companyId)->where(fn ($q) => $this->logins($q, $employee)), Rule::unique('employees', 'user_id')->ignore($employee?->id)],
            'join_date'     => ['required', 'date', new Day],
            'basic_salary'  => ['required', 'numeric', 'min:0', 'max:99999999'],
            'annual_leave_days' => ['nullable', 'integer', 'between:0,60'],
            'notes'         => ['nullable', 'string', 'max:2000'],
            'insured'       => ['nullable', 'boolean'],
            'insurance_salary' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'monthly_income_tax' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'allowances'    => ['nullable', 'array', 'max:20'],
            'allowances.*.name'    => ['required', 'string', 'max:80'],
            'allowances.*.name_ar' => ['nullable', 'string', 'max:80'],
            'allowances.*.amount'  => ['required', 'numeric', 'min:0', 'max:99999999'],
            'deductions'    => ['nullable', 'array', 'max:20'],
            'deductions.*.name'    => ['required', 'string', 'max:80'],
            'deductions.*.name_ar' => ['nullable', 'string', 'max:80'],
            'deductions.*.amount'  => ['required', 'numeric', 'min:0', 'max:99999999'],
        ]);

        $data['insured'] = (bool) ($data['insured'] ?? false);
        $data['monthly_income_tax'] = (float) ($data['monthly_income_tax'] ?? 0);

        // "—" is an answer in a clinic with branches: he works in all of them
        $none = array_key_exists('branch_id', $data) && $data['branch_id'] === null && Branches::pinned() === null && Branch::query()->count() > 1;
        $data['branch_id'] = $none ? null : ($data['branch_id'] ?? ($employee?->branch_id ?? (Branches::current() ?: Branch::query()->orderBy('id')->value('id'))));

        return $data;
    }

    /** Back to the file, with a word when an allowance pays a doctor what his terms already add to this salary. */
    private function saved(Employee $employee, string $message): RedirectResponse
    {
        $twice = CommissionService::paidTwice($employee);

        return redirect()->route('employees.show', $employee)
            ->with($twice ? 'warning' : 'success', $twice ? __('ui.em_monthly_twice', ['amount' => number_format((float) $twice->amount, 2)]) : $message);
    }

    /** Replace a person's usual allowances and fixed deductions with what the form sent. */
    private function syncPayItems(Employee $employee, array $allowances, array $deductions): void
    {
        $employee->payItems()->delete();

        foreach (['allowance' => $allowances, 'deduction' => $deductions] as $kind => $rows) {
            foreach (array_values($rows) as $i => $r) {
                EmployeePayItem::create([
                    'company_id' => $employee->company_id, 'employee_id' => $employee->id, 'kind' => $kind, 'name' => trim($r['name']),
                    'name_ar' => ($r['name_ar'] ?? '') !== '' ? trim($r['name_ar']) : null, 'amount' => round((float) $r['amount'], 2), 'sort' => $i,
                ]);
            }
        }
    }

    /** The logins an employee may be linked to: of the person's branch or of no branch, and the one already linked. */
    private function logins($query, ?Employee $employee)
    {
        return $query->where(fn ($q) => Branches::limitPeople($q))->when($employee?->user_id && Branches::pinned(), fn ($q) => $q->orWhere('users.id', $employee->user_id));
    }

    private function form(?Employee $employee): Response
    {
        $companyId = auth()->user()->company_id;
        $taken     = Employee::query()->whereNotNull('user_id')->when($employee, fn ($q) => $q->whereKeyNot($employee->id))->pluck('user_id');

        $branches  = Branch::query()->when(Branches::pinned(), fn ($q, $b) => $q->whereKey($b))->orderBy('id')->get(['id', 'name', 'name_ar']);

        return Inertia::render('Employees/Form', [
            'e'       => $employee ? $this->detail($employee) + ['basic_salary' => $employee->basic_salary] : null,
            'departments' => Employee::DEPARTMENTS,
            'branch_list' => $branches->all(),
            'default_branch' => Branches::current() ?: ($branches->count() === 1 ? $branches->first()->id : null),
            'logins'  => User::query()->where('company_id', $companyId)->where(fn ($q) => $this->logins($q, $employee))->where('role', '!=', 'super_admin')->whereNotIn('id', $taken)->orderBy('name')->get(['id', 'name', 'email', 'role'])->all(),
            'default_annual' => (int) auth()->user()->company->setting('annual_leave_days', 21),
            'currency' => auth()->user()->company->currency,
            'today'   => today()->toDateString(),
        ]);
    }

    private function row(Employee $e, bool $salary): array
    {
        return [
            'id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'name_ar' => $e->name_ar, 'job_title' => $e->job_title, 'job_title_ar' => $e->job_title_ar, 'department' => $e->department,
            'branch' => $e->branch ? ['name' => $e->branch->name, 'name_ar' => $e->branch->name_ar] : null, 'join_date' => $e->join_date->toDateString(), 'status' => $e->status,
            'has_login' => $e->user_id !== null,
        ] + ($salary ? ['basic_salary' => $e->basic_salary] : []);
    }

    private function detail(Employee $e): array
    {
        return $this->row($e, $this->seesSalary()) + [
            'phone' => $e->phone, 'national_id' => $this->mayEdit() ? $e->national_id : null, 'branch_id' => $e->branch_id, 'user_id' => $e->user_id,
            'login' => $e->relationLoaded('user') && $e->user ? ['name' => $e->user->name, 'email' => $e->user->email] : null,
            'end_date' => $e->end_date?->toDateString(), 'end_reason' => $e->end_reason, 'left_before' => $e->leftBefore(), 'annual_leave_days' => $e->annual_leave_days, 'notes' => $e->notes,
        ] + ($this->seesSalary() ? [
            'insured' => (bool) $e->insured, 'insurance_salary' => $e->insurance_salary, 'monthly_income_tax' => $e->monthly_income_tax,
            'allowances' => $e->payItems()->where('kind', 'allowance')->get()->map(fn ($i) => ['name' => $i->name, 'name_ar' => $i->name_ar, 'amount' => $i->amount])->values()->all(),
            'deductions' => $e->payItems()->where('kind', 'deduction')->get()->map(fn ($i) => ['name' => $i->name, 'name_ar' => $i->name_ar, 'amount' => $i->amount])->values()->all(),
        ] : []);
    }

    private function documentRow(EmployeeDocument $d): array
    {
        $state = null;
        if ($d->expires_on) {
            $state = $d->expires_on->lt(today()) ? 'expired' : ($d->expires_on->lte(today()->addDays(30)) ? 'soon' : 'ok');
        }

        return ['id' => $d->id, 'type' => $d->type, 'name' => $d->name, 'size' => $d->size, 'expires_on' => $d->expires_on?->toDateString(), 'state' => $state, 'added' => $d->created_at->toDateString()];
    }
}

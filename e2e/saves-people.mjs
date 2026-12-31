// Doctors' shares, employees, attendance, leave, salaries.
import { BEFORE, C1, R, TAG, THIS, TODAY, ahead, ago, last, mine, one, pdf, reason, send, sql, workday } from './saves-core.mjs';

export default async function () {
    const no = ['pharmacy', 'reception'];
    // ── a doctor's share ──
    await R('PUT doctors/{doctor}/contract', { by: 'accountant', deny: no, path: () => '/doctors/4/contract', body: () => ({ starts_on: `${BEFORE}-01`, percent: 40, categories: ['cons'], fixed_monthly: 1000, fees: [] }), count: ['doctor_contracts'], bad: [[{ percent: 140 }, ['percent']], [{ starts_on: '' }, ['starts_on']]], vue: 'Pages/Doctors/Show' });
    // a consultation of 450 done and paid: 40% of it is 180
    sql(`insert into invoices (company_id,branch_id,patient_id,doctor_id,number,series_ym,seq,status,invoice_date,currency,exchange_rate,subtotal,total,patient_share,insurer_share,paid_amount,issued_at,created_at) values (1,1,1,4,'D-${TAG}','2612',9500,'issued','${TODAY}','EGP',1,450,450,450,0,450,now(),now())`);
    sql(`insert into invoice_lines (company_id,invoice_id,service_id,name,category,quantity,unit_price,standard_price,taxable,covered,needs_approval,amount,discount,sort,created_at) values (1,${last('invoices', `number='D-${TAG}'`)},1,'General consultation','cons',1,450,450,0,0,0,450,0,0,now())`);
    await R('POST doctors/run', { by: 'accountant', deny: no, body: () => ({ doctor_id: 4 }), count: ['commission_statements'] });
    await R('POST doctors/{doctor}/pay', { by: 'accountant', deny: no, path: () => '/doctors/4/pay', body: () => ({ amount: 100, paid_from: 'bank', paid_on: TODAY }), count: ['doctor_payments'], bad: [[{ amount: 0 }, ['amount']], [{ amount: 9999999 }, ['amount']]], vue: 'Pages/Doctors/Show' });
    await R('POST doctor-payments/{payment}/void', { by: 'accountant', deny: no, path: () => `/doctor-payments/${mine('doctor_payments')}/void`, body: () => ({ reason: 'Wrong doctor' }), after: ['select status from doctor_payments where company_id=1 order by id desc limit 1', 'voided'], bad: reason, vue: 'Pages/Doctors/Show' });
    sql(`update commission_statements set total=total-500 where user_id=4 and status='accrued' order by id desc limit 1`);     // a refund after he was paid
    await R('POST doctors/{doctor}/receive', { by: 'accountant', deny: no, path: () => '/doctors/4/receive', body: () => ({ amount: 10, received_in: 'bank', received_on: TODAY }), count: ['doctor_payments'], bad: [[{ amount: 0 }, ['amount']], [{ amount: 9999999 }, ['amount']]], vue: 'Pages/Doctors/Show' });
    sql(`update commission_statements set total=total+500 where user_id=4 and status='accrued' order by id desc limit 1`);
    await R('POST commissions/{statement}/cancel', { by: 'accountant', deny: no, path: () => `/commissions/${mine('commission_statements')}/cancel`, body: () => ({ reason: 'Wrong share' }), after: ['select status from commission_statements where company_id=1 order by id desc limit 1', 'cancelled'], bad: reason, vue: 'Pages/Doctors/Statement' });
    // ── an employee: 6,000 a month ──
    const emp = () => last('employees', `name='Saved Nurse ${TAG}'`), at = (x = '') => `/employees/${emp()}${x}`;
    const body = { name: `Saved Nurse ${TAG}`, job_title: 'Nurse', department: 'medical', branch_id: 1, join_date: `${BEFORE}-01`, basic_salary: 6000, insured: false, allowances: [], deductions: [] };
    await R('POST employees', { by: 'hr', deny: no, body: () => body, count: ['employees'], bad: [[{ name: '', join_date: '', basic_salary: '' }, ['name', 'join_date', 'basic_salary']], [{ allowances: [{ name: '', amount: -1 }] }, ['allowances']]], vue: 'Pages/Employees/Form' });
    await R('PATCH employees/{employee}', { by: 'hr', deny: no, path: () => at(), body: () => ({ ...body, basic_salary: 6500 }), after: ['select basic_salary from employees order by id desc limit 1', '6500.00'], bad: [[{ name: '' }, ['name']]], vue: 'Pages/Employees/Form' });
    await R('POST employees/{employee}/documents', { by: 'hr', deny: no, path: () => at('/documents'), body: () => ({ type: 'contract' }), file: pdf('file'), count: ['employee_documents'], bad: [[{ type: '' }, ['file', 'type']]], vue: 'Pages/Employees/Show' });
    await R('DELETE employees/{employee}/documents/{document}', { by: 'hr', deny: no, path: () => at(`/documents/${last('employee_documents')}`), count: ['employee_documents'], rows: -1 });
    // ── attendance and leave ──
    await R('PUT attendance/mark', { by: 'hr', deny: no, body: () => ({ employee_id: Number(emp()), date: ago(1), status: 'absent', late_minutes: 0, overtime_hours: 0 }), count: ['attendance_marks'], bad: [[{ status: '' }, ['status']], [{ status: 'present', late_minutes: 9999 }, ['late_minutes']]], vue: 'Pages/Attendance/Index' });
    await R('PUT attendance/rules', { by: 'hr', deny: [...no, 'accountant'], body: () => ({ weekly_off: [5], holidays: [{ date: ahead(20), name: 'Saved day' }], annual_days: 22, casual_days: 6 }), bad: [[{ annual_days: 100 }, ['annual_days']], [{ holidays: [{ date: '', name: '' }] }, ['holidays']]], vue: 'Pages/Attendance/Index' });
    const leave = () => last('leave_requests'), ask = (n) => ({ employee_id: Number(emp()), type: 'annual', starts_on: workday(n), ends_on: workday(n), reason: 'Family', approve_now: false }), state = (s) => ['select status from leave_requests order by id desc limit 1', s];
    await R('POST leave', { by: 'hr', deny: no, body: () => ask(5), count: ['leave_requests'], bad: [[{ employee_id: null, starts_on: '' }, ['employee_id', 'starts_on']], [{ starts_on: ahead(9), ends_on: ahead(5) }, []]], vue: 'Pages/Attendance/Index' });
    await R('POST leave/{leave}/approve', { by: 'hr', deny: no, path: () => `/leave/${leave()}/approve`, after: state('approved') });
    await R('POST leave/{leave}/cancel', { by: 'hr', deny: no, path: () => `/leave/${leave()}/cancel`, after: state('cancelled') });
    await send('hr', 'POST', '/leave', ask(12));
    await R('POST leave/{leave}/decline', { by: 'hr', deny: no, path: () => `/leave/${leave()}/decline`, after: state('declined') });
    // ── salaries ──
    const run = (x = '') => `/payroll/${last('payroll_runs')}${x}`, line = () => one(`select id from payroll_lines where run_id=${last('payroll_runs')} and employee_id=${emp()}`), st = (s) => ['select status from payroll_runs order by id desc limit 1', s];
    await R('PUT payroll/rules', { by: 'accountant', deny: [...no, 'hr'], body: () => ({ employee_percent: 11, employer_percent: 18.75, divisor: 30, hours_per_day: 8, overtime_multiplier: 1.5, deduct_late: true }), bad: [[{ divisor: 5 }, ['divisor']], [{ employee_percent: 80 }, ['employee_percent']]], vue: 'Pages/Payroll/Index' });
    await R('POST payroll', { by: 'hr', deny: no, body: () => ({ month: THIS }), count: ['payroll_runs'], bad: [[{ month: '' }, ['month']]], vue: 'Pages/Payroll/Index' });
    await R('PUT payroll/{run}/lines/{line}', { by: 'hr', deny: no, path: () => run(`/lines/${line()}`), body: () => ({ bonus: 250, other_deduction: 0, income_tax: 0 }), after: [`select bonus from payroll_lines where employee_id=${emp() ?? 0} order by id desc limit 1`, '250.00'], bad: [[{ bonus: -5 }, ['bonus']]], vue: 'Pages/Payroll/Show' });
    await R('POST payroll/{run}/recalculate', { by: 'hr', deny: no, path: () => run('/recalculate'), after: [`select bonus from payroll_lines where employee_id=${emp() ?? 0} order by id desc limit 1`, '250.00'] });
    await R('POST payroll/{run}/post', { by: 'accountant', deny: [...no, 'hr'], path: () => run('/post'), after: st('posted') });
    await R('POST payroll/{run}/pay', { by: 'accountant', deny: [...no, 'hr'], path: () => run('/pay'), body: () => ({ paid_from: 'bank', paid_on: TODAY, line_ids: [Number(line())] }), count: ['payroll_payments'], bad: [[{ paid_from: '' }, ['paid_from']]], vue: 'Pages/Payroll/Show' });
    await R('POST payroll-payments/{payment}/void', { by: 'accountant', deny: [...no, 'hr'], path: () => `/payroll-payments/${last('payroll_payments')}/void`, body: () => ({ reason: 'Bank refused' }), after: ['select status from payroll_payments order by id desc limit 1', 'voided'], bad: reason, vue: 'Pages/Payroll/Show' });
    await R('POST payroll/{run}/cancel', { by: 'accountant', deny: no, path: () => run('/cancel'), body: () => ({ reason: 'Wrong month' }), after: st('cancelled'), bad: reason, vue: 'Pages/Payroll/Show' });
    await R('POST employees/{employee}/end', { by: 'hr', deny: no, path: () => at('/end'), body: () => ({ end_date: ago(1), end_reason: 'Moved' }), after: ['select status from employees order by id desc limit 1', 'left'], bad: [[{ end_date: ahead(9) }, ['end_date']]], vue: 'Pages/Employees/Show' });
    await R('POST employees/{employee}/reactivate', { by: 'hr', deny: no, path: () => at('/reactivate'), body: () => ({ back_on: TODAY }), bad: [[{ back_on: '' }, ['back_on']]], after: ['select status from employees order by id desc limit 1', 'active'] });
}

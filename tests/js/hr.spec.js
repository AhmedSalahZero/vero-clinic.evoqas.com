// @vitest-environment jsdom
// Vero Clinics — employees, attendance and leave screens (run: npm test)
// Location: tests/js/hr.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Index } = await import('@/Pages/Employees/Index.vue');
const { default: Form } = await import('@/Pages/Employees/Form.vue');
const { default: Show } = await import('@/Pages/Employees/Show.vue');
const { default: Attendance } = await import('@/Pages/Attendance/Index.vue');

beforeEach(() => reset());

const emp = (over = {}) => ({ id: 4, code: 'EMP-0004', name: 'Sara Adel', name_ar: 'سارة عادل', job_title: 'Nurse', job_title_ar: 'ممرضة', department: 'medical', branch: { name: 'Maadi', name_ar: 'المعادي' }, join_date: '2025-03-01', status: 'active', has_login: true, basic_salary: 9000, ...over });
const indexProps = (over = {}) => ({
    rows: { data: [emp(), emp({ id: 5, code: 'EMP-0005', name: 'Omar Said', name_ar: null, job_title: 'Receptionist', job_title_ar: null, department: 'front', has_login: false, basic_salary: 6000 })], links: [], total: 2, from: 1, to: 2, prev_page_url: null, next_page_url: null },
    filters: { q: '', department: '', status: 'active' }, departments: ['medical', 'front', 'pharmacy', 'lab', 'admin', 'other'],
    counts: { all: 2, medical: 1, front: 1, pharmacy: 0, lab: 0, admin: 0, other: 0 }, tiles: { headcount: 2, payroll: 15000, new_hires: 1, expiring: 3 }, currency: 'EGP', can_edit: true, can_salary: true, ...over,
});

describe.each(['en', 'ar'])('the staff list in %s', (lang) => {
    it('lists the people, the tiles and no raw keys', async () => {
        ctx.locale = lang;
        const el = await mount(Index, indexProps());
        expect(el.querySelectorAll('[data-employee]').length).toBe(2);
        expect(el.textContent).toContain(ui[lang].em_title);
        expect(el.textContent).toContain(lang === 'ar' ? 'سارة عادل' : 'Sara Adel');
        expect(el.textContent).not.toMatch(/\bem_[a-z_]+/);
    });
});

describe('the staff list', () => {
    it('salaries and the payroll tile are for the owner and the HR officer only', async () => {
        const full = await mount(Index, indexProps());
        expect(full.textContent).toContain('9,000');
        expect(full.querySelectorAll('.tile').length).toBe(4);
        reset();
        const limited = await mount(Index, indexProps({ can_salary: false, can_edit: false, tiles: { headcount: 2, payroll: null, new_hires: 1, expiring: null }, rows: { ...indexProps().rows, data: [emp({ basic_salary: undefined })] } }));
        expect(limited.textContent).not.toContain('9,000');
        expect(limited.textContent).not.toContain(ui.en.em_col_salary);
        expect(limited.querySelectorAll('.tile').length).toBe(2);
        expect(limited.querySelectorAll('[data-employee] td.num').length).toBe(0);                     // not even an empty salary cell
        expect(limited.querySelector('[data-act="new"]')).toBeFalsy();
    });

    it('a department or status chip asks the server for it', async () => {
        const el = await mount(Index, indexProps());
        await click(el.querySelector('[data-dept="front"]'));
        expect(lastCall('/employees')).toMatchObject({ method: 'get', data: { department: 'front' } });
        await click(el.querySelector('[data-status="left"]'));
        expect(lastCall('/employees').data.status).toBe('left');
    });

    it('marks a person who has left and one who signs in', async () => {
        const el = await mount(Index, indexProps({ rows: { ...indexProps().rows, data: [emp({ status: 'left' })] } }));
        expect(el.textContent).toContain(ui.en.em_status_left);
        expect(el.textContent).toContain(ui.en.em_login_tag);
    });

    it('an empty list says so', async () => {
        const el = await mount(Index, indexProps({ rows: { ...indexProps().rows, data: [], total: 0 } }));
        expect(el.textContent).toContain(ui.en.em_none);
    });
});

describe('the employee form', () => {
    const base = { departments: ['medical', 'front', 'pharmacy', 'lab', 'admin', 'other'], branch_list: [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }], logins: [{ id: 9, name: 'Dr. Layla', email: 'layla@x.test', role: 'doctor' }], default_annual: 21, currency: 'EGP', today: '2026-11-05' };

    it('a new employee is sent with numbers as numbers and empty choices as nothing', async () => {
        const el = await mount(Form, { ...base, e: null });
        await type(el.querySelector('[name="name"]'), 'Nour Hassan');
        await type(el.querySelector('[name="job_title"]'), 'Nurse');
        await pick(el.querySelector('[name="department"]'), 'medical');
        await type(el.querySelector('[name="basic_salary"]'), '8500');
        await submit(el.querySelector('form'));
        expect(lastCall('/employees')).toMatchObject({ method: 'post', data: { name: 'Nour Hassan', job_title: 'Nurse', department: 'medical', basic_salary: 8500, branch_id: null, user_id: null, annual_leave_days: null, join_date: '2026-11-05' } });
    });

    it('an account can be linked and the yearly leave overridden', async () => {
        const el = await mount(Form, { ...base, e: null });
        await type(el.querySelector('[name="name"]'), 'Dr. Layla');
        await type(el.querySelector('[name="job_title"]'), 'Doctor');
        await type(el.querySelector('[name="basic_salary"]'), '0');
        await pick(el.querySelector('[name="user_id"]'), '9');
        await type(el.querySelector('[name="annual_leave_days"]'), '30');
        await submit(el.querySelector('form'));
        expect(lastCall('/employees').data).toMatchObject({ user_id: 9, annual_leave_days: 30, basic_salary: 0 });
        expect(el.textContent).toContain(ui.en.em_h_leave.replace(':n', '21'));
    });

    it('editing starts from the saved values and changes them with a patch', async () => {
        const el = await mount(Form, { ...base, e: { ...emp(), branch_id: 1, user_id: null, phone: '010', national_id: null, annual_leave_days: null, notes: null, end_date: null } });
        expect(el.querySelector('[name="name"]').value).toBe('Sara Adel');
        expect(el.querySelector('[name="basic_salary"]').value).toBe('9000');
        await type(el.querySelector('[name="basic_salary"]'), '9500');
        await submit(el.querySelector('form'));
        expect(lastCall('/employees/4')).toMatchObject({ method: 'patch', data: { basic_salary: 9500, name: 'Sara Adel' } });
    });

    it('shows what the server refused next to the field', async () => {
        ctx.errors = { name: 'The name is required.' };
        const el = await mount(Form, { ...base, e: null });
        expect(el.textContent).toContain('The name is required.');
    });
});

describe('one employee', () => {
    const detail = (over = {}) => ({ ...emp(), phone: '0100', national_id: '29001010101010', branch_id: 1, user_id: 9, login: { name: 'Sara', email: 'sara@x.test' }, end_date: null, end_reason: null, annual_leave_days: null, notes: null, ...over });
    const props = (over = {}) => ({
        e: detail(), documents: [], doc_types: ['contract', 'license', 'id', 'certificate', 'other'], balances: { annual: { entitled: 21, used: 5, left: 16 }, casual: { entitled: 6, used: 1, left: 5 } },
        leaves: [{ id: 1, type: 'annual', starts_on: '2026-11-09', ends_on: '2026-11-13', days: 4, status: 'approved' }], attendance: { month: '2026-11', absent: 1, leave: 4, late_minutes: 30, overtime_hours: 5 },
        currency: 'EGP', today: '2026-11-05', can_edit: true, can_salary: true, ...over,
    });

    it('shows the file, the salary, the leave left and this month', async () => {
        const el = await mount(Show, props());
        expect(el.querySelector('[data-salary]').textContent).toContain('9,000');
        expect(el.querySelector('[data-balance="annual"]').textContent).toContain(ui.en.em_leave_left.replace(':left', '16').replace(':entitled', '21'));
        expect(el.querySelector('[data-card="month"]').textContent).toContain('30');
        expect(el.querySelector('[data-leave]').textContent).toContain(ui.en.lv_status_approved);
    });

    it('the branch manager sees no salary, no national ID and no documents', async () => {
        const el = await mount(Show, props({ can_edit: false, can_salary: false, documents: null, e: detail({ basic_salary: undefined, national_id: null }) }));
        expect(el.querySelector('[data-salary]')).toBeFalsy();
        expect(el.querySelector('[data-card="documents"]')).toBeFalsy();
        expect(el.querySelector('[data-act="edit"]')).toBeFalsy();
        expect(el.querySelector('[data-act="end"]')).toBeFalsy();
    });

    it('documents show when they expire and the upload needs a file first', async () => {
        const docs = [{ id: 1, type: 'license', name: 'Nursing licence', size: 10, expires_on: '2026-11-20', state: 'soon', added: '2026-01-01' }, { id: 2, type: 'contract', name: 'Contract', size: 10, expires_on: '2026-10-01', state: 'expired', added: '2026-01-01' }, { id: 3, type: 'id', name: 'ID', size: 10, expires_on: null, state: null, added: '2026-01-01' }];
        const el = await mount(Show, props({ documents: docs }));
        expect(el.querySelectorAll('[data-document]').length).toBe(3);
        expect(el.querySelector('[data-state="soon"]')).toBeTruthy();
        expect(el.querySelector('[data-state="expired"]')).toBeTruthy();
        expect(el.querySelector('[data-act="upload"]').disabled).toBe(true);
        window.confirm = () => false;
        await click(el.querySelectorAll('[data-act="drop-doc"]')[0]);
        expect(lastCall('/employees/4/documents/1')).toBeUndefined();              // the file cannot be brought back, so it asks first
        window.confirm = () => true;
        await click(el.querySelectorAll('[data-act="drop-doc"]')[0]);
        expect(lastCall('/employees/4/documents/1').method).toBe('delete');
    });

    it('a document is sent as a file upload with its kind and expiry', async () => {
        const el = await mount(Show, props());
        const input = el.querySelector('input[type="file"]');
        Object.defineProperty(input, 'files', { value: [new File(['x'], 'licence.pdf', { type: 'application/pdf' })] });
        input.dispatchEvent(new Event('change'));
        await pick(el.querySelector('[name="type"]'), 'license');
        await type(el.querySelector('[name="expires_on"]'), '2027-01-01');
        await click(el.querySelector('[data-act="upload"]'));
        expect(lastCall('/employees/4/documents')).toMatchObject({ method: 'post', options: { forceFormData: true }, data: { type: 'license', expires_on: '2027-01-01', name: null } });
    });

    it('says how a wrong first day back is put right, only for somebody who came back', async () => {
        const el = await mount(Show, props({ e: detail({ left_before: '2026-10-20' }) }));
        await click(el.querySelector('[data-act="end"]'));
        expect(el.querySelector('[data-wrong-back]').textContent).toContain('2026-10-20');
        expect(el.querySelector('[name="end_date"]').min).toBe('2026-10-20');
        const never = await mount(Show, props({ e: detail({ left_before: null }) }));
        await click(never.querySelector('[data-act="end"]'));
        expect(never.querySelector('[data-wrong-back]')).toBeFalsy();
        expect(never.querySelector('[name="end_date"]').min).toBe(props().e.join_date);
    });

    it('marking someone as left asks for the last day, and a person who left can come back', async () => {
        const el = await mount(Show, props());
        await click(el.querySelector('[data-act="end"]'));
        await type(el.querySelector('[name="end_reason"]'), 'Resigned');
        await click(el.querySelector('[data-act="end-confirm"]'));
        expect(lastCall('/employees/4/end')).toMatchObject({ method: 'post', data: { end_date: '2026-11-05', end_reason: 'Resigned' } });
        reset();
        const gone = await mount(Show, props({ e: detail({ status: 'left', end_date: '2026-10-31', end_reason: 'Resigned' }), balances: null }));
        expect(gone.querySelector('[data-left]').textContent).toContain('2026-10-31');
        expect(gone.querySelector('[data-act="end"]')).toBeFalsy();
        await click(gone.querySelector('[data-act="rejoin"]'));
        expect(lastCall('/employees/4/reactivate')).toBeUndefined();                                   // first the day he is back
        await type(gone.querySelector('[data-back-form] [name="back_on"]'), '2026-11-03');
        await click(gone.querySelector('[data-act="rejoin-confirm"]'));
        expect(lastCall('/employees/4/reactivate')).toMatchObject({ method: 'post', data: { back_on: '2026-11-03' } });
        expect(gone.querySelector('[data-card="balances"]')).toBeFalsy();
    });

    it('the page follows the news: left, then back at work, with the open form closed', async () => {
        const p = reactive(props());
        const el = await mount(Show, p);
        await click(el.querySelector('[data-act="end"]'));
        await click(el.querySelector('[data-act="end-confirm"]'));
        p.e = detail({ status: 'left', end_date: '2026-11-05' });
        lastCall('/employees/4/end').options.onSuccess();
        await tick();
        expect(el.querySelector('[data-end-form]')).toBeFalsy();
        expect(el.querySelector('[data-left]').textContent).toContain('2026-11-05');
        expect(el.querySelector('[data-act="end"]')).toBeFalsy();

        await click(el.querySelector('[data-act="rejoin"]'));
        expect(el.querySelector('[data-back-form] [name="back_on"]').value).toBe('2026-11-05');
        await click(el.querySelector('[data-act="rejoin-confirm"]'));
        p.e = detail();
        lastCall('/employees/4/reactivate').options.onSuccess();
        await tick();
        expect(el.querySelector('[data-back-form]')).toBeFalsy();
        expect(el.querySelector('[data-left]')).toBeFalsy();
        expect(el.querySelector('[data-act="end"]')).toBeTruthy();
    });

    it('after an upload the form is empty and waits for a file; after a refusal it keeps what was typed', async () => {
        const el = await mount(Show, props());
        const input = el.querySelector('input[type="file"]');
        let chosen = [new File(['x'], 'contract.pdf', { type: 'application/pdf' })];
        Object.defineProperty(input, 'files', { get: () => chosen });
        Object.defineProperty(input, 'value', { get: () => (chosen.length ? 'contract.pdf' : ''), set: (v) => { if (v === '') chosen = []; } });
        input.dispatchEvent(new Event('change'));
        await pick(el.querySelector('[name="type"]'), 'license');
        await type(el.querySelector('[data-card="documents"] [name="name"]'), 'Work contract 2020');
        await type(el.querySelector('[name="expires_on"]'), '2027-01-01');
        await click(el.querySelector('[data-act="upload"]'));
        await tick();
        expect(el.querySelector('[data-card="documents"] [name="name"]').value).toBe('Work contract 2020');
        expect(el.querySelector('[data-act="upload"]').disabled).toBe(false);

        lastCall('/employees/4/documents').options.onSuccess();
        await tick();
        expect(el.querySelector('[data-card="documents"] [name="name"]').value).toBe('');
        expect(el.querySelector('[name="expires_on"]').value).toBe('');
        expect(el.querySelector('[data-card="documents"] [name="type"]').value).toBe('contract');
        expect(input.files.length).toBe(0);
        expect(el.querySelector('[data-act="upload"]').disabled).toBe(true);
    });

    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        expect((await mount(Show, props({ documents: [{ id: 1, type: 'license', name: 'L', size: 1, expires_on: '2026-11-20', state: 'soon', added: 'x' }] }))).textContent).not.toMatch(/\b(em|lv|at)_[a-z_]+/);
    });
});

describe('attendance and leave', () => {
    // Nov 2026: 1 Sun … 6 Fri (off) … only the first ten days are built here, enough to test the grid
    const days = Array.from({ length: 10 }, (_, i) => ({ date: `2026-11-${String(i + 1).padStart(2, '0')}`, day: i + 1, dow: (i + 0) % 7, off: i + 1 === 6 }));
    const cells = ['present', 'present', 'absent', 'leave', 'leave', 'off', 'present', 'present', 'future', 'future'].map((s) => ({ s, l: 0, o: 0 }));
    const row = (over = {}) => ({ id: 4, code: 'EMP-0004', name: 'Sara Adel', name_ar: 'سارة عادل', job_title: 'Nurse', job_title_ar: null, cells, marks: { '2026-11-03': { status: 'absent', late: 0, overtime: 0, note: 'No call' } }, totals: { absent: 1, late_minutes: 0, overtime_hours: 0 }, ...over });
    const props = (over = {}) => ({
        month: '2026-11', prev: '2026-10', next: '2026-12', days, rows: [row()], leaves: [], people: [{ id: 4, code: 'EMP-0004', name: 'Sara Adel', name_ar: 'سارة عادل', balances: { annual: { entitled: 21, used: 5, left: 16 }, casual: { entitled: 6, used: 0, left: 6 } } }],
        leave_types: ['annual', 'casual', 'sick', 'unpaid'], rules: { weekly_off: [5], holidays: [{ date: '2026-11-10', name: 'Holiday' }], annual_days: 21, casual_days: 6 }, today: '2026-11-08', tab: 'grid',
        can_mark: true, can_decide: true, can_rules: true, ...over,
    });
    const leave = (over = {}) => ({ id: 7, type: 'annual', starts_on: '2026-11-15', ends_on: '2026-11-19', days: 5, status: 'pending', reason: 'Family', decision_note: null, employee: { id: 4, code: 'EMP-0004', name: 'Sara Adel', name_ar: null }, ...over });

    it.each(['en', 'ar'])('the month opens in %s with the legend, the people and no raw keys', async (lang) => {
        ctx.locale = lang;
        const el = await mount(Attendance, props());
        expect(el.textContent).toContain(ui[lang].at_title);
        expect(el.querySelectorAll('[data-row]').length).toBe(1);
        expect(el.querySelector('[data-cell="4|2026-11-03"]').textContent).toContain(ui[lang].at_c_absent);
        expect(el.textContent).not.toMatch(/\b(at|lv)_[a-z_]+/);
    });

    it('links to the previous and next month', async () => {
        const el = await mount(Attendance, props());
        expect(el.querySelector('[data-act="prev"]').getAttribute('href')).toBe('/attendance?month=2026-10');
        expect(el.querySelector('[data-act="next"]').getAttribute('href')).toBe('/attendance?month=2026-12');
    });

    it('future days and days before joining cannot be marked, and neither can anything for a person who may only look', async () => {
        const el = await mount(Attendance, props());
        expect(el.querySelector('[data-cell="4|2026-11-09"]').disabled).toBe(true);
        expect(el.querySelector('[data-cell="4|2026-11-01"]').disabled).toBe(false);
        reset();
        const looking = await mount(Attendance, props({ can_mark: false }));
        expect(looking.querySelector('[data-cell="4|2026-11-01"]').disabled).toBe(true);
    });

    it('marking a day absent sends the day, the status and the note', async () => {
        const el = await mount(Attendance, props());
        await click(el.querySelector('[data-cell="4|2026-11-02"]'));
        await pick(el.querySelector('[data-editor] [name="status"]'), 'absent');
        await type(el.querySelector('[data-editor] [name="note"]'), 'Sick');
        await click(el.querySelector('[data-act="save"]'));
        expect(lastCall('/attendance/mark')).toMatchObject({ method: 'put', data: { employee_id: 4, date: '2026-11-02', status: 'absent', late_minutes: 0, overtime_hours: 0, note: 'Sick' } });
    });

    it('late minutes and overtime are sent for a present day; an absent day sends neither', async () => {
        const el = await mount(Attendance, props());
        await click(el.querySelector('[data-cell="4|2026-11-07"]'));
        await type(el.querySelector('[data-editor] [name="late_minutes"]'), '25');
        await type(el.querySelector('[data-editor] [name="overtime_hours"]'), '1.5');
        await click(el.querySelector('[data-act="save"]'));
        expect(lastCall('/attendance/mark').data).toMatchObject({ status: 'present', late_minutes: 25, overtime_hours: 1.5 });
    });

    it('an existing mark opens with what was saved, and "back to normal" clears it', async () => {
        const el = await mount(Attendance, props());
        await click(el.querySelector('[data-cell="4|2026-11-03"]'));
        expect(el.querySelector('[data-editor] [name="status"]').value).toBe('absent');
        expect(el.querySelector('[data-editor] [name="note"]').value).toBe('No call');
        await click(el.querySelector('[data-act="clear"]'));
        expect(lastCall('/attendance/mark').data).toMatchObject({ employee_id: 4, date: '2026-11-03', status: 'present', late_minutes: 0, overtime_hours: 0, note: null });
    });

    it('a day off or a leave day allows only overtime — no absent choice', async () => {
        const el = await mount(Attendance, props());
        await click(el.querySelector('[data-cell="4|2026-11-06"]'));
        expect(el.querySelector('[data-editor] [name="status"]')).toBeFalsy();
        expect(el.querySelector('[data-editor] [name="late_minutes"]')).toBeFalsy();
        await type(el.querySelector('[data-editor] [name="overtime_hours"]'), '3');
        await click(el.querySelector('[data-act="save"]'));
        expect(lastCall('/attendance/mark').data).toMatchObject({ date: '2026-11-06', status: 'present', overtime_hours: 3, late_minutes: 0 });
    });

    it('a new leave request needs a person, shows the balance and sends the dates', async () => {
        const el = await mount(Attendance, props({ tab: 'leave' }));
        expect(el.querySelector('[data-act="send-leave"]').disabled).toBe(true);
        await pick(el.querySelector('[name="employee_id"]'), '4');
        expect(el.querySelector('[data-balance]').textContent).toContain('16');
        await pick(el.querySelector('[name="type"]'), 'casual');
        await type(el.querySelector('[name="starts_on"]'), '2026-11-15');
        await type(el.querySelector('[name="ends_on"]'), '2026-11-16');
        await click(el.querySelector('[name="approve_now"]'));
        await click(el.querySelector('[data-act="send-leave"]'));
        expect(lastCall('/leave')).toMatchObject({ method: 'post', data: { employee_id: 4, type: 'casual', starts_on: '2026-11-15', ends_on: '2026-11-16', approve_now: true, reason: null } });
    });

    it('waiting requests can be approved or declined, and an approved one that has not ended can be cancelled', async () => {
        const el = await mount(Attendance, props({ tab: 'leave', leaves: [leave(), leave({ id: 8, status: 'approved', starts_on: '2026-11-20', ends_on: '2026-11-21' }), leave({ id: 9, status: 'approved', starts_on: '2026-10-01', ends_on: '2026-10-02' }), leave({ id: 10, status: 'declined' })] }));
        const rows = el.querySelectorAll('[data-leave]');
        await click(rows[0].querySelector('[data-act="approve"]'));
        expect(lastCall('/leave/7/approve').method).toBe('post');
        await click(rows[0].querySelector('[data-act="decline"]'));
        await click(el.querySelector('[data-act="decline-confirm"]'));
        expect(lastCall('/leave/7/decline')).toMatchObject({ method: 'post', data: { note: null } });
        await click(rows[1].querySelector('[data-act="cancel"]'));
        expect(lastCall('/leave/8/cancel').method).toBe('post');
        expect(rows[1].querySelector('[data-act="approve"]')).toBeFalsy();
        expect(rows[2].querySelector('[data-act="cancel"]')).toBeFalsy();
        expect(rows[3].querySelector('[data-act]')).toBeFalsy();
    });

    it('declining asks why: the note is sent, kept on the row it was typed for, and shown afterwards', async () => {
        const el = await mount(Attendance, props({ tab: 'leave', leaves: [leave(), leave({ id: 8 }), leave({ id: 9, status: 'declined', decision_note: 'Busy week' })] }));
        const rows = el.querySelectorAll('[data-leave]');
        expect(rows[2].textContent).toContain('Busy week');
        await click(rows[0].querySelector('[data-act="decline"]'));
        expect(lastCall('/leave/7/decline')).toBeUndefined();
        await type(el.querySelector('[data-decline-form] [name="note"]'), 'No cover');
        await click(rows[1].querySelector('[data-act="decline"]'));
        expect(el.querySelectorAll('[data-decline-form]').length).toBe(1);
        expect(el.querySelector('[data-decline-form] [name="note"]').value).toBe('');
        await type(el.querySelector('[data-decline-form] [name="note"]'), 'Two are away');
        await click(el.querySelector('[data-act="decline-confirm"]'));
        expect(lastCall('/leave/8/decline').data).toEqual({ note: 'Two are away' });
        lastCall('/leave/8/decline').options.onSuccess();
        await tick();
        expect(el.querySelector('[data-decline-form]')).toBeFalsy();
    });

    it('an emptied box of leave days is sent as nothing, a typed 0 as 0', async () => {
        const el = await mount(Attendance, props({ tab: 'rules' }));
        await type(el.querySelector('[name="annual_days"]'), '');
        await type(el.querySelector('[name="casual_days"]'), '0');
        await click(el.querySelector('[data-act="save-rules"]'));
        expect(lastCall('/attendance/rules').data).toMatchObject({ annual_days: null, casual_days: 0 });
        await type(el.querySelector('[name="annual_days"]'), '0');
        await type(el.querySelector('[name="casual_days"]'), '');
        await click(el.querySelector('[data-act="save-rules"]'));
        expect(lastCall('/attendance/rules').data).toMatchObject({ annual_days: 0, casual_days: null });
    });

    it('someone who may not decide sees the requests but no buttons and no form', async () => {
        const el = await mount(Attendance, props({ tab: 'leave', can_decide: false, leaves: [leave()] }));
        expect(el.querySelector('[data-card="new-leave"]')).toBeFalsy();
        expect(el.querySelector('[data-act="approve"]')).toBeFalsy();
    });

    it('the waiting count shows on the tab', async () => {
        const el = await mount(Attendance, props({ leaves: [leave(), leave({ id: 8 })] }));
        expect(el.querySelector('[data-tab="leave"] .cnt').textContent).toBe('2');
    });

    it('the rules: days off are toggled, holidays added and removed, and everything is sent', async () => {
        const el = await mount(Attendance, props({ tab: 'rules' }));
        expect(el.querySelector('[data-dow="5"]').classList.contains('on')).toBe(true);
        await click(el.querySelector('[data-dow="6"]'));
        await click(el.querySelector('[data-dow="5"]'));
        await click(el.querySelector('[data-act="add-holiday"]'));
        const rows = el.querySelectorAll('[data-holiday]');
        await type(rows[1].querySelector('[name="holiday_name"]'), 'Revolution Day');
        await type(rows[1].querySelector('[name="holiday_date"]'), '2026-07-23');
        await type(el.querySelector('[name="annual_days"]'), '24');
        await click(el.querySelector('[data-act="save-rules"]'));
        expect(lastCall('/attendance/rules')).toMatchObject({ method: 'put', data: { weekly_off: [6], annual_days: 24, casual_days: 6 } });
        expect(lastCall('/attendance/rules').data.holidays).toEqual([{ date: '2026-11-10', name: 'Holiday' }, { date: '2026-07-23', name: 'Revolution Day' }]);
        await click(el.querySelectorAll('[data-act="drop-holiday"]')[0]);
        await click(el.querySelector('[data-act="save-rules"]'));
        expect(lastCall('/attendance/rules').data.holidays).toEqual([{ date: '2026-07-23', name: 'Revolution Day' }]);
    });

    it('a holiday with no name is sent, so that the server can say what is missing, and the rules are read-only for a person who may not change them', async () => {
        const el = await mount(Attendance, props({ tab: 'rules' }));
        await click(el.querySelector('[data-act="add-holiday"]'));
        await click(el.querySelector('[data-act="save-rules"]'));
        expect(lastCall('/attendance/rules').data.holidays[1]).toEqual({ date: '2026-11-08', name: null });
        await type(el.querySelectorAll('[data-holiday]')[1].querySelector('[name="holiday_date"]'), '');
        await click(el.querySelector('[data-act="save-rules"]'));
        expect(lastCall('/attendance/rules').data.holidays.length).toBe(1);                             // nothing in the row at all
        reset();
        const ro = await mount(Attendance, props({ tab: 'rules', can_rules: false }));
        expect(ro.querySelector('[data-act="save-rules"]')).toBeFalsy();
        expect(ro.querySelector('[data-dow="5"]').disabled).toBe(true);
    });
});

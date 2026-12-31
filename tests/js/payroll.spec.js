// @vitest-environment jsdom
// Vero Clinics — payroll screens and the pay details of the employee file (run: npm test)
// Location: tests/js/payroll.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Index } = await import('@/Pages/Payroll/Index.vue');
const { default: Show } = await import('@/Pages/Payroll/Show.vue');
const { default: Slips } = await import('@/Pages/Payroll/Slips.vue');
const { default: Form } = await import('@/Pages/Employees/Form.vue');
const { default: EmpShow } = await import('@/Pages/Employees/Show.vue');

beforeEach(() => reset());

const run = (over = {}) => ({ id: 1, number: 'PR-2026-11-00001', month: '2026-10', status: 'draft', gross: 15000, employee_insurance: 660, employer_insurance: 1125, income_tax: 250, other_deductions: 100, net: 13990, employer_cost: 16125, paid: 0, people: 2, rules: { employee_percent: 11, employer_percent: 18.75, divisor: 30, hours_per_day: 8, overtime_multiplier: 1.5, deduct_late: false }, entry_count: 0, cancel_reason: null, posted_at: null, ...over });
const line = (over = {}) => ({ id: 11, employee_id: 4, code: 'EMP-0004', name: 'Sara Adel', name_ar: 'سارة عادل', job_title: 'Nurse', job_title_ar: null, department: 'medical', excluded: false, employed_days: 31, month_days: 31,
    basic: 9000, allowances: 600, overtime_pay: 0, bonus: 0, absence_deduction: 0, late_deduction: 0, gross: 9600, employee_insurance: 660, employer_insurance: 1125, income_tax: 250, tax_edited: false, fixed_deductions: 100, other_deduction: 0, net: 8590,
    absent_days: 0, unpaid_days: 0, late_minutes: 0, overtime_hours: 0, note: null, paid_amount: 0, remaining: 8590, ...over });
const showProps = (over = {}) => ({
    run: run(), lines: [line(), line({ id: 12, employee_id: 5, code: 'EMP-0005', name: 'Omar Said', name_ar: null, department: 'front', basic: 5400, gross: 5400, allowances: 0, employee_insurance: 0, income_tax: 0, fixed_deductions: 0, net: 5400, remaining: 5400 })],
    departments: [{ department: 'medical', people: 1, gross: 9600, net: 8590, cost: 10725 }, { department: 'front', people: 1, gross: 5400, net: 5400, cost: 5400 }],
    payments: [], today: '2026-11-05', currency: 'EGP', can_prepare: true, can_post: true, ...over,
});

describe.each(['en', 'ar'])('payroll months in %s', (lang) => {
    it('lists the months, the rules and no raw keys', async () => {
        ctx.locale = lang;
        const el = await mount(Index, { runs: [{ id: 1, number: 'PR-2026-10-00001', month: '2026-10', status: 'posted', gross: 15000, employee_insurance: 0, employer_insurance: 0, income_tax: 0, other_deductions: 0, net: 14000, employer_cost: 15000, paid: 14000, people: 2 }],
            rules: { employee_percent: 11, employer_percent: 18.75, divisor: 30, hours_per_day: 8, overtime_multiplier: 1.5, deduct_late: false }, suggest: '2026-10', this_month: '2026-11', currency: 'EGP', can_prepare: true, can_rules: true });
        expect(el.textContent).toContain(ui[lang].pr_title);
        expect(el.querySelectorAll('[data-run]').length).toBe(1);
        expect(el.textContent).not.toMatch(/\b(pr|em)_[a-z_]+/);
    });
});

describe('payroll months', () => {
    const base = { runs: [], rules: { employee_percent: 11, employer_percent: 18.75, divisor: 30, hours_per_day: 8, overtime_multiplier: 1.5, deduct_late: false }, suggest: '2026-10', this_month: '2026-11', currency: 'EGP', can_prepare: true, can_rules: true };

    it('preparing starts from the suggested month and sends the chosen one', async () => {
        const el = await mount(Index, base);
        expect(el.querySelector('[name="month"]').value).toBe('2026-10');
        await type(el.querySelector('[name="month"]'), '2026-09');
        await click(el.querySelector('[data-act="prepare"]'));
        expect(lastCall('/payroll')).toMatchObject({ method: 'post', data: { month: '2026-09' } });
    });

    it('the rules are sent as numbers, with the late switch', async () => {
        const el = await mount(Index, base);
        await type(el.querySelector('[name="employee_percent"]'), '11');
        await type(el.querySelector('[name="employer_percent"]'), '18.75');
        await type(el.querySelector('[name="divisor"]'), '26');
        await click(el.querySelector('[data-act="toggle-late"]'));
        await click(el.querySelector('[data-act="save-rules"]'));
        expect(lastCall('/payroll/rules')).toMatchObject({ method: 'put', data: { employee_percent: 11, employer_percent: 18.75, divisor: 26, hours_per_day: 8, overtime_multiplier: 1.5, deduct_late: true } });
    });

    it('an emptied box of the rules is sent as nothing, a typed 0 as 0', async () => {
        const el = await mount(Index, base);
        for (const box of ['employee_percent', 'employer_percent', 'divisor', 'hours_per_day', 'overtime_multiplier']) {
            await type(el.querySelector(`[name="${box}"]`), '');
            await click(el.querySelector('[data-act="save-rules"]'));
            expect(lastCall('/payroll/rules').data[box]).toBeNull();
            await type(el.querySelector(`[name="${box}"]`), '0');
            await click(el.querySelector('[data-act="save-rules"]'));
            expect(lastCall('/payroll/rules').data[box]).toBe(0);
        }
    });

    it('a person who may not prepare sees no prepare box, and one who may not change rules sees them read-only', async () => {
        const el = await mount(Index, { ...base, can_prepare: false, can_rules: false });
        expect(el.querySelector('[data-card="prepare"]')).toBeFalsy();
        expect(el.querySelector('[data-act="save-rules"]')).toBeFalsy();
        expect(el.querySelector('[name="divisor"]').disabled).toBe(true);
    });

    it('an empty list says so', async () => {
        expect((await mount(Index, base)).textContent).toContain(ui.en.pr_none);
    });
});

describe('one payroll month — being prepared', () => {
    it('shows every person with the figures of the slip and the totals', async () => {
        const el = await mount(Show, showProps());
        expect(el.querySelectorAll('[data-line]').length).toBe(2);
        expect(el.querySelector('[data-line] [data-net]').textContent).toBe('8,590');
        expect(el.querySelectorAll('.tile').length).toBe(4);
        expect(el.querySelectorAll('[data-dept]').length).toBe(2);
        expect(el.querySelector('[data-status]').textContent).toBe(ui.en.pr_status_draft);
    });

    it('says what is special about a person: a part month, absence, a note, left out', async () => {
        const el = await mount(Show, showProps({ lines: [line({ employed_days: 15, month_days: 30, absent_days: 2, unpaid_days: 1, note: 'Joined mid-month' }), line({ id: 13, excluded: true, name: 'Away', gross: 0, net: 0, remaining: 0 })] }));
        const first = el.querySelectorAll('[data-line]')[0].textContent;
        expect(first).toContain(ui.en.pr_part_month.replace(':d', '15').replace(':m', '30'));
        expect(first).toContain(ui.en.pr_days_absent.replace(':n', '2'));
        expect(first).toContain(ui.en.pr_days_unpaid.replace(':n', '1'));
        expect(first).toContain('Joined mid-month');
        expect(el.querySelectorAll('[data-line]')[1].textContent).toContain(ui.en.pr_left_out);
    });

    it('adjusting a person sends the bonus, the deduction, the tax (empty = the usual) and the note', async () => {
        const el = await mount(Show, showProps());
        await click(el.querySelector('[data-act="adjust"]'));
        await type(el.querySelector('[data-editor] [name="bonus"]'), '300');
        await type(el.querySelector('[data-editor] [name="other_deduction"]'), '50');
        await type(el.querySelector('[data-editor] [name="note"]'), 'Extra shift');
        await click(el.querySelector('[data-act="save-line"]'));
        expect(lastCall('/payroll/1/lines/11')).toMatchObject({ method: 'put', data: { bonus: 300, other_deduction: 50, income_tax: null, note: 'Extra shift', excluded: false } });
    });

    it('a tax typed for the month is sent, and leaving someone out is a tick', async () => {
        const el = await mount(Show, showProps());
        await click(el.querySelector('[data-act="adjust"]'));
        await type(el.querySelector('[data-editor] [name="income_tax"]'), '400');
        await click(el.querySelector('[data-editor] [name="excluded"]'));
        await click(el.querySelector('[data-act="save-line"]'));
        expect(lastCall('/payroll/1/lines/11').data).toMatchObject({ income_tax: 400, excluded: true });
    });

    it('work it out again and put it in the books', async () => {
        const el = await mount(Show, showProps());
        await click(el.querySelector('[data-act="recalc"]'));
        expect(lastCall('/payroll/1/recalculate').method).toBe('post');
        await click(el.querySelector('[data-act="post"]'));
        expect(lastCall('/payroll/1/post').method).toBe('post');
    });

    it('a month being prepared can be dropped, with a reason', async () => {
        const el = await mount(Show, showProps());
        await click(el.querySelector('[data-act="ask-cancel"]'));
        await type(el.querySelector('[data-cancel-form] input'), 'Wrong month');
        await click(el.querySelector('[data-act="cancel"]'));
        expect(lastCall('/payroll/1/cancel').data).toEqual({ reason: 'Wrong month' });
        lastCall('/payroll/1/cancel').options.onSuccess();
        await tick();
        expect(el.querySelector('[data-cancel-form]')).toBeFalsy();
        expect((await mount(Show, showProps({ can_post: false }))).querySelector('[data-act="ask-cancel"]')).toBeFalsy();
    });

    it('an HR officer may prepare but not post; nobody can pay or print slips before the books', async () => {
        const el = await mount(Show, showProps({ can_post: false }));
        expect(el.querySelector('[data-act="adjust"]')).toBeTruthy();
        expect(el.querySelector('[data-act="post"]')).toBeFalsy();
        expect(el.querySelector('[data-card="pay"]')).toBeFalsy();
        expect(el.querySelector('[data-act="slips"]')).toBeFalsy();
    });
});

describe('one payroll month — in the books', () => {
    const posted = (over = {}) => showProps({ run: run({ status: 'posted', entry_count: 1, posted_at: '2026-11-05 09:00' }), ...over });

    it('has no adjusting, offers the payslips and the cancel, and a pay box', async () => {
        const el = await mount(Show, posted());
        expect(el.querySelector('[data-act="adjust"]')).toBeFalsy();
        expect(el.querySelector('[data-act="post"]')).toBeFalsy();
        expect(el.querySelector('[data-act="slips"]').getAttribute('href')).toBe('/payroll/1/slips');
        expect(el.querySelector('[data-card="pay"]')).toBeTruthy();
    });

    it('pays everyone who is still owed, from cash or the bank, with the date and reference', async () => {
        const el = await mount(Show, posted());
        await pick(el.querySelector('[name="paid_from"]'), 'bank');
        await type(el.querySelector('[name="reference"]'), 'TR-1');
        await click(el.querySelector('[data-act="pay-all"]'));
        expect(lastCall('/payroll/1/pay')).toMatchObject({ method: 'post', data: { paid_from: 'bank', paid_on: '2026-11-05', reference: 'TR-1' } });
        expect(lastCall('/payroll/1/pay').data.line_ids).toBeUndefined();
    });

    it('asks which branch pays in cash only while somebody without a branch is waiting', async () => {
        const branches = [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }, { id: 2, name: 'Heliopolis', name_ar: null }];
        const el = await mount(Show, { ...posted(), cash_branches: branches, cash_branch: 1 });
        expect(el.querySelector('[name="cash_branch_id"]').value).toBe('1');
        await pick(el.querySelector('[name="cash_branch_id"]'), '2');
        await click(el.querySelector('[data-act="pay-all"]'));
        expect(lastCall('/payroll/1/pay').data).toMatchObject({ paid_from: 'cash', cash_branch_id: 2 });
        await pick(el.querySelector('[name="paid_from"]'), 'bank');
        expect(el.querySelector('[name="cash_branch_id"]')).toBeFalsy();
        await click(el.querySelector('[data-act="pay-all"]'));
        expect(lastCall('/payroll/1/pay').data.cash_branch_id).toBeUndefined();

        const plain = await mount(Show, { ...posted(), cash_branches: [], cash_branch: 1 });
        expect(plain.querySelector('[name="cash_branch_id"]')).toBeFalsy();
    });

    it('pays one person only', async () => {
        const el = await mount(Show, posted());
        await click(el.querySelectorAll('[data-act="pay-one"]')[1]);
        expect(lastCall('/payroll/1/pay').data).toMatchObject({ line_ids: [12], paid_from: 'cash' });
    });

    it('a person who was paid has no pay button; when everyone was paid the box says so', async () => {
        const el = await mount(Show, posted({ lines: [line({ paid_amount: 8590, remaining: 0 }), line({ id: 12, paid_amount: 5400, remaining: 0 })] }));
        expect(el.querySelector('[data-act="pay-one"]')).toBeFalsy();
        expect(el.querySelector('[data-act="pay-all"]')).toBeFalsy();
        expect(el.querySelector('[data-card="pay"]').textContent).toContain(ui.en.pr_pay_done);
    });

    it('a person left out is never owed anything', async () => {
        const el = await mount(Show, posted({ lines: [line({ excluded: true, remaining: 8590 })] }));
        expect(el.querySelector('[data-act="pay-all"]')).toBeFalsy();
    });

    it('cancelling the month needs a reason', async () => {
        const el = await mount(Show, posted());
        await click(el.querySelector('[data-act="ask-cancel"]'));
        expect(el.querySelector('[data-act="cancel"]').disabled).toBe(true);
        await type(el.querySelector('[data-cancel-form] input'), 'Wrong rates');
        await click(el.querySelector('[data-act="cancel"]'));
        expect(lastCall('/payroll/1/cancel')).toMatchObject({ method: 'post', data: { reason: 'Wrong rates' } });
    });

    it('a payment can be cancelled with a reason; a cancelled one is marked', async () => {
        const payments = [{ id: 7, number: 'SP-2026-11-00001', amount: 8590, paid_from: 'cash', paid_on: '2026-11-05', reference: null, status: 'posted' }, { id: 8, number: 'SP-2026-11-00002', amount: 100, paid_from: 'bank', paid_on: '2026-11-05', reference: null, status: 'voided' }];
        const el = await mount(Show, posted({ payments }));
        expect(el.querySelectorAll('[data-payment]').length).toBe(2);
        expect(el.querySelectorAll('[data-act="void"]').length).toBe(1);
        await click(el.querySelector('[data-act="void"]'));
        expect(el.querySelector('[data-act="void-confirm"]').disabled).toBe(true);
        await type(el.querySelector('[data-void-form] input'), 'Wrong account');
        await click(el.querySelector('[data-act="void-confirm"]'));
        expect(lastCall('/payroll-payments/7/void')).toMatchObject({ method: 'post', data: { reason: 'Wrong account' } });
    });

    it('the reason typed for one payment is not in the box of the next one', async () => {
        const payments = [7, 8].map((id) => ({ id, number: `SP-${id}`, amount: 100, paid_from: 'bank', paid_on: '2026-11-05', reference: null, status: 'posted' }));
        const el = await mount(Show, posted({ payments }));
        await click(el.querySelectorAll('[data-act="void"]')[0]);
        await type(el.querySelector('[data-void-form] input'), 'Paid twice');
        await click(el.querySelectorAll('[data-act="void"]')[1]);
        expect(el.querySelector('[data-void-form] input').value).toBe('');
        expect(el.querySelector('[data-act="void-confirm"]').disabled).toBe(true);
    });

    it('the reference of a payment stands next to it, and nothing when there is none', async () => {
        const payments = [{ id: 7, number: 'SP-7', amount: 100, paid_from: 'bank', paid_on: '2026-11-05', reference: 'TRF 88121', status: 'posted' }, { id: 8, number: 'SP-8', amount: 100, paid_from: 'bank', paid_on: '2026-11-05', reference: null, status: 'posted' }];
        const el = await mount(Show, posted({ payments }));
        const rows = el.querySelectorAll('[data-payment]');
        expect(rows[0].textContent).toContain(`${ui.en.pr_bank_label} · TRF 88121`);
        expect(rows[1].querySelector('td').textContent.trim().endsWith(ui.en.pr_bank_label)).toBe(true);
    });

    it('the payment date starts at the day the month went in the books', async () => {
        const el = await mount(Show, posted({ run: run({ status: 'posted', entry_date: '2026-10-31' }) }));
        expect(el.querySelector('[name="paid_on"]').getAttribute('min')).toBe('2026-10-31');
    });

    it('the net pay, what was paid and the buttons are in the last cell, which stays in sight', async () => {
        const el = await mount(Show, posted({ lines: [line({ paid_amount: 1000, remaining: 7590 })] }));
        const cell = el.querySelector('[data-line] td:last-child');
        expect(cell.querySelector('[data-net]').textContent).toBe('8,590');
        expect(cell.querySelector('[data-paid]').textContent).toContain('1,000');
        expect(cell.querySelector('[data-act="pay-one"]')).toBeTruthy();
        expect(cell.querySelector('[data-act="slip"]')).toBeTruthy();
        expect(cell.classList.contains('keep')).toBe(true);
        expect(el.querySelectorAll('thead th').length).toBe(el.querySelectorAll('[data-line] td').length);
        expect((await mount(Show, showProps())).querySelector('[data-paid]')).toBeFalsy();
    });

    it('someone who may only prepare cannot pay or cancel', async () => {
        const el = await mount(Show, posted({ can_post: false }));
        for (const a of ['pay-all', 'pay-one', 'ask-cancel', 'void']) expect(el.querySelector(`[data-act="${a}"]`)).toBeFalsy();
        expect(el.querySelector('[data-act="slips"]')).toBeTruthy();
    });

    it('a cancelled month says so and offers nothing', async () => {
        const el = await mount(Show, showProps({ run: run({ status: 'cancelled' }), can_post: true }));
        expect(el.querySelector('[data-cancelled]')).toBeTruthy();
        for (const a of ['post', 'pay-all', 'ask-cancel', 'recalc', 'adjust']) expect(el.querySelector(`[data-act="${a}"]`)).toBeFalsy();
    });

    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        expect((await mount(Show, posted())).textContent).not.toMatch(/\b(pr|em)_[a-z_]+/);
    });
});

describe('the payslips', () => {
    const slip = (over = {}) => ({ ...line(), items: { allowances: [{ name: 'Transport', name_ar: null, amount: 600 }], deductions: [{ name: 'Loan', name_ar: null, amount: 100 }] }, ...over });
    const props = (slips = [slip()]) => ({ run: { id: 1, number: 'PR-2026-11-00001', month: '2026-10' }, slips, clinic: { name: 'Vero Clinic', name_ar: 'فيرو', phone: '0100' }, currency: 'EGP' });

    it('shows the earnings, the deductions and the net pay with the signature line', async () => {
        const el = await mount(Slips, props());
        const text = el.querySelector('[data-slip]').textContent;
        expect(text).toContain('Transport'); expect(text).toContain('Loan');
        expect(el.querySelector('[data-gross]').textContent).toBe('9,600');
        expect(el.querySelector('[data-net]').textContent).toContain('8,590');
        expect(text).toContain(ui.en.pr_slip_sign);
    });

    it('a part month: an allowance is shared by days, the monthly amount of a doctor was already', async () => {
        const allowances = [{ name: 'Transport', name_ar: null, amount: 600 }, { name: 'Fixed monthly amount', name_ar: 'مبلغ شهري ثابت', amount: 2000, earned: true }];
        const el = await mount(Slips, props([slip({ employed_days: 15, month_days: 30, basic: 3000, gross: 5300, items: { allowances, deductions: [] } })]));
        const cells = [...el.querySelectorAll('[data-slip] tbody')[0].querySelectorAll('tr')].map((r) => r.lastElementChild.textContent);
        expect(cells.slice(0, 3)).toEqual(['3,000', '300', '2,000']);
    });

    it('one page per person, and only the lines that have something', async () => {
        const el = await mount(Slips, props([slip(), slip({ id: 12, name: 'Omar', employee_insurance: 0, income_tax: 0, overtime_pay: 0, bonus: 0, absence_deduction: 0, items: { allowances: [], deductions: [] }, fixed_deductions: 0 })]));
        expect(el.querySelectorAll('[data-slip]').length).toBe(2);
        const second = el.querySelectorAll('[data-slip]')[1].textContent;
        expect(second).not.toContain(ui.en.pr_slip_tax);
        expect(second).not.toContain(ui.en.pr_slip_ot);
    });

    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        expect((await mount(Slips, props())).textContent).not.toMatch(/\b(pr|em)_[a-z_]+/);
    });
});

describe('pay details in the employee file', () => {
    const base = { departments: ['medical', 'front', 'pharmacy', 'lab', 'admin', 'other'], branch_list: [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }], logins: [], default_annual: 21, currency: 'EGP', today: '2026-11-05' };

    it('a new employee: insurance, tax, allowances and fixed deductions are sent; empty rows are not', async () => {
        const el = await mount(Form, { ...base, e: null });
        await type(el.querySelector('[name="name"]'), 'Nour');
        await type(el.querySelector('[name="job_title"]'), 'Nurse');
        await type(el.querySelector('[name="basic_salary"]'), '8000');
        await click(el.querySelector('[data-act="toggle-insured"]'));
        await type(el.querySelector('[name="insurance_salary"]'), '6000');
        await type(el.querySelector('[name="monthly_income_tax"]'), '120.5');
        await click(el.querySelector('[data-act="add-allowances"]'));
        await click(el.querySelector('[data-act="add-allowances"]'));
        const rows = el.querySelectorAll('[data-item="allowances"]');
        await type(rows[0].querySelector('[name="item_name"]'), 'Transport');
        await type(rows[0].querySelector('[name="item_amount"]'), '500');
        await click(el.querySelector('[data-act="add-deductions"]'));
        const ded = el.querySelectorAll('[data-item="deductions"]')[0];
        await type(ded.querySelector('[name="item_name"]'), 'Loan');
        await type(ded.querySelector('[name="item_amount"]'), '200');
        await submit(el.querySelector('form'));
        expect(lastCall('/employees').data).toMatchObject({ insured: true, insurance_salary: 6000, monthly_income_tax: 120.5, allowances: [{ name: 'Transport', amount: 500 }], deductions: [{ name: 'Loan', amount: 200 }] });
    });

    it('the Arabic name of an allowance is sent, and a half-filled row goes to the server to be refused', async () => {
        ctx.errors = { 'allowances.1.amount': 'The amount is needed.' };
        const el = await mount(Form, { ...base, e: null });
        for (let i = 0; i < 4; i++) await click(el.querySelector('[data-act="add-allowances"]'));
        const row = (i) => el.querySelectorAll('[data-item="allowances"]')[i];
        await type(row(0).querySelector('[name="item_name"]'), 'Transport');
        await type(row(0).querySelector('[name="item_name_ar"]'), 'بدل انتقال');
        await type(row(0).querySelector('[name="item_amount"]'), '150');
        await type(row(1).querySelector('[name="item_name"]'), 'Uniform');
        await type(row(2).querySelector('[name="item_amount"]'), '80');
        await submit(el.querySelector('form'));
        expect(lastCall('/employees').data.allowances).toEqual([{ name: 'Transport', name_ar: 'بدل انتقال', amount: 150 }, { name: 'Uniform', name_ar: null, amount: null }, { name: null, name_ar: null, amount: 80 }]);
        expect(el.querySelector('[data-card="pay-details"]').textContent).toContain('The amount is needed.');
    });

    it('a new employee starts on the branch of the switcher, "—" is offered only where there are branches, and it is sent', async () => {
        const two = [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }, { id: 2, name: 'Smouha', name_ar: 'سموحة' }];
        const el = await mount(Form, { ...base, branch_list: two, default_branch: 2, e: null });
        expect(el.querySelector('[name="branch_id"]').value).toBe('2');
        await pick(el.querySelector('[name="branch_id"]'), '');
        await submit(el.querySelector('form'));
        expect(lastCall('/employees').data.branch_id).toBeNull();
        const one = await mount(Form, { ...base, default_branch: 1, e: null });
        expect(one.querySelector('[name="branch_id"]').value).toBe('1');
        expect(one.querySelectorAll('[name="branch_id"] option').length).toBe(1);
    });

    it('not insured: no insurance salary box, and the amounts go as nothing', async () => {
        const el = await mount(Form, { ...base, e: null });
        expect(el.querySelector('[name="insurance_salary"]')).toBeFalsy();
        await type(el.querySelector('[name="name"]'), 'Nour');
        await type(el.querySelector('[name="job_title"]'), 'Nurse');
        await type(el.querySelector('[name="basic_salary"]'), '8000');
        await submit(el.querySelector('form'));
        expect(lastCall('/employees').data).toMatchObject({ insured: false, insurance_salary: null, monthly_income_tax: 0, allowances: [], deductions: [] });
    });

    it('editing starts from what is saved', async () => {
        const e = { id: 4, code: 'EMP-0004', name: 'Sara', name_ar: null, job_title: 'Nurse', job_title_ar: null, department: 'medical', branch_id: 1, user_id: null, join_date: '2025-01-01', basic_salary: 9000, phone: null, national_id: null, annual_leave_days: null, notes: null,
            insured: true, insurance_salary: 7000, monthly_income_tax: 90, allowances: [{ name: 'Housing', name_ar: null, amount: 800 }], deductions: [] };
        const el = await mount(Form, { ...base, e });
        expect(el.querySelector('[name="insurance_salary"]').value).toBe('7000');
        expect(el.querySelector('[name="monthly_income_tax"]').value).toBe('90');
        expect(el.querySelector('[data-item="allowances"] [name="item_name"]').value).toBe('Housing');
        await click(el.querySelector('[data-act="drop-allowances"]'));
        await submit(el.querySelector('form'));
        expect(lastCall('/employees/4').data.allowances).toEqual([]);
    });

    it('the profile shows the pay details to the owner and HR only', async () => {
        const e = { id: 4, code: 'EMP-0004', name: 'Sara', name_ar: null, job_title: 'Nurse', job_title_ar: null, department: 'medical', branch: null, join_date: '2025-01-01', status: 'active', has_login: false, basic_salary: 9000, phone: null, national_id: null, login: null,
            insured: true, insurance_salary: null, monthly_income_tax: 90, allowances: [{ name: 'Housing', name_ar: null, amount: 800 }], deductions: [], end_date: null, end_reason: null, annual_leave_days: null, notes: null };
        const common = { documents: [], doc_types: ['other'], balances: null, leaves: [], attendance: { month: '2026-11', absent: 0, leave: 0, late_minutes: 0, overtime_hours: 0 }, currency: 'EGP', today: '2026-11-05', can_edit: true };
        const full = await mount(EmpShow, { ...common, e, can_salary: true });
        expect(full.querySelector('[data-card="pay-details"]').textContent).toContain('Housing');
        expect(full.querySelector('[data-insured]').textContent).toBe(ui.en.em_yes);
        reset();
        const limited = await mount(EmpShow, { ...common, e: { ...e, insured: undefined, allowances: undefined }, can_salary: false, can_edit: false, documents: null });
        expect(limited.querySelector('[data-card="pay-details"]')).toBeFalsy();
    });
});

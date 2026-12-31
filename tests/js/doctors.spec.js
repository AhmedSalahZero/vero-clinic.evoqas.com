// @vitest-environment jsdom
// Vero Clinics — doctors & commissions screens (run: npm test)
// Location: tests/js/doctors.spec.js
// Covers: the overview, one doctor (pending amounts, paying, pay terms form), and the printed statement — in both languages.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, pick, reset, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Index } = await import('@/Pages/Doctors/Index.vue');
const { default: Show } = await import('@/Pages/Doctors/Show.vue');
const { default: Statement } = await import('@/Pages/Doctors/Statement.vue');

beforeEach(() => reset());

const contract = { id: 1, starts_on: '2026-01-01', percent: 40, categories: ['cons', 'proc', 'dent', 'derm'], fixed_monthly: null, notes: null, fees_count: 1, fees: [{ service_id: 7, fee: 150 }] };
const doctor = (over = {}) => ({ id: 3, name: 'Dr. Layla Hamdy', specialty: 'Cardiology', specialty_ar: 'القلب', is_active: true, contract, earned: 1000, paid: 400, balance: 600, waiting: 120, ...over });
const indexProps = (over = {}) => ({
    tab: 'st', doctors: [doctor(), doctor({ id: 4, name: 'Dr. Adel Hegazy', contract: null, earned: 0, paid: 0, balance: 0, waiting: 0 })],
    tiles: { earned_month: 1000, we_owe: 600, waiting: 120, top: { name: 'Dr. Layla Hamdy', amount: 1000 } },
    recent: [{ id: 9, number: 'CM-2026-11-00001', status: 'accrued', period_end: '2026-11-02', period_start: null, total: 1000, doctor: { id: 3, name: 'Dr. Layla Hamdy' } }], currency: 'EGP', can_manage: true, ...over,
});
const services = [{ id: 7, code: 'S07', name: 'ECG', name_ar: 'رسم قلب', category: 'proc', price: 300 }, { id: 1, code: 'S01', name: 'Consultation', name_ar: 'كشف', category: 'cons', price: 450 }];
const showProps = (over = {}) => ({
    doctor: { id: 3, name: 'Dr. Layla Hamdy', specialty: 'Cardiology', specialty_ar: 'القلب' }, contract, history: [contract],
    pending: { rows: [{ invoice_id: 11, number: 'INV-2026-11-00004', patient_id: 5, invoice_date: '2026-11-01', base: 500, base_change: 500, cumulative: 200, commission: 200 }], total: 200, base_total: 500 },
    statements: [{ id: 9, number: 'CM-2026-11-00001', status: 'accrued', period_end: '2026-11-02', total: 1000, doctor: { id: 3, name: 'x' } }],
    payments: [{ id: 21, number: 'DP-2026-11-00001', amount: 400, paid_from: 'cash', paid_on: '2026-11-02', reference: null, status: 'posted', void_reason: null }],
    balance: 600, services, categories: ['cons', 'proc', 'dent', 'derm', 'lab', 'rad', 'vac'], default_categories: ['cons', 'proc', 'dent', 'derm'], today: '2026-11-05', currency: 'EGP', can_manage: true, can_terms: true, ...over,
});

describe.each(['en', 'ar'])('the overview in %s', (lang) => {
    it('shows the tiles, the doctors, the statements and no raw keys', async () => {
        ctx.locale = lang;
        const el = await mount(Index, indexProps());
        const text = el.textContent;
        expect(text).toContain(ui[lang].dc_title);
        expect(text).toContain(ui[lang].dc_t_owe);
        expect(el.querySelectorAll('[data-doctor]').length).toBe(2);
        expect(el.querySelector('[data-statement]').textContent).toContain('CM-2026-11-00001');
        expect(text).not.toMatch(/\bdc_[a-z_]+/);
    });
});

describe('the overview', () => {
    it('what we owe a doctor is shown in red when it is negative, and the pay terms tab says how each is paid', async () => {
        const el = await mount(Index, indexProps({ doctors: [doctor({ balance: -50 })] }));
        expect(el.querySelector('[data-doctor] b').classList.contains('neg')).toBe(true);
        await click(el.querySelector('[data-tab="ct"]'));
        const row = el.querySelector('[data-terms]').textContent;
        expect(row).toContain(ui.en.dc_terms_percent.replace(':p', '40'));
        expect(row).toContain(ui.en.dc_terms_fees.replace(':n', '1'));
    });

    it('what is still to be taken off a doctor is red too', async () => {
        const p = indexProps(); p.doctors = [{ ...p.doctors[0], balance: 0, waiting: -400 }];
        const el = await mount(Index, p);
        expect(el.querySelector('[data-doctor] .neg').textContent).toContain('400');
    });

    it('a monthly amount says "with the salary" only when it is added to it', async () => {
        const el = await mount(Index, indexProps({ tab: 'ct', doctors: [doctor({ contract: { ...contract, fixed_monthly: 4000, in_payroll: true } }), doctor({ id: 4, contract: { ...contract, fixed_monthly: 4000, in_payroll: false } })] }));
        const rows = el.querySelectorAll('[data-terms]');
        expect(rows[0].textContent).toContain(ui.en.dc_terms_fixed.replace(':amount', '4,000'));
        expect(rows[1].textContent).toContain(ui.en.dc_terms_fixed_only.replace(':amount', '4,000'));
        expect(rows[1].textContent).not.toContain(ui.en.dc_terms_fixed.replace(':amount', '4,000'));
    });

    it('a doctor with no terms says so', async () => {
        const el = await mount(Index, indexProps());
        await click(el.querySelector('[data-tab="ct"]'));
        expect(el.querySelectorAll('[data-terms]')[1].textContent).toContain(ui.en.dc_no_terms);
    });

    it('"add what doctors earned" posts to the run address — and only a manager sees it', async () => {
        const el = await mount(Index, indexProps());
        await click(el.querySelector('[data-act="run"]'));
        expect(lastCall('/doctors/run')).toMatchObject({ method: 'post' });
        reset();
        expect((await mount(Index, indexProps({ can_manage: false }))).querySelector('[data-act="run"]')).toBeFalsy();
    });

    it('the top earner tile is empty when nobody earned anything', async () => {
        const el = await mount(Index, indexProps({ tiles: { earned_month: 0, we_owe: 0, waiting: 0, top: null } }));
        expect(el.querySelectorAll('.tile .v')[3].textContent).toBe('—');
    });
});

describe('one doctor', () => {
    it.each(['en', 'ar'])('the tiles in %s carry plain labels, not the text of a saved message', async (lang) => {
        ctx.locale = lang;
        const el = await mount(Show, showProps());
        expect(el.querySelector('.tiles').textContent).toContain(ui[lang].dc_col_paid);
        expect(el.querySelector('.tiles').textContent).not.toContain(':number');
    });

    it('shows what is waiting, with its total', async () => {
        const el = await mount(Show, showProps());
        const rows = el.querySelectorAll('[data-pending-row]');
        expect(rows.length).toBe(1);
        expect(rows[0].textContent).toContain('INV-2026-11-00004');
        expect(el.querySelector('[data-card="pending"] .tot').textContent).toContain('200');
    });

    it('with nothing waiting it says so and offers no button', async () => {
        const el = await mount(Show, showProps({ pending: { rows: [], total: 0, base_total: 0 } }));
        expect(el.textContent).toContain(ui.en.dc_pending_none);
        expect(el.querySelector('[data-act="run-one"]')).toBeFalsy();
    });

    it('"add it now" runs commissions for this doctor only', async () => {
        const el = await mount(Show, showProps());
        await click(el.querySelector('[data-act="run-one"]'));
        expect(lastCall('/doctors/run')).toMatchObject({ method: 'post', data: { doctor_id: 3 } });
    });

    it('paying: the amount starts as everything we owe; the person can change the method, the date and the reference', async () => {
        const el = await mount(Show, showProps());
        expect(el.querySelector('input[name="amount"]').value).toBe('600');
        await type(el.querySelector('input[name="amount"]'), '250');
        await pick(el.querySelector('select[name="paid_from"]'), 'bank');
        await type(el.querySelector('input[name="reference"]'), 'TR-9');
        await click(el.querySelector('[data-act="pay"]'));
        expect(lastCall('/doctors/3/pay')).toMatchObject({ method: 'post', data: { amount: 250, paid_from: 'bank', paid_on: '2026-11-05', reference: 'TR-9' } });
        await click(el.querySelector('[data-act="pay-all"]'));
        await click(el.querySelector('[data-act="pay"]'));
        expect(lastCall('/doctors/3/pay').data.amount).toBe(600);
    });

    it('a doctor without a branch: the cash of which branch is asked, not for the bank and not for a doctor of one branch', async () => {
        const branches = [{ id: 1, name: 'Maadi', name_ar: null }, { id: 2, name: 'Heliopolis', name_ar: null }];
        const el = await mount(Show, { ...showProps(), cash_branches: branches, cash_branch: 1 });
        const box = () => el.querySelector('[name="cash_branch_id"]');
        expect(box().value).toBe('1');
        await pick(box(), '2');
        await click(el.querySelector('[data-act="pay"]'));
        expect(lastCall('/doctors/3/pay').data).toMatchObject({ paid_from: 'cash', cash_branch_id: 2 });
        await pick(el.querySelector('select[name="paid_from"]'), 'bank');
        expect(box()).toBeFalsy();
        await click(el.querySelector('[data-act="pay"]'));
        expect(lastCall('/doctors/3/pay').data.cash_branch_id).toBeUndefined();

        expect((await mount(Show, { ...showProps(), cash_branch: 1 })).querySelector('[name="cash_branch_id"]')).toBeFalsy();
    });

    it('when we owe nothing there is no payment form', async () => {
        const el = await mount(Show, showProps({ balance: 0 }));
        expect(el.querySelector('[data-act="pay"]')).toBeFalsy();
        expect(el.textContent).toContain(ui.en.dc_pay_none);
    });

    it('cancelling a payment needs a reason first', async () => {
        const el = await mount(Show, showProps());
        await click(el.querySelector('[data-act="void"]'));
        const confirmBtn = el.querySelector('[data-act="void-confirm"]');
        expect(confirmBtn.disabled).toBe(true);
        await type(el.querySelector('[data-void-form] input'), 'Wrong doctor');
        await click(el.querySelector('[data-act="void-confirm"]'));
        expect(lastCall('/doctor-payments/21/void')).toMatchObject({ method: 'post', data: { reason: 'Wrong doctor' } });
    });

    it('the reason typed for one payment is not in the box of the next one, and the reference is shown', async () => {
        const payment = (id, reference) => ({ id, number: `DP-${id}`, amount: 400, paid_from: 'bank', paid_on: '2026-11-02', reference, status: 'posted', void_reason: null });
        const el = await mount(Show, showProps({ payments: [payment(21, 'TRF 88121'), payment(22, null)] }));
        const rows = el.querySelectorAll('[data-payment]');
        expect(rows[0].textContent).toContain(`${ui.en.dc_bank_label} · TRF 88121`);
        expect(rows[1].querySelector('td').textContent.trim().endsWith(ui.en.dc_bank_label)).toBe(true);
        await click(el.querySelectorAll('[data-act="void"]')[0]);
        await type(el.querySelector('[data-void-form] input'), 'Paid twice');
        await click(el.querySelectorAll('[data-act="void"]')[1]);
        expect(el.querySelector('[data-void-form] input').value).toBe('');
        expect(el.querySelector('[data-act="void-confirm"]').disabled).toBe(true);
    });

    it('the earlier terms name the monthly amount, alone and with a percentage', async () => {
        const only = { ...contract, percent: null, fees_count: 0, fees: [] };
        const el = await mount(Show, showProps({ history: [{ ...only, id: 3, starts_on: '2026-12-01', fixed_monthly: 4800, in_payroll: true }, { ...only, id: 2, starts_on: '2026-10-01', fixed_monthly: 4000 }, { ...contract, id: 1, fixed_monthly: 500 }] }));
        const rows = [...el.querySelectorAll('[data-history]')].map((r) => r.lastElementChild.textContent.trim());
        expect(rows).toEqual([
            ui.en.dc_terms_fixed.replace(':amount', '4,800'), ui.en.dc_terms_fixed_only.replace(':amount', '4,000'),
            [ui.en.dc_terms_percent.replace(':p', '40'), ui.en.dc_terms_fees.replace(':n', '1'), ui.en.dc_terms_fixed_only.replace(':amount', '500')].join(' · '),
        ]);
    });

    it('the owner or the accountant ticks the monthly amount into the salary; the tick of the terms in force is kept', async () => {
        const staff = { can_payroll: true, payroll: { linked: true, allowances: [{ name: 'Transport', name_ar: null, amount: 300 }] } };
        const el = await mount(Show, showProps({ ...staff, contract: { ...contract, fixed_monthly: 4000, in_payroll: true } }));
        expect(el.querySelector('[name="in_payroll"]').checked).toBe(true);
        expect(el.querySelector('[data-allowances]').textContent).toContain('Transport');
        await type(el.querySelector('[name="fixed_monthly"]'), '4800');
        await click(el.querySelector('[data-act="save-terms"]'));
        expect(lastCall('/doctors/3/contract').data).toMatchObject({ fixed_monthly: 4800, in_payroll: true });
        await click(el.querySelector('[name="in_payroll"]'));
        await click(el.querySelector('[data-act="save-terms"]'));
        expect(lastCall('/doctors/3/contract').data.in_payroll).toBe(false);

        const loose = await mount(Show, showProps({ can_payroll: true, payroll: { linked: false, allowances: [] } }));
        expect(loose.querySelector('[name="in_payroll"]').disabled).toBe(true);
        expect(loose.querySelector('[data-card="terms"]').textContent).toContain(ui.en.dc_in_payroll_no_file);
    });

    it('a branch manager gets no tick, says nothing about it, and cannot change terms that are in a salary', async () => {
        const el = await mount(Show, showProps({ can_payroll: false, payroll: null }));
        expect(el.querySelector('[name="in_payroll"]')).toBeFalsy();
        await click(el.querySelector('[data-act="save-terms"]'));
        expect(lastCall('/doctors/3/contract').data).not.toHaveProperty('in_payroll');
        const locked = await mount(Show, showProps({ can_payroll: false, payroll: null, contract: { ...contract, fixed_monthly: 4000, in_payroll: true } }));
        expect(locked.querySelector('[data-act="save-terms"]').disabled).toBe(true);
        expect(locked.querySelector('[data-card="terms"]').textContent).toContain(ui.en.dc_in_payroll_who);
    });

    it('a cancelled payment is marked and has no cancel button', async () => {
        const el = await mount(Show, showProps({ payments: [{ id: 21, number: 'DP-1', amount: 400, paid_from: 'cash', paid_on: '2026-11-02', reference: null, status: 'voided', void_reason: 'x' }] }));
        expect(el.querySelector('[data-act="void"]')).toBeFalsy();
        expect(el.querySelector('[data-payment]').textContent).toContain(ui.en.dc_status_cancelled);
    });

    it('the pay terms form starts from today\'s terms and saves a new version from the chosen date', async () => {
        const el = await mount(Show, showProps());
        expect(el.querySelector('input[name="percent"]').value).toBe('40');
        expect(el.querySelector('[data-cat="cons"]').classList.contains('on')).toBe(true);
        expect(el.querySelector('[data-cat="lab"]').classList.contains('on')).toBe(false);
        await type(el.querySelector('input[name="percent"]'), '45');
        await click(el.querySelector('[data-cat="lab"]'));
        await click(el.querySelector('[data-cat="derm"]'));
        await click(el.querySelector('[data-act="save-terms"]'));
        const sent = lastCall('/doctors/3/contract');
        expect(sent).toMatchObject({ method: 'put', data: { starts_on: '2026-11-05', percent: 45, fixed_monthly: null } });
        expect(sent.data.categories).toEqual(['cons', 'proc', 'dent', 'lab']);
        expect(sent.data.fees).toEqual([{ service_id: 7, fee: 150 }]);
    });

    it('fixed fees can be added and removed; an empty row is not sent', async () => {
        const el = await mount(Show, showProps({ contract: { ...contract, fees: [] } }));
        await click(el.querySelector('[data-act="add-fee"]'));
        await click(el.querySelector('[data-act="add-fee"]'));
        const rows = el.querySelectorAll('[data-fee-row]');
        await pick(rows[0].querySelector('select'), '1');
        await type(rows[0].querySelector('input'), '120');
        await click(el.querySelector('[data-act="save-terms"]'));
        expect(lastCall('/doctors/3/contract').data.fees).toEqual([{ service_id: 1, fee: 120 }]);
        await pick(rows[1].querySelector('select'), '7');                                               // a service and no fee: the server says what is missing
        await click(el.querySelector('[data-act="save-terms"]'));
        expect(lastCall('/doctors/3/contract').data.fees[1]).toEqual({ service_id: 7, fee: null });
        await click(el.querySelectorAll('[data-act="drop-fee"]')[0]);
        expect(el.querySelectorAll('[data-fee-row]').length).toBe(1);
    });

    it('somebody who is only owed from before is paid and gets no new terms', async () => {
        const el = await mount(Show, showProps({ can_terms: false }));
        expect(el.querySelector('[data-act="pay"]')).toBeTruthy();
        expect(el.querySelector('[data-act="save-terms"]')).toBeFalsy();
        expect(el.querySelector('[data-card="terms"]').textContent).toContain(ui.en.dc_f_percent);
    });

    it('a person who may only look sees no forms and no buttons', async () => {
        const el = await mount(Show, showProps({ can_manage: false, can_terms: false }));
        for (const a of ['pay', 'save-terms', 'run-one', 'void']) expect(el.querySelector(`[data-act="${a}"]`)).toBeFalsy();
    });

    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        const el = await mount(Show, showProps());
        expect(el.textContent).toContain(ui[lang].dc_pay_title);
        expect(el.textContent).not.toMatch(/\bdc_[a-z_]+/);
    });
});

describe('the printed statement', () => {
    const s = (over = {}) => ({
        id: 9, number: 'CM-2026-11-00002', status: 'accrued', period_start: '2026-11-03', period_end: '2026-11-30', base_total: 700, total: 280, cancel_reason: null, doctor: { id: 3, name: 'Dr. Layla Hamdy' },
        lines: [{ id: 1, invoice_id: 11, number: 'INV-2026-11-00004', date: '2026-11-01', patient: { id: 5, code: 'P-1', name: 'Mona Fathy', name_ar: 'منى فتحي' }, base: 500, commission: 200 }, { id: 2, invoice_id: 12, number: 'INV-2026-11-00005', date: '2026-11-02', patient: { id: 6, code: 'P-2', name: 'Omar Said', name_ar: null }, base: 200, commission: 80 }], ...over,
    });
    const props = (over = {}, extra = {}) => ({ s: s(over), cancel_problem: null, clinic: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو', phone: '0100' }, currency: 'EGP', can_manage: true, can_invoices: true, ...extra });

    it('lists each invoice with what was earned and the total', async () => {
        const el = await mount(Statement, props());
        expect(el.querySelectorAll('[data-line]').length).toBe(2);
        expect(el.querySelector('[data-total]').textContent).toBe('280');
        expect(el.textContent).toContain(ui.en.dc_stmt_period.replace(':from', '2026-11-03').replace(':to', '2026-11-30'));
    });

    it('an old line that kept no fees collected shows a dash, a line that lost everything shows 0', async () => {
        const row = (over) => ({ id: 1, invoice_id: 11, number: 'INV-1', date: '2026-11-01', patient: { id: 5, code: 'P-1', name: 'Mona', name_ar: null }, base: 0, commission: 500, ...over });
        const el = await mount(Statement, props({ lines: [row(), row({ id: 2, commission: -500 })] }));
        const cells = [...el.querySelectorAll('[data-line]')].map((r) => r.children[2].textContent);
        expect(cells).toEqual(['—', '0']);
    });

    it('the first statement of a doctor reads "everything up to"', async () => {
        const el = await mount(Statement, props({ period_start: null }));
        expect(el.textContent).toContain(ui.en.dc_stmt_first.replace(':to', '2026-11-30'));
    });

    it('cancelling asks for a reason and then posts it', async () => {
        const el = await mount(Statement, props());
        await click(el.querySelector('[data-act="ask-cancel"]'));
        const go = el.querySelector('[data-act="cancel"]');
        expect(go.disabled).toBe(true);
        await type(el.querySelector('[data-cancel-form] input'), 'Wrong run');
        await click(el.querySelector('[data-act="cancel"]'));
        expect(lastCall('/commissions/9/cancel')).toMatchObject({ method: 'post', data: { reason: 'Wrong run' } });
    });

    it('when it cannot be cancelled the screen says why instead of offering the button', async () => {
        const el = await mount(Statement, props({}, { cancel_problem: ui.en.dc_cancel_latest_only }));
        expect(el.querySelector('[data-act="ask-cancel"]')).toBeFalsy();
        expect(el.querySelector('[data-cancel-problem]').textContent).toContain(ui.en.dc_cancel_latest_only);
    });

    it('a cancelled statement is marked and offers no cancel', async () => {
        const el = await mount(Statement, props({ status: 'cancelled', cancel_reason: 'Wrong run' }));
        expect(el.textContent).toContain(ui.en.dc_status_cancelled);
        expect(el.querySelector('[data-act="ask-cancel"]')).toBeFalsy();
    });

    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        expect((await mount(Statement, props())).textContent).not.toMatch(/\bdc_[a-z_]+/);
    });
});

describe('a doctor who owes the clinic', () => {
    const none = { rows: [], total: 0, base_total: 0 };
    const waiting = (total) => ({ rows: [{ invoice_id: 11, number: 'INV-1', patient_id: 5, invoice_date: '2026-11-01', base: total * 2.5, base_change: total * 2.5, cumulative: 0, commission: total }], total, base_total: total * 2.5 });
    const card = (el) => el.querySelector('[data-card="receive"]');
    const branches = [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }, { id: 2, name: 'Heliopolis', name_ar: 'مصر الجديدة' }];

    it.each(['en', 'ar'])('the card says what he owes and records what he gave back, in %s', async (lang) => {
        ctx.locale = lang;
        const el = await mount(Show, showProps({ balance: -160, pending: none }));
        expect(card(el).textContent).toContain(ui[lang].dc_receive_title);
        expect(card(el).querySelector('[data-receive-owes]').textContent).toContain('160');
        expect(card(el).textContent).toContain(ui[lang].dc_receive_hint);
        expect(card(el).textContent).not.toMatch(/\b(dc|fa)_[a-z_]+/);
        expect(card(el).querySelector('[name=back_amount]').value).toBe('160');
        expect(card(el).querySelector('[name=back_branch_id]')).toBeNull();
        await click(card(el).querySelector('[data-act=receive]'));
        expect(lastCall('/doctors/3/receive').data).toEqual({ amount: 160, received_in: 'cash', received_on: '2026-11-05', reference: null });
    });

    it('asks which cash it goes into, and not for the bank', async () => {
        const el = await mount(Show, showProps({ balance: -160, pending: none, receive_branches: branches, receive_branch: 2 }));
        expect(card(el).textContent).toContain(ui.en.fa_d_cash_branch);
        expect(card(el).querySelector('[name=back_branch_id]').value).toBe('2');
        await pick(card(el).querySelector('[name=back_branch_id]'), 1);
        await type(card(el).querySelector('[name=back_amount]'), '60');
        await click(card(el).querySelector('[data-act=receive]'));
        expect(lastCall('/doctors/3/receive').data).toMatchObject({ amount: 60, received_in: 'cash', cash_branch_id: 1 });
        await pick(card(el).querySelector('[name=received_in]'), 'bank');
        expect(card(el).querySelector('[name=back_branch_id]')).toBeNull();
        await click(card(el).querySelector('[data-act=receive]'));
        expect(lastCall('/doctors/3/receive').data).not.toHaveProperty('cash_branch_id');
    });

    it('what is waiting is added first', async () => {
        for (const [balance, total] of [[0, -160], [-160, 100], [100, -160]]) {
            const el = await mount(Show, showProps({ balance, pending: waiting(total) }));
            expect(card(el).textContent).toContain(ui.en.dc_receive_wait);
            expect(card(el).querySelector('[data-act=receive]')).toBeNull();
        }
    });

    it('nothing is shown when the clinic owes him, after all is counted, or to somebody who may only look', async () => {
        for (const over of [{ balance: 200, pending: waiting(-50) }, { balance: 0, pending: none }, { balance: 160, pending: waiting(-160) }, { balance: -160, pending: none, can_manage: false }]) {
            expect(card(await mount(Show, showProps(over)))).toBeNull();
        }
    });

    it('somebody who treats no patients any more is not told about his next commission', async () => {
        const el = await mount(Show, showProps({ balance: -160, pending: none, can_terms: false }));
        expect(card(el).textContent).not.toContain(ui.en.dc_receive_hint);
    });

    it('what he gave back is named in the list, with its amount', async () => {
        const row = { id: 22, number: 'DP-2', amount: -160, paid_from: 'cash', paid_on: '2026-11-03', reference: null, status: 'posted', void_reason: null };
        const el = await mount(Show, showProps({ balance: 0, pending: none, payments: [row] }));
        const text = el.querySelector('[data-payment]').textContent;
        expect(text).toContain(ui.en.dc_received_label);
        expect(text).toContain('160');
        expect(text).not.toMatch(/[-−]\s?160/);
    });

    it('why it was refused is said under the box', async () => {
        ctx.errors = { amount: 'You can receive at most 160.', received_on: 'The month is closed.' };
        const el = await mount(Show, showProps({ balance: -160, pending: none }));
        expect(card(el).textContent).toContain('You can receive at most 160.');
        expect(card(el).textContent).toContain('The month is closed.');
    });
});

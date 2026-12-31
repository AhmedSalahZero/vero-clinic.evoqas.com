// @vitest-environment jsdom
// Vero Clinics — expenses, supplier bills and paying suppliers behaviour tests (run: npm test)
// Location: tests/js/payables.spec.js
// The sums shown while typing (against the hand-worked sheet), what is sent, what the buttons offer, and that a refusal is shown.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';
import { billPayload, billTotals, drawerChoices, expenseTotals } from '@/lib/payables.js';
import { reactive } from 'vue';
import { readFileSync } from 'node:fs';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Expenses } = await import('@/Pages/Expenses/Index.vue');
const { default: Bills } = await import('@/Pages/Bills/Index.vue');
const { default: BillForm } = await import('@/Pages/Bills/Form.vue');
const { default: BillShow } = await import('@/Pages/Bills/Show.vue');
const { default: SupplierPage } = await import('@/Pages/Bills/Supplier.vue');

beforeEach(reset);

const q = (el, s) => el.querySelector(`[data-test="${s}"]`);
const qa = (el, s) => [...el.querySelectorAll(`[data-test="${s}"]`)];
const pager = { data: [], from: null, to: null, total: 0, prev_page_url: null, next_page_url: null };
const sheet = JSON.parse(readFileSync('tests/Fixtures/payables_cases.json', 'utf8'));

describe('the sums while typing', () => {
    for (const c of sheet.bills) {
        it(c.why, () => {
            const t = billTotals(c.lines.map((a) => ({ amount: String(a) })), { vatOn: c.vat_rate > 0, vatRate: c.vat_rate, whtOn: c.wht_rate > 0, whtRate: c.wht_rate });
            expect(t).toEqual({ net: c.net, vat: c.vat, wht: c.wht, payable: c.payable });
        });
    }
    it('VAT and withholding that are switched off count as nothing, even with a rate typed', () => {
        expect(billTotals([{ amount: 100 }], { vatOn: false, vatRate: 14, whtOn: false, whtRate: 1 })).toEqual({ net: 100, vat: 0, wht: 0, payable: 100 });
    });
    it('blank, text and negative amounts count as nothing', () => {
        expect(billTotals([{ amount: '' }, { amount: 'abc' }, { amount: -5 }, { amount: '10' }]).net).toBe(10);
    });
    it('an expense adds its VAT to what is paid', () => {
        expect(expenseTotals('200', { vatOn: true, vatRate: 14 })).toEqual({ net: 200, vat: 28, total: 228 });
        expect(expenseTotals('200', { vatOn: false, vatRate: 14 })).toEqual({ net: 200, vat: 0, total: 200 });
    });
    it('a bill is sent without its empty lines', () => {
        const p = billPayload({ supplier_id: 1, lines: [{ category_id: 1, description: ' Rent ', amount: '500' }, { category_id: 1, description: '', amount: '' }] });
        expect(p.lines).toEqual([{ category_id: 1, description: 'Rent', amount: 500 }]);
    });
});

describe('expenses', () => {
    const props = (over = {}) => ({
        expenses: pager, filters: { q: '', category: '', status: '', from: '', to: '' }, categories: [{ id: 1, name: 'Rent', name_ar: 'الإيجار', account_code: '5300' }, { id: 2, name: 'Utilities', name_ar: null, account_code: '5310' }],
        accounts: [{ code: '5300', name: 'Rent', name_ar: null }], branch_list: [{ id: 1, name: 'Main', name_ar: null }], branch: 1, currency: 'EGP', today: '2026-11-02', vat: { on: true, rate: 14 },
        balances: { cash: 500, bank: 2000 }, month_total: 120, can_manage_categories: true, ...over,
    });
    const row = (over = {}) => ({ id: 5, number: 'EX-2026-11-00001', date: '2026-11-02', description: 'Electricity', category: { name: 'Utilities', name_ar: null }, net: 200, vat: 28, total: 228, paid_from: 'bank', status: 'posted', has_receipt: true, void_reason: null, ...over });

    it('shows the cash, the bank and this month\'s spending', async () => {
        const el = await mount(Expenses, props());
        expect(el.textContent).toContain('500'); expect(el.textContent).toContain('2,000'); expect(el.textContent).toContain('120');
    });
    it('lists expenses and offers Void only for the recorded ones', async () => {
        const el = await mount(Expenses, props({ expenses: { ...pager, total: 2, from: 1, to: 2, data: [row(), row({ id: 6, number: 'EX-2', status: 'voided' })] } }));
        const rows = qa(el, 'px-expense');
        expect(rows).toHaveLength(2);
        expect(rows[0].querySelector('[data-test="px-void"]')).not.toBeNull();
        expect(rows[1].querySelector('[data-test="px-void"]')).toBeNull();
        expect(rows[0].querySelector('a[href="/expenses/5/receipt"]')).not.toBeNull();
    });
    it('the total follows the amount and the VAT switch, and Save waits for an amount and a description', async () => {
        const el = await mount(Expenses, props());
        await click(q(el, 'px-new'));
        expect(q(el, 'px-save').disabled).toBe(true);
        await type(q(el, 'px-net'), '200'); await type(q(el, 'px-what'), 'Electricity');
        expect(q(el, 'px-total').textContent).toContain('200');
        await click(q(el, 'px-vat'));
        expect(q(el, 'px-total').textContent).toContain('228');
        expect(q(el, 'px-category').value).toBe('');                   // nobody books to the first one on the list without noticing
        expect(q(el, 'px-save').disabled).toBe(true);
        await pick(q(el, 'px-category'), '1');
        expect(q(el, 'px-save').disabled).toBe(false);
    });
    it('sends the expense to the right address', async () => {
        const el = await mount(Expenses, props());
        await click(q(el, 'px-new'));
        await type(q(el, 'px-net'), '90'); await type(q(el, 'px-what'), 'Cleaning'); await pick(q(el, 'px-category'), '1');
        await click(q(el, 'px-from-bank'));
        await submit(q(el, 'px-net').closest('form'));
        const c = lastCall('/expenses');
        expect(c.method).toBe('post');
        expect(c.data).toMatchObject({ expense_date: '2026-11-02', category_id: 1, description: 'Cleaning', net: 90, paid_from: 'bank', vat: false, branch_id: 1 });
    });
    it('has no VAT switch when the clinic is not registered for VAT', async () => {
        const el = await mount(Expenses, props({ vat: { on: false, rate: 14 } }));
        await click(q(el, 'px-new'));
        expect(q(el, 'px-vat')).toBeNull();
    });
    it('shows the server\'s refusal (not enough money) inside the form', async () => {
        ctx.errors = { amount: 'The cash in the drawer is not enough.' };
        const el = await mount(Expenses, props());
        await click(q(el, 'px-new'));
        expect(q(el, 'px-error').textContent).toContain('not enough');
    });
    it('voiding asks for a reason first', async () => {
        const el = await mount(Expenses, props({ expenses: { ...pager, total: 1, from: 1, to: 1, data: [row()] } }));
        await click(q(el, 'px-void'));
        expect(q(el, 'px-void-confirm').disabled).toBe(true);
        await type(q(el, 'px-reason'), 'Entered twice');
        await submit(q(el, 'px-reason').closest('form'));
        const c = lastCall('/expenses/5/void');
        expect(c.data).toEqual({ reason: 'Entered twice' });
    });
    it('the reason typed for one expense does not wait in the window of the next', async () => {
        const el = await mount(Expenses, props({ expenses: { ...pager, total: 2, from: 1, to: 2, data: [row(), row({ id: 6, number: 'EX-2' })] } }));
        await click(qa(el, 'px-void')[0]); await type(q(document, 'px-reason'), 'Entered twice');
        await click(button(document.querySelector('.mdl'), ui.en.back));
        await click(qa(el, 'px-void')[1]);
        expect(document.querySelector('.mdl').textContent).toContain('EX-2');
        expect(q(document, 'px-reason').value).toBe('');
        expect(q(document, 'px-void-confirm').disabled).toBe(true);
    });
    it('the cash tile says it is of all branches when it is', async () => {
        const one = await mount(Expenses, props({ all_branches: false }));
        expect(one.textContent).toContain(ui.en.px_cash_here); expect(one.textContent).not.toContain(ui.en.mv_cash_all);
        reset();
        expect((await mount(Expenses, props({ all_branches: true }))).textContent).toContain(ui.en.mv_cash_all);
    });
    it('the VAT under the amount is in Arabic on the Arabic page', async () => {
        ctx.locale = 'ar';
        const el = await mount(Expenses, props({ expenses: { ...pager, total: 1, from: 1, to: 1, data: [row()] } }));
        expect(q(el, 'px-expense').textContent).toContain(`${ui.ar.px_sum_vat} 28`);
        expect(q(el, 'px-expense').textContent).not.toContain('VAT');
    });
    it('a new category is offered to those who may add one, and not to others', async () => {
        const a = await mount(Expenses, props());
        expect(q(a, 'px-cat-open')).not.toBeNull();
        reset();
        const b = await mount(Expenses, props({ can_manage_categories: false, accounts: [] }));
        expect(q(b, 'px-cat-open')).toBeNull();
    });
    it('a new category waits until somebody chooses its account', async () => {
        const el = await mount(Expenses, props());
        await click(q(el, 'px-cat-open'));
        await type(q(el, 'px-cat-name'), 'Electricity');
        expect([q(el, 'px-cat-account').value, q(el, 'px-cat-save').disabled]).toEqual(['', true]);
        await pick(q(el, 'px-cat-account'), props().accounts[0].code);
        expect(q(el, 'px-cat-save').disabled).toBe(false);
    });
});

describe('bills list', () => {
    const bill = (over = {}) => ({ id: 3, number: 'BL-2026-11-00001', ref: 'A-77', date: '2026-11-01', due: '2026-10-30', supplier: { name: 'MedSupply', name_ar: null }, payable: 1130, paid: 130, balance: 1000, status: 'part', late: true, ...over });
    const props = (over = {}) => ({ bills: { ...pager, total: 1, from: 1, to: 1, data: [bill()] }, filters: { q: '', status: '', supplier: '' }, suppliers: [{ id: 1, name: 'MedSupply', name_ar: null, phone: '010', owed: 1000 }], currency: 'EGP', owed: 1000, late: 1000, can_pay: true, ...over });

    it('lists bills with their status and marks late ones', async () => {
        const el = await mount(Bills, props());
        const r = q(el, 'px-bill');
        expect(r.textContent).toContain('MedSupply'); expect(r.textContent).toContain(ui.en.px_st_part);
        expect(r.querySelector('.neg')).not.toBeNull();
    });
    it('shows the suppliers with what is owed to each', async () => {
        const el = await mount(Bills, props());
        await click(q(el, 'px-tab-suppliers'));
        expect(qa(el, 'px-supplier')[0].textContent).toContain('1,000');
        expect(qa(el, 'px-supplier')[0].querySelector('a').getAttribute('href')).toBe('/suppliers/1');
    });
    it('adding a supplier needs a name and goes to the right address', async () => {
        const el = await mount(Bills, props());
        await click(q(el, 'px-supplier-open'));
        expect(q(el, 'px-s-save').disabled).toBe(true);
        await type(q(el, 'px-s-name'), 'CleanCo');
        await submit(q(el, 'px-s-name').closest('form'));
        expect(lastCall('/suppliers').data).toMatchObject({ name: 'CleanCo' });
    });
});

describe('the bill form', () => {
    const props = (over = {}) => ({ suppliers: [{ id: 1, name: 'MedSupply', name_ar: null }], categories: [{ id: 1, name: 'Rent', name_ar: null }], branch_list: [{ id: 1, name: 'Main', name_ar: null }], branch: 1, currency: 'EGP', today: '2026-11-02', vat: { on: true, rate: 14 }, wht: { on: true, rate: 1 }, ...over });
    const fill = async (el) => { await type(q(el, 'px-supplier'), '1'); q(el, 'px-supplier').dispatchEvent(new Event('change', { bubbles: true })); const line = q(el, 'px-line'); const inputs = line.querySelectorAll('input'); await type(inputs[0], 'Rent'); await type(inputs[1], '1000'); await pick(q(el, 'px-line-category'), '1'); };

    it('asks for the branch only when there are several, and sends the one that was picked', async () => {
        expect(q(await mount(BillForm, props()), 'px-branch')).toBeNull();
        reset();
        ctx.errors = { branch_id: 'Pick your branch.' };
        const el = await mount(BillForm, props({ branch_list: [{ id: 1, name: 'Main', name_ar: null }, { id: 2, name: 'Dokki', name_ar: null }] }));
        const sel = q(el, 'px-branch');
        expect(sel.value).toBe('1');
        expect(sel.closest('.fld').textContent).toContain('Pick your branch.');
        sel.value = '2'; sel.dispatchEvent(new Event('change', { bubbles: true })); await tick();
        await fill(el);
        await submit(el.querySelector('form'));
        expect(lastCall('/bills').data.branch_id).toBe(2);
    });
    it('the summary follows the lines, the VAT and the withholding exactly as the sheet says', async () => {
        const el = await mount(BillForm, props());
        await fill(el);
        expect(q(el, 'px-sum-payable').textContent).toContain('1,000');
        await click(q(el, 'px-vat'));
        expect(q(el, 'px-sum-vat').textContent).toContain('140');
        await click(q(el, 'px-wht'));
        expect(q(el, 'px-sum-wht').textContent).toContain('10');
        expect(q(el, 'px-sum-payable').textContent).toContain('1,130');
        await type(q(el, 'px-wht-rate'), '5');
        expect(q(el, 'px-sum-payable').textContent).toContain('1,090');
    });
    it('shows no VAT or withholding switch when the clinic does not use them', async () => {
        const el = await mount(BillForm, props({ vat: { on: false, rate: 14 }, wht: { on: false, rate: 1 } }));
        expect(q(el, 'px-vat')).toBeNull(); expect(q(el, 'px-wht')).toBeNull();
    });
    it('cannot be saved without a supplier and an amount, and a line can be added', async () => {
        const el = await mount(BillForm, props());
        expect(q(el, 'px-save').disabled).toBe(true);
        await click(q(el, 'px-add-line'));
        expect(qa(el, 'px-line')).toHaveLength(2);
    });
    it('a line waits until somebody chooses what it is for', async () => {
        const el = await mount(BillForm, props());
        await fill(el);
        expect(q(el, 'px-save').disabled).toBe(false);
        await pick(q(el, 'px-line-category'), '');
        expect(q(el, 'px-save').disabled).toBe(true);
    });
    it('sends the bill without its empty lines', async () => {
        const el = await mount(BillForm, props());
        await fill(el);
        await click(q(el, 'px-add-line'));
        await submit(q(el, 'px-supplier').closest('form'));
        const c = lastCall('/bills');
        expect(c.method).toBe('post');
        expect(c.data.supplier_id).toBe(1);
        expect(c.data.lines).toEqual([{ category_id: 1, description: 'Rent', amount: 1000 }]);
    });
});

describe('a bill and paying it', () => {
    const bill = (over = {}) => ({
        id: 3, number: 'BL-2026-11-00001', ref: null, date: '2026-11-01', due: null, supplier: { id: 1, name: 'MedSupply', name_ar: null }, net: 1000, vat_rate: 14, vat: 140, wht_rate: 1, wht: 10, payable: 1130, paid: 0, balance: 1130,
        status: 'unpaid', notes: null, cancel_reason: null, has_receipt: false, entry_id: 9, lines: [{ description: 'Rent', category: { name: 'Rent', name_ar: null }, amount: 1000 }], payments: [], ...over,
    });
    const props = (over = {}) => ({ bill: bill(), currency: 'EGP', today: '2026-11-02', branch: 1, balances: { cash: 300, bank: 5000 }, can_pay: true, ...over });
    const pay = (id = 11, status = 'posted') => ({ id, number: 'PY-1', date: '2026-11-02', amount: 100, paid_from: 'cash', reference: null, status, void_reason: null });

    it('shows what the supplier is owed after VAT and the tax withheld', async () => {
        const el = await mount(BillShow, props());
        const s = q(el, 'px-bill-summary').textContent;
        expect(s).toContain('1,130'); expect(s).toContain('140'); expect(s).toContain('10');
        expect(q(el, 'px-status').textContent).toBe(ui.en.px_st_unpaid);
    });
    it('Pay starts with the whole balance, says what is available, and sends the payment', async () => {
        const el = await mount(BillShow, props());
        await click(q(el, 'px-pay-open'));
        expect(q(el, 'px-pay-amount').value).toBe('1130');
        expect(q(el, 'px-available').textContent).toContain('300'); expect(q(el, 'px-available').textContent).toContain('5,000');
        await type(q(el, 'px-pay-amount'), '400');
        await click(q(el, 'px-pay-bank'));
        await submit(q(el, 'px-pay-amount').closest('form'));
        const c = lastCall('/bills/3/pay');
        expect(c.data).toMatchObject({ amount: 400, paid_from: 'bank', paid_on: '2026-11-02' });
    });
    it('shows the refusal when the money is not enough', async () => {
        ctx.errors = { amount: 'The bank balance is not enough.' };
        const el = await mount(BillShow, props());
        await click(q(el, 'px-pay-open'));
        expect(q(el, 'px-pay-error').textContent).toContain('not enough');
    });
    it('offers Cancel only while nothing is paid, and Pay only while something is owed', async () => {
        const a = await mount(BillShow, props());
        expect(q(a, 'px-cancel-open')).not.toBeNull();
        reset();
        const b = await mount(BillShow, props({ bill: bill({ payments: [pay()], paid: 100, balance: 1030, status: 'part' }) }));
        expect(q(b, 'px-cancel-open')).toBeNull();
        expect(q(b, 'px-pay-open')).not.toBeNull();
        reset();
        const c = await mount(BillShow, props({ bill: bill({ payments: [pay()], paid: 1130, balance: 0, status: 'paid' }) }));
        expect(q(c, 'px-pay-open')).toBeNull();
    });
    it('a cancelled bill offers nothing', async () => {
        const el = await mount(BillShow, props({ bill: bill({ status: 'cancelled', balance: 0, cancel_reason: 'Wrong supplier' }) }));
        expect(q(el, 'px-pay-open')).toBeNull(); expect(q(el, 'px-cancel-open')).toBeNull();
        expect(el.textContent).toContain('Wrong supplier');
    });
    it('a payment is voided with a reason, and a voided payment has no button', async () => {
        const el = await mount(BillShow, props({ bill: bill({ payments: [pay(11), pay(12, 'voided')], paid: 100, balance: 1030, status: 'part' }) }));
        expect(qa(el, 'px-void-payment')).toHaveLength(1);
        await click(q(el, 'px-void-payment'));
        expect([...document.querySelectorAll('.mdl .mf button')].map((b) => b.textContent.trim())).toEqual(['Back', 'Void the payment']);
        await type(q(el, 'px-reason'), 'Wrong amount');
        await submit(q(el, 'px-reason').closest('form'));
        expect(lastCall('/bill-payments/11/void').data).toEqual({ reason: 'Wrong amount' });
    });
    it('shows the note, and nothing when there is none', async () => {
        expect(q(await mount(BillShow, props({ bill: bill({ notes: 'Ask for the delivery note' }) })), 'px-bill-notes').textContent).toContain('Ask for the delivery note');
        reset();
        expect(q(await mount(BillShow, props()), 'px-bill-notes')).toBeNull();
    });
    it('a refusal from an earlier window is not shown in the next one', async () => {
        ctx.errors = { reason: 'The reason is too short.' };
        const el = await mount(BillShow, props());
        await click(q(el, 'px-cancel-open'));
        expect(document.querySelector('.mdl').textContent).not.toContain('too short');
    });
    it('cancelling the bill sends the reason to the bill', async () => {
        const el = await mount(BillShow, props());
        await click(q(el, 'px-cancel-open'));
        await type(q(el, 'px-reason'), 'Duplicate');
        await submit(q(el, 'px-reason').closest('form'));
        expect(lastCall('/bills/3/cancel').data).toEqual({ reason: 'Duplicate' });
    });
    it('someone who may not pay sees the bill but no money buttons', async () => {
        const el = await mount(BillShow, props({ can_pay: false, bill: bill({ payments: [pay()], paid: 100, balance: 1030, status: 'part' }) }));
        expect(q(el, 'px-pay-open')).toBeNull(); expect(q(el, 'px-cancel-open')).toBeNull(); expect(q(el, 'px-void-payment')).toBeNull();
    });
});

describe('where the cash of an expense came from', () => {
    const open = { id: 5, branch_id: 1, number: 'SH-5', cashier: 'Hany', open: true, left: 500, opened: '2026-11-02' };
    const short = { id: 4, branch_id: 1, number: 'SH-4', cashier: 'Mona', open: false, left: 350, opened: '2026-11-01' };
    const page = (drawers, over = {}) => ({ expenses: pager, filters: { q: '', status: '', category: '', from: '', to: '' }, categories: [{ id: 2, name: 'Rent', name_ar: 'إيجار', account_code: '5300' }], accounts: [],
        branch_list: [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }, { id: 2, name: 'Nasr', name_ar: 'نصر' }], branch: 1, currency: 'EGP', today: '2026-11-02', vat: { on: false, rate: 14 }, balances: { cash: 900, bank: 100 }, month_total: 0, can_manage_categories: false, drawers, ...over });
    const fill = async (el, net) => { await click(q(el, 'px-new')); await pick(q(document, 'px-category'), 2); await type(q(document, 'px-what'), 'Electricity'); await type(q(document, 'px-net'), net); };

    it('offers the open drawers of the branch, and a closed one when half of the amount is missing there', () => {
        const ids = (branch, total) => drawerChoices([open, short], branch, total).map((d) => d.id);
        expect(ids(1, 0)).toEqual([5]); expect(ids(1, 700)).toEqual([5, 4]); expect(ids(1, 700.01)).toEqual([5]); expect(ids(2, 100)).toEqual([]);
    });
    it('nothing is chosen for the person, and Save waits for the choice', async () => {
        const el = await mount(Expenses, page([open, short])); await fill(el, '400');
        expect(q(document, 'px-drawer').value).toBe(''); expect(q(document, 'px-save').disabled).toBe(true);
        await pick(q(document, 'px-drawer'), 4);
        expect(q(document, 'px-drawer-over').textContent).toContain('50');
        expect(q(document, 'px-save').disabled).toBe(false);
        await submit(q(document, 'px-save').closest('form'));
        expect(lastCall('/expenses').data).toMatchObject({ paid_from: 'cash', drawer: 4 });
    });
    it('a choice that no longer fits is dropped: another amount, the bank', async () => {
        const el = await mount(Expenses, page([open, short])); await fill(el, '400');
        await pick(q(document, 'px-drawer'), 4); await type(q(document, 'px-net'), '900');
        expect(q(document, 'px-drawer').value).toBe('');
        await pick(q(document, 'px-drawer'), 'safe'); await click(q(document, 'px-from-bank'));
        expect(q(document, 'px-drawer')).toBeNull(); expect(q(document, 'px-save').disabled).toBe(false);
        await submit(q(document, 'px-save').closest('form'));
        expect(lastCall('/expenses').data.drawer).toBe('');
    });
    it('no drawer, no question', async () => {
        const el = await mount(Expenses, page([])); await fill(el, '400');
        expect(q(document, 'px-drawer')).toBeNull(); expect(q(document, 'px-save').disabled).toBe(false);
    });
    it('voiding after the shift was closed asks what happened to the money', async () => {
        const row = (over) => ({ id: 9, number: 'EX-9', date: '2026-11-02', description: 'Electricity', category: { name: 'Rent' }, net: 400, vat: 0, total: 400, paid_from: 'cash', status: 'posted', shift: 'SH-4', drawer_closed: true, ...over });
        const el = await mount(Expenses, page([], { expenses: { ...pager, data: [row()] } }));
        expect(q(el, 'px-expense').textContent).toContain('SH-4');
        await click(q(el, 'px-void')); await type(q(document, 'px-reason'), 'Typed wrong');
        expect(q(document, 'px-void-confirm').disabled).toBe(true);
        await click(q(document, 'px-money-returned'));
        expect(document.querySelector('.mdl').textContent).toContain('400 EGP');
        await submit(q(document, 'px-reason').closest('form'));
        expect(lastCall('/expenses/9/void').data).toEqual({ reason: 'Typed wrong', money: 'returned' });
    });
    it('a row that left the list keeps its window, with the reason', async () => {
        const row = { id: 9, number: 'EX-9', date: '2026-11-02', description: 'Electricity', category: { name: 'Rent' }, net: 400, vat: 0, total: 400, paid_from: 'cash', status: 'posted', shift: null, drawer_closed: false };
        const list = reactive({ ...pager, data: [row] });
        const el = await mount(Expenses, page([], { expenses: list }));
        await click(q(el, 'px-void')); await type(q(document, 'px-reason'), 'Typed wrong');
        list.data = []; await tick();
        expect(document.querySelector('.mdl').textContent).toContain('EX-9');
        expect(q(document, 'px-reason').value).toBe('Typed wrong');
        await click(button(document.querySelector('.mdl'), ui.en.back));
        expect(q(document, 'px-reason')).toBeNull();
    });
    it('the shift is closed while the window is open: the question appears', async () => {
        const row = (c) => ({ id: 9, number: 'EX-9', date: '2026-11-02', description: 'Electricity', category: { name: 'Rent' }, net: 400, vat: 0, total: 400, paid_from: 'cash', status: 'posted', shift: 'SH-4', drawer_closed: c });
        const list = reactive({ ...pager, data: [row(false)] });
        const el = await mount(Expenses, page([], { expenses: list }));
        await click(q(el, 'px-void')); await type(q(document, 'px-reason'), 'Typed wrong');
        expect(q(document, 'px-money-mistake')).toBeNull();
        list.data = [row(true)]; await tick();
        expect(q(document, 'px-reason').value).toBe('Typed wrong');
        expect(q(document, 'px-void-confirm').disabled).toBe(true);
        await click(q(document, 'px-money-mistake'));
        await submit(q(document, 'px-reason').closest('form'));
        expect(lastCall('/expenses/9/void').data).toEqual({ reason: 'Typed wrong', money: 'mistake' });
    });
});

describe('a supplier\'s statement', () => {
    it('lists bills and payments with the running balance and what is owed now', async () => {
        const rows = [{ date: '2026-11-01', id: 3, kind: 'bill', number: 'BL-1', debit: 1130, credit: 0, balance: 1130 }, { date: '2026-11-02', id: 3, kind: 'payment', number: 'PY-1', debit: 0, credit: 400, balance: 730 }];
        const el = await mount(SupplierPage, { supplier: { id: 1, name: 'MedSupply', name_ar: null, phone: null, owed: 730 }, rows, owed: 730, currency: 'EGP' });
        expect(qa(el, 'px-stmt-row')).toHaveLength(2);
        expect(q(el, 'px-stmt-owed').textContent).toContain('730');
    });
    it('shows the phone and the tax number, with a dash for what is missing', async () => {
        const page = (over) => ({ supplier: { id: 1, name: 'MedSupply', name_ar: null, phone: null, tax_number: null, owed: 0, ...over }, rows: [], owed: 0, currency: 'EGP' });
        const full = q(await mount(SupplierPage, page({ phone: '0100', tax_number: '555-111' })), 'px-supplier-card').textContent;
        expect(full).toContain('0100'); expect(full).toContain('555-111'); expect(full).not.toContain('—');
        reset();
        expect(q(await mount(SupplierPage, page()), 'px-supplier-card').textContent.match(/—/g)).toHaveLength(2);
    });
    it('Edit opens with what is saved now, and sends the change', async () => {
        const p = reactive({ supplier: { id: 1, name: 'MedSupply', name_ar: null, phone: '0100', tax_number: null, owed: 0 }, rows: [], owed: 0, currency: 'EGP' });
        const el = await mount(SupplierPage, p);
        await click(q(el, 'px-supplier-edit'));
        expect(q(document, 'px-s-name').value).toBe('MedSupply'); expect(q(document, 'px-s-phone').value).toBe('0100');
        await type(q(document, 'px-s-tax'), '555-111');
        await submit(q(document, 'px-s-name').closest('form'));
        const c = lastCall('/suppliers/1');
        expect(c).toMatchObject({ method: 'patch', data: { name: 'MedSupply', name_ar: '', phone: '0100', tax_number: '555-111' } });
        p.supplier = { ...p.supplier, tax_number: '555-111' }; c.options.onSuccess(); await tick();
        expect(q(document, 'px-s-name')).toBeNull();
        await click(q(el, 'px-supplier-edit'));
        expect(q(document, 'px-s-tax').value).toBe('555-111');
        await type(q(document, 'px-s-name'), ' ');
        expect(q(document, 'px-s-save').disabled).toBe(true);
    });
});

describe('wording', () => {
    it('every wording used by these screens exists in English and Arabic', () => {
        const files = ['Expenses/Index', 'Bills/Index', 'Bills/Form', 'Bills/Show', 'Bills/Supplier'];
        for (const f of files) {
            const src = readFileSync(`resources/js/Pages/${f}.vue`, 'utf8');
            const keys = new Set([...src.matchAll(/t\('(px_[a-z_]*[a-z])'/g)].map((m) => m[1]));
            for (const k of keys) { expect(ui.en[k], `${f}: ${k}`).toBeTruthy(); expect(ui.ar[k], `${f}: ${k}`).toBeTruthy(); }
        }
        for (const k of ['unpaid', 'part', 'paid', 'cancelled']) { expect(ui.en['px_st_' + k]).toBeTruthy(); expect(ui.ar['px_st_' + k]).toBeTruthy(); }
        for (const k of ['drawer_open', 'drawer_closed', 'void_mistake', 'void_returned', 'void_mistake_note', 'void_returned_note']) { expect(ui.en['px_' + k]).toBeTruthy(); expect(ui.ar['px_' + k]).toBeTruthy(); }
        for (const k of ['cash', 'bank']) { expect(ui.en['px_from_' + k]).toBeTruthy(); expect(ui.ar['px_from_' + k]).toBeTruthy(); }
        for (const k of ['expense', 'bill', 'bill_payment']) { expect(ui.en['au_kind_' + k]).toBeTruthy(); expect(ui.ar['au_kind_' + k]).toBeTruthy(); }
    });
});

describe('a cost of the whole clinic', () => {
    const branch_list = [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }, { id: 2, name: 'Nasr', name_ar: 'نصر' }];
    const drawer = { id: 5, branch_id: 2, number: 'SH-5', cashier: 'Hany', open: true, left: 7000, opened: '2026-11-02' };
    const expenses = (over = {}) => ({ expenses: pager, filters: { q: '', status: '', category: '', from: '', to: '' }, categories: [{ id: 1, name: 'Marketing', name_ar: 'التسويق' }], accounts: [], branch_list, branch: 1, all_branches: true,
        currency: 'EGP', today: '2026-11-02', vat: { on: false, rate: 14 }, balances: { cash: 900, bank: 100 }, month_total: 0, can_manage_categories: false, drawers: [drawer], ...over });
    const options = (sel) => [...sel.options].map((o) => o.textContent);
    const fill = async (el) => { await click(q(el, 'px-new')); await pick(q(document, 'px-category'), 1); await type(q(document, 'px-what'), 'Ad'); await type(q(document, 'px-net'), '6000'); };
    const send = () => submit(q(document, 'px-net').closest('form'));

    it.each(['en', 'ar'])('is where the expense form starts, and the cash of a branch is asked for (%s)', async (lang) => {
        ctx.locale = lang;
        await fill(await mount(Expenses, expenses()));
        expect(q(document, 'px-branch').value).toBe('');
        expect(options(q(document, 'px-branch'))[0]).toBe(ui[lang].fa_shared);
        expect(q(document, 'px-cash-branch').closest('.fld').textContent).toContain(ui[lang].px_f_cash_branch);
        expect(q(document, 'px-drawer')).toBeNull();                        // Maadi has no drawer open
        await pick(q(document, 'px-cash-branch'), 2);
        await pick(q(document, 'px-drawer'), 5);
        await send();
        expect(lastCall('/expenses').data).toMatchObject({ branch_id: '', cash_branch_id: 2, drawer: 5, paid_from: 'cash' });
    });
    it('from the bank asks for no branch', async () => {
        await fill(await mount(Expenses, expenses()));
        await click(q(document, 'px-from-bank'));
        expect(q(document, 'px-cash-branch')).toBeNull();
    });
    it('is not where the form starts when a branch is picked at the top, and nothing is asked in a clinic with one branch', async () => {
        await fill(await mount(Expenses, expenses({ all_branches: false, branch: 2 })));
        expect([q(document, 'px-branch').value, q(document, 'px-cash-branch')]).toEqual(['2', null]);
        reset();
        await fill(await mount(Expenses, expenses({ all_branches: false, branch_list: branch_list.slice(0, 1), drawers: [] })));
        expect([q(document, 'px-branch'), q(document, 'px-cash-branch')]).toEqual([null, null]);
        await send();
        expect(lastCall('/expenses').data.branch_id).toBe(1);
    });
    it('says so in the list', async () => {
        const row = (id, shared) => ({ id, number: `EX-${id}`, date: '2026-11-02', description: 'Ad', category: { name: 'Marketing' }, net: 1, vat: 0, total: 1, paid_from: 'cash', shift: null, shared, status: 'posted' });
        const el = await mount(Expenses, expenses({ expenses: { ...pager, total: 2, from: 1, to: 2, data: [row(1, true), row(2, false)] } }));
        expect(qa(el, 'px-expense').map((r) => !!q(r, 'px-shared'))).toEqual([true, false]);
    });

    const bill = (over = {}) => mount(BillForm, { suppliers: [], categories: [], branch_list, branch: 1, all_branches: true, currency: 'EGP', today: '2026-11-02', vat: { on: false, rate: 14 }, wht: { on: false, rate: 1 }, ...over });
    it('is where the bill form starts, unless a branch is picked at the top', async () => {
        const el = await bill();
        expect([q(el, 'px-branch').value, options(q(el, 'px-branch'))]).toEqual(['', [ui.en.fa_shared, 'Maadi', 'Nasr']]);
        reset();
        expect(q(await bill({ all_branches: false, branch: 2 }), 'px-branch').value).toBe('2');
    });
    it('is paid with the cash of the branch that is chosen', async () => {
        const props = (over) => ({ bill: { id: 3, number: 'BL-1', date: '2026-11-01', supplier: { id: 1, name: 'Nile' }, shared: true, net: 6000, vat: 0, wht: 0, payable: 6000, paid: 0, balance: 6000, status: 'unpaid', lines: [], payments: [] },
            currency: 'EGP', today: '2026-11-02', branch: 1, balances: { cash: 900, bank: 100 }, can_pay: true, ...over });
        const el = await mount(BillShow, props({ pay_branches: [{ ...branch_list[0], cash: 900 }, { ...branch_list[1], cash: 7000 }] }));
        expect(q(el, 'px-shared').textContent).toBe(ui.en.fa_shared);
        await click(q(el, 'px-pay-open'));
        expect(q(document, 'px-available').textContent).toContain('900');
        await pick(q(document, 'px-pay-branch'), 2);
        expect(q(document, 'px-available').textContent).toContain('7,000');
        await submit(q(document, 'px-pay-amount').closest('form'));
        expect(lastCall('/bills/3/pay').data).toMatchObject({ amount: 6000, branch_id: 2 });
        reset();
        await click(q(await mount(BillShow, props()), 'px-pay-open'));       // a bill of a branch
        expect(q(document, 'px-pay-branch')).toBeNull();
    });
});

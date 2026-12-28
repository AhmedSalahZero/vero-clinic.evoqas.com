// @vitest-environment jsdom
// Vero Clinics — invoice screen behaviour tests (run: npm test)
// Location: tests/js/invoiceEditor.spec.js
// Not "does it open" but "does it work": adding and removing services, the automatic saving while typing,
// currencies, the discount choice, and the pop-ups for payments, voiding, cancelling and credit notes.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Show } = await import('@/Pages/Invoices/Show.vue');

const pat = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل' };
const line = (id, name, qty, price, extra = {}) => ({ id, service_id: id, package_id: null, name, name_ar: name, quantity: qty, unit_price: price, standard_price: price, covered: true, needs_approval: false, approval_number: null, taxable: false, amount: qty * price, discount: 0, vat: 0, total: qty * price, ...extra });
const invoice = (over = {}) => ({ id: 5, number: null, status: 'draft', invoice_date: '2026-11-02', visit_id: null, patient: pat, doctor: { id: 1, name: 'Dr. Layla Hamdy' }, insurer: null, contract: null, currency: 'EGP', exchange_rate: 1,
    total_foreign: null, subtotal: 450, discount_type: 'percent', discount_value: 0, discount_amount: 0, discount_percent: 0, discount_reason: null, discount_approved: false, vat_rate: 14, vat_amount: 0, total: 450,
    copay_percent: null, patient_share: 450, insurer_share: 0, wht_rate: null, wht_amount: 0, notes: null, issued_at: null, cancelled_at: null, cancel_reason: null, ...over });
const base = (over = {}) => ({
    invoice: invoice(), lines: [line(1, 'General consultation', 1, 450)], entries: [], problems: {},
    can: { edit: true, delete: false, change_issued: false, cancel_draft: true, approve_discount: false },
    catalog: [{ id: 1, code: 'S01', name: 'General consultation', name_ar: 'كشف عام', category: 'cons', price: 450, taxable: false }, { id: 2, code: 'S02', name: 'Laser session', name_ar: 'جلسة ليزر', category: 'derm', price: 1000, taxable: true }],
    packages: [], currencies: { main: 'EGP', extra: ['USD'], rates: { USD: 50 } }, clinic: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو', branch: null }, my_limit: 10, ...over,
});
const lineRows = (el) => [...el.querySelectorAll('table.tbl.dense tbody tr')].filter((r) => r.querySelector('input.qty'));
const put = vi.fn();

beforeEach(() => {
    reset();
    vi.useFakeTimers();
    put.mockReset();
    put.mockImplementation(async (url, payload) => ({ data: { invoice: invoice(), lines: [], problems: {}, can: base().can } }));
    window.axios = { put };
});
afterEach(() => vi.useRealTimers());

describe('adding and removing services on a draft', () => {
    it('adds a service from the list, and adding it again raises the quantity instead of a second line', async () => {
        const el = await mount(Show, base({ lines: [] }));
        expect(lineRows(el).length).toBe(0);
        expect(el.textContent).toContain(ui.en.vs_svc_none);
        const list = el.querySelector('select.inp.sm');
        await pick(list, 's:2'); await click(button(el, ui.en.vs_add));
        expect(lineRows(el).length).toBe(1);
        expect(lineRows(el)[0].querySelector('input.qty').value).toBe('1');
        await pick(list, 's:2'); await click(button(el, ui.en.vs_add));
        expect(lineRows(el).length).toBe(1);
        expect(lineRows(el)[0].querySelector('input.qty').value).toBe('2');
        expect(lineRows(el)[0].textContent).toContain('2,000');                // 2 x 1,000
    });

    it('the Add button stays off until a service is chosen', async () => {
        const el = await mount(Show, base());
        expect(button(el, ui.en.vs_add).disabled).toBe(true);
        await pick(el.querySelector('select.inp.sm'), 's:1');
        expect(button(el, ui.en.vs_add).disabled).toBe(false);
    });

    it('removing the last line leaves the empty message and switches Issue off', async () => {
        const el = await mount(Show, base());
        expect(button(el, ui.en.inv_issue).disabled).toBe(false);
        await click(el.querySelector('button.ib[aria-label]'));
        expect(lineRows(el).length).toBe(0);
        expect(el.textContent).toContain(ui.en.vs_svc_none);
        expect(button(el, ui.en.inv_issue).disabled).toBe(true);
    });

    it('shows a line amount of quantity x price as the quantity is typed', async () => {
        const el = await mount(Show, base());
        await type(el.querySelector('input.qty'), '3');
        expect(lineRows(el)[0].textContent).toContain('1,350');
    });
});

describe('saving while typing', () => {
    it('waits a moment, then sends the whole draft once', async () => {
        const el = await mount(Show, base());
        await type(el.querySelector('input.qty'), '3');
        expect(put).not.toHaveBeenCalled();                                   // not on every key
        await vi.advanceTimersByTimeAsync(500);
        expect(put).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(400);
        expect(put).toHaveBeenCalledTimes(1);
        const [url, payload] = put.mock.calls[0];
        expect(url).toBe('/invoices/5');
        expect(payload.lines).toEqual([{ service_id: 1, quantity: 3, covered: true, approval_number: null }]);
    });

    it('several quick changes make a single save', async () => {
        const el = await mount(Show, base());
        const qty = el.querySelector('input.qty');
        await type(qty, '2'); await vi.advanceTimersByTimeAsync(300);
        await type(qty, '4'); await vi.advanceTimersByTimeAsync(300);
        await type(qty, '5'); await vi.advanceTimersByTimeAsync(900);
        expect(put).toHaveBeenCalledTimes(1);
        expect(put.mock.calls[0][1].lines[0].quantity).toBe(5);
    });

    it('does not save when nothing really changed', async () => {
        const el = await mount(Show, base());
        await type(el.querySelector('input.qty'), '1');
        await vi.advanceTimersByTimeAsync(2000);
        expect(put).not.toHaveBeenCalled();
    });

    it('tells the person when it is saving and when it has saved', async () => {
        const el = await mount(Show, base());
        await type(el.querySelector('input.qty'), '2');
        expect(el.textContent).toContain(ui.en.inv_saving);
        await vi.advanceTimersByTimeAsync(900);
        await tick();
        expect(el.textContent).toContain(ui.en.inv_saved);
    });

    it('shows the server\'s complaint next to the field it is about', async () => {
        put.mockRejectedValueOnce({ response: { data: { errors: { discount_reason: ['A reason is needed for a discount'] } } } });
        const el = await mount(Show, base());
        await type(el.querySelector('input[type=number][step="0.01"]'), '10');
        await vi.advanceTimersByTimeAsync(900); await tick();
        expect(el.textContent).toContain('A reason is needed for a discount');
    });
});

describe('discount, currency and cover choices', () => {
    it('switching the discount from % to an amount is saved as such', async () => {
        const el = await mount(Show, base());
        await click(button(el, ui.en.inv_discount_amt));
        await type(el.querySelector('input[type=number][step="0.01"]'), '50');
        await vi.advanceTimersByTimeAsync(900);
        expect(put.mock.calls[0][1]).toMatchObject({ discount_type: 'amount', discount_value: 50 });
    });

    it('choosing another currency is saved, then the rate box appears with the last rate used; going back to the main currency hides it', async () => {
        // The server answers a save with the invoice as it now stands: in USD, at the company's last rate (50).
        put.mockImplementationOnce(async () => ({ data: { invoice: invoice({ currency: 'USD', exchange_rate: 50 }), lines: [line(1, 'General consultation', 1, 450)], problems: {}, can: base().can } }));
        const el = await mount(Show, base());
        const cur = [...el.querySelectorAll('select.inp')].find((s) => [...s.options].some((o) => o.value === 'USD'));
        expect(el.querySelector('input[step="0.0001"]')).toBeNull();           // no rate box in the main currency
        await pick(cur, 'USD');
        await vi.advanceTimersByTimeAsync(900); await tick();
        expect(put.mock.calls[0][1]).toMatchObject({ currency: 'USD' });
        expect(el.querySelector('input[step="0.0001"]').value).toBe('50');
        await pick(cur, 'EGP');
        expect(cur.value).toBe('EGP');
    });

    it('on an insured invoice the cover switch flips a line to patient-pays and saves it', async () => {
        const insured = invoice({ insurer: { id: 1, name: 'MedNet', name_ar: 'ميدنت', type: 'insurance' }, copay_percent: 20, wht_rate: 1 });
        const el = await mount(Show, base({ invoice: insured }));
        const sw = el.querySelector('button.sw');
        expect(sw.getAttribute('aria-checked')).toBe('true');
        await click(sw);
        expect(sw.getAttribute('aria-checked')).toBe('false');
        await vi.advanceTimersByTimeAsync(900);
        expect(put.mock.calls[0][1].lines[0].covered).toBe(false);
        expect(put.mock.calls[0][1].wht_rate).toBe(1);
    });

    it('a self-pay invoice never sends a withholding rate', async () => {
        const el = await mount(Show, base());
        await type(el.querySelector('input.qty'), '2');
        await vi.advanceTimersByTimeAsync(900);
        expect(put.mock.calls[0][1].wht_rate).toBeNull();
    });
});

describe('issuing and cancelling', () => {
    it('Issue sends the invoice to the server', async () => {
        const el = await mount(Show, base());
        await click(button(el, ui.en.inv_issue)); await tick();
        expect(lastCall('/invoices/5/issue')).toBeTruthy();
    });

    it('a pending change is saved before the invoice is issued', async () => {
        const el = await mount(Show, base());
        await type(el.querySelector('input.qty'), '2');
        await click(button(el, ui.en.inv_issue)); await vi.advanceTimersByTimeAsync(10);
        expect(put).toHaveBeenCalledTimes(1);
        expect(lastCall('/invoices/5/issue')).toBeTruthy();
    });

    it('cancelling asks for a reason first and sends it', async () => {
        const el = await mount(Show, base());
        await click(button(el, ui.en.inv_cancel));
        const confirm = button(document.body, ui.en.inv_cancel_confirm);
        expect(confirm.disabled).toBe(true);                                   // no reason, no cancel
        await type(document.querySelector('.mdl input.inp'), '   ');
        expect(confirm.disabled).toBe(true);                                   // spaces are not a reason
        await type(document.querySelector('.mdl input.inp'), 'Patient left');
        expect(confirm.disabled).toBe(false);
        await submit(document.querySelector('.mdl'));
        expect(lastCall('/invoices/5/cancel').data).toEqual({ reason: 'Patient left' });
    });
});

describe('payments on an issued invoice', () => {
    const issued = (over = {}) => base({
        invoice: invoice({ status: 'issued', number: 'INV-2026-11-00001', patient_share: 1000, total: 1000 }), lines: [line(11, 'Laser session', 2, 500)],
        can: { edit: false, delete: false, change_issued: false, cancel_draft: false, approve_discount: false },
        billing: { paid: 0, credited: 0, due: 1000, pay_status: 'unpaid', payments: [], credit_notes: [], credited_quantity: {}, patient_credit: 0, shift: { id: 1 }, can_collect: true, can_credit_note: true, refund_limit: 500, unlimited_refund: false, insurer: null }, ...over });

    it('Collect opens the box with the balance already filled in, and records the payment', async () => {
        const el = await mount(Show, issued());
        await click(button(el, ui.en.py_collect));
        const box = document.querySelector('.mdl');
        expect(box.querySelector('input[step="0.01"]').value).toBe('1000');
        await type(box.querySelector('input[step="0.01"]'), '400');
        await click(button(box, ui.en.py_m_card));
        await submit(box);
        expect(lastCall('/invoices/5/payments').data).toMatchObject({ method: 'card', amount: 400, currency: 'EGP' });
    });

    it('paying in another currency asks for the rate and pre-fills the last one', async () => {
        const el = await mount(Show, issued());
        await click(button(el, ui.en.py_collect));
        const box = document.querySelector('.mdl');
        expect(box.querySelector('input[step="0.0001"]')).toBeNull();
        await pick([...box.querySelectorAll('select')].find((s) => [...s.options].some((o) => o.value === 'USD')), 'USD');
        expect(box.querySelector('input[step="0.0001"]').value).toBe('50');
    });

    it('warns when there is no open cashier shift', async () => {
        const el = await mount(Show, issued({ billing: { ...issued().billing, shift: null } }));
        await click(button(el, ui.en.py_collect));
        expect(document.querySelector('.mdl').textContent).toContain(ui.en.py_no_shift);
    });

    it('voiding a payment needs a reason', async () => {
        const pay = { id: 9, number: 'PAY-1', type: 'payment', method: 'cash', status: 'posted', amount: 400, paid_at: '10:00', amount_foreign: null, can_void: true, fx: 0, currency: 'EGP', exchange_rate: 1 };
        const el = await mount(Show, issued({ billing: { ...issued().billing, paid: 400, due: 600, pay_status: 'partial', payments: [pay] } }));
        await click(button(el, ui.en.py_void));
        const ok = button(document.body, ui.en.py_void_confirm);
        expect(ok.disabled).toBe(true);
        await type(document.querySelector('.mdl input.inp'), 'Wrong patient');
        expect(ok.disabled).toBe(false);
        await submit(document.querySelector('.mdl'));
        expect(lastCall('/payments/9/void').data).toEqual({ reason: 'Wrong patient' });
    });
});

describe('credit notes', () => {
    const issued = (billing = {}) => base({
        invoice: invoice({ status: 'issued', number: 'INV-2026-11-00001', patient_share: 1000, total: 1000 }), lines: [line(11, 'Laser session', 2, 500)],
        can: { edit: false, delete: false, change_issued: false, cancel_draft: false, approve_discount: false },
        billing: { paid: 0, credited: 0, due: 1000, pay_status: 'unpaid', payments: [], credit_notes: [], credited_quantity: {}, patient_credit: 0, shift: { id: 1 }, can_collect: true, can_credit_note: true, refund_limit: 500, unlimited_refund: false, insurer: null, ...billing } });

    it('works out the credit from the quantity typed, and stays off until there is an amount and a reason', async () => {
        const el = await mount(Show, issued());
        await click(button(el, ui.en.cn_new));
        const box = document.querySelector('.mdl');
        const issue = button(box, ui.en.cn_issue);
        expect(issue.disabled).toBe(true);
        await type(box.querySelector('input.qty'), '1');                       // 1 of 2 sessions = half of 1,000
        expect(box.textContent).toContain('500 EGP');
        expect(issue.disabled).toBe(true);                                     // still no reason
        await type(box.querySelector('.fld.full input.inp'), 'Session not done');
        expect(issue.disabled).toBe(false);
        await submit(box);
        expect(lastCall('/invoices/5/credit-notes').data).toMatchObject({ reason: 'Session not done', lines: [{ invoice_line_id: 11, quantity: 1 }] });
    });

    it('cannot credit more than what is left on the line', async () => {
        const el = await mount(Show, issued({ credited_quantity: { 11: 1 } }));
        await click(button(el, ui.en.cn_new));
        const box = document.querySelector('.mdl');
        expect(box.querySelector('input.qty').max).toBe('1');                  // one of two is already credited
        await type(box.querySelector('input.qty'), '2');
        expect(box.textContent).toContain('500 EGP');                          // capped at the one left
    });

    it('asks how to give the money back only when the patient has paid more than the invoice is now worth', async () => {
        const unpaid = await mount(Show, issued());
        await click(button(unpaid, ui.en.cn_new));
        await type(document.querySelector('.mdl input.qty'), '1');
        expect(document.querySelector('.mdl').textContent).not.toContain(ui.en.cn_settle_cash);
        reset();
        const paid = await mount(Show, issued({ paid: 1000, due: 0, pay_status: 'paid' }));
        await click(button(paid, ui.en.cn_new));
        const box = document.querySelector('.mdl');
        await type(box.querySelector('input.qty'), '1');
        for (const k of ['cash', 'bank', 'credit']) expect(box.textContent, k).toContain(ui.en['cn_settle_' + k]);
        await click(button(box, ui.en.cn_settle_credit));
        await type(box.querySelector('.fld.full input.inp'), 'Wrong item');
        await submit(box);
        expect(lastCall('/invoices/5/credit-notes').data).toMatchObject({ settlement: 'credit' });
    });
});

describe('Arabic', () => {
    it('shows the same screen with Arabic words and keeps the figures in Western digits', async () => {
        ctx.locale = 'ar';
        const el = await mount(Show, base({ lines: [line(1, 'كشف عام', 3, 450)] }));
        expect(el.textContent).toContain(ui.ar.inv_issue);
        expect(el.textContent).toContain('1,350');
        expect(/[٠-٩]/.test(el.textContent)).toBe(false);
    });
});

// @vitest-environment jsdom
// Vero Clinics — invoice screen behaviour tests (run: npm test)
// Location: tests/js/invoiceEditor.spec.js
// Not "does it open" but "does it work": adding and removing services, the automatic saving while typing,
// currencies, the discount choice, and the pop-ups for payments, voiding, cancelling and credit notes.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { router } from '@inertiajs/vue3';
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

/** What the server answers after a save. */
const answer = (over = {}, lines = []) => ({ data: { invoice: invoice(over), lines, problems: {}, can: base().can } });
const refuse = (errors, status = 422) => Object.assign(new Error('refused'), { response: { status, data: { errors, message: Object.values(errors)[0]?.[0] } } });
/** A slow server: each save waits until the test answers it. */
const slow = () => { const open = []; put.mockImplementation(() => new Promise((yes, no) => open.push({ yes, no }))); return open; };
const pass = async (ms = 900) => { await vi.advanceTimersByTimeAsync(ms); await tick(); };
const qty = (el, i = 0) => el.querySelectorAll('input.qty')[i];
const notSaved = (el) => el.querySelector('[data-not-saved]');
const consult = (n, extra) => line(1, 'General consultation', n, 450, extra);

describe('a save that is refused or lost', () => {
    it('says so by the Issue button and under the quantity, does not issue, and issues once it is corrected', async () => {
        put.mockRejectedValue(refuse({ 'lines.0.quantity': ['The quantity must be between 1 and 99.'] }));
        const el = await mount(Show, base());
        await type(qty(el), '100');
        await pass();
        expect(notSaved(el).textContent).toContain(ui.en.inv_not_saved);
        expect(notSaved(el).textContent).toContain('between 1 and 99');
        expect(lineRows(el)[0].querySelector('.err').textContent).toContain('between 1 and 99');

        await click(button(el, ui.en.inv_issue)); await pass(10);
        expect(lastCall('/invoices/5/issue')).toBeUndefined();
        expect(notSaved(el).textContent).toContain(ui.en.inv_not_issued);
        expect(button(el, ui.en.inv_issue).disabled).toBe(false);

        put.mockResolvedValue(answer({}, [consult(3)]));
        await type(qty(el), '3');
        await click(button(el, ui.en.inv_issue)); await pass(10);
        expect(ctx.calls.filter((c) => c.url === '/invoices/5/issue')).toHaveLength(1);
        expect(notSaved(el)).toBeNull();
    });

    it('typing the saved value back takes the message away', async () => {
        put.mockRejectedValue(refuse({ invoice_date: ['The date cannot be in the future.'] }));
        const el = await mount(Show, base());
        const date = el.querySelector('input[type=date]');
        await type(date, '2027-01-01'); await pass();
        expect(el.textContent).toContain('cannot be in the future');
        await type(date, '2026-11-02'); await pass();
        expect(el.textContent).not.toContain('cannot be in the future');
        expect(notSaved(el)).toBeNull();
        expect(put).toHaveBeenCalledTimes(1);
        await click(button(el, ui.en.inv_issue)); await tick();
        expect(lastCall('/invoices/5/issue')).toBeTruthy();
    });

    it('an emptied quantity is sent empty and refused, not turned into 1', async () => {
        put.mockRejectedValue(refuse({ 'lines.0.quantity': ['The quantity is required.'] }));
        const el = await mount(Show, base());
        await type(qty(el), ''); await pass();
        expect(put.mock.calls[0][1].lines[0].quantity).toBeNull();
        expect(lineRows(el)[0].textContent).toContain('The quantity is required.');
    });

    it('no answer for 20 seconds is "not saved", and Try again sends it', async () => {
        put.mockRejectedValueOnce(new Error('timeout of 20000ms exceeded'));
        const el = await mount(Show, base());
        await type(qty(el), '2'); await pass();
        expect(put.mock.calls[0][2]).toMatchObject({ timeout: 20000 });
        expect(notSaved(el).textContent).toContain(ui.en.inv_no_connection);
        put.mockResolvedValue(answer({}, [consult(2)]));
        await click(button(notSaved(el), ui.en.try_again)); await pass(10);
        expect(put).toHaveBeenCalledTimes(2);
        expect(notSaved(el)).toBeNull();
        expect(el.textContent).toContain(ui.en.inv_saved);
    });

    it('after a lost answer the old value is sent too: the server may have taken the new one', async () => {
        put.mockRejectedValueOnce(new Error('Network Error'));
        const el = await mount(Show, base());
        await type(qty(el), '2'); await pass();
        put.mockResolvedValue(answer({}, [consult(1)]));
        await type(qty(el), '1'); await pass();
        expect(put.mock.calls[1][1].lines[0].quantity).toBe(1);
        expect(put.mock.calls[1][1].touched).toEqual(['s1.quantity']);
    });
});

describe('quick edits on a slow connection', () => {
    it('1, then 2 while it is sent, then 1 again ends as 1, and two saves are never on the way together', async () => {
        const open = slow();
        const el = await mount(Show, base());
        await type(qty(el), '2'); await pass();
        await type(qty(el), '1'); await pass(3000);
        expect(put).toHaveBeenCalledTimes(1);
        open[0].yes(answer({}, [consult(2)])); await pass(10);
        expect(put).toHaveBeenCalledTimes(2);
        expect(put.mock.calls[1][1].lines[0].quantity).toBe(1);
        expect(qty(el).value).toBe('1');
        open[1].yes(answer({}, [consult(1)])); await pass(10);
        expect(qty(el).value).toBe('1');
        expect(el.textContent).toContain(ui.en.inv_saved);
        expect(put).toHaveBeenCalledTimes(2);
    });

    it('a late answer does not replace what was typed since', async () => {
        const open = slow();
        const el = await mount(Show, base());
        await type(qty(el), '2'); await pass();
        await type(qty(el), '7');
        open[0].yes(answer({}, [consult(2)])); await tick(); await tick();
        expect(qty(el).value).toBe('7');
        await pass();
        expect(put.mock.calls[1][1].lines[0].quantity).toBe(7);
    });

    it('Issue pressed twice while a save is on the way is sent once, after the save', async () => {
        const open = slow();
        const el = await mount(Show, base());
        await type(qty(el), '2');
        const press = button(el, ui.en.inv_issue);
        await click(press); press.disabled = false; await click(press);
        expect(el.querySelector('.grid.g-21').inert || el.querySelector('.grid.g-21').hasAttribute('inert')).toBe(true);
        expect(lastCall('/invoices/5/issue')).toBeUndefined();
        open[0].yes(answer({}, [consult(2)])); await pass(10);
        expect(ctx.calls.filter((c) => c.url === '/invoices/5/issue')).toHaveLength(1);
        expect(put).toHaveBeenCalledTimes(1);
    });
});

describe('two people on one draft', () => {
    it('names only the boxes changed on this page', async () => {
        const insured = invoice({ insurer: { id: 1, name: 'MedNet', name_ar: 'ميدنت', type: 'insurance' }, copay_percent: 20, wht_rate: 1 });
        const two = [consult(1, { needs_approval: true }), line(2, 'Laser session', 1, 1000)];
        put.mockImplementation(async (url, body) => answer({ ...insured, notes: body.notes }, two));
        const el = await mount(Show, base({ invoice: insured, lines: two }));
        await type(el.querySelector('textarea'), 'Call him'); await pass();
        expect(put.mock.calls[0][1].touched).toEqual(['notes']);
        await type(el.querySelector(`input[aria-label="${ui.en.inv_approval_no}"]`), 'AP-7'); await pass();
        expect(put.mock.calls[1][1].touched).toEqual(['s1.approval_number']);
        await click(el.querySelectorAll('button.sw')[1]); await pass();
        expect(put.mock.calls[2][1].touched).toContain('s2.covered');
        expect(put.mock.calls[2][1].touched).not.toContain('s1.quantity');
        await click(el.querySelectorAll('button.ib[aria-label]')[1]); await pass();
        expect(put.mock.calls[3][1].touched).toEqual(expect.arrayContaining(['s2.quantity', 's2.covered', 's2.approval_number']));
        expect(put.mock.calls[3][1].lines).toHaveLength(1);
    });

    it('takes in what somebody else chose, and does not send it back as mine', async () => {
        put.mockImplementation(async (url, body) => answer({ notes: 'Theirs', discount_value: 10, discount_reason: 'Family' }, [consult(body.lines[0].quantity)]));
        const el = await mount(Show, base({ lines: [consult(1)] }));
        await type(qty(el), '3'); await pass();
        const first = put.mock.calls[0][1];
        await type(el.querySelector('textarea'), 'Mine too'); await pass();
        const second = put.mock.calls.at(-1)[1];
        expect(first.touched).not.toContain('discount');
        expect(second).toMatchObject({ discount_value: 10, discount_reason: 'Family', notes: 'Mine too', touched: ['notes'] });
    });

    it('shows the test the lab added meanwhile', async () => {
        put.mockResolvedValue(answer({ total: 630 }, [consult(1), line(9, 'CBC', 1, 180)]));
        const el = await mount(Show, base());
        await type(el.querySelector('textarea'), 'x'); await pass();
        expect(lineRows(el)).toHaveLength(2);
        expect(el.textContent).toContain('CBC');
    });

    it('takes the withholding rate the new payer brings, and does not send the old one back', async () => {
        const insured = { insurer: { id: 1, name: 'MedNet', name_ar: 'ميدنت', type: 'insurance' }, copay_percent: 20, wht_rate: 1, invoice_date: '2026-11-01' };
        put.mockResolvedValue(answer(insured, [consult(1)]));
        const el = await mount(Show, base({ invoice: invoice({ wht_rate: 0 }) }));
        await type(el.querySelector('input[type=date]'), '2026-11-01'); await pass(); await pass(2000);
        expect(put).toHaveBeenCalledTimes(1);
        await type(el.querySelector('textarea'), 'x'); await pass();
        expect(put.mock.calls[1][1].wht_rate).toBe(1);
    });
});

describe('leaving a draft', () => {
    const visit = (over = {}) => ({ detail: { visit: { method: 'get', async: false, prefetch: false, url: new URL('/patients', window.location.href), ...over } } });
    const listener = async (props) => {
        let before; const on = vi.spyOn(router, 'on').mockImplementation((name, fn) => { if (name === 'before') before = fn; return () => {}; });
        const el = await mount(Show, props ?? base()); on.mockRestore();
        return [el, (v) => before(v)];
    };

    it('sends what was typed a moment before, also on the browser Back', async () => {
        const el = await mount(Show, base());
        await type(qty(el), '2'); await vi.advanceTimersByTimeAsync(200);
        el.__app.unmount(); await pass(10);
        expect(put).toHaveBeenCalledTimes(1);
        expect(put.mock.calls[0][1].lines[0].quantity).toBe(2);
    });

    it('sends nothing when nothing changed, and nothing after the draft is deleted', async () => {
        const el = await mount(Show, base());
        el.__app.unmount(); await pass();
        const other = await mount(Show, base({ can: { ...base().can, delete: true } }));
        await type(qty(other), '2');
        await click(button(other, ui.en.inv_delete));
        other.__app.unmount(); await pass();
        expect(put).not.toHaveBeenCalled();
    });

    it('asks only when the last change was refused, and only for another page', async () => {
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const [el, before] = await listener();
        await type(qty(el), '2');
        expect(before(visit())).toBeUndefined();                               // sent on the way out
        await pass(10);
        expect(put).toHaveBeenCalledTimes(1);
        expect(ask).not.toHaveBeenCalled();

        put.mockRejectedValue(refuse({ 'lines.0.quantity': ['No'] }));
        await type(el.querySelector('textarea'), 'more'); await pass();
        expect(before(visit({ url: new URL(window.location.href) }))).toBeUndefined();
        expect(before(visit({ method: 'post' }))).toBeUndefined();
        expect(before(visit({ async: true }))).toBeUndefined();
        expect(ask).not.toHaveBeenCalled();
        expect(before(visit())).toBe(false);
        expect(ask).toHaveBeenCalledWith(ui.en.inv_leave_unsaved);
        ask.mockReturnValue(true);
        expect(before(visit())).toBeUndefined();
        ask.mockRestore();
    });

    it('closing the tab asks while something is not saved', async () => {
        const add = vi.spyOn(window, 'addEventListener'); const off = vi.spyOn(window, 'removeEventListener');
        const el = await mount(Show, base());
        const ask = add.mock.calls.find(([name]) => name === 'beforeunload')[1];
        const close = () => { const e = new Event('beforeunload', { cancelable: true }); ask(e); return e.defaultPrevented; };
        expect(close()).toBe(false);
        await type(qty(el), '2');
        expect(close()).toBe(true);
        el.__app.unmount(); await pass(10);
        expect(off).toHaveBeenCalledWith('beforeunload', ask);
        add.mockRestore(); off.mockRestore();
    });
});

describe('the doctor of a bill made by hand', () => {
    const doctors = [{ id: 4, name: 'Dr. Dentist' }, { id: 6, name: 'Dr. Second' }];

    it('is chosen on the draft and saved', async () => {
        put.mockResolvedValue(answer({ doctor: doctors[0] }, [consult(1)]));
        const el = await mount(Show, base({ invoice: invoice({ doctor: null, doctor_fixed: false }), doctors }));
        expect(el.querySelector('#inv-doctor').value).toBe('');
        expect(el.textContent).toContain(ui.en.inv_doctor_hint);
        await pick(el.querySelector('#inv-doctor'), 4); await pass();
        expect(put.mock.calls[0][1]).toMatchObject({ doctor_id: 4, touched: ['doctor'] });
        expect(el.querySelector('.paper').textContent).toContain('Dr. Dentist');
    });

    it('is only read on the bill of a visit, and never sent', async () => {
        const el = await mount(Show, base({ invoice: invoice({ doctor_fixed: true }), doctors }));
        expect(el.querySelector('#inv-doctor')).toBeNull();
        await type(qty(el), '2'); await pass();
        expect(put.mock.calls[0][1]).not.toHaveProperty('doctor_id');
        expect(put.mock.calls[0][1].touched).toEqual(['s1.quantity']);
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

    it('choosing another currency is saved, the rate box appears at once with the last rate used, and going back to the main currency hides it', async () => {
        // The server answers a save with the invoice as it now stands: in USD, at the company's last rate (50).
        put.mockImplementationOnce(async () => ({ data: { invoice: invoice({ currency: 'USD', exchange_rate: 50 }), lines: [line(1, 'General consultation', 1, 450)], problems: {}, can: base().can } }));
        const el = await mount(Show, base());
        const cur = [...el.querySelectorAll('select.inp')].find((s) => [...s.options].some((o) => o.value === 'USD'));
        expect(el.querySelector('input[step="0.0001"]')).toBeNull();           // no rate box in the main currency
        await pick(cur, 'USD');
        expect(el.querySelector('input[step="0.0001"]').value).toBe('50');     // at once, before the save
        await vi.advanceTimersByTimeAsync(900); await tick();
        expect(put.mock.calls[0][1]).toMatchObject({ currency: 'USD', exchange_rate: 50 });
        expect(el.querySelector('input[step="0.0001"]').value).toBe('50');
        await pick(cur, 'EGP');
        expect(cur.value).toBe('EGP');
        expect(el.querySelector('input[step="0.0001"]')).toBeNull();
    });

    it('a currency used for the first time asks for its rate, and the bill is saved once it is typed', async () => {
        put.mockImplementation(async (url, body) => { if (!body.exchange_rate) throw refuse({ exchange_rate: ['Enter the exchange rate for EUR.'] }); return answer({ currency: 'EUR', exchange_rate: 55 }, [consult(1)]); });
        const el = await mount(Show, base({ currencies: { main: 'EGP', extra: ['USD', 'EUR'], rates: { USD: 50 } } }));
        await pick([...el.querySelectorAll('select.inp')].find((s) => [...s.options].some((o) => o.value === 'EUR')), 'EUR');
        expect(el.querySelector('input[step="0.0001"]').value).toBe('');
        await pass();
        expect(put.mock.calls[0][1].exchange_rate).toBeNull();
        expect(el.textContent).toContain('Enter the exchange rate for EUR.');
        await type(el.querySelector('input[step="0.0001"]'), '55'); await pass();
        expect(put.mock.calls[1][1]).toMatchObject({ currency: 'EUR', exchange_rate: 55 });
        expect(el.textContent).not.toContain('Enter the exchange rate for EUR.');
    });

    it('a currency that was refused and taken back is not sent as my choice later', async () => {
        put.mockImplementationOnce(async () => { throw refuse({ exchange_rate: ['Enter the exchange rate for EUR.'] }); });
        put.mockImplementation(async (url, body) => answer({}, [consult(body.lines[0].quantity)]));
        const el = await mount(Show, base({ lines: [consult(1)], currencies: { main: 'EGP', extra: ['EUR'], rates: {} } }));
        const cur = [...el.querySelectorAll('select.inp')].find((s) => [...s.options].some((o) => o.value === 'EUR'));
        await pick(cur, 'EUR'); await pass();
        await pick(cur, 'EGP'); await pass();
        await type(qty(el), '3'); await pass();
        expect(put.mock.calls.at(-1)[1].touched).toEqual(['s1.quantity']);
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
        const { options } = lastCall('/invoices/5/cancel');
        options.onStart(); await tick();
        await submit(document.querySelector('.mdl'));
        expect(ctx.calls.filter((c) => c.url === '/invoices/5/cancel')).toHaveLength(1);
        options.onFinish(); await tick();
        expect(document.querySelector('.mdl input.inp').value).toBe('Patient left');   // refused: the window and the reason stay
        options.onSuccess(); await tick();
        expect(document.querySelector('.mdl')).toBeNull();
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

    const currency = async (box, code) => pick([...box.querySelectorAll('select')].find((s) => [...s.options].some((o) => o.value === 'USD')), code);
    const amount = (box) => box.querySelector('input[step="0.01"]');
    const euro = { currencies: { main: 'EGP', extra: ['USD', 'EUR'], rates: { USD: 50 } } };

    it('another currency suggests what the balance comes to in it, and keeps an amount the person typed', async () => {
        const el = await mount(Show, issued({ ...euro, billing: { ...issued().billing, due: 1120 } }));
        await click(button(el, ui.en.py_collect));
        const box = document.querySelector('.mdl');
        await currency(box, 'USD');
        expect(amount(box).value).toBe('22.4');                                // 1,120 / 50
        await type(box.querySelector('input[step="0.0001"]'), '49.5');
        expect(amount(box).value).toBe('22.63');
        await currency(box, 'EUR');
        expect(amount(box).value).toBe('');                                    // no rate known
        await type(box.querySelector('input[step="0.0001"]'), '56');
        expect(amount(box).value).toBe('20');
        await currency(box, 'EGP');
        expect(amount(box).value).toBe('1120');
        await type(amount(box), '10');
        await currency(box, 'USD');
        expect(amount(box).value).toBe('10');
    });

    it('a dollar bill suggests the dollars it is printed with, also on a day with another rate', async () => {
        const el = await mount(Show, issued({ invoice: invoice({ status: 'issued', number: 'INV-1', currency: 'USD', exchange_rate: 48.5, total: 1000, total_foreign: 20.62 }) }));
        await click(button(el, ui.en.py_collect));
        const box = document.querySelector('.mdl');
        await currency(box, 'USD');
        expect(box.querySelector('input[step="0.0001"]').value).toBe('50');
        expect(amount(box).value).toBe('20.62');
    });

    it('the credit used in the same payment comes off the suggested amount', async () => {
        const el = await mount(Show, issued({ billing: { ...issued().billing, patient_credit: 300 } }));
        await click(button(el, ui.en.py_collect));
        const box = document.querySelector('.mdl');
        await type(box.querySelectorAll('input[step="0.01"]')[1], '250');
        expect(amount(box).value).toBe('750');
    });

    it('the window opens clean the second time', async () => {
        const el = await mount(Show, issued());
        await click(button(el, ui.en.py_collect));
        let box = document.querySelector('.mdl');
        await click(button(box, ui.en.py_m_card));
        await type(box.querySelector('input.inp[dir=ltr]:not([type=number])'), 'POS-77');
        await submit(box);
        lastCall('/invoices/5/payments').options.onSuccess(); await tick();
        await click(button(el, ui.en.py_collect));
        box = document.querySelector('.mdl');
        await submit(box);
        expect(lastCall('/invoices/5/payments').data).toMatchObject({ method: 'cash', reference: '', amount: 1000, currency: 'EGP' });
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
        lastCall('/invoices/5/credit-notes').options.onSuccess(); await tick();
        await click(button(el, ui.en.cn_new));
        expect(document.querySelector('.mdl .fld.full input.inp').value).toBe('');       // clean the second time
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

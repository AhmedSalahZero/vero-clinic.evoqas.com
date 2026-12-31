// @vitest-environment jsdom
// Vero Clinics — invoice buttons behaviour tests (run: npm test)
// Location: tests/js/invoiceButtons.spec.js
// The buttons around an invoice that the editor tests do not press: Issue, back to draft, delete, approve a discount,
// refresh from the visit and print. Each is pressed like a person would, and the request sent is checked.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, reset, submit, tick, type, ui } from './helpers.js';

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

const issued = (can = {}, over = {}) => base({
    invoice: invoice({ status: 'issued', number: 'INV-2026-11-00001', patient_share: 450, total: 450 }),
    can: { edit: false, delete: false, change_issued: false, cancel_draft: false, approve_discount: false, ...can },
    billing: { paid: 0, credited: 0, due: 450, pay_status: 'unpaid', payments: [], credit_notes: [], credited_quantity: {}, patient_credit: 0, shift: { id: 1 }, can_collect: true, can_credit_note: true, refund_limit: 500, unlimited_refund: false, insurer: null }, ...over });

beforeEach(() => { reset(); window.axios = { put: vi.fn(async () => ({ data: { invoice: invoice(), lines: [], problems: {}, can: base().can } })) }; });

describe('the opening balance of an insurer (an invoice without a patient)', () => {
    it.each(['en', 'ar'])('opens in %s with the insurer in place of the patient, and no link to a patient file', async (lang) => {
        ctx.locale = lang;
        const mednet = { id: 7, name: 'MedNet', name_ar: 'ميدنت', type: 'insurance' };
        const props = issued({}, { invoice: invoice({ status: 'issued', number: 'OB-1-I1', patient: null, doctor: null, insurer: mednet, patient_share: 0, insurer_share: 800, total: 800 }), lines: [] });
        const el = await mount(Show, props);
        expect(el.textContent).toContain('OB-1-I1');
        expect(el.textContent).toContain(lang === 'ar' ? 'ميدنت' : 'MedNet');
        expect(el.querySelector('a[href^="/patients/"]')).toBeNull();
    });

    it('an invoice of a patient still links to the file', async () => {
        const el = await mount(Show, issued());
        expect(el.querySelector('a[href="/patients/3"]')).not.toBeNull();
    });
});

describe('the buttons of an invoice', () => {
    it('Issue sends the invoice to be numbered and posted, stays off while it works, and comes back when finished', async () => {
        const el = await mount(Show, base());
        await click(button(el, ui.en.inv_issue));
        await tick();
        const sent = lastCall('/invoices/5/issue');
        expect(sent.method).toBe('post');
        expect(button(el, ui.en.inv_issue).disabled).toBe(true);      // cannot be pressed twice while it works
        sent.options.onFinish();
        await tick();
        expect(button(el, ui.en.inv_issue).disabled).toBe(false);
    });

    it('an issued invoice can be set back to draft by those allowed, and others do not see the button', async () => {
        const el = await mount(Show, issued({ change_issued: true }));
        await click(button(el, ui.en.inv_back_to_draft));
        expect(lastCall('/invoices/5/draft')).toMatchObject({ method: 'post' });
        reset();
        const plain = await mount(Show, issued());
        expect(button(plain, ui.en.inv_back_to_draft)).toBeUndefined();
    });

    it('an invoice of an earlier month asks first, because it is cancelled and copied', async () => {
        const el = await mount(Show, issued({ change_issued: true, makes_new: true }));
        await click(button(el, ui.en.inv_back_to_draft));
        expect(lastCall('/invoices/5/draft')).toBeUndefined();
        expect(el.textContent).toContain('will be cancelled today');
        await click(button(el, ui.en.inv_makes_new_confirm));
        expect(lastCall('/invoices/5/draft')).toMatchObject({ method: 'post' });
    });

    it('a draft is deleted by its button, only for those who may', async () => {
        const el = await mount(Show, base({ can: { edit: true, delete: true, change_issued: false, cancel_draft: true, approve_discount: false } }));
        await click(button(el, ui.en.inv_delete));
        expect(lastCall('/invoices/5')).toMatchObject({ method: 'delete' });
        reset();
        const plain = await mount(Show, base());
        expect(button(plain, ui.en.inv_delete)).toBeUndefined();
    });

    it('a discount above the persons own limit is approved by someone with a higher limit', async () => {
        const el = await mount(Show, base({ invoice: invoice({ discount_value: 20, discount_percent: 20, discount_amount: 90 }), can: { edit: true, delete: false, change_issued: false, cancel_draft: true, approve_discount: true } }));
        await click(button(el, ui.en.inv_discount_approve));
        expect(lastCall('/invoices/5/approve-discount')).toMatchObject({ method: 'post' });
        expect(lastCall('/invoices/5/approve-discount').options.preserveScroll).toBe(true);
        reset();
        const plain = await mount(Show, base());
        expect(button(plain, ui.en.inv_discount_approve)).toBeUndefined();
    });

    it('a draft made from a visit can be refreshed from that visit, and a manual one has no such button', async () => {
        const el = await mount(Show, base({ invoice: invoice({ visit_id: 9 }) }));
        await click(button(el, ui.en.inv_refresh));
        expect(lastCall('/invoices/5/refresh')).toMatchObject({ method: 'post' });
        reset();
        const manual = await mount(Show, base());
        expect(button(manual, ui.en.inv_refresh)).toBeUndefined();
    });

    it('Print opens the browser print window', async () => {
        const print = vi.fn();
        window.print = print;
        const el = await mount(Show, base());
        await click(button(el, ui.en.inv_print));
        expect(print).toHaveBeenCalledTimes(1);
    });
});

describe('voiding from the receipt', () => {
    const receipt = (over = {}) => ({ payment: { id: 9, number: 'RC-2026-11-00001', type: 'advance', status: 'posted', method: 'cash', currency: 'EGP', exchange_rate: 1, amount_foreign: null, amount: 200, cleared: 200, fx: 0, reference: null,
        paid_at: '2026-11-02 10:00', by: 'Hany', shift: 'SH-1', void_reason: null, can_void: true, ...over }, patient: pat, invoice: null, credit: 200, main_currency: 'EGP', clinic: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو' } });

    it('an advance is voided with a reason; a refusal keeps the window and the reason', async () => {
        const { default: Receipt } = await import('@/Pages/Payments/Receipt.vue');
        const el = await mount(Receipt, receipt());
        await click(button(el, ui.en.py_void));
        const box = () => document.querySelector('.mdl');
        expect(button(box(), ui.en.py_void_confirm).disabled).toBe(true);
        await type(box().querySelector('input'), 'Wrong patient');
        await submit(box());
        const { data, options } = lastCall('/payments/9/void');
        expect(data).toEqual({ reason: 'Wrong patient' });
        options.onStart(); await submit(box());
        expect(ctx.calls.filter((c) => c.url === '/payments/9/void')).toHaveLength(1);
        options.onFinish(); await tick();
        expect(box().querySelector('input').value).toBe('Wrong patient');
        options.onSuccess(); await tick();
        expect(box()).toBeNull();
    });

    it('has no button when it may not be voided', async () => {
        const { default: Receipt } = await import('@/Pages/Payments/Receipt.vue');
        expect(button(await mount(Receipt, receipt({ can_void: false })), ui.en.py_void)).toBeUndefined();
    });

    it('the credit list leads to the receipt of an advance, and only of an advance', async () => {
        const { default: CreditSources } = await import('@/Components/CreditSources.vue');
        const row = (over) => ({ date: '2026-11-02', kind: 'advance', number: 'RC-1', amount: 200, reference: null, branch: null, ...over });
        const el = await mount(CreditSources, { sources: { rows: [row({ id: 9 }), row({ id: null, number: 'RC-2' }), row({ kind: 'used', number: 'RC-3' })], older: 0 } });
        expect([...el.querySelectorAll('a')].map((a) => a.getAttribute('href'))).toEqual(['/payments/9']);
    });
});

describe('a new invoice from the list', () => {
    it('a refused one keeps the window and the patient, and a second press while it is sent does nothing', async () => {
        const { default: Invoices } = await import('@/Pages/Invoices/Index.vue');
        const el = await mount(Invoices, { invoices: { data: [], links: [], total: 0 }, filters: { q: '', status: '' }, counts: {}, tiles: {}, currency: 'EGP' });
        await click(button(el, ui.en.inv_new));
        const box = () => document.querySelector('.mdl');
        window.axios = { get: vi.fn(async () => ({ data: { patients: [pat] } })) };
        await type(box().querySelector('input'), 'Sal');
        await vi.waitFor(() => expect(box().querySelector('[role=option] button')).toBeTruthy());
        await click(box().querySelector('[role=option] button'));
        await submit(box());
        const { data, options } = lastCall('/invoices');
        expect(data).toEqual({ patient_id: 3 });
        options.onStart(); await tick();
        await submit(box());
        expect(ctx.calls.filter((c) => c.url === '/invoices')).toHaveLength(1);
        options.onFinish(); await tick();
        expect(button(box(), ui.en.save).disabled).toBe(false);
        options.onSuccess(); await tick();
        expect(box()).toBeNull();
    });
});

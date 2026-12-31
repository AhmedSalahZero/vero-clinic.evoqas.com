// @vitest-environment jsdom
// Vero Clinics — insurance claim screen behaviour tests (run: npm test)
// Location: tests/js/claimActions.spec.js
// The pop-ups of a claim: sending, the insurer's answer, the insurer's payment (with the withholding tax worked out
// live), write-offs, voiding and adding invoices. Figures are worked by hand in the comments.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { today } from '@/lib/format.js';
import { button, click, ctx, lastCall, mount, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Claim } = await import('@/Pages/Claims/Show.vue');

const patient = { code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل' };
const line = (id, number, over = {}) => ({ id, state: 'open', claimed: 912, approved: 912, paid: 0, withheld: 0, written_off: 0, reason: null, payable: 912, rejected_left: 0, outstanding: 912,
    invoice: { id: id + 10, number, date: '2026-11-02', wht_amount: 8, patient }, can_release: false, can_writeoff: true, ...over });
const claim = (status, over = {}) => ({ id: 1, number: 'CL-2026-11-00001', status, reference: 'INS-4411', notes: null, submitted_on: '2026-11-02', responded_on: '2026-11-03', claimed: 1312, approved: 912, paid: 0, withheld: 0,
    written_off: 0, payable: 912, rejected_left: 400, insurer: { id: 1, name: 'MedNet Insurance', name_ar: 'ميدنت للتأمين', credit_terms_days: 30 }, ...over });
const can = (over = {}) => ({ edit: false, submit: false, pending: false, respond: false, pay: false, writeoff: true, void: true, resubmit: false, delete: false, ...over });
const base = (over = {}) => ({ claim: claim('approved'), lines: [line(1, 'INV-1'), line(2, 'INV-2', { claimed: 400, approved: 0, payable: 0, outstanding: 400 })], payments: [], writeoffs: [], entries: [],
    pay_default: { gross: 912, withheld: 8 }, can: can({ pay: true }), methods: ['transfer', 'cheque'], currency: 'EGP', ...over });
const box = () => document.querySelector('.mdl');
const inputs = () => [...box().querySelectorAll('input.inp')];
const netShown = () => box().querySelector('.row.mt b[dir=ltr]').textContent;

beforeEach(reset);

describe('the insurer pays', () => {
    // The insurer settles 912 and the invoices carry 8 of withholding tax, so a full payment is 912 - 8 = 904 to the bank.
    it('opens with the full amount and the expected tax, and shows what reaches the bank', async () => {
        const el = await mount(Claim, base());
        await click(button(el, ui.en.cl_pay));
        const [gross, withheld] = inputs();
        expect(gross.value).toBe('912');
        expect(withheld.value).toBe('8');
        expect(netShown()).toBe('904 EGP');
    });

    it('a part payment carries its share of the tax: half the money, half the tax', async () => {
        const el = await mount(Claim, base());
        await click(button(el, ui.en.cl_pay));
        const [gross, withheld] = inputs();
        await type(gross, '456');                                           // 456 / 912 x 8 = 4
        expect(withheld.value).toBe('4');
        expect(netShown()).toBe('452 EGP');
        await type(gross, '100');                                           // 100 / 912 x 8 = 0.877 -> 0.88
        expect(withheld.value).toBe('0.88');
        expect(netShown()).toBe('99.12 EGP');
    });

    it('a tax figure typed by hand replaces the estimate and stays when the amount changes', async () => {
        const el = await mount(Claim, base());
        await click(button(el, ui.en.cl_pay));
        const [gross, withheld] = inputs();
        await type(gross, '100');
        await type(withheld, '10');
        expect(netShown()).toBe('90 EGP');
        await type(gross, '200');
        expect(inputs()[1].value).toBe('10');
        expect(netShown()).toBe('190 EGP');
    });

    it('sends the tax only when it was typed; otherwise the server works it out', async () => {
        const el = await mount(Claim, base());
        await click(button(el, ui.en.cl_pay));
        await submit(box());
        expect(lastCall('/claims/1/pay').data).toMatchObject({ method: 'transfer', gross: 912, withheld: null });
        reset();
        const again = await mount(Claim, base());
        await click(button(again, ui.en.cl_pay));
        await click(button(box(), ui.en.cl_m_cheque));
        await type(inputs()[1], '12');
        await submit(box());
        expect(lastCall('/claims/1/pay').data).toMatchObject({ method: 'cheque', withheld: '12' });
    });

    it('a second opening starts clean, not with the figures of the first', async () => {
        const el = await mount(Claim, base());
        await click(button(el, ui.en.cl_pay));
        await type(inputs()[0], '100'); await type(inputs()[1], '10');
        await click(button(box(), ui.en.cancel));
        await click(button(el, ui.en.cl_pay));
        expect(inputs()[0].value).toBe('912');
        expect(inputs()[1].value).toBe('8');
        await click(button(box(), ui.en.cl_m_cheque));
        await type(box().querySelector('input[type=date]'), '2026-11-03');
        await submit(box());
        lastCall('/claims/1/pay').options.onSuccess(); await tick();
        await click(button(el, ui.en.cl_pay));
        await submit(box());
        expect(lastCall('/claims/1/pay').data).toMatchObject({ method: 'transfer', received_on: today(), reference: null });
    });

    it('shows the server\'s complaint at the top of the screen', async () => {
        const el = await mount(Claim, base());
        await click(button(el, ui.en.cl_pay));
        await submit(box());
        lastCall('/claims/1/pay').options.onError({ gross: 'More than the insurer owes' });
        await tick();
        expect(el.textContent).toContain('More than the insurer owes');
    });
});

describe('the insurer answers', () => {
    it('starts with everything approved, and asks for a reason only for a line approved for less', async () => {
        const el = await mount(Claim, base({ claim: claim('submitted'), can: can({ respond: true }) }));
        await click(button(el, ui.en.cl_respond));
        const rows = [...box().querySelectorAll('tbody tr')];
        expect(rows.length).toBe(2);
        expect(rows[0].querySelector('input').value).toBe('912');
        expect(rows[0].querySelectorAll('input').length).toBe(1);          // fully approved: no reason box
        await type(rows[0].querySelector('input'), '500');
        expect(rows[0].querySelectorAll('input').length).toBe(2);          // part approved: a reason box appears
        await type(rows[0].querySelectorAll('input')[1], 'Over the limit');
        await submit(box());
        const sent = lastCall('/claims/1/respond').data.answers;
        expect(sent[0]).toEqual({ claim_invoice_id: 1, approved: 500, reason: 'Over the limit' });
        expect(sent[1]).toEqual({ claim_invoice_id: 2, approved: 400, reason: null });
    });

    it('only lines still open are asked about', async () => {
        const lines = [line(1, 'INV-1'), line(2, 'INV-2', { state: 'returned' })];
        const el = await mount(Claim, base({ claim: claim('submitted'), lines, can: can({ respond: true }) }));
        await click(button(el, ui.en.cl_respond));
        expect(box().querySelectorAll('tbody tr').length).toBe(1);
    });
});

describe('write-off, void and the simple buttons', () => {
    it('a write-off opens with the amount outstanding and needs a reason', async () => {
        const el = await mount(Claim, base());
        await click(el.querySelector('button.btn.line.xs'));
        expect(inputs()[0].value).toBe('912');
        const ok = button(box(), ui.en.cl_writeoff);
        expect(ok.disabled).toBe(true);
        await type(inputs()[0], '400');
        await type(inputs()[1], 'Insurer will not pay');
        expect(ok.disabled).toBe(false);
        await submit(box());
        expect(lastCall('/claims/1/writeoff').data).toEqual({ claim_invoice_id: 1, amount: 400, reason: 'Insurer will not pay' });
    });

    it('voiding a payment needs a reason and names the payment', async () => {
        const payments = [{ id: 7, number: 'IP-1', received_on: '2026-11-04', method: 'transfer', reference: null, gross: 912, withheld: 8, net: 904, status: 'posted', void_reason: null, by: 'Hany' }];
        const el = await mount(Claim, base({ payments, claim: claim('settled', { paid: 912 }), can: can() }));
        await click(button(el, ui.en.cl_void));
        expect(box().textContent).toContain('IP-1');
        expect(button(box(), ui.en.cl_void).disabled).toBe(true);
        await type(inputs()[0], 'Wrong claim');
        await submit(box());
        expect(lastCall('/claim-payments/7/void').data).toEqual({ reason: 'Wrong claim' });
    });

    it('sending takes the date and the reference, and an empty reference is sent as nothing', async () => {
        const el = await mount(Claim, base({ claim: claim('draft', { reference: null, submitted_on: null, responded_on: null }), can: can({ submit: true }) }));
        await click(button(el, ui.en.cl_submit));
        await submit(box());
        expect(lastCall('/claims/1/submit').data).toMatchObject({ reference: null });
        expect(lastCall('/claims/1/submit').data.submitted_on).toMatch(/^\d{4}-\d{2}-\d{2}$/);
    });

    it('the status buttons each go to their own address', async () => {
        const el = await mount(Claim, base({ claim: claim('submitted'), can: can({ pending: true }) }));
        await click(button(el, ui.en.cl_mark_pending));
        expect(lastCall('/claims/1/pending')).toBeTruthy();
        reset();
        const rejected = await mount(Claim, base({ claim: claim('rejected'), can: can({ resubmit: true }) }));
        await click(button(rejected, ui.en.cl_resubmit));
        expect(lastCall('/claims/1/resubmit')).toBeTruthy();
    });
});

describe('adding invoices to a draft', () => {
    it('fetches what is waiting for this insurer and sends the ticked ones', async () => {
        const get = vi.fn(async () => ({ data: { invoices: [{ id: 21, number: 'INV-21', patient, due: 300 }, { id: 22, number: 'INV-22', patient, due: 700 }] } }));
        window.axios = { get };
        const el = await mount(Claim, base({ claim: claim('draft', { submitted_on: null, responded_on: null }), can: can({ edit: true, submit: true }) }));
        await click(button(el, ui.en.cl_add_invoices)); await tick(); await tick();
        expect(get).toHaveBeenCalledWith('/claims/claimable', { params: { insurer_id: 1 } });
        const ok = button(box(), ui.en.cl_add_invoices);
        expect(ok.disabled).toBe(true);                                    // nothing ticked yet
        const boxes = box().querySelectorAll('input[type=checkbox]');
        boxes[1].checked = true; boxes[1].dispatchEvent(new Event('change', { bubbles: true })); await tick();
        expect(ok.disabled).toBe(false);
        await submit(box());
        expect(lastCall('/claims/1/add').data).toEqual({ invoice_ids: [22] });
    });

    it('says so when nothing is waiting', async () => {
        window.axios = { get: vi.fn(async () => ({ data: { invoices: [] } })) };
        const el = await mount(Claim, base({ claim: claim('draft', { submitted_on: null, responded_on: null }), can: can({ edit: true }) }));
        await click(button(el, ui.en.cl_add_invoices)); await tick(); await tick();
        expect(box().textContent).toContain(ui.en.cl_no_claimable);
    });
});

describe('Arabic', () => {
    it('works out the same net in Arabic, in Western digits', async () => {
        ctx.locale = 'ar';
        const el = await mount(Claim, base());
        await click(button(el, ui.ar.cl_pay));
        await type(inputs()[0], '456');
        expect(netShown()).toBe('452 EGP');
        expect(/[٠-٩]/.test(box().textContent)).toBe(false);
    });
});

describe('the buttons of a line', () => {
    it('are under the number of the invoice and of the payment, not in a last column', async () => {
        const paid = { id: 5, number: 'CP-1', status: 'posted', method: 'transfer', gross: 100, withheld: 0, net: 100, received_on: '2026-11-03', reference: null };
        const el = await mount(Claim, base({ lines: [line(1, 'INV-1', { can_release: true })], payments: [paid], can: can({ edit: true }) }));
        const [invoices, payments] = el.querySelectorAll('table.tbl.dense');
        for (const [table, words, columns] of [[invoices, [ui.en.cl_remove, ui.en.cl_release, ui.en.cl_writeoff], 6], [payments, [ui.en.cl_void], 5]]) {
            expect(table.querySelectorAll('thead th')).toHaveLength(columns);
            for (const w of words) expect(button(table.querySelector('tbody td'), w), w).toBeTruthy();
        }
    });
});

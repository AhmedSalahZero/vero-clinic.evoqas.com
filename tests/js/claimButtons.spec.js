// @vitest-environment jsdom
// Vero Clinics — insurance claim buttons behaviour tests (run: npm test)
// Location: tests/js/claimButtons.spec.js
// The small buttons of a claim that the pop-up tests do not press: take an invoice out of a draft, release a rejected
// invoice to be corrected, delete a draft, and the way an error from the server is shown and then cleared.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, lastCall, mount, reset, tick, ui } from './helpers.js';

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

beforeEach(reset);

describe('the small buttons of a claim', () => {
    it('a draft claim can take an invoice out, and can be deleted', async () => {
        const el = await mount(Claim, base({ claim: claim('draft'), can: can({ edit: true, delete: true, writeoff: false, void: false, pay: false }) }));
        await click(button(el, ui.en.cl_remove));
        expect(lastCall('/claims/1/remove')).toMatchObject({ method: 'post', data: { invoice_id: 11 } });
        await click(button(el, ui.en.cl_delete));
        expect(lastCall('/claims/1')).toMatchObject({ method: 'delete' });
    });

    it('an invoice the insurer rejected completely can be released to be corrected', async () => {
        const rejected = line(1, 'INV-1', { state: 'open', approved: 0, payable: 0, rejected_left: 912, can_release: true });
        const el = await mount(Claim, base({ claim: claim('rejected'), lines: [rejected], can: can({ writeoff: true, resubmit: true, pay: false }) }));
        await click(button(el, ui.en.cl_release));
        expect(lastCall('/claims/1/release')).toMatchObject({ method: 'post', data: { claim_invoice_id: 1 } });
    });

    it('those without the right see none of these buttons', async () => {
        const el = await mount(Claim, base({ can: can({ writeoff: false, void: false, pay: false }) }));
        for (const k of ['cl_remove', 'cl_release', 'cl_delete']) expect(button(el, ui.en[k]), k).toBeUndefined();
    });

    it('an error from the server is shown at the top and goes away after the next successful action', async () => {
        const el = await mount(Claim, base({ claim: claim('draft'), can: can({ edit: true, writeoff: false, void: false, pay: false }) }));
        await click(button(el, ui.en.cl_remove));
        lastCall('/claims/1/remove').options.onError({ invoice: 'This invoice is not in the claim' });
        await tick();
        expect(el.textContent).toContain('This invoice is not in the claim');
        await click(button(el, ui.en.cl_remove));
        const again = lastCall('/claims/1/remove');
        expect(again.options.preserveScroll).toBe(true);
    });
});

describe('creating a claim from the list', () => {
    it('choosing an insurer lists its waiting invoices; "select all" and single boxes pick them; Create sends the chosen ones; a refusal from the server is shown', async () => {
        const { default: Claims } = await import('@/Pages/Claims/Index.vue');
        const pat = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل' };
        const waiting = [{ id: 11, number: 'INV-1', date: '2026-11-02', due: 500, patient: pat }, { id: 12, number: 'INV-2', date: '2026-11-03', due: 250, patient: pat }];
        window.axios = { get: vi.fn().mockResolvedValue({ data: { invoices: waiting } }) };
        const paged = { data: [], links: [], from: 0, to: 0, total: 0, current_page: 1, last_page: 1, per_page: 25 };
        const el = await mount(Claims, { claims: paged, filters: { q: '', status: '' }, tab: 'claims', counts: { all: 0, draft: 0, submitted: 0, pending: 0, approved: 0, rejected: 0, settled: 0, cancelled: 0 },
            tiles: { sent: 0, approved: 0, rejected: 0, rejected_count: 0, collected: 0, avg_days: 0 }, insurers: [{ id: 1, name: 'MedNet', name_ar: 'ميدنت', claimable: 2 }], aging: null, currency: 'EGP', can_money: true });
        await click(button(el, ui.en.cl_new));
        const select = document.querySelector('.mdl select');
        select.value = '1'; select.dispatchEvent(new Event('change', { bubbles: true })); await tick(); await tick();
        const boxes = () => [...document.querySelectorAll('.mdl tbody input[type=checkbox]')];
        expect(boxes()).toHaveLength(2);
        expect(button(document.querySelector('.mdl'), ui.en.cl_create).disabled).toBe(true);
        await click(document.querySelector('.mdl thead input[type=checkbox]'));           // "select all"
        expect(boxes().every((b) => b.checked)).toBe(true);
        await click(boxes()[1]);                                                          // take one out again
        document.querySelector('.mdl form, form.mdl').dispatchEvent(new Event('submit', { cancelable: true, bubbles: true })); await tick();
        const sent = lastCall('/claims');
        expect(sent.method).toBe('post');
        expect(sent.data).toMatchObject({ insurer_id: 1, invoice_ids: [11] });
        sent.options.onError({ invoices: 'The invoice is already on another claim.' }); await tick();      // the server refuses: the reason shows in the window
        expect(document.querySelector('.mdl .err').textContent).toContain('already on another claim');
    });
});

describe('the list of claims and the insurers', () => {
    it('cancelled claims have their own chip', async () => {
        const { default: Claims } = await import('@/Pages/Claims/Index.vue');
        const counts = { all: 4, draft: 0, submitted: 1, pending: 0, approved: 0, rejected: 0, settled: 0, cancelled: 3 };
        const el = await mount(Claims, { claims: { data: [], links: [], total: 0 }, filters: { q: '', status: '' }, tab: 'claims', counts, tiles: { sent: 0, approved: 0, rejected: 0, rejected_count: 0, collected: 0, average_days: null }, insurers: [], aging: null, currency: 'EGP', can_money: true });
        const chip = [...el.querySelectorAll('.chip')].find((c) => c.textContent.includes(ui.en.cl_f_cancelled));
        expect(chip.textContent).toContain('3');
        await click(chip);
        expect(lastCall('/claims').data).toMatchObject({ status: 'cancelled' });
    });

    it('an insurer shows what it still owes, and a bar of its limit only when there is one and the figure is of the whole clinic', async () => {
        const { default: Insurers } = await import('@/Pages/Insurers/Index.vue');
        const one = (over) => ({ id: 1, name: 'Al Nada', name_ar: 'الندى', type: 'insurance', is_active: true, credit_terms_days: 30, credit_limit: 1000, patients: 2, contracts: 1, copay: 20, contract: '2026', outstanding: 962, ...over });
        const open = (props) => mount(Insurers, { currency: 'EGP', today: '2026-11-02', one_branch: false, ...props });
        const el = await open({ insurers: [one()] });
        expect(el.textContent).toContain(`${ui.en.ins_outstanding}962 EGP`);
        expect(el.querySelector('.pbar i').style.width).toBe('96%');
        expect((await open({ insurers: [one({ credit_limit: null })] })).querySelector('.pbar')).toBeNull();
        expect((await open({ insurers: [one()], one_branch: true })).querySelector('.pbar')).toBeNull();
    });

    it('a contract is edited from under its name', async () => {
        const { default: Insurer } = await import('@/Pages/Insurers/Show.vue');
        const el = await mount(Insurer, { insurer: { id: 1, name: 'Al Nada', name_ar: 'الندى', type: 'insurance', is_active: true, credit_terms_days: 30, credit_limit: null, patients: 2 }, currency: 'EGP',
            contracts: [{ id: 7, name: '2026', starts_on: '2026-01-01', ends_on: null, copay: 20, unlisted_covered: true, lines: 3, state: 'active' }] });
        expect(el.querySelectorAll('thead th')).toHaveLength(5);
        expect(el.querySelector('tbody td a').getAttribute('href')).toBe('/contracts/7/edit');
    });
});

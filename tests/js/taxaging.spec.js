// @vitest-environment jsdom
// Vero Clinics — who owes us / who we owe, and the VAT and withholding pages (run: npm test)
// Location: tests/js/taxaging.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, pick, reset, submit, type, ui } from './helpers.js';
import { readFileSync } from 'node:fs';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Aging } = await import('@/Pages/Aging/Index.vue');
const { default: Tax } = await import('@/Pages/Tax/Index.vue');

beforeEach(reset);

const q = (el, s) => el.querySelector(`[data-test="${s}"]`);
const qa = (el, s) => [...el.querySelectorAll(`[data-test="${s}"]`)];
const sheet = JSON.parse(readFileSync('tests/Fixtures/aging_parties_cases.json', 'utf8'));

const report = (over = {}) => ({
    tab: 'patients', as_of: '2026-11-02', buckets: ['current', 'd1_30', 'd31_60', 'd61_90', 'over_90'],
    rows: [
        { party: { id: 7, name: 'Mona', name_ar: 'منى' }, buckets: { current: 0, d1_30: 200, d31_60: 0, d61_90: 0, over_90: 400 }, total: 600, late: 600 },
        { party: { id: 8, name: 'Omar', name_ar: null }, buckets: { current: 50, d1_30: 0, d31_60: 0, d61_90: 0, over_90: 0 }, total: 50, late: 0 },
    ],
    totals: { current: 50, d1_30: 200, d31_60: 0, d61_90: 0, over_90: 400 }, total: 650, late: 600, ledger: 650, difference: 0, ...over,
});

describe('who owes us / who we owe', () => {
    const props = (over = {}) => ({ report: report(), tab: 'patients', currency: 'EGP', insurance: true, ...over });

    it('shows the five bands with their totals, and the people by how much they owe', async () => {
        const el = await mount(Aging, props());
        for (const b of sheet && ['current', 'd1_30', 'd31_60', 'd61_90', 'over_90']) expect(q(el, 'ag-band-' + b)).not.toBeNull();
        expect(q(el, 'ag-band-over_90').textContent).toContain('400');
        expect(qa(el, 'ag-row')).toHaveLength(2);
        expect(q(el, 'ag-total').textContent).toBe('650');
    });
    it('each name opens that party\'s own page: patient, insurer or supplier', async () => {
        const a = await mount(Aging, props());
        expect(q(a, 'ag-party').getAttribute('href')).toBe('/patients/7');
        reset();
        const b = await mount(Aging, props({ tab: 'insurers' }));
        expect(q(b, 'ag-party').getAttribute('href')).toBe('/insurers/7');
        reset();
        const c = await mount(Aging, props({ tab: 'suppliers' }));
        expect(q(c, 'ag-party').getAttribute('href')).toBe('/suppliers/7');
    });
    it('the tabs ask for the other lists, and a clinic without insurance has no insurer tab', async () => {
        const el = await mount(Aging, props());
        await click(q(el, 'ag-tab-suppliers'));
        expect(lastCall('/aging').data).toEqual({ tab: 'suppliers' });
        reset();
        const no = await mount(Aging, props({ insurance: false }));
        expect(q(no, 'ag-tab-insurers')).toBeNull();
    });
    it('says whether the list agrees with the books, and by how much when it does not', async () => {
        const ok = await mount(Aging, props());
        expect(q(ok, 'ag-status').textContent).toContain(ui.en.ag_agree);
        reset();
        const bad = await mount(Aging, props({ report: report({ difference: -75, ledger: 575 }) }));
        expect(q(bad, 'ag-status').textContent).toContain('75');
    });
    it('says so when nothing is open', async () => {
        const el = await mount(Aging, props({ report: report({ rows: [], totals: { current: 0, d1_30: 0, d31_60: 0, d61_90: 0, over_90: 0 }, total: 0 }) }));
        expect(q(el, 'ag-none')).not.toBeNull();
    });
});

describe('VAT page', () => {
    const vat = (over = {}) => ({ year: 2026, month: 10, charged: 1400, given_back: 0, output: 1400, input: 400, net: 1000, brought_forward: 0, paid: 0, position: 1000, to_pay: 1000, carry_forward: 0, taxable_sales: 10000, exempt_sales: 2000, credit_notes_base: 0, credit_notes_vat: 0, ...over });
    const props = (over = {}) => ({ tab: 'vat', month: '2026-10', wht_on: true, currency: 'EGP', today: '2026-11-02', vat: vat(), wht: null, filed: false, can_file: true, can_pay: true, can_reopen: true, outstanding: 1000, payments: [], ...over });

    it('shows sales, VAT charged, VAT on purchases and what is to pay', async () => {
        const el = await mount(Tax, props());
        expect(q(el, 'tx-taxable').textContent).toBe('10,000'); expect(q(el, 'tx-exempt').textContent).toBe('2,000');
        expect(q(el, 'tx-output').textContent).toBe('1,400'); expect(q(el, 'tx-net').textContent).toBe('1,000');
        expect(q(el, 'tx-result-label').textContent).toBe(ui.en.tx_to_pay);
        expect(q(el, 'tx-result').textContent).toContain('1,000');
    });
    it('a negative result is a balance in our favour, carried forward', async () => {
        const el = await mount(Tax, props({ vat: vat({ output: 500, input: 800, net: -300, position: -300, to_pay: 0, carry_forward: 300 }), outstanding: 0 }));
        expect(q(el, 'tx-result-label').textContent).toBe(ui.en.tx_carry);
        expect(q(el, 'tx-result').textContent).toContain('300');
        expect(q(el, 'tx-pay-open')).toBeNull();
    });
    it('nothing to pay says so', async () => {
        const el = await mount(Tax, props({ vat: vat({ position: 0, to_pay: 0 }), outstanding: 0 }));
        expect(q(el, 'tx-result-label').textContent).toBe(ui.en.tx_settled);
    });
    it('the month arrows ask for the neighbouring month, across a year end', async () => {
        const el = await mount(Tax, props({ month: '2026-01' }));
        await click(q(el, 'tx-prev'));
        expect(lastCall('/tax').data).toMatchObject({ tab: 'vat', month: '2025-12' });
        reset();
        const e2 = await mount(Tax, props({ month: '2026-12' }));
        await click(q(e2, 'tx-next'));
        expect(lastCall('/tax').data).toMatchObject({ month: '2027-01' });
    });
    it('Mark as filed sends the month; a filed month offers Reopen with a reason instead', async () => {
        const el = await mount(Tax, props());
        await click(q(el, 'tx-file'));
        expect(lastCall('/tax/file').data).toEqual({ month: '2026-10' });
        reset();
        const f = await mount(Tax, props({ filed: true }));
        expect(q(f, 'tx-file')).toBeNull();
        expect(q(f, 'tx-filed').textContent).toBe(ui.en.tx_filed);
        await click(q(f, 'tx-reopen-open'));
        expect(q(f, 'tx-reopen-confirm').disabled).toBe(true);
        await type(q(f, 'tx-reopen-reason'), 'Wrong figure');
        await submit(q(f, 'tx-reopen-reason').closest('form'));
        expect(lastCall('/tax/reopen').data).toEqual({ month: '2026-10', reason: 'Wrong figure' });
    });
    it('someone who may not file, pay or reopen sees the figures only', async () => {
        const el = await mount(Tax, props({ can_file: false, can_pay: false, can_reopen: false }));
        expect(q(el, 'tx-file')).toBeNull(); expect(q(el, 'tx-pay-open')).toBeNull();
        reset();
        const f = await mount(Tax, props({ filed: true, can_file: false, can_pay: false, can_reopen: false }));
        expect(q(f, 'tx-reopen-open')).toBeNull();
    });
    it('paying starts with what can be paid, and sends the payment', async () => {
        const el = await mount(Tax, props());
        await click(q(el, 'tx-pay-open'));
        expect(q(el, 'tx-pay-amount').value).toBe('1000');
        await type(q(el, 'tx-pay-amount'), '600');
        await click(q(el, 'tx-pay-cash'));
        await type(q(el, 'tx-pay-ref'), 'Receipt 55');
        await submit(q(el, 'tx-pay-amount').closest('form'));
        const c = lastCall('/tax/payments');
        expect(c.method).toBe('post');
        expect(c.data).toMatchObject({ kind: 'vat', paid_from: 'cash', paid_on: '2026-11-02', reference: 'Receipt 55' });
        expect(Number(c.data.amount)).toBe(600);
    });
    it('shows the refusal inside the payment form', async () => {
        ctx.errors = { amount: 'That is more than is owed. At most 1,000.00 can be paid.' };
        const el = await mount(Tax, props());
        await click(q(el, 'tx-pay-open'));
        expect(q(el, 'tx-pay-error').textContent).toContain('more than is owed');
    });
    it('lists the month\'s payments and voids one with a reason', async () => {
        const pays = [{ id: 4, number: 'TX-2026-10-00001', date: '2026-10-20', amount: 300, paid_from: 'bank', reference: null, status: 'posted', void_reason: null }, { id: 5, number: 'TX-2', date: '2026-10-21', amount: 50, paid_from: 'cash', reference: null, status: 'voided', void_reason: 'x' }];
        const el = await mount(Tax, props({ payments: pays }));
        expect(qa(el, 'tx-payment')).toHaveLength(2);
        expect(qa(el, 'tx-void')).toHaveLength(1);
        await click(q(el, 'tx-void'));
        expect(q(el, 'tx-void-confirm').disabled).toBe(true);
        await type(q(el, 'tx-void-reason'), 'Paid twice');
        await submit(q(el, 'tx-void-reason').closest('form'));
        expect(lastCall('/tax/payments/4/void').data).toEqual({ reason: 'Paid twice' });
    });
    it('the reason typed for one payment, and its refusal, do not wait for the next', async () => {
        const row = (id) => ({ id, number: `TX-${id}`, date: '2026-10-20', amount: 300, paid_from: 'bank', reference: null, status: 'posted', void_reason: null });
        ctx.errors = { reason: 'The reason is too short.' };
        const el = await mount(Tax, props({ payments: [row(4), row(5)] }));
        await click(qa(el, 'tx-void')[0]);
        expect(el.textContent).not.toContain('too short');
        await type(q(el, 'tx-void-reason'), 'Paid twice');
        await click(qa(el, 'tx-void')[1]);
        expect(q(el, 'tx-void-reason').value).toBe('');
        expect(q(el, 'tx-void-confirm').disabled).toBe(true);
    });
    it('offers the Excel return for the month', async () => {
        const el = await mount(Tax, props());
        expect(q(el, 'tx-export').getAttribute('href')).toBe('/tax/vat.xlsx?month=2026-10');
    });
    it('a clinic without withholding tax has no withholding tab', async () => {
        const el = await mount(Tax, props({ wht_on: false }));
        expect(q(el, 'tx-tab-wht')).toBeNull();
    });
});

describe('withholding tax page', () => {
    const wht = { year: 2026, month: 10, withheld_by_us: 10, paid_over: 0, we_owe: 10, withheld_from_us: 60, to_collect: 160 };
    const props = (over = {}) => ({ tab: 'wht', month: '2026-10', wht_on: true, currency: 'EGP', today: '2026-11-02', vat: null, wht, filed: false, can_file: false, can_pay: true, can_reopen: false, outstanding: 10, payments: [], ...over });

    it('shows what we withheld and owe, and what insurers withheld from us', async () => {
        const el = await mount(Tax, props());
        expect(q(el, 'tx-wht-added').textContent).toBe('10'); expect(q(el, 'tx-wht-owe').textContent).toContain('10');
        expect(q(el, 'tx-wht-from').textContent).toBe('60'); expect(q(el, 'tx-wht-collect').textContent).toContain('160');
        expect(q(el, 'tx-file')).toBeNull(); expect(q(el, 'tx-export')).toBeNull();
    });
    it('a clinic without VAT has no VAT tab', async () => {
        const el = await mount(Tax, props({ vat_on: false }));
        expect(q(el, 'tx-tab-vat')).toBeNull(); expect(q(el, 'tx-tab-wht')).not.toBeNull();
    });
    it('paying what we withheld says it is withholding', async () => {
        const el = await mount(Tax, props());
        await click(q(el, 'tx-pay-open'));
        await submit(q(el, 'tx-pay-amount').closest('form'));
        const c = lastCall('/tax/payments');
        expect(c.data.kind).toBe('wht'); expect(Number(c.data.amount)).toBe(10);
    });
});

describe('wording', () => {
    it('every wording used exists in English and Arabic', () => {
        for (const f of ['Aging/Index', 'Tax/Index']) {
            const src = readFileSync(`resources/js/Pages/${f}.vue`, 'utf8');
            const keys = new Set([...src.matchAll(/\bt\('((?:ag|tx)_[a-z_0-9]*[a-z0-9])'/g)].map((m) => m[1]));
            for (const k of keys) { expect(ui.en[k], `${f}: ${k}`).toBeTruthy(); expect(ui.ar[k], `${f}: ${k}`).toBeTruthy(); }
        }
        for (const b of ['current', 'd1_30', 'd31_60', 'd61_90', 'over_90']) { expect(ui.en['ag_band_' + b]).toBeTruthy(); expect(ui.ar['ag_band_' + b]).toBeTruthy(); }
        for (const k of ['patients', 'insurers', 'suppliers']) { expect(ui.en['ag_tab_' + k]).toBeTruthy(); expect(ui.ar['ag_tab_' + k]).toBeTruthy(); }
        for (const k of ['vat_output', 'vat_input', 'wht_payable']) { expect(ui.en['au_ck_' + k]).toBeTruthy(); expect(ui.ar['au_ck_' + k]).toBeTruthy(); }
    });
    it('the plain-words rule: no accounting jargon on these screens, in either language', () => {
        const banned = /journal|ledger|debit|credit|trial balance|account code|يومية|أستاذ|مدين\b|دائن|ميزان المراجعة/i;
        for (const lang of ['en', 'ar']) {
            for (const [k, v] of Object.entries(ui[lang])) if (k.startsWith('ag_') || k.startsWith('tx_')) expect(String(v), `${lang}:${k}`).not.toMatch(banned);
        }
    });
});

describe('whose cash pays the tax', () => {
    const cash_branches = [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }, { id: 2, name: 'Heliopolis', name_ar: 'مصر الجديدة' }];
    const props = (over = {}) => ({ tab: 'wht', month: '2026-10', wht_on: true, currency: 'EGP', today: '2026-11-02', vat: null, wht: { withheld_by_us: 10, paid_over: 0, we_owe: 10, withheld_from_us: 0, to_collect: 0 }, can_pay: true, outstanding: 10, payments: [], ...over });
    const send = async (el) => { await submit(q(el, 'tx-pay-amount').closest('form')); return lastCall('/tax/payments').data; };

    it('is asked for cash only, and the branch that is chosen is sent', async () => {
        const el = await mount(Tax, props({ cash_branches, cash_branch: 1 }));
        await click(q(el, 'tx-pay-open'));
        expect(q(el, 'tx-pay-branch')).toBeNull();                       // the bank is of no branch
        expect(await send(el)).not.toHaveProperty('cash_branch_id');
        await click(q(el, 'tx-pay-cash'));
        expect(q(el, 'tx-pay-branch').closest('.fld').textContent).toContain(ui.en.px_f_cash_branch);
        expect(await send(el)).toMatchObject({ paid_from: 'cash', cash_branch_id: 1 });
        await pick(q(el, 'tx-pay-branch'), 2);
        expect(await send(el)).toMatchObject({ paid_from: 'cash', cash_branch_id: 2 });
    });
    it('is not asked in a clinic with one branch', async () => {
        const el = await mount(Tax, props({ cash_branches: [], cash_branch: 1 }));
        await click(q(el, 'tx-pay-open'));
        await click(q(el, 'tx-pay-cash'));
        expect(q(el, 'tx-pay-branch')).toBeNull();
        expect(await send(el)).not.toHaveProperty('cash_branch_id');
    });
    it('a refused branch is said, and a payment of another branch has no void button', async () => {
        ctx.errors = { cash_branch_id: 'Not a branch of yours.' };
        const row = (id, can_void) => ({ id, number: `TX-${id}`, date: '2026-10-20', amount: 10, paid_from: 'cash', reference: null, status: 'posted', void_reason: null, can_void });
        const el = await mount(Tax, props({ cash_branches, cash_branch: 1, payments: [row(1, false), row(2, true)] }));
        expect(el.querySelectorAll('[data-test="tx-void"]').length).toBe(1);
        await click(q(el, 'tx-pay-open'));
        await click(q(el, 'tx-pay-cash'));
        expect(el.textContent).toContain('Not a branch of yours.');
    });
});

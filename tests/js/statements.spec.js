// @vitest-environment jsdom
// Vero Clinics — financial statements: the rows, the period choices, the pages and the issued pack (run: npm test)
// Location: tests/js/statements.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, reset, submit, tick, type, ui } from './helpers.js';
import { balanceRows, cashRows, incomeRows, periodRange } from '@/lib/statements.js';
import { readFileSync } from 'node:fs';
import { reactive } from 'vue';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Index } = await import('@/Pages/Statements/Index.vue');
const { default: Issue } = await import('@/Pages/Statements/Issue.vue');
const { default: Pack } = await import('@/Pages/Statements/Pack.vue');

beforeEach(reset);

const q = (el, s) => el.querySelector(`[data-test="${s}"]`);
const qa = (el, s) => [...el.querySelectorAll(`[data-test="${s}"]`)];
const t = (k, v = {}) => Object.entries(v).reduce((s, [a, b]) => s.replaceAll(':' + a, b), ui.en[k] ?? k);
const nm = (x) => x.name ?? x.code;

const sec = (lines, total, prior_total) => ({ lines, total, ...(prior_total === undefined ? {} : { prior_total }) });
const L = (code, name, amount, prior) => ({ code, name, name_ar: null, amount, ...(prior === undefined ? {} : { prior }) });
const incomeCur = (cmp) => ({
    revenue: sec([L('4010', 'Consultation revenue', 10000, cmp ? 8000 : undefined), L('4020', 'Procedures revenue', 5000, cmp ? 0 : undefined)], 15000),
    discounts: sec([L('4090', 'Discounts allowed', 1000, cmp ? 0 : undefined)], 1000), net_revenue: 14000,
    cost: sec([L('5100', 'Doctors’ commissions', 3000, cmp ? 2000 : undefined)], 3000), gross_profit: 11000, gross_margin: 78.6,
    opex: sec([L('5300', 'Rent', 2000, cmp ? 2000 : undefined)], 2000), operating_profit: 9000,
    other_income: sec([], 0), other_expense: sec([], 0), other: 0, net_profit: 9000, net_margin: 64.3,
});
const packOf = (over = {}) => {
    const cmp = over.compare ?? true;
    return {
        period: { from: '2026-10-01', to: '2026-10-31' }, compare: cmp, currency: 'EGP', branch: null, is_final: true,
        income: { current: incomeCur(cmp), prior: cmp ? { revenue: { total: 8000 }, discounts: { total: 0 }, net_revenue: 8000, cost: { total: 2000 }, gross_profit: 6000, gross_margin: 75, opex: { total: 2000 }, operating_profit: 4000, other: 0, net_profit: 4000, net_margin: 50 } : null, prior_period: { from: '2025-10-01', to: '2025-10-31' } },
        balance: {
            current: {
                as_of: '2026-10-31', current_assets: sec([L('1000', 'Petty cash', 7000, cmp ? 5000 : undefined)], 7000), fixed_assets: sec([L('1300', 'Medical equipment (cost)', 10000, cmp ? 10000 : undefined)], 10000), assets: 17000,
                current_liabilities: sec([L('2000', 'Suppliers payable', 2000, cmp ? 1000 : undefined)], 2000), long_term_liabilities: sec([], 0), liabilities: 2000,
                equity: sec([L('3000', 'Owners’ capital', 6000, cmp ? 6000 : undefined)], 6000), current_profit: 9000, equity_total: 15000, liabilities_and_equity: 17000, difference: 0, balanced: true,
            },
            prior: cmp ? { assets: 15000, liabilities: 1000, fixed_assets: { total: 10000 }, long_term_liabilities: { total: 0 }, current_profit: 0, equity_total: 14000, liabilities_and_equity: 15000 } : null, prior_as_of: '2025-12-31',
        },
        cash: {
            operating: { lines: [{ key: 'profit', code: null, amount: 9000 }, { key: 'account', code: '2000', name: 'Suppliers payable', name_ar: null, amount: 1000 }], total: 10000 },
            investing: { lines: [], total: 0 }, financing: { lines: [], total: 0 }, net_change: 10000, opening_cash: -3000 + 3000, closing_cash: 10000, difference: 0, reconciles: true,
        },
        ...over,
    };
};
const filters = { from: '2026-10-01', to: '2026-10-31', branch: '', compare: true, tab: 'pl' };

describe('quick period choices', () => {
    it('this month, last month, quarter, year and last year, counted from today', () => {
        expect(periodRange('month', '2026-11-02')).toEqual({ from: '2026-11-01', to: '2026-11-02' });
        expect(periodRange('last_month', '2026-11-02')).toEqual({ from: '2026-10-01', to: '2026-10-31' });
        expect(periodRange('quarter', '2026-11-02')).toEqual({ from: '2026-10-01', to: '2026-11-02' });
        expect(periodRange('year', '2026-11-02')).toEqual({ from: '2026-01-01', to: '2026-11-02' });
        expect(periodRange('last_year', '2026-11-02')).toEqual({ from: '2025-01-01', to: '2025-12-31' });
    });
    it('last month in January is December of last year, and February has its real last day', () => {
        expect(periodRange('last_month', '2026-01-15')).toEqual({ from: '2025-12-01', to: '2025-12-31' });
        expect(periodRange('last_month', '2028-03-10')).toEqual({ from: '2028-02-01', to: '2028-02-29' });
    });
});

describe('the rows', () => {
    it('profit & loss shows deductions as minus and the totals in order', () => {
        const rows = incomeRows(packOf({ compare: false }), t, nm);
        const totals = rows.filter((r) => r.k === 'total').map((r) => [r.label, r.amount]);
        expect(totals).toEqual([[ui.en.st_net_revenue, 14000], [ui.en.st_gross, 11000], [ui.en.st_operating, 9000], [ui.en.st_net_profit, 9000]]);
        expect(rows.find((r) => r.k === 'sub' && r.label === ui.en.st_cost).amount).toBe(-3000);
        expect(rows.find((r) => r.k === 'sub' && r.label === ui.en.st_discounts).amount).toBe(-1000);
        expect(rows.filter((r) => r.k === 'pct').map((r) => r.amount)).toEqual([78.6, 64.3]);
    });
    it('with a comparison every row carries last year, and without one it does not', () => {
        const withPrior = incomeRows(packOf(), t, nm);
        expect(withPrior.find((r) => r.code === '4010').prior).toBe(8000);
        expect(withPrior.find((r) => r.k === 'total' && r.label === ui.en.st_net_profit).prior).toBe(4000);
        expect(incomeRows(packOf({ compare: false }), t, nm).every((r) => r.prior === null || r.prior === undefined)).toBe(true);
    });
    it('the balance sheet ends with what we owe plus the owners\' share, equal to what we own', () => {
        const rows = balanceRows(packOf({ compare: false }), t, nm);
        const last = rows.at(-1);
        expect(last.label).toBe(ui.en.st_total_le);
        expect(last.amount).toBe(rows.find((r) => r.label === ui.en.st_total_assets).amount);
        expect(rows.some((r) => r.label === ui.en.st_current_profit && r.amount === 9000)).toBe(true);
    });
    it('cash flow names the profit and depreciation lines in words, not as accounts', () => {
        const rows = cashRows(packOf(), t, nm);
        expect(rows[1].label).toBe(ui.en.st_cf_profit);
        expect(rows.at(-1)).toMatchObject({ label: ui.en.st_close_cash, amount: 10000 });
    });
    it('cash flow names the equipment lines in words in both languages: the wear, the gain or loss on a sale, the sale money and the equipment bought', () => {
        const pack = packOf();
        pack.cash.operating.lines = [{ key: 'profit', code: null, amount: 500 }, { key: 'depreciation', code: '5400', amount: 500 }, { key: 'gain_on_disposal', code: '4110', amount: -1000 }, { key: 'loss_on_disposal', code: '5940', amount: 200 }];
        pack.cash.investing.lines = [{ key: 'equipment_sold', code: null, amount: 7000 }, { key: 'equipment_bought', code: '1300', amount: -3000 }];
        for (const lang of ['en', 'ar']) {
            const tt = (k) => ui[lang][k];
            const labels = cashRows(pack, tt, nm).map((r) => r.label);
            for (const k of ['st_cf_profit', 'st_cf_dep', 'st_cf_gain', 'st_cf_loss', 'st_cf_sold', 'st_cf_bought']) expect(labels).toContain(ui[lang][k]);
            expect(labels.join(' ')).not.toMatch(/\bst_cf_/);
        }
    });
});

describe('the statements page', () => {
    const props = (over = {}) => ({ pack: packOf(), filters, branch_list: [{ id: 1, name: 'Main', name_ar: null }], can_trace: true, today: '2026-11-02', ...over });

    it('shows profit & loss first, with last year beside it', async () => {
        const el = await mount(Index, props());
        expect(q(el, 'st-pl')).not.toBeNull(); expect(q(el, 'st-bs')).toBeNull();
        expect(el.textContent).toContain(ui.en.st_col_last_year);
        expect(q(el, 'st-pl-total').textContent).toContain('14,000');
    });
    it('turns to the other statements with the tabs, keeping the dates', async () => {
        const el = await mount(Index, props());
        await click(q(el, 'st-tab-bs'));
        const c = lastCall('/statements');
        expect(c.method).toBe('get');
        expect(c.data).toMatchObject({ from: '2026-10-01', to: '2026-10-31', tab: 'bs', compare: 1 });
    });
    it('a quick choice asks for that period', async () => {
        const el = await mount(Index, props());
        await click(q(el, 'st-preset-last_year'));
        expect(lastCall('/statements').data).toMatchObject({ from: '2025-01-01', to: '2025-12-31' });
    });
    it('typed dates and the comparison switch are sent', async () => {
        const el = await mount(Index, props());
        await type(q(el, 'st-from'), '2026-09-01');
        await click(q(el, 'st-compare'));
        await submit(q(el, 'st-from').closest('form'));
        expect(lastCall('/statements').data).toMatchObject({ from: '2026-09-01', compare: 0 });
    });
    it('has no branch choice for a single-branch clinic, and sends the branch when there are several', async () => {
        const one = await mount(Index, props());
        expect(q(one, 'st-branch')).toBeNull();
        reset();
        const el = await mount(Index, props({ branch_list: [{ id: 1, name: 'Main', name_ar: null }, { id: 2, name: 'Second', name_ar: null }] }));
        const sel = q(el, 'st-branch'); sel.value = '2'; sel.dispatchEvent(new Event('change', { bubbles: true }));
        await submit(sel.closest('form'));
        expect(lastCall('/statements').data.branch).toBe(2);
    });
    it('says Draft when the period is not closed and nothing when it is', async () => {
        const d = await mount(Index, props({ pack: packOf({ is_final: false }) }));
        expect(q(d, 'st-draft-note')).not.toBeNull();
        reset();
        const f = await mount(Index, props());
        expect(q(f, 'st-draft-note')).toBeNull();
    });
    it('shows both sides agree on the balance sheet, and a difference in plain words when they do not', async () => {
        const ok = await mount(Index, props({ filters: { ...filters, tab: 'bs' } }));
        expect(q(ok, 'st-bs-status').textContent).toContain(ui.en.st_balanced);
        reset();
        const bad = packOf(); bad.balance.current.balanced = false; bad.balance.current.difference = -100;
        const el = await mount(Index, props({ pack: bad, filters: { ...filters, tab: 'bs' } }));
        expect(q(el, 'st-bs-status').textContent).toContain('100');
    });
    it('cash flow says whether it agrees with the cash and bank', async () => {
        const el = await mount(Index, props({ filters: { ...filters, tab: 'cf' } }));
        expect(q(el, 'st-cf-status').textContent).toContain(ui.en.st_cf_ok);
        reset();
        const bad = packOf(); bad.cash.reconciles = false; bad.cash.difference = 50;
        const e2 = await mount(Index, props({ pack: bad, filters: { ...filters, tab: 'cf' } }));
        expect(q(e2, 'st-cf-status').textContent).toContain('50');
    });
    it('lines open the details only for those who may see them', async () => {
        const a = await mount(Index, props());
        expect(a.querySelector('a[href="/auditor/ledger/4010?from=2026-10-01&to=2026-10-31"]')).not.toBeNull();
        reset();
        const b = await mount(Index, props({ can_trace: false }));
        expect(b.querySelector('a[href^="/auditor/ledger"]')).toBeNull();
    });
    it('a figure opens its account on the same days, and on the same branch for profit and loss only', async () => {
        const at = async (tab, code) => { reset(); const el = await mount(Index, props({ pack: packOf({ branch: { id: 2, name: 'Second', name_ar: null } }), filters: { ...filters, tab } })); return el.querySelector(`a[href^="/auditor/ledger/${code}"]`).getAttribute('href'); };
        expect(await at('pl', '4010')).toBe('/auditor/ledger/4010?from=2026-10-01&to=2026-10-31&branch=2');
        expect(await at('bs', '1000')).toBe('/auditor/ledger/1000?from=2026-01-01&to=2026-10-31');
        expect(await at('cf', '2000')).toBe('/auditor/ledger/2000?from=2026-10-01&to=2026-10-31');
    });
    it('says where the costs without a branch are, only when a branch is chosen', async () => {
        expect(q(await mount(Index, props()), 'st-no-branch-note')).toBeNull();
        reset();
        const el = await mount(Index, props({ pack: packOf({ branch: { id: 2, name: 'Second', name_ar: null } }) }));
        expect(q(el, 'st-no-branch-note').textContent).toBe(ui.en.st_no_branch_note);
    });
    it('a period over five years is said, and the fields follow the days that were used', async () => {
        const p = reactive(props({ too_long: false }));
        const el = await mount(Index, p);
        expect(q(el, 'st-too-long')).toBeNull();
        await type(q(el, 'st-from'), '2018-01-01');
        p.too_long = true; p.filters = { ...filters, from: '2021-10-27' }; await tick();
        expect(q(el, 'st-too-long').textContent).toBe(ui.en.st_too_long);
        expect(q(el, 'st-from').value).toBe('2021-10-27');
    });
    it.each(['pl', 'bs'])('in Arabic only the dates run left to right (%s)', async (tab) => {
        ctx.locale = 'ar';
        const line = (await mount(Index, props({ filters: { ...filters, tab } }))).querySelector('.st-per');
        expect(line.hasAttribute('dir')).toBe(false);
        expect([...line.querySelectorAll('span[dir="ltr"]')].map((s) => s.textContent)).toEqual(tab === 'pl' ? ['2026-10-01 → 2026-10-31', '2025-10-01 → 2025-10-31'] : ['2026-10-31', '2025-12-31']);
    });
    it('Issue statements carries the chosen period', async () => {
        const el = await mount(Index, props());
        expect(q(el, 'st-issue').getAttribute('href')).toBe('/statements/issue?from=2026-10-01&to=2026-10-31');
    });
    it('Arabic shows the Arabic account names and wording', async () => {
        ctx.locale = 'ar';
        const p = packOf({ compare: false }); p.income.current.revenue.lines[0].name_ar = 'إيراد الكشوفات';
        const el = await mount(Index, props({ pack: p, filters: { ...filters, compare: false } }));
        expect(el.textContent).toContain('إيراد الكشوفات'); expect(el.textContent).toContain(ui.ar.st_tab_pl);
    });
});

describe('issuing', () => {
    const props = (over = {}) => ({ issued: [], branch_list: [{ id: 1, name: 'Main', name_ar: null }], defaults: { from: '2026-01-01', to: '2026-11-02' }, today: '2026-11-02', ...over });

    it('sends the period, branch and comparison', async () => {
        const el = await mount(Issue, props());
        await type(q(el, 'st-i-from'), '2026-07-01'); await type(q(el, 'st-i-to'), '2026-09-30');
        await submit(q(el, 'st-i-from').closest('form'));
        const c = lastCall('/statements/issue');
        expect(c.method).toBe('post');
        expect(c.data).toMatchObject({ from: '2026-07-01', to: '2026-09-30', branch_id: null, compare: true });
    });
    it('shows the refusal, and lists packs already issued with a Draft mark', async () => {
        ctx.errors = { from: 'The period can be at most five years.' };
        const el = await mount(Issue, props({ issued: [{ id: 3, number: 'ST-2026-11-00001', from: '2026-01-01', to: '2026-10-31', is_draft: true, prepared_by: 'Mona', issued_on: '2026-11-02', branch: null }] }));
        expect(q(el, 'st-i-error').textContent).toContain('five years');
        expect(qa(el, 'st-issued')).toHaveLength(1);
        expect(q(el, 'st-issued').textContent).toContain(ui.en.st_draft);
        expect(q(el, 'st-issued').querySelector('a').getAttribute('href')).toBe('/statements/issued/3');
    });
    it('says so when nothing was issued yet', async () => {
        const el = await mount(Issue, props());
        expect(q(el, 'st-none')).not.toBeNull();
    });
});

describe('the issued pack', () => {
    const issue = (over = {}) => ({ id: 3, number: 'ST-2026-11-00001', is_draft: false, prepared_by: 'Mona', issued_on: '2026-11-02', company: 'Vero Clinic', ...over });

    it('has a cover with the number, period and who prepared it, then all three statements', async () => {
        const el = await mount(Pack, { issue: issue(), pack: packOf(), currency: 'EGP' });
        const cover = el.textContent;
        for (const x of ['Vero Clinic', 'ST-2026-11-00001', '2026-10-01', 'Mona', 'EGP', ui.en.st_basis_title]) expect(cover).toContain(x);
        expect(q(el, 'st-pl')).not.toBeNull(); expect(q(el, 'st-bs')).not.toBeNull(); expect(q(el, 'st-cf')).not.toBeNull();
        expect(q(el, 'st-stamp')).toBeNull();
        expect(q(el, 'st-status').textContent).toBe(ui.en.st_final);
    });
    it('a draft carries the stamp', async () => {
        const el = await mount(Pack, { issue: issue({ is_draft: true }), pack: packOf({ is_final: false }), currency: 'EGP' });
        expect(q(el, 'st-stamp').textContent).toBe(ui.en.st_draft);
        expect(q(el, 'st-status').textContent).toBe(ui.en.st_draft);
    });
    it('offers Excel and printing, and the printed pack has no links into the books', async () => {
        const el = await mount(Pack, { issue: issue(), pack: packOf(), currency: 'EGP' });
        expect(q(el, 'st-excel').getAttribute('href')).toBe('/statements/issued/3/excel');
        const spy = vi.fn(); window.print = spy;
        await click(q(el, 'st-print'));
        expect(spy).toHaveBeenCalled();
        expect(el.querySelector('a[href^="/auditor"]')).toBeNull();
    });
});

describe('wording', () => {
    it('every wording used exists in English and Arabic', () => {
        for (const f of ['Pages/Statements/Index', 'Pages/Statements/Issue', 'Pages/Statements/Pack', 'Components/StatementSet', 'Components/StatementTable', 'lib/statements']) {
            const src = readFileSync(`resources/js/${f}.${f.startsWith('lib') ? 'js' : 'vue'}`, 'utf8');
            const keys = new Set([...src.matchAll(/\bt\('(st_[a-z_]*[a-z])'/g)].map((m) => m[1]));
            for (const k of keys) { expect(ui.en[k], `${f}: ${k}`).toBeTruthy(); expect(ui.ar[k], `${f}: ${k}`).toBeTruthy(); }
        }
        for (const k of ['month', 'last_month', 'quarter', 'year', 'last_year']) { expect(ui.en['st_p_' + k]).toBeTruthy(); expect(ui.ar['st_p_' + k]).toBeTruthy(); }
    });
    it('the plain-words rule: no accounting jargon on these screens, in either language', () => {
        const banned = /journal|ledger|debit|credit|trial balance|account code|يومية|أستاذ|مدين|دائن|ميزان المراجعة/i;
        for (const lang of ['en', 'ar']) {
            for (const [k, v] of Object.entries(ui[lang])) if (k.startsWith('st_')) expect(String(v), `${lang}:${k}`).not.toMatch(banned);
        }
    });
});

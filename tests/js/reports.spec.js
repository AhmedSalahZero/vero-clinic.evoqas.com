// @vitest-environment jsdom
// Vero Clinics — the Reports centre and the analysis reports (run: npm test)
// Location: tests/js/reports.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, reset, type, pick, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Index } = await import('@/Pages/Reports/Index.vue');
const { default: Analysis } = await import('@/Pages/Reports/Analysis.vue');
const { default: Block } = await import('@/Components/Reports/AnalysisBlock.vue');
const { default: HeatMap } = await import('@/Components/Charts/HeatMap.vue');

beforeEach(() => reset());

const groups = () => [
    { key: 'financial', color: 'blue', items: [{ key: 'is', icon: 'trend', href: '/statements?tab=pl' }, { key: 'trial', icon: 'scale', href: '/auditor/trial' }] },
    { key: 'clinical', color: 'teal', items: [{ key: 'revenue', icon: 'trend', href: '/reports/revenue' }, { key: 'visits', icon: 'users', href: '/reports/visits' }] },
    { key: 'lab', color: 'amber', items: [{ key: 'an_lab', icon: 'flask', href: '/reports/lab' }, { key: 'labscreen', icon: 'flask', href: '/lab' }] },
];

describe.each(['en', 'ar'])('the Reports centre in %s', (lang) => {
    it('lists the reports in groups with no raw keys', async () => {
        ctx.locale = lang;
        const el = await mount(Index, { groups: groups() });
        expect(el.querySelectorAll('[data-group]').length).toBe(3);
        expect(el.querySelectorAll('[data-report]').length).toBe(6);
        expect(el.textContent).toContain(ui[lang].rp_is);
        expect(el.textContent).not.toMatch(/\b(rp|an)_[a-z_]+/);
    });
});

describe('the Reports centre', () => {
    it('every report is a link to where it lives', async () => {
        const el = await mount(Index, { groups: groups() });
        expect([...el.querySelectorAll('[data-report]')].map((a) => a.getAttribute('href'))).toEqual(['/statements?tab=pl', '/auditor/trial', '/reports/revenue', '/reports/visits', '/reports/lab', '/lab']);
    });
    it('the search narrows by name and by what the report says it shows, and drops empty groups', async () => {
        const el = await mount(Index, { groups: groups() });
        await type(el.querySelector('[data-search]'), 'trial');
        expect(el.querySelectorAll('[data-report]').length).toBe(1);
        expect(el.querySelectorAll('[data-group]').length).toBe(1);
        await type(el.querySelector('[data-search]'), 'busiest hours');
        expect(el.querySelector('[data-report]').getAttribute('data-key')).toBe('visits');
        await type(el.querySelector('[data-search]'), 'zzzz');
        expect(el.querySelector('[data-none]')).toBeTruthy();
    });
    it('a person with no reports sees the plain message', async () => {
        expect((await mount(Index, { groups: [] })).querySelector('[data-none]')).toBeTruthy();
    });
});

const kpi = (key, value, prior, kind = 'number', less = false) => ({ key, value, prior, delta: value === null || prior === null || prior === 0 ? null : Math.round(((value - prior) / Math.abs(prior)) * 1000) / 10, kind, less_is_better: less });

describe('a block of figures', () => {
    it('shows each figure, how it changed and what it was before', async () => {
        const el = await mount(Block, { block: { type: 'kpis', key: 'summary', items: [kpi('net_revenue', 12000, 10000, 'money'), kpi('noshow_rate', 5, 8, 'percent', true), kpi('visits', 40, null), kpi('avg_wait', null, null, 'minutes')] } });
        const rev = el.querySelector('[data-kpi="net_revenue"]');
        expect(rev.textContent).toContain('12,000');
        expect(rev.textContent).toContain('▲ 20%');
        expect(rev.textContent).toContain('10,000');
        expect(rev.querySelector('[data-delta]').classList.contains('up')).toBe(true);
        const ns = el.querySelector('[data-kpi="noshow_rate"]');
        expect(ns.textContent).toContain('5%');
        expect(ns.querySelector('[data-delta]').classList.contains('up')).toBe(true);        // fewer no-shows is good
        expect(el.querySelector('[data-kpi="visits"]').textContent).toContain(ui.en.an_no_compare);
        expect(el.querySelector('[data-kpi="avg_wait"] .v').textContent).toBe('—');
    });
    it('minutes, hours and days carry their unit', async () => {
        const el = await mount(Block, { block: { type: 'kpis', key: 'summary', items: [kpi('avg_wait', 12.5, 10, 'minutes'), kpi('turnaround', 3, 4, 'hours'), kpi('days_to_collect', 21, 30, 'days')] } });
        expect(el.querySelector('[data-kpi="avg_wait"] .v').textContent).toBe(`12.5 ${ui.en.an_u_min}`);
        expect(el.querySelector('[data-kpi="turnaround"] .v').textContent).toBe(`3 ${ui.en.an_u_hours}`);
        expect(el.querySelector('[data-kpi="days_to_collect"] .v').textContent).toBe(`21 ${ui.en.an_u_days}`);
    });
});

describe('a figure below zero', () => {
    it('keeps its minus sign in the tiles and in the tables', async () => {
        const el = await mount(Block, { block: { type: 'kpis', key: 'summary', items: [kpi('variance', -44.5, null, 'money')] } });
        expect(el.querySelector('[data-kpi="variance"] .v').textContent).toBe('-44.5');
        reset();
        const rows = await mount(Block, { block: { type: 'table', key: 'shift_table', columns: [{ key: 'variance', type: 'money' }], rows: [{ variance: -50 }, { variance: 5.5 }] } });
        expect([...rows.querySelectorAll('[data-row] td')].map((x) => x.textContent)).toEqual(['-50', '5.5']);
    });
    it('a tile in Arabic follows the page and the unit comes after the number', async () => {
        ctx.locale = 'ar';
        const el = await mount(Block, { block: { type: 'kpis', key: 'summary', items: [kpi('days_to_collect', 9.4, null, 'days')] } });
        const v = el.querySelector('[data-kpi="days_to_collect"] .v');
        expect(v.getAttribute('dir')).toBeNull();
        expect(v.querySelector('bdi').textContent).toBe(`9.4 ${ui.ar.an_u_days}`);
    });
});

describe('a table', () => {
    const table = (rows) => ({ type: 'table', key: 'by_doctor', columns: [{ key: 'name', type: 'name' }, { key: 'invoices', type: 'number' }, { key: 'revenue', type: 'money' }, { key: 'delta', type: 'percent' }], rows });

    it('formats each column by its type and shows names in the language of the screen', async () => {
        const rows = [{ name: 'Dr. Layla', name_ar: 'د. ليلى', invoices: 40, revenue: 30000, delta: 12.5 }, { name: 'Dr. Omar', name_ar: null, invoices: 25, revenue: 20000, delta: null }];
        const en = await mount(Block, { block: table(rows) });
        const r = en.querySelectorAll('[data-row]');
        expect(r[0].textContent).toContain('Dr. Layla');
        expect(r[0].textContent).toContain('30,000');
        expect(r[0].textContent).toContain('12.5%');
        expect(r[1].textContent).toContain('—');
        reset(); ctx.locale = 'ar';
        const ar = await mount(Block, { block: table(rows) });
        expect(ar.querySelectorAll('[data-row]')[0].textContent).toContain('د. ليلى');
        expect(ar.querySelectorAll('[data-row]')[1].textContent).toContain('Dr. Omar');
    });
    it('says so when there is nothing', async () => {
        expect((await mount(Block, { block: table([]) })).querySelector('[data-empty]').textContent).toContain(ui.en.an_empty);
    });
    it('the words in a row (retention, kind, department) and a mixed column follow the row', async () => {
        const el = await mount(Block, { block: { type: 'table', key: 'retention', columns: [{ key: 'label', type: 'retention' }, { key: 'value', type: 'mixed' }], rows: [{ label: 'returned_90', kind: 'percent', value: 41.5 }, { label: 'lost', kind: 'number', value: 120 }, { label: 'returned_365', kind: 'percent', value: null }] } });
        const r = el.querySelectorAll('[data-row]');
        expect(r[0].textContent).toContain(ui.en.an_r_returned_90);
        expect(r[0].textContent).toContain('41.5%');
        expect(r[1].textContent).toContain('120');
        expect(r[2].textContent).toContain('—');
        reset();
        const k = await mount(Block, { block: { type: 'table', key: 'lab_margin', columns: [{ key: 'kind', type: 'kind' }, { key: 'margin', type: 'money' }], rows: [{ kind: 'rad', margin: -50 }] } });
        expect(k.querySelector('[data-row]').textContent).toContain(ui.en.an_k_rad);
    });
});

describe('the charts of a report', () => {
    it('a trend draws its series with their names', async () => {
        const el = await mount(Block, { block: { type: 'trend', key: 'revenue_month', kind: 'money', labels: ['2026-09', '2026-10'], series: [{ key: 'this_period', data: [100, 200] }, { key: 'last_year', data: [90, 150] }] } });
        expect(el.querySelectorAll('[data-line]').length).toBe(2);
        expect(el.querySelector('.legend').textContent).toContain(ui.en.an_s_last_year);
        expect(el.querySelector('.ch h3').textContent).toBe(ui.en.an_b_revenue_month);
    });
    it('bars keep names as they are, and an unknown age group is named', async () => {
        const el = await mount(Block, { block: { type: 'bars', key: 'age_groups', kind: 'number', labels: ['0-12', '13-25', 'unknown'], stacked: false, series: [{ key: 'patients', data: [3, 5, 1] }] } });
        expect(el.querySelectorAll('[data-bar]').length).toBe(3);
        expect(el.textContent).toContain(ui.en.an_i_unknown);
        expect(el.textContent).toContain('13-25');
        reset();
        const free = await mount(Block, { block: { type: 'bars', key: 'claims_by_insurer', kind: 'money', free_labels: true, labels: ['MedNet Insurance'], stacked: false, series: [{ key: 'claimed', data: [5] }, { key: 'paid', data: [3] }] } });
        expect(free.textContent).toContain('MedNet Insurance');
    });
    it('a ring names its parts, from the wording or as given', async () => {
        const el = await mount(Block, { block: { type: 'donut', key: 'reject_reasons', kind: 'number', items: [{ key: 'no_reason', label: null, value: 2 }, { key: null, label: 'Not covered', value: 5 }] } });
        const legend = [...el.querySelectorAll('[data-legend]')].map((x) => x.textContent);
        expect(legend[0]).toContain(ui.en.an_i_no_reason);
        expect(legend[1]).toContain('Not covered');
    });
    it('horizontal bars and the peak-hours map', async () => {
        const h = await mount(Block, { block: { type: 'hbars', key: 'doctor_revenue', kind: 'money', items: [{ label: 'Dr. Layla', value: 30000 }, { label: 'Dr. Omar', value: 15000 }] } });
        expect(h.querySelectorAll('[data-hbar]').length).toBe(2);
        reset();
        const grid = Array.from({ length: 7 }, (_, d) => [d === 0 ? 4 : 0, d === 0 ? 1 : 0, 0]);
        const heat = await mount(Block, { block: { type: 'heat', key: 'peak_hours', hours: [9, 10, 11], data: grid } });
        expect(heat.querySelectorAll('[data-cell]').length).toBe(21);
        expect(heat.textContent).toContain(ui.en.an_wd_0);
        reset();
        const cell = await mount(HeatMap, { hours: [9, 10], data: [[4, 0]], days: ['Mon'] });
        expect(cell.querySelectorAll('[data-cell]')[0].style.background).not.toBe('transparent');
        expect(cell.querySelectorAll('[data-cell]')[1].style.background).toBe('transparent');
    });
});

const report = (tab = 'revenue') => ({ tab, from: '2026-11-01', to: '2026-11-02', prev: { from: '2026-10-30', to: '2026-10-31' }, blocks: [
    { type: 'kpis', key: 'summary', items: [kpi('net_revenue', 2000, null, 'money')] },
    { type: 'table', key: 'by_line', columns: [{ key: 'name', type: 'name' }, { key: 'amount', type: 'money' }], rows: [{ name: 'Consultation revenue', name_ar: 'إيراد الكشوفات', amount: 1600 }] },
    { type: 'donut', key: 'payers', kind: 'money', items: [{ key: 'patient', value: 2000 }, { key: 'insurer', value: 0 }] },
] });
const page = (over = {}) => ({ report: report(), tabs: ['revenue', 'visits', 'patients'], filters: { from: '2026-11-01', to: '2026-11-02', branch: '' }, branch_list: [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }, { id: 2, name: 'Heliopolis', name_ar: 'مصر الجديدة' }], today: '2026-11-02', currency: 'EGP', ...over });

describe('an analysis report', () => {
    it.each(['en', 'ar'])('opens in %s with its blocks and no raw keys', async (lang) => {
        ctx.locale = lang;
        const el = await mount(Analysis, page());
        expect(el.querySelectorAll('[data-block]').length).toBe(3);
        expect(el.textContent).not.toMatch(/\b(rp|an)_[a-z_]+/);
        expect(el.textContent).toContain(ui[lang].an_tab_revenue);
    });
    it('the tabs keep the dates and the branch, and mark the open one', async () => {
        const el = await mount(Analysis, page({ filters: { from: '2026-11-01', to: '2026-11-02', branch: 2 } }));
        const tabs = [...el.querySelectorAll('[data-tab]')];
        expect(tabs.map((t) => t.getAttribute('data-tab'))).toEqual(['revenue', 'visits', 'patients']);
        expect(tabs[0].classList.contains('on')).toBe(true);
        expect(tabs[1].getAttribute('href')).toBe('/reports/visits?from=2026-11-01&to=2026-11-02&branch=2');
    });
    it('changing a date or the branch asks for the report again', async () => {
        const el = await mount(Analysis, page());
        await type(el.querySelector('[name="from"]'), '2026-10-01');
        el.querySelector('[name="from"]').dispatchEvent(new Event('change', { bubbles: true }));         // a date field fires input, then change
        expect(lastCall('/reports/revenue')).toMatchObject({ method: 'get', data: { from: '2026-10-01', to: '2026-11-02' } });
        await pick(el.querySelector('[name="branch"]'), '2');
        expect(lastCall('/reports/revenue').data).toMatchObject({ from: '2026-10-01', branch: 2 });
    });
    it('a quick period sets both dates', async () => {
        const el = await mount(Analysis, page());
        await click(el.querySelector('[data-preset="last_month"]'));
        expect(lastCall('/reports/revenue').data).toMatchObject({ from: '2026-10-01', to: '2026-10-31' });
        await click(el.querySelector('[data-preset="year"]'));
        expect(lastCall('/reports/revenue').data).toMatchObject({ from: '2026-01-01', to: '2026-11-02' });
        await click(el.querySelector('[data-preset="last_year"]'));
        expect(lastCall('/reports/revenue').data).toMatchObject({ from: '2025-01-01', to: '2025-12-31' });
    });
    it('the Excel link carries the same stretch and branch, and says what it is compared with', async () => {
        const el = await mount(Analysis, page({ filters: { from: '2026-11-01', to: '2026-11-02', branch: 1 } }));
        expect(el.querySelector('[data-act="excel"]').getAttribute('href')).toBe('/reports/revenue?from=2026-11-01&to=2026-11-02&branch=1&export=xlsx');
        expect(el.querySelector('[data-vs]').textContent).toContain('2026-10-30');
    });
    it('one branch means no branch picker, and print asks the browser', async () => {
        const el = await mount(Analysis, page({ branch_list: [] }));
        expect(el.querySelector('[name="branch"]')).toBeFalsy();
        const spy = vi.spyOn(window, 'print').mockImplementation(() => {});
        await click(el.querySelector('[data-act="print"]'));
        expect(spy).toHaveBeenCalled();
    });
});

describe('the staff report of one branch', () => {
    it.each(['en', 'ar'])('says that costs without a branch are left out (%s)', async (lang) => {
        const page = (one) => ({ report: { tab: 'people', from: '2026-11-01', to: '2026-11-02', prev: { from: '2026-10-30', to: '2026-10-31' }, blocks: [], ...one }, tabs: ['people'], filters: { from: '2026-11-01', to: '2026-11-02', branch: 1 }, branch_list: [], today: '2026-11-02', currency: 'EGP' });
        ctx.locale = lang;
        expect((await mount(Analysis, page({ one_branch: true }))).querySelector('[data-no-branch-note]').textContent).toBe(ui[lang].an_people_note);
        reset();
        expect((await mount(Analysis, page({}))).querySelector('[data-no-branch-note]')).toBeNull();
    });
});

// @vitest-environment jsdom
// Vero Clinics — the dashboards, the charts behind them, and the lists of "needs attention" (run: npm test)
// Location: tests/js/dashboards.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, reset, ui } from './helpers.js';
import { areaOf, barLayout, chartRange, compact, donutSlices, gridValues, hbarWidths, linePoints, niceMax, pathOf } from '@/lib/charts';
import { deltaText, deltaTone, monthLabel } from '@/lib/dash';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Dashboard } = await import('@/Pages/Dashboard.vue');
const { default: TrendChart } = await import('@/Components/Charts/TrendChart.vue');
const { default: BarChart } = await import('@/Components/Charts/BarChart.vue');
const { default: Donut } = await import('@/Components/Charts/Donut.vue');
const { default: HBars } = await import('@/Components/Charts/HBars.vue');

beforeEach(() => reset());

describe('the chart calculations', () => {
    it('compact numbers', () => {
        expect([0, 950, 1234, 15000, 2500000, 1200000000, -2500].map(compact)).toEqual(['0', '950', '1.2K', '15K', '2.5M', '1.2B', '-2.5K']);
    });
    it('a round top for the grid', () => {
        expect([0, -5, 0.7, 1, 1.5, 3, 7, 12, 480, 1234, 98000].map(niceMax)).toEqual([1, 1, 1, 1, 2, 5, 10, 20, 500, 2000, 100000]);
    });
    it('a line sits between the left and right edges and a single point in the middle', () => {
        const p = linePoints([0, 50, 100], 200, 100, 100);
        expect(p.map((x) => [x.x, x.y])).toEqual([[0, 100], [100, 50], [200, 0]]);
        expect(linePoints([10], 200, 100, 10)[0].x).toBe(100);
        expect(pathOf(p)).toBe('M0.0,100.0 L100.0,50.0 L200.0,0.0');
        expect(areaOf(p, 100)).toBe('M0.0,100.0 L100.0,50.0 L200.0,0.0 L200.0,100 L0.0,100 Z');
        expect(areaOf([], 100)).toBe('');
    });
    it('a loss goes under the zero line, and zero stays on the grid', () => {
        expect(chartRange([100, 40, 0])).toMatchObject({ min: 0, max: 100 });
        expect(chartRange([])).toMatchObject({ min: 0, max: 1 });
        expect(chartRange([16953, 500, -7597])).toMatchObject({ min: -10000, max: 20000 });
        expect(chartRange([-7597])).toMatchObject({ min: -8000, max: 0 });
        expect(gridValues(chartRange([16953, 500, -7597]))).toEqual([-10000, 0, 10000, 20000]);
        expect(gridValues(chartRange([100]))).toEqual([0, 25, 50, 75, 100]);
        expect(linePoints([-100, 0, 100], 200, 100, 100, -100).map((p) => p.y)).toEqual([100, 50, 0]);
    });
    it('a negative bar hangs from the zero line, alone and in a stack', () => {
        const alone = barLayout([{ data: [100, -100] }], 2, 200, 100);
        expect([alone.min, alone.max]).toEqual([-100, 100]);
        expect(alone.bars.map((b) => [b.v, b.y, b.h])).toEqual([[100, 0, 50], [-100, 50, 50]]);
        const stack = barLayout([{ data: [100] }, { data: [-50] }, { data: [-50] }], 1, 200, 100, true);
        expect(stack.bars.map((b) => [b.y, b.h])).toEqual([[0, 50], [50, 25], [75, 25]]);
    });
    it('bars side by side and stacked', () => {
        const s = [{ data: [10, 20] }, { data: [30, 0] }];
        const grouped = barLayout(s, 2, 200, 100);
        expect(grouped.max).toBe(50);
        expect(grouped.bars.map((b) => Math.round(b.h))).toEqual([20, 60, 40, 0]);
        const stacked = barLayout(s, 2, 200, 100, true);
        expect(stacked.max).toBe(50);
        expect(stacked.bars.filter((b) => b.group === 0).reduce((a, b) => a + b.h, 0)).toBe(80);
        expect(barLayout([{ data: [0, 0] }], 2, 200, 100).max).toBe(1);
    });
    it('a ring: every slice has its share, an empty or all-zero ring has none, one item fills it', () => {
        const slices = donutSlices([{ name: 'A', value: 75 }, { name: 'B', value: 25 }, { name: 'C', value: 0 }], 70, 46);
        expect(slices.map((s) => s.percent)).toEqual([75, 25]);
        expect(slices.every((s) => s.d.startsWith('M'))).toBe(true);
        expect(donutSlices([], 70, 46)).toEqual([]);
        expect(donutSlices([{ name: 'A', value: 0 }], 70, 46)).toEqual([]);
        expect(donutSlices([{ name: 'A', value: 5 }], 70, 46)).toHaveLength(1);
    });
    it('horizontal bars as a share of the biggest', () => {
        expect(hbarWidths([{ value: 50 }, { value: 100 }, { value: 0 }]).map((r) => r.share)).toEqual([0.5, 1, 0]);
        expect(hbarWidths([])).toEqual([]);
    });
    it('the words around a change', () => {
        expect(deltaText(6.8, 'vs last month')).toBe('▲ 6.8% vs last month');
        expect(deltaText(-2, '')).toBe('▼ 2%');
        expect(deltaText(0, 'x')).toBe('■ 0% x');
        expect(deltaText(null, 'x')).toBe('');
        expect([deltaTone(5), deltaTone(-5), deltaTone(0), deltaTone(null), deltaTone(-5, true), deltaTone(5, true)]).toEqual(['up', 'down', '', '', 'up', 'down']);
        expect(monthLabel('2026-11')).toBe('Nov 26');
    });
});

describe('the chart components', () => {
    it('a trend draws one line per series with a tooltip on every point', async () => {
        const el = await mount(TrendChart, { labels: ['2026-09', '2026-10', '2026-11'], series: [{ name: 'Revenue', data: [100, 200, 300] }, { name: 'Profit', data: [10, 20, 30] }], title: 'Trend' });
        expect(el.querySelectorAll('[data-line]').length).toBe(2);
        expect(el.querySelectorAll('circle title').length).toBe(6);
        expect(el.querySelector('svg').getAttribute('aria-label')).toBe('Trend');
        expect(el.querySelector('.legend').textContent).toContain('Profit');
    });
    it('bars make one rectangle per value', async () => {
        const el = await mount(BarChart, { labels: ['A', 'B', 'C'], series: [{ name: 'X', data: [1, 2, 3] }] });
        expect(el.querySelectorAll('[data-bar]').length).toBe(3);
        expect(el.querySelector('.legend')).toBeFalsy();
    });
    it.each([['a line', () => TrendChart], ['bars', () => BarChart]])('the names under %s are whole, never two side by side, and dates are shortened', async (_, chart) => {
        const shown = async (labels) => {
            const el = await mount(chart(), { labels, series: [{ name: 'Revenue', data: labels.map(() => 5) }], title: 'T' });
            return [...el.querySelectorAll('svg > text')].filter((x) => x.style.display !== 'none').map((x) => x.textContent);
        };
        expect(await shown(['سبتمبر 26', 'أكتوبر 26', 'نوفمبر 26'])).toEqual(['سبتمبر 26', 'أكتوبر 26', 'نوفمبر 26']);
        expect(await shown(['Sept 26', 'Oct 26'])).toEqual(['Sept 26', 'Oct 26']);
        expect(await shown(['2026-09', '2026-10'])).toEqual(['26-09', '26-10']);
        expect(await shown(['2026-11-04', '2026-11-05'])).toEqual(['11-04', '11-05']);
        expect(await shown(Array.from({ length: 12 }, (_, i) => `M${i + 1}`))).toEqual(['M2', 'M4', 'M6', 'M8', 'M10', 'M12']);
    });

    it('a ring has a slice and a legend row for each item, and an empty ring still draws', async () => {
        const el = await mount(Donut, { items: [{ name: 'A', value: 3 }, { name: 'B', value: 1 }], center: '4', sub: 'total' });
        expect(el.querySelectorAll('[data-slice]').length).toBe(2);
        expect(el.querySelectorAll('[data-legend]').length).toBe(2);
        reset();
        const empty = await mount(Donut, { items: [] });
        expect(empty.querySelectorAll('[data-slice]').length).toBe(0);
        expect(empty.querySelector('circle')).toBeTruthy();
    });
    it('horizontal bars scale to the biggest and say so when empty', async () => {
        const el = await mount(HBars, { items: [{ name: 'A', value: 50 }, { name: 'B', value: 100 }] });
        expect([...el.querySelectorAll('[data-fill]')].map((f) => f.style.width)).toEqual(['50%', '100%']);
        reset();
        expect((await mount(HBars, { items: [], empty: 'Nothing' })).querySelector('[data-empty]').textContent).toBe('Nothing');
    });
});

// ── the dashboards ──────────────────────────────────────────────────────

const attention = [{ key: 'unpaid_old', severity: 'warn', count: 3, amount: 4500, href: '/invoices' }, { key: 'shift_open_old', severity: 'bad', count: 1, amount: null, href: '/cashier' }];
const owner = (over = {}) => ({
    kind: 'owner', period: 'month', range: { from: '2026-11-01', to: '2026-11-05', prev_from: '2026-10-01', prev_to: '2026-10-05' }, today: '2026-11-05', currency: 'EGP', attention,
    tiles: { revenue: { value: 84600, delta: 6.8 }, profit: { value: 20300, margin: 24, delta: -3.1 }, visits: { value: 118, delta: null }, cash: { value: 640000 }, receivables: { value: 250000, insurers: 180000 }, noshow: { value: 6.2, before: 7.3 } },
    trend: ['2026-09', '2026-10', '2026-11'].map((m, i) => ({ month: m, revenue: 1000 * (i + 1), profit: 100 * (i + 1) })),
    by_service: [{ code: '4010', name: 'Consultation revenue', name_ar: 'إيراد الكشوفات', amount: 50000 }, { code: '4050', name: 'Laboratory revenue', name_ar: 'إيراد المعمل', amount: 20000 }],
    top_doctors: [{ id: 1, name: 'Dr. Layla', revenue: 30000, invoices: 40 }, { id: 2, name: 'Dr. Omar', revenue: 20000, invoices: 25 }],
    payer_mix: { patient: 60000, insurer: 40000 }, money_goes: [{ key: 'salaries', amount: 20000 }, { key: 'commissions', amount: 12000 }], ...over,
});
const show = (dash, props = {}) => mount(Dashboard, { platform: null, alerts: [], dash, ...props });

describe.each(['en', 'ar'])('the owner dashboard in %s', (lang) => {
    it('shows the six figures, the charts and the lists, with no raw keys', async () => {
        ctx.locale = lang;
        const el = await show(owner());
        expect(el.querySelectorAll('[data-tile]').length).toBe(6);
        for (const c of ['trend', 'service', 'doctors', 'payers', 'money', 'attention']) expect(el.querySelector(`[data-card="${c}"]`), c).toBeTruthy();
        expect(el.querySelector('[data-kind="owner"]')).toBeTruthy();
        expect(el.textContent).not.toMatch(/\bdb_[a-z_]+/);
        expect(el.textContent).toContain(ui[lang].db_t_revenue);
    });
});

describe('the owner dashboard', () => {
    it('each figure says how it compares, and says so plainly when there is nothing to compare with', async () => {
        const el = await show(owner());
        expect(el.querySelector('[data-tile="revenue"]').textContent).toContain('▲ 6.8%');
        expect(el.querySelector('[data-tile="revenue"]').textContent).toContain(ui.en.db_vs_last_month);
        expect(el.querySelector('[data-tile="visits"]').textContent).toContain(ui.en.db_no_compare);
        expect(el.querySelector('[data-tile="profit"]').textContent).toContain('24');
        expect(el.querySelector('[data-tile="noshow"]').textContent).toContain('6.2%');
    });
    it('the year to date compares with last year', async () => {
        const el = await show(owner({ period: 'ytd' }));
        expect(el.querySelector('[data-tile="revenue"]').textContent).toContain(ui.en.db_vs_last_year);
        expect(el.querySelector('[data-period-btn="ytd"]').classList.contains('on')).toBe(true);
    });
    it('the period buttons ask for that period', async () => {
        const el = await show(owner());
        await click(el.querySelector('[data-period-btn="ytd"]'));
        expect(lastCall('/dashboard')).toMatchObject({ method: 'get', data: { period: 'ytd' } });
    });
    it('the revenue by service uses the clinic’s own names in the language of the screen', async () => {
        ctx.locale = 'ar';
        const el = await show(owner());
        expect(el.querySelector('[data-card="service"]').textContent).toContain('إيراد الكشوفات');
    });
    it('a clinic with nothing yet shows empty cards, not errors', async () => {
        const el = await show(owner({ by_service: [], top_doctors: [], money_goes: [], payer_mix: { patient: 0, insurer: 0 }, attention: [],
            tiles: { revenue: { value: 0, delta: null }, profit: { value: 0, margin: null, delta: null }, visits: { value: 0, delta: null }, cash: { value: 0 }, receivables: { value: 0, insurers: 0 }, noshow: { value: null, before: null } } }));
        expect(el.querySelector('[data-tile="noshow"]').textContent).toContain('—');
        expect(el.querySelector('[data-card="doctors"] [data-empty]')).toBeTruthy();
        expect(el.querySelector('[data-card="attention"] [data-none]')).toBeTruthy();
    });
});

describe('a month that lost money', () => {
    const lost = { ...owner().tiles, profit: { value: -7597.52, margin: -44.8, delta: null } };

    it.each(['en', 'ar'])('the owner sees the minus sign in %s, in front of the number', async (lang) => {
        ctx.locale = lang;
        const el = await show(owner({ tiles: lost }));
        expect(el.querySelector('[data-tile="profit"] .v bdi').textContent).toBe('-7,597.52');
    });
    it('the line of the profit goes under zero', async () => {
        const el = await show(owner({ trend: [{ month: '2026-10', revenue: 500, profit: 500 }, { month: '2026-11', revenue: 16953, profit: -7597 }] }));
        const card = el.querySelector('[data-card="trend"]');
        const dots = card.querySelectorAll('circle');
        const zero = [...card.querySelectorAll('svg g > text')].find((x) => x.textContent === '0');
        expect(Number(dots[3].getAttribute('cy')) + 12).toBeGreaterThan(Number(zero.getAttribute('y')));
    });
    it('the accountant sees it too, and cash or VAT below zero as well', async () => {
        const el = await show({ kind: 'accountant', today: '2026-11-05', currency: 'EGP', attention: [], tiles: { cash: { value: -10 }, receivables: { value: 0, insurers: 0 }, payables: { value: 0 }, vat: { value: -280 }, profit: { value: -8097.52 } },
            checklist: [], cash_trend: [], recent: [] });
        expect(['cash', 'vat', 'profit'].map((k) => el.querySelector(`[data-tile="${k}"] .v`).textContent)).toEqual(['-10', '-280', '-8,097.52']);
    });
});

describe('the profit of one branch', () => {
    const profit = (el) => el.querySelector('[data-tile="profit"]').textContent;
    const accountant = (over = {}) => ({ kind: 'accountant', today: '2026-11-05', currency: 'EGP', attention: [], tiles: { cash: { value: 0 }, receivables: { value: 0, insurers: 0 }, payables: { value: 0 }, vat: { value: 0 }, profit: { value: 10000, ...over } }, checklist: [], cash_trend: [], recent: [] });

    it.each(['en', 'ar'])('the owner and the accountant are told that costs without a branch are left out, in %s', async (lang) => {
        ctx.locale = lang;
        const tiles = { ...owner().tiles, profit: { value: 10000, margin: 100, delta: null, one_branch: true } };
        expect(profit(await show(owner({ tiles })))).toContain(ui[lang].st_no_branch_note);
        expect(profit(await show(accountant({ one_branch: true })))).toContain(ui[lang].st_no_branch_note);
    });
    it('nothing is said under All branches', async () => {
        expect(profit(await show(owner()))).not.toContain(ui.en.st_no_branch_note);
        expect(profit(await show(accountant()))).not.toContain(ui.en.st_no_branch_note);
    });
});

describe('needs attention', () => {
    it('the dot stays between the words and the amount in Arabic', async () => {
        ctx.locale = 'ar';
        const el = await show(owner());
        const amount = el.querySelector('[data-attention] [dir="ltr"]');
        expect(amount.textContent).toBe('4,500');
        expect(amount.parentElement.parentElement.textContent).toBe(`${ui.ar.db_att_unpaid_old} · 4,500`);
    });
    it('lists what is waiting with its number, its money and where to go', async () => {
        const el = await show(owner());
        const rows = el.querySelectorAll('[data-attention]');
        expect(rows.length).toBe(2);
        expect(rows[0].getAttribute('href')).toBe('/invoices');
        expect(rows[0].textContent).toContain(ui.en.db_att_unpaid_old);
        expect(rows[0].textContent).toContain('4,500');
        expect(rows[1].querySelector('[data-count]').classList.contains('bad')).toBe(true);
        expect(rows[1].textContent).not.toContain('·');
    });
    it('says so when nothing is waiting, and every kind has its words in both languages', async () => {
        expect((await show(owner({ attention: [] }))).querySelector('[data-none]').textContent).toContain(ui.en.db_att_none);
        for (const k of ['unpaid_old', 'claims_rejected', 'bills_due', 'loans_due', 'depreciation_due', 'payroll_missing', 'month_not_closed', 'shift_open_old', 'leave_waiting', 'documents_expiring', 'results_waiting', 'long_wait']) {
            expect(ui.en['db_att_' + k], k).toBeTruthy();
            expect(ui.ar['db_att_' + k], k).toBeTruthy();
        }
    });
});

const appt = (id, time, status, over = {}) => ({ id, time, minutes: 20, status, patient: { name: 'Sara Adel', name_ar: 'سارة عادل', code: 'P-1' }, doctor: 'Dr. Layla', service: { name: 'Consultation', name_ar: 'كشف' }, ...over });

describe('the branch manager dashboard', () => {
    const d = (over = {}) => ({ kind: 'branch', today: '2026-11-05', currency: 'EGP', attention,
        tiles: { appointments: { value: 12, done: 5, noshow: 1 }, waiting: { value: 3, avg_wait: 11 }, revenue: { value: 8400 }, collected: { value: 7100, by_method: { cash: 2000, card: 5100 } }, unpaid: { value: 6, amount: 1325 } },
        schedule: [appt(1, '09:00', 'inconsult'), appt(2, '09:30', 'booked')], utilization: [{ id: 1, name: 'Dr. Layla', booked: 180, available: 240, percent: 75 }, { id: 2, name: 'Dr. Omar', booked: 0, available: 0, percent: null }], ...over });

    it('shows today: the tiles, the schedule, the utilisation and what needs attention', async () => {
        const el = await show(d());
        expect(el.querySelector('[data-tile="appointments"]').textContent).toContain('12');
        expect(el.querySelector('[data-tile="appointments"]').textContent).toContain('5');
        expect(el.querySelector('[data-tile="waiting"]').textContent).toContain('11');
        expect(el.querySelector('[data-tile="collected"]').textContent).toContain(ui.en.db_m_card);
        expect(el.querySelectorAll('[data-appt]').length).toBe(2);
        expect(el.querySelectorAll('[data-hbar]').length).toBe(2);
        expect(el.querySelector('[data-card="attention"]')).toBeTruthy();
    });
    it('an empty day says so', async () => {
        expect((await show(d({ schedule: [], utilization: [] }))).querySelector('[data-none]').textContent).toContain(ui.en.db_no_appts);
    });
    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        expect((await show(d())).textContent).not.toMatch(/\bdb_[a-z_]+/);
    });
});

describe('the doctor dashboard', () => {
    const d = (over = {}) => ({ kind: 'doctor', today: '2026-11-05', currency: 'EGP', attention: [],
        tiles: { patients: { value: 8, seen: 3 }, consult: { value: 18 }, results: { value: 3, lab: 2, imaging: 1 }, earnings: { value: 61800, owed: 20000, waiting: 5000 } },
        next: appt(4, '10:00', 'arrived'), schedule: [appt(3, '09:30', 'done'), appt(4, '10:00', 'arrived')],
        earnings: ['2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'].map((m, i) => ({ month: m, amount: 1000 * (i + 1) })), ...over });

    it('shows my day, my next patient and my earnings', async () => {
        const el = await show(d());
        expect(el.querySelector('[data-tile="patients"]').textContent).toContain('3');
        expect(el.querySelector('[data-tile="consult"]').textContent).toContain('18');
        expect(el.querySelector('[data-tile="earnings"]').textContent).toContain('61,800');
        expect(el.querySelector('[data-tile="earnings"]').textContent).toContain('20,000');
        expect(el.querySelector('[data-next]').textContent).toContain('Sara Adel');
        expect(el.querySelectorAll('[data-appt]').length).toBe(2);
        expect(el.querySelectorAll('[data-bar]').length).toBe(6);
    });
    it('no next patient, and no consultations measured yet, are said plainly', async () => {
        const el = await show(d({ next: null, schedule: [], tiles: { patients: { value: 0, seen: 0 }, consult: { value: null }, results: { value: 0, lab: 0, imaging: 0 }, earnings: { value: 0, owed: 0, waiting: 0 } } }));
        expect(el.querySelector('[data-no-next]')).toBeTruthy();
        expect(el.querySelector('[data-tile="consult"]').textContent).toContain('—');
    });
    it('the patient is shown in the language of the screen', async () => {
        ctx.locale = 'ar';
        expect((await show(d())).querySelector('[data-next]').textContent).toContain('سارة عادل');
    });
});

describe('the front desk dashboard', () => {
    const q = (id, status, wait) => ({ id, arrived: '09:05', patient: { name: 'Sara Adel', name_ar: null, code: 'P-1' }, doctor: 'Dr. Layla', status, wait });
    const d = (over = {}) => ({ kind: 'front', today: '2026-11-05', currency: 'EGP', attention: [], long_wait: 20,
        tiles: { arrived: { value: 4 }, later: { value: 6 }, to_pay: { value: 1 }, unpaid: { value: 6, amount: 1325 } }, queue: [q(1, 'waiting', 25), q(2, 'inconsult', null), q(3, 'billing', null), q(4, 'waiting', 5)], ...over });

    it('shows the live queue and marks who has waited too long', async () => {
        const el = await show(d());
        const rows = el.querySelectorAll('[data-queue-row]');
        expect(rows.length).toBe(4);
        expect(rows[0].querySelector('[data-status]').classList.contains('bad')).toBe(true);
        expect(rows[3].querySelector('[data-status]').classList.contains('bad')).toBe(false);
        expect(rows[1].querySelector('[data-wait]')).toBeFalsy();
        expect(el.querySelector('[data-tile="to_pay"]').textContent).toContain('1');
    });
    it('quick actions lead to the places the front desk works', async () => {
        const el = await show(d());
        expect([...el.querySelectorAll('[data-card="quick"] a')].map((a) => a.getAttribute('href'))).toEqual(['/patients', '/appointments', '/invoices', '/cashier']);
    });
    it('an empty queue says so', async () => {
        expect((await show(d({ queue: [] }))).querySelector('[data-none]').textContent).toContain(ui.en.db_queue_empty);
    });
});

describe('the accountant dashboard', () => {
    const d = (over = {}) => ({ kind: 'accountant', today: '2026-11-05', currency: 'EGP', attention: [], month: '2026-10',
        tiles: { cash: { value: 640000 }, receivables: { value: 250000, insurers: 180000 }, payables: { value: 90000 }, vat: { value: 12000 }, profit: { value: 410000 } },
        checklist: [{ key: 'payroll', done: true }, { key: 'depreciation', done: true }, { key: 'commissions', done: false }, { key: 'shifts', done: true }, { key: 'closed', done: false }],
        cash_trend: ['2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'].map((m, i) => ({ month: m, amount: 100000 * (i + 1) })),
        recent: [{ id: 1, number: 'JV-2026-11-00001', memo: 'Payroll PR-2026-10-00001', date: '2026-11-03', amount: 54000 }], ...over });

    it('shows the position of the books, the close checklist with its progress, the cash trend and the latest entries', async () => {
        const el = await show(d());
        expect(el.querySelectorAll('[data-tile]').length).toBe(5);
        expect(el.querySelectorAll('[data-check]').length).toBe(5);
        expect(el.querySelectorAll('[data-check][data-done="1"]').length).toBe(3);
        expect(el.querySelector('[data-progress]').textContent).toContain('3');
        expect(el.querySelector('[data-card="checklist"]').textContent).toContain('2026-10');
        expect(el.querySelector('[data-card="cash"] [data-line]')).toBeTruthy();
        expect(el.querySelector('[data-entry]').textContent).toContain('JV-2026-11-00001');
    });
    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        expect((await show(d())).textContent).not.toMatch(/\bdb_[a-z_]+/);
    });
});

describe('the short pages of the other roles', () => {
    it.each([
        ['nurse', { vitals: { value: 3 }, consult: { value: 2 }, today: { value: 14 } }, 3],
        ['cashier', { shift: { value: 'SH-1', since: '08:00' }, took: { value: 5200 }, to_pay: { value: 2 }, unpaid: { value: 6, amount: 1325 } }, 4],
        ['lab', { waiting: { value: 5, lab: 3, imaging: 2 }, released: { value: 7 }, outside: { value: 1 } }, 3],
        ['hr', { people: { value: 14 }, leave: { value: 2 }, documents: { value: 1 }, payroll: { value: 'draft', month: '2026-10' } }, 4],
        ['auditor', { checks: { value: 0, total: 14 } }, 1],
    ])('the %s sees %i figures about their own work', async (kind, tiles, n) => {
        const el = await show({ kind, today: '2026-11-05', currency: 'EGP', attention: [], tiles });
        expect(el.querySelectorAll('[data-tile]').length).toBe(n);
        expect(el.textContent).not.toMatch(/\bdb_[a-z_]+/);
    });
    it('a cashier with no shift open says so', async () => {
        const el = await show({ kind: 'cashier', today: '2026-11-05', currency: 'EGP', attention: [], tiles: { shift: { value: null, since: null }, took: { value: 0 }, to_pay: { value: 0 }, unpaid: { value: 0, amount: 0 } } });
        expect(el.querySelector('[data-tile="shift"]').textContent).toContain(ui.en.db_k_none);
    });
    it('an auditor whose checks differ sees how many', async () => {
        const el = await show({ kind: 'auditor', today: '2026-11-05', currency: 'EGP', attention: [], tiles: { checks: { value: 2, total: 14 } } });
        expect(el.querySelector('[data-tile="checks"]').textContent).toContain('2');
    });
    it('the pharmacist is told when the pharmacy page arrives', async () => {
        expect((await show({ kind: 'pharmacist', today: '2026-11-05', currency: 'EGP', attention: [] })).querySelector('[data-soon]').textContent).toContain(ui.en.db_p_soon.slice(0, 20));
    });
});

describe('the dashboard page', () => {
    it('without a dashboard for the role it keeps the workspace shortcuts', async () => {
        const el = await mount(Dashboard, { platform: null, alerts: [] });
        expect(el.querySelector('[data-dashboard]')).toBeFalsy();
        expect(el.textContent).toContain(ui.en.your_workspace);
    });
    it('the cash difference alerts still come first', async () => {
        const el = await show(owner(), { alerts: [{ id: 1, kind: 'cash_variance', severity: 'danger', data: { number: 'SH-1', variance: -50, cashier: 'Ali' }, at: '2026-11-05 18:00' }] });
        expect(el.querySelector('[role="alert"]')).toBeTruthy();
        expect(el.querySelector('[data-dashboard]')).toBeTruthy();
    });
    it('every wording the dashboards use exists in both languages', () => {
        for (const k of Object.keys(ui.en).filter((x) => x.startsWith('db_'))) expect(ui.ar[k], k).toBeTruthy();
    });
});

describe('a patient with an Arabic name only', () => {
    const patient = { id: 5, code: 'P-10005', name: null, name_ar: 'مجدي أنيس' };
    const text = async (page, d) => { const { default: Page } = await import(`../../resources/js/Pages/Dashboards/${page}.vue`); return (await mount(Page, { d })).textContent; };
    const row = { id: 1, time: '10:00', minutes: null, status: 'arrived', patient, doctor: 'Dr. Mona', service: null };

    it('has his name on the home pages in English too', async () => {
        const doctorPage = { kind: 'doctor', tiles: { patients: { value: 1, seen: 0 }, consult: { value: null }, results: { value: 0, lab: 0, imaging: 0 }, earnings: { value: 0, owed: 0, waiting: 0 } }, next: row, schedule: [row], earnings: [] };
        expect((await text('Doctor', doctorPage)).split('مجدي أنيس').length - 1).toBe(2);
    });
    it('the branch manager and the front desk see it as well', async () => {
        const branch = { kind: 'branch', currency: 'EGP', attention: [], tiles: { appointments: { value: 1, done: 0, noshow: 0 }, waiting: { value: 0, avg_wait: null }, revenue: { value: 0 }, collected: { value: 0, by_method: {} }, unpaid: { value: 0, amount: 0 } }, schedule: [row], utilization: [] };
        const front = { kind: 'front', currency: 'EGP', attention: [], long_wait: 20, tiles: { arrived: { value: 1 }, later: { value: 0 }, to_pay: { value: 0 }, unpaid: { value: 0, amount: 0 } }, queue: [{ id: 1, arrived: '09:05', patient, doctor: 'Dr. Mona', status: 'waiting', wait: 5 }] };
        expect(await text('Branch', branch)).toContain('مجدي أنيس');
        expect(await text('Front', front)).toContain('مجدي أنيس');
    });
});

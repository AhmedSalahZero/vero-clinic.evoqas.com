// @vitest-environment jsdom
// Vero Clinics — close-out: Excel/PDF buttons, opening insurers and suppliers, the words (run: npm test)
// Location: tests/js/closeout.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, pick, reset, type, ui } from './helpers.js';
import { readFileSync } from 'node:fs';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: ExportButtons } = await import('@/Components/ExportButtons.vue');
const { default: Opening } = await import('@/Pages/OpeningBalance/Index.vue');
const { default: Checks } = await import('@/Pages/Auditor/Checks.vue');
const { summarize } = await import('@/lib/openingBalance.js');

beforeEach(reset);

const q = (el, s) => el.querySelector(`[data-test="${s}"]`);
const qa = (el, s) => [...el.querySelectorAll(`[data-test="${s}"]`)];

describe('Excel and PDF on a list', () => {
    it('Excel asks for the same address with export=xlsx; PDF prints the screen', async () => {
        const print = vi.fn();
        vi.stubGlobal('print', print);
        window.print = print;
        const el = await mount(ExportButtons);
        expect(q(el, 'export-excel').getAttribute('href')).toBe('/?export=xlsx');
        await click(q(el, 'export-pdf'));
        expect(print).toHaveBeenCalled();
        expect(q(el, 'export-excel').parentElement.className).toContain('no-print');
    });
});

describe('opening balances: insurers and suppliers', () => {
    const props = (over = {}) => ({ branch_list: [{ id: 1, name: 'Main' }], currency: 'EGP', today: '2026-11-02', opening: null,
        insurers: [{ id: 3, name: 'MedNet', name_ar: null }], suppliers: [{ id: 4, name: 'MediSupply', name_ar: null }], ...over });

    it('the preview adds what insurers owe us and takes off what we owe suppliers', () => {
        const s = summarize({ bank: 1000, insurers: [{ amount: 800 }], suppliers: [{ amount: 300 }] });
        expect(s.assets).toBe(1800);
        expect(s.liabilities).toBe(300);
        expect(s.equity).toBe(1500);
    });
    it('adds an insurer and a supplier row, shows them in the summary, and sends them by id', async () => {
        const el = await mount(Opening, props());
        await type(q(el, 'ob-bank'), '1000');
        await click(q(el, 'ob-add-insurers'));
        await pick(q(el, 'ob-insurers-pick'), '3');
        await type(q(el, 'ob-insurers-amount'), '800');
        await click(q(el, 'ob-add-suppliers'));
        await pick(q(el, 'ob-suppliers-pick'), '4');
        await type(q(el, 'ob-suppliers-amount'), '300');
        expect(q(el, 'ob-sum-insurers').textContent).toContain('800');
        expect(q(el, 'ob-equity').textContent).toContain('1,500');
        await click(q(el, 'ob-save'));
        const c = lastCall('/opening-balances');
        expect(c.data.insurers).toEqual([{ insurer_id: 3, amount: 800 }]);
        expect(c.data.suppliers).toEqual([{ supplier_id: 4, amount: 300 }]);
    });
    it('with no insurers or suppliers yet it says what to do first instead of offering an empty list', async () => {
        const el = await mount(Opening, props({ insurers: [], suppliers: [] }));
        expect(q(el, 'ob-add-insurers')).toBeNull();
        expect(el.textContent).toContain(ui.en.ob_ins_none);
        expect(el.textContent).toContain(ui.en.ob_sup_none);
    });
    it('a saved opening lists them by name', async () => {
        const el = await mount(Opening, props({ opening: { id: 1, as_of: '2026-11-01', assets: 1800, liabilities: 300, equity: 1500, blocked: null,
            data: { cash: [], bank: 1000, stock: 0, equipment: [], owing: [], advances: [], insurers: [{ insurer_id: 3, amount: 800 }], suppliers: [{ supplier_id: 4, amount: 300 }] } } }));
        expect(el.textContent).toContain('MedNet');
        expect(el.textContent).toContain('MediSupply');
    });
});

describe('the books check with nothing left to come', () => {
    it('hides the "arrive with later steps" card when nothing is pending', async () => {
        const report = { checks: [{ key: 'cash_bank', ok: true, ledger: 5, other: 5, difference: 0, count: 0 }], pending: [], all_ok: true };
        const el = await mount(Checks, { report, tabs: ['bookscheck'], currency: 'EGP', today: '2026-11-02' });
        expect(qa(el, 'au-ck-pending')).toHaveLength(0);
        expect(el.textContent).not.toContain(ui.en.au_ck_pending_title);
    });
});

describe('the words', () => {
    it('everything new exists in English and Arabic', () => {
        for (const k of ['export_excel', 'export_pdf', 'ob_ins_title', 'ob_sup_title', 'ob_done_insurer', 'ob_done_supplier', 'ob_bill_protected', 'au_ck_patient_credits', 'au_ck_wht_receivable', 'au_ck_cash_bank']) {
            expect(ui.en[k], k).toBeTruthy(); expect(ui.ar[k], k).toBeTruthy();
        }
        for (const f of ['OpeningBalance/Index']) {
            const src = readFileSync(`resources/js/Pages/${f}.vue`, 'utf8');
            for (const m of src.matchAll(/\bt\('(ob_[a-z_0-9]*[a-z0-9])'/g)) { expect(ui.en[m[1]], m[1]).toBeTruthy(); expect(ui.ar[m[1]], m[1]).toBeTruthy(); }
        }
    });
    it('the new opening-balance wording is free of accounting jargon, in both languages', () => {
        const banned = /journal|ledger|debit|\bcredits?\b|trial balance|account code|يومية|أستاذ|مدين\b|دائن|ميزان المراجعة/i;
        for (const lang of ['en', 'ar']) for (const [k, v] of Object.entries(ui[lang])) if (/^ob_(ins_|sup_|done_insurer|done_supplier|sum_insurers_owe|sum_owes_what|bill_protected)/.test(k)) expect(String(v), `${lang}:${k}`).not.toMatch(banned);
    });
});

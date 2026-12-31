// @vitest-environment jsdom
// Vero Clinics — opening balances screen behaviour tests (run: npm test)
// Location: tests/js/openingBalance.spec.js
// The "picture on day one" that updates while figures are typed, what is sent to the server, and the clear-and-redo step.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';
import { hasAnything, overWrittenOff, payload, summarize } from '@/lib/openingBalance.js';
import { readFileSync } from 'node:fs';
import { reactive } from 'vue';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Opening } = await import('@/Pages/OpeningBalance/Index.vue');

beforeEach(reset);

const branches = [{ id: 1, name: 'Main', name_ar: 'الرئيسي' }, { id: 2, name: 'North', name_ar: null }];
const props = (over = {}) => ({ branch_list: branches, currency: 'EGP', today: '2026-11-02', opening: null, ...over });
const q = (el, sel) => el.querySelector(`[data-test="${sel}"]`);
const qa = (el, sel) => [...el.querySelectorAll(`[data-test="${sel}"]`)];

describe('summarize (the preview sum)', () => {
    const cases = JSON.parse(readFileSync('tests/Fixtures/opening_balance_cases.json', 'utf8')).screen_preview;
    for (const c of cases) it(c.why, () => {
        const s = summarize(c.input);
        expect(s.assets).toBe(c.assets);
        if (c.liabilities !== undefined) { expect(s.liabilities).toBe(c.liabilities); expect(s.equity).toBe(c.equity); }
    });

    it('the owners are worth what the clinic has: nothing is owed in this step', () => {
        const s = summarize({ cash: [{ amount: 500 }], bank: 250.5 });
        expect(s.liabilities).toBe(0);
        expect(s.equity).toBe(750.5);
    });
    it('knows when nothing has been entered and when equipment is written off too much', () => {
        expect(hasAnything({})).toBe(false);
        expect(hasAnything({ stock: 1 })).toBe(true);
        expect(overWrittenOff({ cost: 100, accumulated: 150 })).toBe(true);
        expect(overWrittenOff({ cost: 100, accumulated: 100 })).toBe(false);
    });
    it('advances alone still count as something to save (the clinic owes them)', () => {
        expect(hasAnything({ advances: [{ amount: 50 }] })).toBe(true);
    });
    it('sends patient rows by patient id, a half filled row too, and leaves out only the empty ones', () => {
        const p = payload('2026-11-01', { owing: [{ patient: { id: 5 }, amount: '120' }, { patient: null, amount: '' }, { patient: null, amount: '9' }, { patient: { id: 6 }, amount: '' }], advances: [{ patient: { id: 7 }, amount: '30' }] });
        expect(p.owing).toEqual([{ patient_id: 5, amount: 120 }, { patient_id: null, amount: 9 }, { patient_id: 6, amount: null }]);
        expect(p.advances).toEqual([{ patient_id: 7, amount: 30 }]);
    });
    it('sends insurer and supplier rows by id, a half filled row too, and leaves out only the empty ones', () => {
        const p = payload('2026-11-01', { insurers: [{ id: '3', amount: '500' }, { id: '', amount: '' }, { id: '', amount: '9' }], suppliers: [{ id: '4', amount: '70' }, { id: '5', amount: '' }] });
        expect(p.insurers).toEqual([{ insurer_id: 3, amount: 500 }, { insurer_id: null, amount: 9 }]);
        expect(p.suppliers).toEqual([{ supplier_id: 4, amount: 70 }, { supplier_id: 5, amount: null }]);
    });
    it('a minus is sent as typed, so the server can refuse it', () => {
        expect(hasAnything({ stock: '-15' })).toBe(true);
        expect(payload('2026-11-01', { stock: '-15', bank: '-1', cash: [{ branch_id: 1, amount: '-2' }] })).toMatchObject({ stock: -15, bank: -1, cash: [{ branch_id: 1, amount: -2 }] });
    });
    it('insurers alone, or suppliers alone, still count as something to save', () => {
        expect(hasAnything({ insurers: [{ amount: 5 }] })).toBe(true);
        expect(hasAnything({ suppliers: [{ amount: 5 }] })).toBe(true);
    });
    it('leaves empty rows out of what is sent', () => {
        const p = payload('2026-11-01', { cash: [{ branch_id: 1, amount: '' }, { branch_id: 2, amount: '300' }], bank: '', stock: '10', equipment: [{ name: '', cost: '', accumulated: '' }, { name: ' Chair ', group: 'furniture', cost: '100', accumulated: '' }] });
        expect(p).toEqual({ as_of: '2026-11-01', cash: [{ branch_id: 2, amount: 300 }], bank: 0, stock: 10, equipment: [{ name: 'Chair', group: 'furniture', cost: 100, accumulated: 0 }], owing: [], advances: [], insurers: [], suppliers: [] });
    });
});

describe('the form', () => {
    it('asks for cash for every branch, and starts on today with nothing to save', async () => {
        const el = await mount(Opening, props());
        expect(qa(el, 'ob-cash')).toHaveLength(2);
        expect(q(el, 'ob-date').value).toBe('2026-11-02');
        expect(q(el, 'ob-save').disabled).toBe(true);
    });

    it('the picture on day one updates as figures are typed', async () => {
        const el = await mount(Opening, props());
        await type(qa(el, 'ob-cash')[0], '1000');
        await type(q(el, 'ob-bank'), '2000');
        await type(q(el, 'ob-stock'), '3000');
        await click(q(el, 'ob-add'));
        const eq = q(el, 'ob-equipment');
        const inputs = eq.querySelectorAll('input');
        await type(inputs[1], '10000'); await type(inputs[2], '4000');
        expect(q(el, 'ob-assets').textContent).toContain('12,000');
        expect(q(el, 'ob-equity').textContent).toContain('12,000');
        expect(q(el, 'ob-save').disabled).toBe(false);
    });

    it('stops the save and says why when equipment is written off for more than it cost', async () => {
        const el = await mount(Opening, props());
        await type(q(el, 'ob-bank'), '100');
        await click(q(el, 'ob-add'));
        const inputs = q(el, 'ob-equipment').querySelectorAll('input');
        await type(inputs[1], '100'); await type(inputs[2], '150');
        expect(q(el, 'ob-too-much').textContent).toContain(ui.en.ob_depreciated_too_much);
        expect(q(el, 'ob-save').disabled).toBe(true);
    });

    it('sends only what was filled in, to the right address', async () => {
        const el = await mount(Opening, props());
        await type(qa(el, 'ob-cash')[1], '300');
        await type(q(el, 'ob-stock'), '50');
        await submit(el.querySelector('form'));
        const call = lastCall('/opening-balances');
        expect(call.method).toBe('post');
        expect(call.data).toEqual({ as_of: '2026-11-02', cash: [{ branch_id: 2, amount: 300 }], bank: 0, stock: 50, equipment: [], owing: [], advances: [], insurers: [], suppliers: [] });
    });

    it('an amount without a patient is sent, and the reason stands on that row even with an empty row before it', async () => {
        ctx.errors = reactive({});
        const el = await mount(Opening, props());
        await click(q(el, 'ob-add-owing')); await click(q(el, 'ob-add-owing')); await click(q(el, 'ob-add-owing'));
        await type(qa(el, 'ob-owing')[1].querySelector('input[type=number]'), '300');
        await type(qa(el, 'ob-owing')[2].querySelector('input[type=number]'), '40');
        await submit(el.querySelector('form'));
        expect(lastCall('/opening-balances').data.owing).toEqual([{ patient_id: null, amount: 300 }, { patient_id: null, amount: 40 }]);
        ctx.errors['owing.1.patient_id'] = 'Choose the patient.'; await tick();
        expect(qa(el, 'ob-owing')).toHaveLength(2);
        expect(qa(el, 'ob-owing')[0].textContent).not.toContain('Choose the patient.');
        expect(qa(el, 'ob-owing')[1].textContent).toContain('Choose the patient.');
    });

    it('the reason for the cash of the second branch stands under the second branch', async () => {
        ctx.errors = reactive({});
        const el = await mount(Opening, props());
        await type(qa(el, 'ob-cash')[1], '-5');
        await submit(el.querySelector('form'));
        expect(lastCall('/opening-balances').data.cash).toEqual([{ branch_id: 2, amount: -5 }]);
        ctx.errors['cash.0.amount'] = 'Not less than zero.'; await tick();
        expect(qa(el, 'ob-cash')[1].closest('.fld').textContent).toContain('Not less than zero.');
        expect(qa(el, 'ob-cash')[0].closest('.fld').textContent).not.toContain('Not less than zero.');
    });

    it('does not send anything when nothing was entered', async () => {
        const el = await mount(Opening, props());
        await submit(el.querySelector('form'));
        expect(lastCall('/opening-balances')).toBeUndefined();
    });

    it('a piece of equipment can be added and removed', async () => {
        const el = await mount(Opening, props());
        await click(q(el, 'ob-add')); await click(q(el, 'ob-add'));
        expect(qa(el, 'ob-equipment')).toHaveLength(2);
        await click(button(qa(el, 'ob-equipment')[0], ui.en.ob_eq_remove));
        expect(qa(el, 'ob-equipment')).toHaveLength(1);
    });

    it('a patient who owes and a patient who paid ahead can be added and show in the picture on day one', async () => {
        const el = await mount(Opening, props());
        await click(q(el, 'ob-add-owing')); await click(q(el, 'ob-add-advances'));
        expect(qa(el, 'ob-owing')).toHaveLength(1);
        expect(qa(el, 'ob-advances')).toHaveLength(1);
        await type(q(el, 'ob-owing').querySelector('input[type=number]'), '300');
        await type(q(el, 'ob-advances').querySelector('input[type=number]'), '100');
        expect(q(el, 'ob-assets').textContent).toContain('300');
        expect(q(el, 'ob-equity').textContent).toContain('200');
    });

    it('shows the server\'s message when it refuses', async () => {
        ctx.errors = { amounts: ui.en.ob_nothing };
        const el = await mount(Opening, props());
        expect(q(el, 'ob-error').textContent).toContain(ui.en.ob_nothing);
    });

    it('shows branch names in Arabic when the language is Arabic', async () => {
        ctx.locale = 'ar';
        const el = await mount(Opening, props());
        expect(el.textContent).toContain('الرئيسي');
        expect(el.textContent).toContain('North');
    });
});

describe('once saved', () => {
    const opening = (over = {}) => ({ id: 7, as_of: '2026-11-01', data: { cash: [{ branch_id: 1, amount: 1000 }], bank: 2000, stock: 3000, equipment: [{ name: 'Chair', group: 'furniture', cost: 10000, accumulated: 4000 }] }, assets: 12000, liabilities: 0, equity: 12000, entries: [], blocked: null, ...over });

    it('shows what was saved instead of the form', async () => {
        const el = await mount(Opening, props({ opening: opening() }));
        expect(el.querySelector('form')).toBeNull();
        const done = q(el, 'ob-done').textContent;
        expect(done).toContain('Main'); expect(done).toContain('Chair'); expect(done).toContain('6,000');
    });

    it('clearing asks for a reason first and sends it', async () => {
        const el = await mount(Opening, props({ opening: opening() }));
        await click(button(el, ui.en.ob_clear));
        const confirm = document.querySelector('[data-test="ob-clear-confirm"]') ?? q(el, 'ob-clear-confirm');
        expect(confirm.disabled).toBe(true);
        await type((document.querySelector('[data-test="ob-reason"]') ?? q(el, 'ob-reason')), 'Wrong stock');
        await submit((document.querySelector('[data-test="ob-reason"]') ?? q(el, 'ob-reason')).closest('form'));
        const call = lastCall('/opening-balances/7/clear');
        expect(call.method).toBe('post');
        expect(call.data).toEqual({ reason: 'Wrong stock' });
    });

    it('lists the patients who owe or paid ahead by name', async () => {
        const el = await mount(Opening, props({ patients: { 5: { name: 'Salma Hassan', name_ar: null } }, opening: opening({ data: { cash: [], bank: 0, stock: 0, equipment: [], owing: [{ patient_id: 5, amount: 120 }], advances: [{ patient_id: 5, amount: 30 }] } }) }));
        const done = q(el, 'ob-done').textContent;
        expect(done).toContain('Salma Hassan'); expect(done).toContain('120'); expect(done).toContain('30');
    });

    it('offers no "clear" once the books have moved on', async () => {
        const el = await mount(Opening, props({ opening: opening({ blocked: ui.en.ob_cannot_clear }) }));
        expect(button(el, ui.en.ob_clear)).toBeUndefined();
        expect(el.textContent).toContain(ui.en.ob_cannot_clear);
    });
});

describe('why it cannot be cleared', () => {
    it('shows the reason it was given', async () => {
        const why = 'An opening balance is in insurance claim CL-7.';
        const el = await mount(Opening, props({ opening: { id: 7, as_of: '2026-11-01', data: { cash: [], bank: 1, stock: 0, equipment: [] }, assets: 1, liabilities: 0, equity: 1, blocked: why } }));
        expect(el.textContent).toContain(why);
        expect(el.textContent).not.toContain(ui.en.ob_cannot_clear);
    });
});

describe('plain words', () => {
    it('the opening balances screen and wording use no accounting terms', () => {
        const banned = /\b(journal|ledger|debit|credit|trial balance|account code|accumulated depreciation)\b/i;
        for (const lang of ['en']) {
            for (const [k, v] of Object.entries(ui[lang])) if (k.startsWith('ob_')) expect(v, k).not.toMatch(banned);
        }
        expect(readFileSync('resources/js/Pages/OpeningBalance/Index.vue', 'utf8').match(/>[^<{]*\b(Debit|Credit|Journal|Ledger)\b/g)).toBeNull();
    });
});

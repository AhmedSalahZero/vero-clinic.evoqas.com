// @vitest-environment jsdom
// Vero Clinics — cashier drawer behaviour tests (run: npm test)
// Location: tests/js/cashierActions.spec.js
// Counting the drawer at the end of a shift: notes and coins by denomination, or a single total, the difference
// against what the system expects, and exactly what is sent when the shift is closed.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Cashier } = await import('@/Pages/Cashier/Index.vue');

// The drawer should hold: float 2,000 + cash taken 28,450 = 30,450 (the card and transfer money is not in the drawer).
const shift = { id: 1, number: 'SH-2026-11-00001', cashier: 'Hany Ragab', cashier_id: 7, opened_at: '08:00', opened_date: '2026-11-02', opening_float: 2000, branch: { name: 'Maadi', name_ar: 'المعادي' },
    totals: { by_method: { cash: 28450, card: 44300, wallet: 5200, transfer: 2000 }, cash_in: 28450, cash_out: 0, expected: 30450 } };
const props = (over = {}) => ({ shift, payments: [], previous: [], others: [], denominations: [200, 100, 50, 20, 10, 5, 1, 0.5, 0.25], currency: 'EGP', is_manager: false, ...over });
const box = () => document.querySelector('.mdl');
const counts = () => [...box().querySelectorAll('.row.mt2 input')];
const row = (label) => { const dl = [...box().querySelectorAll('dl.kv dt')].find((d) => d.textContent === label); return dl.nextElementSibling.textContent.trim(); };
const openBox = async () => { const el = await mount(Cashier, props()); await click(button(el, ui.en.cs_close)); return el; };

beforeEach(reset);

describe('opening a shift', () => {
    it('the Open button waits for an opening float, then sends it', async () => {
        const el = await mount(Cashier, props({ shift: null }));
        const open = button(el, ui.en.cs_open_btn);
        expect(open.disabled).toBe(true);
        await type(el.querySelector('input[type=number]'), '2000');
        expect(open.disabled).toBe(false);
        await submit(el.querySelector('form'));
        expect(lastCall('/cashier/shifts').data).toEqual({ opening_float: 2000 });
        lastCall('/cashier/shifts').options.onSuccess(); await tick();
        expect(el.querySelector('input[type=number]').value).toBe('');         // empty for the next shift
    });

    it('a float of zero is allowed (an empty drawer is not the same as a blank field)', async () => {
        const el = await mount(Cashier, props({ shift: null }));
        await type(el.querySelector('input[type=number]'), '0');
        expect(button(el, ui.en.cs_open_btn).disabled).toBe(false);
    });
});

describe('counting the drawer', () => {
    it('says what the drawer paid as expenses, and what of an old shortage is explained', async () => {
        const paid = { ...shift, totals: { ...shift.totals, cash_out: 400, expenses: 400, expected: 30050 } };
        const el = await mount(Cashier, props({ shift: paid, previous: [{ id: 9, number: 'SH-9', cashier: 'Mona', variance: -300, explained: 200 }] }));
        expect(el.textContent).toContain(ui.en.cs_expenses);
        expect(el.textContent).toContain(ui.en.cs_explained.replace(':n', '200'));
        await click(button(el, ui.en.cs_close));
        expect(row(ui.en.cs_expenses)).toBe('400 EGP');
        expect(row(ui.en.cs_expected)).toBe('30,050 EGP');
    });

    it('says what was taken out of the drawer to the bank, and nothing when nothing was', async () => {
        const el = await mount(Cashier, props({ shift: { ...shift, totals: { ...shift.totals, cash_out: 9500, expenses: 0, moved: 9500, expected: 20950 } } }));
        expect(el.textContent).toContain(`${ui.en.cs_moved}9,500 EGP`);
        await click(button(el, ui.en.cs_close));
        expect(row(ui.en.cs_moved)).toBe('9,500 EGP');
        expect(row(ui.en.cs_expected)).toBe('20,950 EGP');
        reset();
        expect((await mount(Cashier, props({ shift: { ...shift, totals: { ...shift.totals, moved: 0 } } }))).textContent).not.toContain(ui.en.cs_moved);
    });

    it('starts with nothing counted: the whole expected amount shows as missing', async () => {
        await openBox();
        expect(row(ui.en.cs_expected)).toBe('30,450 EGP');
        expect(row(ui.en.cs_counted)).toBe('0 EGP');
        expect(row(ui.en.cs_variance)).toBe('-30,450');
    });

    it('adds up notes and coins: 150 x 200 + 4 x 100 + 1 x 50 = 30,450, exactly right', async () => {
        await openBox();
        const c = counts();
        await type(c[0], '150'); await type(c[1], '4'); await type(c[2], '1');
        expect(row(ui.en.cs_counted)).toBe('30,450 EGP');
        expect(row(ui.en.cs_variance)).toBe('0');
        expect(box().textContent).toContain(ui.en.cs_no_variance);
    });

    it('handles coins of half and quarter: 3 x 0.5 + 2 x 0.25 = 2', async () => {
        await openBox();
        const c = counts();
        await type(c[7], '3'); await type(c[8], '2');
        expect(row(ui.en.cs_counted)).toBe('2 EGP');
    });

    it('a short drawer shows a minus and says by how much', async () => {
        await openBox();
        const c = counts();
        await type(c[0], '150'); await type(c[1], '4');                     // 30,400: 50 short
        expect(row(ui.en.cs_variance)).toBe('-50');
        expect(box().textContent).toContain(ui.en.cs_variance_note.replace(':n', '50'));
        expect(box().textContent).not.toContain(ui.en.cs_no_variance);
    });

    it('an over drawer shows a plus', async () => {
        await openBox();
        await type(counts()[0], '153');                                     // 30,600: 150 over
        expect(row(ui.en.cs_variance)).toBe('+150');
    });

    it('a single typed total works when nothing is counted by denomination', async () => {
        await openBox();
        await type(box().querySelector('.fld.mt input'), '30500');
        expect(row(ui.en.cs_counted)).toBe('30,500 EGP');
        expect(row(ui.en.cs_variance)).toBe('+50');
    });

    it('when both are filled, the count by denomination wins', async () => {
        await openBox();
        await type(box().querySelector('.fld.mt input'), '99999');
        await type(counts()[0], '1');
        expect(row(ui.en.cs_counted)).toBe('200 EGP');
    });

    it('opening the box again starts from zero', async () => {
        const el = await openBox();
        await type(counts()[0], '5');
        await click(button(box(), ui.en.cancel));
        await click(button(el, ui.en.cs_close));
        expect(row(ui.en.cs_counted)).toBe('0 EGP');
        expect(counts()[0].value).toBe('');
    });
});

describe('closing the shift', () => {
    it('sends only the denominations that were counted, with the notes', async () => {
        await openBox();
        const c = counts();
        await type(c[0], '150'); await type(c[1], '4'); await type(c[2], '1'); await type(c[3], '0');
        await type([...box().querySelectorAll('.fld')].find((f) => f.textContent.includes(ui.en.inv_notes)).querySelector('input'), 'Counted twice');
        await submit(box());
        expect(lastCall('/cashier/shifts/1/close').data).toEqual({ counts: [{ d: 200, n: 150 }, { d: 100, n: 4 }, { d: 50, n: 1 }], notes: 'Counted twice' });
    });

    it('sends the typed total when nothing was counted by denomination', async () => {
        await openBox();
        await type(box().querySelector('.fld.mt input'), '30500');
        await submit(box());
        expect(lastCall('/cashier/shifts/1/close').data).toEqual({ counted_cash: 30500, notes: null });
    });

    it('sends nothing counted as nothing, so the server can refuse it', async () => {
        await openBox();
        await submit(box());
        expect(lastCall('/cashier/shifts/1/close').data).toEqual({ counted_cash: null, notes: null });
    });

    it('shows what the server refused, and closes the box only on success', async () => {
        await openBox();
        await submit(box());
        const { options } = lastCall('/cashier/shifts/1/close');
        options.onError({ counted_cash: 'Count the drawer first' });
        await tick();
        expect(box().textContent).toContain('Count the drawer first');       // the box stays open with the message
        options.onSuccess();
        await tick();
        expect(box()).toBeNull();                                            // closed only now
    });
});

describe('Arabic', () => {
    it('counts the same in Arabic, in Western digits', async () => {
        ctx.locale = 'ar';
        const el = await mount(Cashier, props());
        await click(button(el, ui.ar.cs_close));
        await type(counts()[0], '150');
        expect(row(ui.ar.cs_counted)).toBe('30,000 EGP');
        expect(/[٠-٩]/.test(box().textContent)).toBe(false);
    });
});

// @vitest-environment jsdom
// Vero Clinics — the "Cash and bank" screen (run: npm test)
// Location: tests/js/money.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Money } = await import('@/Pages/Money/Index.vue');

beforeEach(reset);

const q = (el, s) => el.querySelector(`[data-test="${s}"]`);
const qa = (el, s) => [...el.querySelectorAll(`[data-test="${s}"]`)];
const ALL = ['to_bank', 'to_cash', 'owner_out', 'owner_in', 'insurance', 'salary_tax', 'deductions'];
const pager = { data: [], from: null, to: null, total: 0, prev_page_url: null, next_page_url: null };
const list = (...data) => ({ ...pager, data, total: data.length, from: 1, to: data.length });
const mona = { id: 7, branch_id: 1, number: 'SH-7', cashier: 'Mona', open: true, left: 10000, opened: '2026-11-02' };
const props = (over = {}) => ({
    movements: pager, filters: { q: '', kind: '', status: '', from: '', to: '' }, kinds: ALL, branch_list: [{ id: 1, name: 'Main', name_ar: 'الرئيسي' }], branch: 1, all_branches: false,
    drawers: [], safes: { 1: 20000 }, balances: { cash: 30000, bank: 50000 }, owed: { insurance: 2975, salary_tax: 400, deductions: 0 }, currency: 'EGP', today: '2026-11-02', ...over,
});
const row = (over = {}) => ({ id: 5, number: 'MV-2026-11-00001', date: '2026-11-02', kind: 'to_bank', amount: 9500, place: 'cash', shift: null, drawer_closed: false, branch: { name: 'Main', name_ar: 'الرئيسي' }, by: 'Karim', reference: 'SLIP-7', note: null, status: 'posted', void_reason: null, ...over });
const opened = async (over = {}) => { const el = await mount(Money, props(over)); await click(q(el, 'mv-new')); return el; };

describe('the page', () => {
    it('shows the cash, the bank and what is owed', async () => {
        const text = (await mount(Money, props())).textContent;
        for (const s of ['30,000', '50,000', '2,975', ui.en.px_cash_here, ui.en.mv_owed_insurance]) expect(text).toContain(s);
    });
    it('says when the cash is of all branches, and shows no debts to a branch manager', async () => {
        const text = (await mount(Money, props({ all_branches: true, owed: {}, kinds: ['to_bank', 'to_cash'] }))).textContent;
        expect(text).toContain(ui.en.mv_cash_all);
        expect(text).not.toContain(ui.en.mv_owed_insurance);
        expect(text).not.toContain(ui.en.mv_k_owner_out);
    });
    it('lists the movements in Arabic and offers Void only for the recorded ones', async () => {
        ctx.locale = 'ar';
        const el = await mount(Money, props({ movements: list(row(), row({ id: 6, status: 'voided', void_reason: 'خطأ' })) }));
        const rows = qa(el, 'mv-row');
        expect(rows[0].textContent).toContain(ui.ar.mv_k_to_bank);
        expect(rows.map((r) => !!q(r, 'mv-void'))).toEqual([true, false]);
    });
    it('sends the filters', async () => {
        const el = await mount(Money, props());
        await pick(q(el, 'mv-f-kind'), 'to_cash');
        expect(lastCall('/money').data).toEqual({ kind: 'to_cash' });
        await type(q(el, 'mv-f-from'), '2026-11-01'); await pick(q(el, 'mv-f-from'), '2026-11-01');
        expect(lastCall('/money').data).toEqual({ kind: 'to_cash', from: '2026-11-01' });
    });
});

describe('recording', () => {
    it('Save waits for the kind and the amount, and a transfer asks for no place', async () => {
        const el = await opened();
        expect(q(el, 'mv-save').disabled).toBe(true);
        await type(q(el, 'mv-amount'), '500');
        expect(q(el, 'mv-save').disabled).toBe(true);
        await click(q(el, 'mv-kind-to_bank'));
        expect(q(el, 'mv-place-cash')).toBeNull();
        expect(q(el, 'mv-save').disabled).toBe(false);
        await submit(el.querySelector('form.mdl'));
        expect(lastCall('/money')).toMatchObject({ method: 'post', data: { kind: 'to_bank', place: 'cash', amount: 500, branch_id: 1, moved_on: '2026-11-02' } });
    });
    it('offers what is owed and takes it away again with another kind', async () => {
        const el = await opened();
        await click(q(el, 'mv-kind-insurance'));
        expect(q(el, 'mv-amount').value).toBe('2975');
        expect(q(el, 'mv-save').disabled).toBe(true);                       // cash or bank is still to be said
        await click(q(el, 'mv-place-bank'));
        expect(q(el, 'mv-save').disabled).toBe(false);
        await click(q(el, 'mv-kind-to_cash'));
        expect(q(el, 'mv-amount').value).toBe('');
        expect(q(el, 'mv-to-safe')).not.toBeNull();
    });
    it('asks which drawer paid, chooses nothing itself, and sends the shift as text', async () => {
        const el = await opened({ drawers: [mona] });
        await click(q(el, 'mv-kind-to_bank'));
        await type(q(el, 'mv-amount'), '9500');
        expect(q(el, 'mv-drawer').value).toBe('');
        expect(q(el, 'mv-save').disabled).toBe(true);
        const text = q(el, 'mv-drawer').textContent;
        expect(text).toContain('The safe (20,000');
        expect(text).toContain('Mona');
        q(el, 'mv-drawer').selectedIndex = 2; q(el, 'mv-drawer').dispatchEvent(new Event('change')); await Promise.resolve();
        await submit(el.querySelector('form.mdl'));
        expect(lastCall('/money').data.drawer).toBe('7');
    });
    it('says when the safe holds less, and still lets it be saved', async () => {
        const el = await opened({ drawers: [mona] });
        await click(q(el, 'mv-kind-to_bank'));
        await type(q(el, 'mv-amount'), '20000');
        await pick(q(el, 'mv-drawer'), 'safe');
        expect(q(el, 'mv-safe-less')).toBeNull();
        await type(q(el, 'mv-amount'), '20500');
        expect(q(el, 'mv-safe-less').textContent).toContain('20,000');
        expect(q(el, 'mv-save').disabled).toBe(false);
    });
    it('the drawer is not asked for cash coming in or money from the bank', async () => {
        const el = await opened({ drawers: [mona] });
        await click(q(el, 'mv-kind-owner_in')); await click(q(el, 'mv-place-cash'));
        expect(q(el, 'mv-drawer')).toBeNull();
        await click(q(el, 'mv-kind-owner_out')); await click(q(el, 'mv-place-bank'));
        expect(q(el, 'mv-drawer')).toBeNull();
        await click(q(el, 'mv-place-cash'));
        expect(q(el, 'mv-drawer')).not.toBeNull();
    });
    it('the drawer follows the branch', async () => {
        const el = await opened({ drawers: [mona], safes: { 1: 20000, 2: 300 }, branch_list: [{ id: 1, name: 'Main' }, { id: 2, name: 'Dokki' }] });
        await click(q(el, 'mv-kind-to_bank'));
        expect(q(el, 'mv-drawer')).not.toBeNull();
        q(el, 'mv-branch').selectedIndex = 1; q(el, 'mv-branch').dispatchEvent(new Event('change')); await tick(); await tick();
        expect(q(el, 'mv-drawer')).toBeNull();
    });
    it('opens empty every time', async () => {
        const el = await opened();
        await click(q(el, 'mv-kind-owner_out')); await type(q(el, 'mv-amount'), '77'); await type(q(el, 'mv-note'), 'Old');
        await click(el.querySelector('.mdl .mf .btn.line'));
        await click(q(el, 'mv-new'));
        expect([q(el, 'mv-amount').value, q(el, 'mv-note').value, q(el, 'mv-kind-owner_out').className]).toEqual(['', '', 'chip']);
    });
});

describe('a refusal', () => {
    it('stands under its field', async () => {
        const el = await opened();
        await click(q(el, 'mv-kind-to_bank'));
        ctx.errors = { place: 'Say where it came from' };                     // the server answers while the window is open
        await click(q(el, 'mv-kind-owner_in'));
        expect(q(el, 'mv-place-cash').closest('.fld').textContent).toContain('Say where it came from');
        const again = await mount(Money, props());
        expect(again.querySelector('.err')).toBeNull();                       // and a window that opens later does not repeat it
    });
});

describe('cancelling', () => {
    it('opens empty for the next movement', async () => {
        const el = await mount(Money, props({ movements: list(row(), row({ id: 6, number: 'MV-2' })) }));
        await click(qa(el, 'mv-void')[0]); await type(q(el, 'mv-reason'), 'Typed twice');
        await click(el.querySelector('.mdl .mf .btn.line'));
        await click(qa(el, 'mv-void')[1]);
        expect(q(el, 'mv-reason').value).toBe('');
        expect(q(el, 'mv-void-confirm').disabled).toBe(true);
    });
    it('asks what happened to the money when the shift is closed', async () => {
        const el = await mount(Money, props({ movements: list(row({ shift: 'SH-7', drawer_closed: true })) }));
        await click(q(el, 'mv-void')); await type(q(el, 'mv-reason'), 'Mistake');
        expect(q(el, 'mv-void-confirm').disabled).toBe(true);
        await click(q(el, 'mv-money-returned'));
        await submit(el.querySelector('form.mdl'));
        expect(lastCall('/money/5/void').data).toEqual({ reason: 'Mistake', money: 'returned' });
    });
});

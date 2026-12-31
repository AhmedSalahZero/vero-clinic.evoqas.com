// @vitest-environment jsdom
// Vero Clinics — one package screen behaviour tests (run: npm test)
// Location: tests/js/packageSessions.spec.js
// The buttons of a sold package: giving a session, undoing one with a reason, cancelling the package with a reason,
// and letting an out-of-time package expire. Each pop-up is opened, filled in, sent and closed like a person would.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Pkg } = await import('@/Pages/Packages/Show.vue');

const patient = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل' };
const pkg = (state, o = {}) => ({ id: 1, number: 'PK-2026-11-00001', name: 'Laser — 6 sessions', name_ar: 'ليزر — ٦ جلسات', status: state, state, patient, used: 2, total: 6, price: 1846.8, paid: 1846.8, sold_on: '2026-11-02',
    expires_on: '2027-05-01', time_up: false, unearned: 1200, allowed: 6, next_value: 300, blocked_unpaid: false, can_session: state === 'active', invoice_id: 5, value: 1800, discount: 180, vat: 226.8,
    recognized: 600, released: 0, category: 'derm', closed_at: null, cancel_reason: null, ...o });
const sessions = [{ id: 1, number: 1, performed_on: '2026-11-02', doctor: 'Dr. Layla Hamdy', value: 300, notes: 'First pass', status: 'given', by: 'Hany', void_reason: null },
    { id: 3, number: 3, performed_on: '2026-11-05', doctor: null, value: 300, notes: null, status: 'voided', by: 'Hany', void_reason: 'Wrong patient' }];
const base = (state = 'active', over = {}, can = { session: true, manage: true }) => ({ package: pkg(state, over), sessions, invoice: { id: 5, number: 'INV-2026-11-00001', status: 'issued', patient_share: 1846.8, paid: 1846.8, credited: 0, due: 0 },
    entries: [], doctors: [{ id: 2, name: 'Dr. Layla Hamdy' }], can, currency: 'EGP' });
const box = () => document.querySelector('.mdl');

beforeEach(reset);

describe('giving a session', () => {
    it('opens with today, sends the date, the doctor and the note, and closes when saved', async () => {
        const el = await mount(Pkg, base());
        await click(button(el, ui.en.pk_record));
        expect(box().querySelector('input[type=date]').value).toMatch(/^\d{4}-\d{2}-\d{2}$/);
        await pick(box().querySelector('select'), '2');
        await type(box().querySelectorAll('input.inp')[1], 'second pass');
        await submit(box());
        const sent = lastCall('/packages/1/sessions');
        expect(sent.data).toMatchObject({ doctor_id: 2, notes: 'second pass' });
        sent.options.onSuccess();
        await tick();
        expect(box()).toBeNull();
        await click(button(el, ui.en.pk_record));
        expect(box().querySelector('select').value).toBe('');                  // clean the second time
        expect(box().querySelectorAll('input.inp')[1].value).toBe('');
    });

    it('the count reads used / total, and stays on the side of the text in Arabic', async () => {
        const el = await mount(Pkg, base());
        const count = [...el.querySelectorAll('.small.b')].find((d) => d.textContent === '2 / 6');
        expect(count.hasAttribute('dir')).toBe(false);
        expect(count.querySelector('span').getAttribute('dir')).toBe('ltr');
    });

    it('closes by Cancel, the cross and a click outside, and opens clean the next time', async () => {
        const el = await mount(Pkg, base());
        await click(button(el, ui.en.pk_record));
        await type(box().querySelectorAll('input.inp')[1], 'typed');
        await click(button(box(), ui.en.cancel));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pk_record));
        expect(box().querySelectorAll('input.inp')[1].value).toBe('');
        await click(box().querySelector('.ib'));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pk_record));
        await click(document.querySelector('.mb-back'));
        expect(box()).toBeNull();
    });
});

describe('undoing a session', () => {
    it('needs a reason, then sends it for that session and closes', async () => {
        const el = await mount(Pkg, base());
        await click(button(el, ui.en.pk_void));                    // the button on the session that was given
        const confirm = button(box(), ui.en.pk_void_confirm);
        expect(confirm.disabled).toBe(true);
        await type(box().querySelector('input.inp'), '  ');
        expect(confirm.disabled).toBe(true);                       // spaces are not a reason
        await type(box().querySelector('input.inp'), 'Wrong patient');
        expect(confirm.disabled).toBe(false);
        await submit(box());
        const sent = lastCall('/package-sessions/1/void');
        expect(sent.data).toEqual({ reason: 'Wrong patient' });
        sent.options.onSuccess();
        await tick();
        expect(box()).toBeNull();
    });

    it('closes by Cancel, the cross and a click outside', async () => {
        const el = await mount(Pkg, base());
        await click(button(el, ui.en.pk_void));
        await click(button(box(), ui.en.cancel));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pk_void));
        await click(box().querySelector('.ib'));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pk_void));
        await click(document.querySelector('.mb-back'));
        expect(box()).toBeNull();
    });

    it('only those who manage packages see the undo button', async () => {
        const el = await mount(Pkg, base('active', {}, { session: true, manage: false }));
        expect([...el.querySelectorAll('button')].some((b) => b.textContent.includes(ui.en.pk_void))).toBe(false);
    });
});

describe('cancelling and expiring', () => {
    it('cancelling needs a reason, is sent with it, and closes with the box emptied', async () => {
        const el = await mount(Pkg, base());
        await click(button(el, ui.en.pk_cancel));
        const confirm = button(box(), ui.en.pk_cancel_confirm);
        expect(confirm.disabled).toBe(true);
        await type(box().querySelector('input.inp'), 'Moving abroad');
        await submit(box());
        const sent = lastCall('/packages/1/cancel');
        expect(sent.data).toEqual({ reason: 'Moving abroad' });
        sent.options.onSuccess();
        await tick();
        expect(box()).toBeNull();
        await click(button(el, ui.en.pk_cancel));
        expect(box().querySelector('input.inp').value).toBe('');
    });

    it('the cancel pop-up closes by Cancel, the cross and a click outside', async () => {
        const el = await mount(Pkg, base());
        await click(button(el, ui.en.pk_cancel));
        await click(button(box(), ui.en.cancel));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pk_cancel));
        await click(box().querySelector('.ib'));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pk_cancel));
        await click(document.querySelector('.mb-back'));
        expect(box()).toBeNull();
    });

    it('a package out of time can be expired, so what was not used becomes revenue; before that there is no such button', async () => {
        const late = await mount(Pkg, base('active', { time_up: true, can_session: false }));
        await click(button(late, ui.en.pk_expire));
        expect(lastCall('/packages/1/expire')).toMatchObject({ method: 'post' });
        reset();
        const early = await mount(Pkg, base());
        expect(button(early, ui.en.pk_expire)).toBeUndefined();
    });
});

// @vitest-environment jsdom
// Vero Clinics — waiting-room board behaviour tests (run: npm test)
// Location: tests/js/queueActions.spec.js
// Minutes waited and the red mark come from tests/Fixtures/queue_flow.json — the same hand-written sheet the server's
// tests use. Also: the clock that keeps moving, the automatic refresh, moving people on, and the walk-in window.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Queue } = await import('@/Pages/Queue/Index.vue');
const sheet = JSON.parse(readFileSync('tests/Fixtures/queue_flow.json', 'utf8'));

const utc = (text) => Date.parse(text.replace(' ', 'T') + 'Z');
const pat = (id, en, ar) => ({ id, code: 'P-1000' + id, name: en, name_ar: ar, phone: '0100 123 456' + id, payer_type: 'cash', insurer_name: null });
const doctor = { id: 1, name: 'Dr. Layla Hamdy', name_ar: null, specialty: 'Cardiology', specialty_ar: 'القلب', branch_id: null };
const entry = (id, status, arrivedAt, over = {}) => ({ id, status, arrived_at: arrivedAt, arrived: '09:00', walkin: false, appointment_id: 5, invoice_id: null, patient: pat(id, 'Patient ' + id, 'مريض ' + id), doctor, service: null, ...over });
const props = (entries, now, over = {}) => ({ entries, tiles: { waiting: 1, longest: 0, inconsult: 0, billing: 0, done: 0 }, expected: [], doctors: [doctor], services: [{ id: 3, name: 'ECG', name_ar: 'رسم قلب' }], now, prefill: null, can_clinical: true, can_invoices: true, ...over });
const waitText = (el) => el.querySelector('.qcard b').textContent.trim();
const isRed = (el) => el.querySelector('.qcard b').classList.contains('neg');
const minutesText = (n) => ui.en.qu_min.replace(':n', n);

beforeEach(() => { reset(); vi.useFakeTimers(); });
afterEach(() => vi.useRealTimers());

describe('minutes waited, from the answer sheet', () => {
    for (const w of sheet.waits) {
        it(`arrived ${w.arrived.slice(11, 16)}, now ${w.now.slice(11, 16)}: ${w.minutes} min, ${w.long ? 'red' : 'not red'}${w.why ? ' — ' + w.why : ''}`, async () => {
            const el = await mount(Queue, props([entry(1, 'waiting', new Date(utc(w.arrived)).toISOString())], utc(w.now)));
            expect(waitText(el)).toBe(minutesText(w.minutes));
            expect(isRed(el)).toBe(w.long);
        });
    }
});

describe('the clock keeps moving after the page loads', () => {
    it('adds the minutes that pass, and turns red when the wait goes past twenty', async () => {
        const now = utc('2026-11-02 12:40:00');
        const el = await mount(Queue, props([entry(1, 'waiting', new Date(utc('2026-11-02 12:21:00')).toISOString())], now));   // 19 minutes
        expect(waitText(el)).toBe(minutesText(19)); expect(isRed(el)).toBe(false);
        await vi.advanceTimersByTimeAsync(60 * 1000); await tick();
        expect(waitText(el)).toBe(minutesText(20)); expect(isRed(el)).toBe(false);   // exactly twenty is still fine
        await vi.advanceTimersByTimeAsync(60 * 1000); await tick();
        expect(waitText(el)).toBe(minutesText(21)); expect(isRed(el)).toBe(true);
    });

    it('asks the server for fresh data every 30 seconds, only for what changes', async () => {
        await mount(Queue, props([], utc('2026-11-02 12:40:00')));
        expect(ctx.calls.filter((c) => c.method === 'reload').length).toBe(0);
        await vi.advanceTimersByTimeAsync(30000);
        expect(ctx.calls.filter((c) => c.method === 'reload').length).toBe(1);
        expect(lastCall().options).toMatchObject({ only: ['entries', 'tiles', 'expected', 'now'], preserveScroll: true });
        await vi.advanceTimersByTimeAsync(60000);
        expect(ctx.calls.filter((c) => c.method === 'reload').length).toBe(3);
    });

    it('stops its clocks when the screen is closed', async () => {
        const el = document.createElement('div'); document.body.appendChild(el);
        const { createApp, h } = await import('vue');
        const app = createApp({ render: () => h(Queue, props([], 1)) }); app.mount(el);
        app.unmount();
        const before = ctx.calls.length;
        await vi.advanceTimersByTimeAsync(120000);
        expect(ctx.calls.length).toBe(before);
    });
});

describe('moving people on', () => {
    const NOW = utc('2026-11-02 12:40:00');
    const arrived = new Date(utc('2026-11-02 12:30:00')).toISOString();
    const board = (...stages) => mount(Queue, props(stages.map((s, i) => entry(i + 1, s, arrived, { invoice_id: s === 'billing' || s === 'done' ? 70 + i : null })), NOW));

    it('each column\'s button moves that person to the next stage (their own address)', async () => {
        const el = await board('waiting', 'vitals', 'inconsult', 'billing');
        for (const [i, stage] of ['waiting', 'vitals', 'inconsult', 'billing'].entries()) {
            await click(button(el.querySelectorAll('.qcard')[i], ui.en['qu_act_' + stage]));
            expect(lastCall(`/queue/${i + 1}/move`), stage).toMatchObject({ method: 'post', data: { from: stage } });
        }
    });

    it('someone in Done has no move button', async () => {
        const el = await board('done');
        expect([...el.querySelectorAll('.qcard button')].some((b) => b.textContent.includes('→') || b.classList.contains('soft'))).toBe(false);
    });

    it('only people still waiting or at vitals can be taken off the list', async () => {
        const el = await board('waiting', 'vitals', 'inconsult', 'billing', 'done');
        const cards = [...el.querySelectorAll('.qcard')];
        expect(cards.map((c) => !!button(c, ui.en.qu_remove))).toEqual([true, true, false, false, false]);
        await click(button(cards[0], ui.en.qu_remove));
        expect(lastCall('/queue/1/leave')).toBeTruthy();
    });

    it('opening the visit or the invoice depends on the stage and on what this role may see', async () => {
        const el = await board('vitals', 'billing');
        const [vitals, billing] = [...el.querySelectorAll('.qcard')];
        expect(button(vitals, ui.en.qu_record_vitals)).toBeDefined();
        expect(button(vitals, ui.en.qu_open_invoice)).toBeUndefined();
        expect(billing.querySelector('a[href="/invoices/71"]')).not.toBeNull();
        await click(button(vitals, ui.en.qu_record_vitals));
        expect(lastCall('/queue/1/visit')).toBeTruthy();
        reset();
        const desk = await mount(Queue, props([entry(1, 'vitals', arrived), entry(2, 'billing', arrived, { invoice_id: 9 })], NOW, { can_clinical: false, can_invoices: false }));
        expect(button(desk, ui.en.qu_record_vitals)).toBeUndefined();
        expect(button(desk, ui.en.qu_open_visit)).toBeUndefined();
        expect(desk.querySelector('a[href="/invoices/9"]')).toBeNull();
    });

    it('an empty column says so', async () => {
        const el = await board('waiting');
        expect(el.querySelectorAll('.qempty').length).toBe(4);
    });
});

describe('expected patients', () => {
    it('Check in sends the appointment, and a late one is marked', async () => {
        const expected = [{ id: 9, time: '10:30', late: true, patient: pat(7, 'Walid Tawfik', 'وليد'), doctor, service: null }, { id: 10, time: '11:00', late: false, patient: pat(8, 'Rana Said', 'رنا'), doctor, service: null }];
        const el = await mount(Queue, props([], 1, { expected }));
        expect(el.querySelectorAll('.listrow .bd.warn').length).toBe(1);
        await click(button(el, ui.en.qu_checkin));
        expect(lastCall('/queue/checkin').data).toEqual({ appointment_id: 9 });
    });
});

describe('walk-in window', () => {
    const open = async (over = {}) => { const el = await mount(Queue, props([], 1, over)); await click(button(el, ui.en.qu_walkin)); return el; };
    const box = () => document.querySelector('.mdl');
    const find = async () => {
        window.axios = { get: vi.fn(async () => ({ data: { patients: [pat(3, 'Salma Adel', 'سلمى عادل')] } })) };
        await type(box().querySelector('.sch input'), 'Sal'); await vi.advanceTimersByTimeAsync(300); await tick();
        await click(box().querySelector('[role=option] button'));
    };

    it('cannot be opened when there is no doctor to see them', async () => {
        const el = await mount(Queue, props([], 1, { doctors: [] }));
        expect(button(el, ui.en.qu_walkin).disabled).toBe(true);
        expect(el.textContent).toContain(ui.en.qu_no_doctors);
    });

    it('the check-in button waits for a patient, then sends patient, doctor and service', async () => {
        await open();
        const go = button(box(), ui.en.qu_checkin_btn);
        expect(go.disabled).toBe(true);
        await find();
        expect(go.disabled).toBe(false);
        await pick(box().querySelectorAll('select')[1], '3');
        await submit(box());
        expect(lastCall('/queue/checkin').data).toEqual({ patient_id: 3, doctor_id: 1, service_id: 3 });
    });

    it('the first doctor is already chosen, and a walk-in with no service sends none', async () => {
        await open();
        await find();
        expect(box().querySelector('select').value).toBe('1');
        await submit(box());
        expect(lastCall('/queue/checkin').data).toMatchObject({ patient_id: 3, doctor_id: 1, service_id: '' });
    });

    it('arriving from "save and check in now" opens the window with that patient already chosen', async () => {
        await mount(Queue, props([], 1, { prefill: pat(3, 'Salma Adel', 'سلمى عادل') }));
        expect(box()).not.toBeNull();
        expect(box().textContent).toContain('Salma Adel');
        expect(button(box(), ui.en.qu_checkin_btn).disabled).toBe(false);
    });

    it('closes only after the server accepts the check-in', async () => {
        await open(); await find();
        await submit(box());
        expect(box()).not.toBeNull();
        lastCall('/queue/checkin').options.onSuccess(); await tick();
        expect(box()).toBeNull();
    });
});

describe('Arabic', () => {
    it('shows the same minutes in Western digits', async () => {
        ctx.locale = 'ar';
        const el = await mount(Queue, props([entry(1, 'waiting', new Date(utc('2026-11-02 12:05:00')).toISOString())], utc('2026-11-02 12:40:00')));
        expect(waitText(el)).toBe(ui.ar.qu_min.replace(':n', '35'));
        expect(/[٠-٩]/.test(waitText(el))).toBe(false);
    });
});

describe('a doctor on leave', () => {
    it('the walk-in window starts on a doctor who is here, and says so when the other one is chosen', async () => {
        const doctors = [{ ...doctor, on_leave: true }, { ...doctor, id: 2, name: 'Dr. Omar', on_leave: false }];
        await mount(Queue, props([], utc('2026-11-02 12:40:00'), { doctors, prefill: pat(7, 'Salma', 'سلمى') }));
        const box = document.querySelector('.mdl');
        const list = [...box.querySelectorAll('select')].find((s) => s.options.length === 2);
        expect(list.value).toBe('2'); expect(box.querySelector('[data-away]')).toBeNull();
        await pick(list, '1');
        expect(box.querySelector('[data-away]').textContent).toBe(ui.en.qu_on_leave);
    });
});

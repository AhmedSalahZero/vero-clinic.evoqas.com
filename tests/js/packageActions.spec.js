// @vitest-environment jsdom
// Vero Clinics — packages screen behaviour tests (run: npm test)
// Location: tests/js/packageActions.spec.js
// Selling a package (patient + package + how many), recording a session, and the "what is for sale" form with the
// regular price worked out live so the saving is clear before the price is saved.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { today } from '@/lib/format.js';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Packages } = await import('@/Pages/Packages/Index.vue');

const paged = (data) => ({ data, links: [], from: 1, to: data.length, total: data.length, current_page: 1, last_page: 1, per_page: 25, prev_page_url: null, next_page_url: null });
const salma = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', phone: '0100 123 4567' };
const templates = [
    { id: 1, name: 'Laser 6 sessions', name_ar: 'ليزر 6 جلسات', sessions: 6, price: 4500, regular_price: 6000, validity_days: 180, is_active: true, service: { id: 20, name: 'Laser session' }, notes: null },
    { id: 2, name: 'Old offer', name_ar: 'عرض قديم', sessions: 3, price: 1000, regular_price: 1500, validity_days: null, is_active: false, service: { id: 20, name: 'Laser session' }, notes: null },
];
const services = [{ id: 20, name: 'Laser session', name_ar: 'جلسة ليزر', price: 1000 }, { id: 21, name: 'Peel', name_ar: 'تقشير', price: 750 }];
const sold = { id: 9, number: 'PK-1', name: 'Laser 6 sessions', name_ar: 'ليزر', status: 'active', patient: salma, sessions: 6, used: 1, remaining: 5, can_session: true, price: 4500, unearned: 3750, expires_on: '2027-05-01' };
const props = (over = {}) => ({ packages: paged([sold]), filters: { q: '', status: '' }, tab: 'sold', counts: { all: 1, active: 1, partial: 0, completed: 0, expired: 0, cancelled: 0 },
    tiles: { active: 1, sessions: 5, unearned: 3750 }, templates, services, doctors: [{ id: 1, name: 'Dr. Layla Hamdy' }], can_manage: true, need_payment: false, currency: 'EGP', ...over });
const box = () => document.querySelector('.mdl');

beforeEach(() => { reset(); vi.useFakeTimers(); });
afterEach(() => vi.useRealTimers());

describe('selling a package', () => {
    const findPatient = async () => {
        window.axios = { get: vi.fn(async () => ({ data: { patients: [salma] } })) };
        await type(box().querySelector('input'), 'Sal'); await vi.advanceTimersByTimeAsync(300); await tick();
        await click(box().querySelector('[role=option] button'));
    };

    it('the Sell button waits for both a patient and a package', async () => {
        const el = await mount(Packages, props());
        await click(button(el, ui.en.pk_sell));
        const go = button(box(), ui.en.pk_sell_go);
        expect(go.disabled).toBe(true);
        await findPatient();
        expect(go.disabled).toBe(true);                                       // a patient, but no package yet
        await pick(box().querySelector('select'), '1');
        expect(go.disabled).toBe(false);
    });

    it('offers only packages that are switched on', async () => {
        const el = await mount(Packages, props());
        await click(button(el, ui.en.pk_sell));
        const names = [...box().querySelectorAll('select option')].map((o) => o.textContent);
        expect(names.some((n) => n.includes('Laser 6 sessions') && n.includes('4,500'))).toBe(true);
        expect(names.some((n) => n.includes('Old offer'))).toBe(false);
    });

    it('sends the patient, the package and the quantity', async () => {
        const el = await mount(Packages, props());
        await click(button(el, ui.en.pk_sell));
        await findPatient();
        await pick(box().querySelector('select'), '1');
        await type(box().querySelector('input[type=number]'), '2');
        await submit(box());
        expect(lastCall('/packages/sell').data).toEqual({ patient_id: 3, package_id: 1, quantity: 2 });
    });

    it('starts again clean each time it is opened', async () => {
        const el = await mount(Packages, props());
        await click(button(el, ui.en.pk_sell));
        await findPatient();
        await pick(box().querySelector('select'), '1');
        await click(button(box(), ui.en.cancel));
        await click(button(el, ui.en.pk_sell));
        expect(box().querySelector('select').value).toBe('');
        expect(box().querySelector('input[type=number]').value).toBe('1');
        expect(button(box(), ui.en.pk_sell_go).disabled).toBe(true);
    });
});

describe('a sale and a session sent again', () => {
    it('a refused sale keeps the window and what was typed, and a second press while it is sent does nothing', async () => {
        const el = await mount(Packages, props());
        await click(button(el, ui.en.pk_sell));
        window.axios = { get: vi.fn(async () => ({ data: { patients: [salma] } })) };
        await type(box().querySelector('input.inp'), 'Sal'); await vi.advanceTimersByTimeAsync(600); await tick();
        await click([...box().querySelectorAll('button')].find((b) => b.textContent.includes('Salma')));
        await pick(box().querySelector('select'), '1');
        await submit(box());
        const { options } = lastCall('/packages/sell');
        options.onStart(); await tick();
        expect(button(box(), ui.en.pk_sell_go).disabled).toBe(true);
        await submit(box());
        expect(ctx.calls.filter((c) => c.url === '/packages/sell')).toHaveLength(1);
        options.onFinish(); await tick();
        expect(box().querySelector('select').value).toBe('1');
        options.onSuccess(); await tick();
        expect(box()).toBeNull();
    });

    it('the session window opens clean after a saved session', async () => {
        const el = await mount(Packages, props());
        await click(button(el, ui.en.pk_record));
        await pick(box().querySelector('select'), '1');
        await type([...box().querySelectorAll('input.inp')].find((i) => i.type !== 'date'), 'Left leg');
        await submit(box());
        lastCall('/packages/9/sessions').options.onSuccess(); await tick();
        await click(button(el, ui.en.pk_record));
        await submit(box());
        expect(lastCall('/packages/9/sessions').data).toEqual({ performed_on: today(), doctor_id: '', notes: '' });
    });
});

describe('recording a session', () => {
    it('opens with today\'s date and sends the doctor and notes', async () => {
        const el = await mount(Packages, props());
        await click(button(el, ui.en.pk_record));
        expect(box().querySelector('input[type=date]').value).toBe(today());      // the local day, not the UTC day
        await pick(box().querySelector('select'), '1');
        await type([...box().querySelectorAll('input.inp')].find((i) => i.type !== 'date'), 'Left leg');
        await submit(box());
        expect(lastCall('/packages/9/sessions').data).toMatchObject({ doctor_id: 1, notes: 'Left leg' });
    });
});

describe('what is for sale', () => {
    const catalog = async () => {
        const el = await mount(Packages, props({ tab: 'catalog' }));
        await click(button(el, ui.en.pk_cat_new));
        return el;
    };
    const fields = () => ({ service: box().querySelector('select'), sessions: box().querySelector('input[min="1"][max="200"]'), price: box().querySelector('input[step="0.01"]') });
    const hint = () => [...box().querySelectorAll('.hint')].map((h) => h.textContent).find((h) => h.includes(ui.en.pk_cat_regular.split(':')[0].trim()));

    it('shows no regular price until a service is chosen', async () => {
        await catalog();
        expect(hint()).toBeUndefined();
    });

    it('regular price = the service price x the sessions: 1,000 x 6 = 6,000, then 750 x 6 = 4,500', async () => {
        await catalog();
        await pick(fields().service, '20');
        expect(hint()).toContain('6,000');
        await type(fields().sessions, '10');
        expect(hint()).toContain('10,000');
        await pick(fields().service, '21');
        expect(hint()).toContain('7,500');
    });

    it('a new package starts with 6 sessions, switched on', async () => {
        await catalog();
        expect(fields().sessions.value).toBe('6');
        expect(box().querySelector('button.sw').getAttribute('aria-checked')).toBe('true');
        await click(box().querySelector('button.sw'));
        expect(box().querySelector('button.sw').getAttribute('aria-checked')).toBe('false');
    });

    it('saves a new package with POST, and an existing one with PUT to its own address', async () => {
        const el = await catalog();
        await type(box().querySelector('input.inp'), 'Peel 4 sessions');
        await pick(fields().service, '21'); await type(fields().price, '2400');
        await submit(box());
        expect(lastCall('/package-templates').method).toBe('post');
        expect(lastCall('/package-templates').data).toMatchObject({ name: 'Peel 4 sessions', service_id: 21, price: 2400, sessions: 6, is_active: true });
        reset();
        const again = await mount(Packages, props({ tab: 'catalog' }));
        await click(button(again, ui.en.pk_cat_edit));
        expect(box().querySelector('input.inp').value).toBe('Laser 6 sessions');
        expect(fields().price.value).toBe('4500');
        await type(fields().price, '4200');
        await submit(box());
        expect(lastCall('/package-templates/1').method).toBe('put');
        expect(lastCall('/package-templates/1').data).toMatchObject({ price: 4200 });
    });

    it('the note is typed in the form, kept when it is opened again, and shown under the name', async () => {
        const noted = { ...templates[0], notes: 'Winter only' };
        const el = await mount(Packages, props({ tab: 'catalog', templates: [noted] }));
        expect(el.querySelector('table').textContent).toContain('Winter only');
        await click(button(el, ui.en.pk_cat_edit));
        expect(box().querySelector('#pk-notes').value).toBe('Winter only');
        await type(box().querySelector('#pk-notes'), 'All year');
        await submit(box());
        expect(lastCall('/package-templates/1').data).toMatchObject({ notes: 'All year' });
    });

    it('only a manager sees the buttons to add and edit', async () => {
        const el = await mount(Packages, props({ tab: 'catalog', can_manage: false }));
        expect(button(el, ui.en.pk_cat_new)).toBeUndefined();
        expect(button(el, ui.en.pk_cat_edit)).toBeUndefined();
    });
});

describe('searching and filtering', () => {
    it('typing in the search box waits, then asks the server for the filtered list', async () => {
        const el = await mount(Packages, props());
        await type(el.querySelector('.sch input'), 'laser');
        expect(lastCall('/packages')).toBeUndefined();
        await vi.advanceTimersByTimeAsync(350);
        expect(lastCall('/packages').data).toEqual({ q: 'laser' });
    });

    it('a status chip filters at once, and All clears the filter', async () => {
        const el = await mount(Packages, props());
        await click(button(el, ui.en.pk_f_expired));
        expect(lastCall('/packages').data).toEqual({ status: 'expired' });
        await click(button(el, ui.en.pk_f_all));
        expect(lastCall('/packages').data).toEqual({});
    });
});

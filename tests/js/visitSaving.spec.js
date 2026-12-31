// Vero Clinics — the visit screen when the net is slow, a save is refused, or two people work on one visit (run: npm test)
// Location: tests/js/visitSaving.spec.js
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Visit } = await import('@/Pages/Visits/Show.vue');

const names = { 1: 'General consultation', 5: 'ECG', 7: 'Dressing', 18: 'CBC', 23: 'Chest X-ray', 24: 'TSH' };
const line = (id, quantity = 1) => ({ service_id: id, name: names[id], name_ar: names[id], quantity, unit_price: 100, total: 100 * quantity });
const base = (over = {}) => ({
    visit: { id: 5, status: 'open', date: '2026-11-02', chief_complaint: 'Headache', examination: '', plan: '', follow_up_days: null, sick_leave_days: 0, doctor: { id: 1, name: 'Dr. Layla Hamdy' } },
    patient: { id: 7, code: 'P-10007', name: 'Omar Nabil', name_ar: 'عمر نبيل', gender: 'M', age: 47, allergies: 'Penicillin', payer_type: 'cash', insurer_name: null },
    vitals: null, diagnoses: [], prescriptions: [], alerts: [], services: [line(1)], orders: [],
    catalog: [[1, 'cons'], [5, 'proc'], [7, 'proc'], [18, 'lab'], [23, 'rad'], [24, 'lab']].map(([id, category]) => ({ id, code: `S${id}`, name: names[id], name_ar: names[id], price: 100, category })),
    previous: null, features: { lab: true, radiology: true }, currency: 'EGP', clinic: { name: 'Vero', name_ar: 'فيرو' }, follow_up_choices: [7], sick_leave_choices: [0, 1], tab: 'b', ...over });

let asked;                                                                         // every autosave: { url, body, ok(answer), no(status, answer) }
const later = () => vi.fn((url, body) => new Promise((resolve, reject) => {
    asked.push({ url, body: JSON.parse(JSON.stringify(body)), ok: async (data = {}) => { resolve({ data }); await settle(); }, no: async (status, data = {}) => { reject(status ? { response: { status, data } } : new Error('Network Error')); await settle(); } });
}));
const settle = async () => { await vi.advanceTimersByTimeAsync(0); await tick(); await tick(); };
const wait = async (ms = 1000) => { await vi.advanceTimersByTimeAsync(ms); await tick(); };
const add = async (el, id) => { await pick(el.querySelector('select.inp.sm'), String(id)); await click(button(el, ui.en.vs_add)); };
const shown = (el) => [...el.querySelectorAll('tbody tr')].map((r) => r.textContent).join('|');
const said = (key, vars = {}) => Object.entries(vars).reduce((s, [k, v]) => s.replace(`:${k}`, v), ui.en[key]);
const finish = async (el) => { await click(button(el, ui.en.vs_finish)); await settle(); };

// in one describe: pressMore.spec.js opens the other test files together, and hooks outside would run for their tests too
describe('saving a visit', () => {
beforeEach(() => { reset(); asked = []; vi.useFakeTimers(); window.axios = { put: later(), patch: later(), get: vi.fn().mockResolvedValue({ data: { drugs: [], diagnoses: [] } }), post: vi.fn() }; });
afterEach(() => { vi.restoreAllMocks(); vi.useRealTimers(); });

describe('a slow net', () => {
    it('a service added while the first is being saved stays, and is sent after it', async () => {
        const el = await mount(Visit, base());
        await add(el, 5); await wait();
        await add(el, 7); await wait();
        expect(asked.length).toBe(1);                                              // one at a time
        await asked[0].ok({ services: [line(1), line(5)] });
        expect(shown(el)).toContain('Dressing');
        expect(asked[1].body).toEqual({ items: [1, 5, 7].map((service_id) => ({ service_id, quantity: 1 })), touched: ['7'] });
        await asked[1].ok({ services: [line(1), line(5), line(7), line(18)] });    // somebody else added the CBC
        expect(shown(el)).toContain('CBC');
    });

    it('the answer of an ordered test does not remove a service that is not saved yet', async () => {
        const el = await mount(Visit, base({ tab: 'o' }));
        await click(el.querySelectorAll('button.ordrow')[0]); await wait();
        await click(button(el, ui.en.vs_tab_b)); await add(el, 7);
        await asked[0].ok({ orders: [{ service_id: 18 }], services: [line(1)] });
        expect(shown(el)).toContain('Dressing');
        await wait();
        expect(asked[1].body.touched).toEqual(['7']);
    });

    it('a row that got no answer is named again with the next change', async () => {
        const el = await mount(Visit, base());
        await add(el, 5); await wait(); await asked[0].no();
        expect(el.textContent).toContain(ui.en.vs_no_answer);
        await add(el, 7); await wait();
        expect(asked[1].body.touched).toEqual(['5', '7']);
        await asked[1].ok({ services: [line(1), line(5), line(7)] });
        expect(el.textContent).not.toContain(ui.en.vs_no_answer);
    });
});

describe('Finish waits for every part', () => {
    it('a part the server refused keeps the visit open, opens its tab and says so', async () => {
        const el = await mount(Visit, base({ tab: 'b' }));
        await add(el, 5); await wait();
        await asked[0].no(422, { message: 'x', errors: { 'items.1.service_id': ['ECG is switched off'] } });
        await click(button(el, ui.en.vs_tab_c));
        await type(el.querySelector('textarea'), 'Headache since Monday'); await wait(); await asked[1].ok({ saved_at: '12:41' });
        expect(el.textContent).toContain('ECG is switched off');                   // another part that was saved does not hide it
        await finish(el);
        await asked[2].no(422, { errors: { 'items.1.service_id': ['ECG is switched off'] } });
        expect(lastCall('/visits/5/finish')).toBeUndefined();
        expect(el.querySelector('[data-finish-note]').textContent).toBe(said('vs_finish_not_saved', { tab: ui.en.vs_tab_b }));
        expect(el.querySelector('select.inp.sm')).not.toBeNull();                  // the services tab is open

        await click([...el.querySelectorAll('tbody button.ib')].at(-1)); await finish(el); await asked[3].ok({ services: [line(1)] });
        expect(lastCall('/visits/5/finish')).toBeTruthy();
    });

    it.each([[undefined, 'vs_finish_no_answer'], [500, 'vs_finish_no_answer'], [419, 'vs_finish_signed_out'], [401, 'vs_finish_signed_out']])('no answer or signed out (%s) keeps it open too', async (status, text) => {
        const el = await mount(Visit, base());
        await add(el, 5); await finish(el); await asked[0].no(status, { message: 'raw' });
        expect(lastCall('/visits/5/finish')).toBeUndefined();
        expect(el.querySelector('[data-finish-note]').textContent).toBe(ui.en[text]);
    });

    it('a visit finished on another screen still asks the server, which says it', async () => {
        const el = await mount(Visit, base());
        await add(el, 5); await finish(el); await asked[0].no(422, { message: 'This visit is finished' });
        expect(el.textContent).toContain('This visit is finished');
        expect(lastCall('/visits/5/finish')).toBeTruthy();
    });

    it('a second press while saving does nothing, and the page cannot be typed in', async () => {
        const el = await mount(Visit, base());
        await add(el, 5); await finish(el); await finish(el);
        expect(el.querySelector('.split').hasAttribute('inert')).toBe(true);
        await asked[0].ok({ services: [line(1), line(5)] });
        expect(ctx.calls.filter((c) => c.url === '/visits/5/finish').length).toBe(1);
        lastCall('/visits/5/finish').options.onFinish(); await settle();
        expect(el.querySelector('.split').hasAttribute('inert')).toBe(false);
    });
});

it('every reason is said when more than one box is refused', async () => {
    const el = await mount(Visit, base());
    await add(el, 5); await wait();
    await asked[0].no(422, { errors: { 'items.0.quantity': ['Quantity: 99 at most.'], 'items.1.quantity': ['Quantity: 99 at most.'], 'items.1.service_id': ['This service is switched off.'] } });
    expect(el.textContent).toContain('Quantity: 99 at most. This service is switched off.');
});

describe('two people on one visit', () => {
    it('a started test that was unticked comes back, the new one stays and is saved', async () => {
        const el = await mount(Visit, base({ tab: 'o', orders: [{ service_id: 18 }] }));
        const [cbc, tsh] = el.querySelectorAll('button.ordrow');
        await click(cbc); await click(tsh); await wait();
        expect(asked[0].body).toEqual({ service_ids: [24], touched: ['18', '24'] });
        await asked[0].no(422, { errors: { service_ids: ['CBC has already been started'] } });
        expect(asked[1].body).toEqual({ service_ids: [24, 18], touched: ['18', '24'] });
        await asked[1].ok({ orders: [{ service_id: 24 }, { service_id: 18, locked: true }], services: [line(1), line(18)] });
        expect(el.textContent).toContain('CBC has already been started');
        await finish(el);
        expect(lastCall('/visits/5/finish')).toBeTruthy();
    });

    it('the text of the other person in the same box is shown, and the next save says it was seen', async () => {
        const el = await mount(Visit, base({ tab: 'c' }));
        await type(el.querySelector('textarea'), 'Headache for 3 days'); await wait();
        expect(asked[0].body.was).toEqual({ chief_complaint: 'Headache' });
        await asked[0].no(422, { errors: { chief_complaint: [ui.en.vs_wrote_meanwhile] }, theirs: { chief_complaint: 'Migraine, BP 150' } });
        expect(asked.length).toBe(1);
        expect(el.querySelector('[data-theirs="chief_complaint"]').textContent).toContain('Migraine, BP 150');
        expect(el.querySelector('textarea').value).toBe('Headache for 3 days');

        await type(el.querySelector('textarea'), 'Headache for 3 days. Migraine, BP 150'); await wait();
        expect(asked[1].body.was).toEqual({ chief_complaint: 'Migraine, BP 150' });
        await asked[1].ok();
        expect(el.querySelector('[data-theirs]')).not.toBeNull();                  // until this person closes it
        await click(el.querySelector('[data-theirs] button'));
        expect(el.querySelector('[data-theirs]')).toBeNull();
    });

    it('Finish shows the unseen text of somebody else first, and goes through the second time', async () => {
        const el = await mount(Visit, base({ tab: 'c' }));
        await type(el.querySelector('textarea'), 'Mine');
        await click(button(el, ui.en.vs_tab_r)); await wait();
        await asked[0].no(422, { errors: { chief_complaint: [ui.en.vs_wrote_meanwhile] }, theirs: { chief_complaint: 'Allergic to contrast dye' } });
        expect(el.querySelector('[data-theirs]')).toBeNull();                      // he is on another tab
        await finish(el);
        expect(asked.length).toBe(1);                                              // nothing was written over it
        expect(lastCall('/visits/5/finish')).toBeUndefined();
        expect(el.querySelector('[data-theirs]').textContent).toContain('Allergic to contrast dye');
        expect(el.querySelector('[data-finish-note]').textContent).toContain(said('vs_finish_not_saved', { tab: ui.en.vs_tab_c }));
        await finish(el);
        await asked[1].ok({ saved_at: '10:00' });
        expect(lastCall('/visits/5/finish')).toBeDefined();
    });

    it('text he saw and saved over does not stop Finish on another tab, although the note is still open', async () => {
        const el = await mount(Visit, base({ tab: 'c' }));
        await type(el.querySelector('textarea'), 'Mine'); await wait();
        await asked[0].no(422, { errors: { chief_complaint: [ui.en.vs_wrote_meanwhile] }, theirs: { chief_complaint: 'Theirs' } });
        await type(el.querySelector('textarea'), 'Mine and theirs'); await wait();
        await asked[1].ok({ saved_at: '10:00' });
        expect(el.querySelector('[data-theirs]')).not.toBeNull();
        await click(button(el, ui.en.vs_tab_b));
        await finish(el);
        expect(lastCall('/visits/5/finish')).toBeDefined();
    });

    it('text refused because the visit was closed is sent when it is opened again', async () => {
        const live = reactive(base({ tab: 'c' }));
        const el = await mount(Visit, live);
        await type(el.querySelector('textarea'), 'Mine'); await wait();
        await asked[0].no(409, { message: 'closed', closed: true });
        live.visit = { ...live.visit, status: 'finished' }; await tick();
        live.visit = { ...live.visit, status: 'open' }; await settle();
        expect(asked.at(-1).body.chief_complaint).toBe('Mine');
        expect(asked.length).toBe(2);
    });

    it('closing the tab with text that is not saved gives a question, and none after it is saved', async () => {
        const listen = vi.spyOn(window, 'addEventListener');
        const el = await mount(Visit, base({ tab: 'c' }));
        const heard = listen.mock.calls.find(([name]) => name === 'beforeunload')[1];
        const leave = () => { const e = new Event('beforeunload', { cancelable: true }); heard(e); return e.defaultPrevented; };
        expect(leave()).toBe(false);
        await type(el.querySelector('textarea'), 'Mine');
        expect(leave()).toBe(true);
        await wait(); await asked[0].ok({ saved_at: '10:00' });
        expect(leave()).toBe(false);
    });

    it('a page in place of an answer is not taken for a save', async () => {
        const el = await mount(Visit, base({ tab: 'c' }));
        await type(el.querySelector('textarea'), 'Mine'); await wait();
        await asked[0].ok('<!DOCTYPE html><html></html>');
        await finish(el);
        expect(asked.length).toBe(2);                                              // still not saved: sent again
    });

    it('my own text, saved with a lost answer, is not shown as somebody else\'s', async () => {
        const el = await mount(Visit, base({ tab: 'c' }));
        await type(el.querySelector('textarea'), 'Headache for 3 days'); await wait(); await asked[0].no();
        await type(el.querySelector('textarea'), 'Headache for 3 days, worse at night'); await wait();
        await asked[1].no(422, { errors: { chief_complaint: ['x'] }, theirs: { chief_complaint: 'Headache for 3 days' } });
        expect(asked[2].body).toMatchObject({ chief_complaint: 'Headache for 3 days, worse at night', was: { chief_complaint: 'Headache for 3 days' } });
        await asked[2].ok();
        expect(el.querySelector('[data-theirs]')).toBeNull();
        expect(el.querySelector('.neg')).toBeNull();
    });

    it('a drug the other person wrote appears after my save', async () => {
        const el = await mount(Visit, base({ tab: 'r', prescriptions: [{ drug: 'Panadol', dose: '1', frequency: '', duration: '' }] }));
        const boxes = () => [...el.querySelectorAll('.rx input[aria-label]')].map((i) => i.value);
        await type(el.querySelectorAll('.rx input[aria-label]')[1], '2 tabs'); await wait();
        await asked[0].ok({ items: [{ drug: 'Panadol', dose: '2 tabs', frequency: null, duration: null }, { drug: 'Augmentin 1 g', dose: null, frequency: null, duration: null }], alerts: { 1: [{ type: 'family', word: 'penicillin' }] } });
        expect(boxes()).toEqual(['Panadol', '2 tabs', '', '', 'Augmentin 1 g', '', '', '']);
        expect(el.querySelector('.note.bad').textContent).toContain('Augmentin 1 g');
        expect(el.querySelector('.note.bad').textContent).toContain(ui.en.vs_family_penicillin);
        await wait();
        expect(asked.length).toBe(1);                                              // taking it in is not a change
    });

    it('the vitals form opens with what is recorded now, and says which boxes were changed here', async () => {
        const props = reactive(base({ tab: 'c' }));
        const el = await mount(Visit, props);
        props.vitals = { bp_systolic: 120, bp_diastolic: 80, pulse: 76 }; await tick();
        await click(button(el, ui.en.vs_vitals_edit));
        const inputs = el.querySelectorAll('form input');
        expect([inputs[0].value, inputs[2].value]).toEqual(['120', '76']);
        await type(inputs[2], '90'); await submit(el.querySelector('form'));
        expect(lastCall('/visits/5/vitals').data).toMatchObject({ bp_systolic: 120, pulse: 90, was: { pulse: 76 } });
    });
});

describe('leaving the page', () => {
    const leaving = () => (url, over = {}) => ctx.heard.before({ detail: { visit: { method: 'get', url, ...over } } });

    it('what was just typed is sent on the way out without a question', async () => {
        const go = leaving(); const confirm = vi.spyOn(window, 'confirm');
        const el = await mount(Visit, base()); await add(el, 5);
        expect(go('/patients')).toBeUndefined();
        expect(confirm).not.toHaveBeenCalled();
        el.__app.unmount(); await settle();
        expect(asked[0].body.touched).toEqual(['5']);
    });

    it('asks when a part was refused, but not when the page opens itself again', async () => {
        const go = leaving(); const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const el = await mount(Visit, base()); await add(el, 5); await wait(); await asked[0].no();
        expect(go('/patients')).toBe(false);
        expect(confirm).toHaveBeenCalledWith(ui.en.vs_leave_unsaved);
        confirm.mockClear();
        go(window.location.pathname); go('/patients', { prefetch: true }); go('/visits/5/finish', { method: 'post' });
        expect(confirm).not.toHaveBeenCalled();
    });

    it('never writes over the unseen text of somebody else on the way out', async () => {
        const el = await mount(Visit, base({ tab: 'c' }));
        await type(el.querySelector('textarea'), 'Mine'); await wait();
        await asked[0].no(422, { errors: { chief_complaint: ['x'] }, theirs: { chief_complaint: 'Theirs' } });
        el.__app.unmount(); await settle();
        expect(asked.length).toBe(1);
    });
});

describe('what is missing is said', () => {
    it('a row with a dose and no drug is sent, so the server can refuse it', async () => {
        const el = await mount(Visit, base({ tab: 'r', prescriptions: [{ drug: 'Panadol', dose: '1', frequency: '', duration: '' }] }));
        await type(el.querySelector('.rx input[aria-label]'), ''); await wait();
        expect(asked[0].body.items).toEqual([{ drug: '', dose: '1', frequency: '', duration: '' }]);
        await asked[0].no(422, { errors: { 'items.0.drug': [ui.en.vs_rx_name_missing] } });
        expect(el.textContent).toContain(ui.en.vs_rx_name_missing);
    });

    it('an empty diagnosis or drug says what to write, until something is typed', async () => {
        const dx = await mount(Visit, base({ tab: 'c' }));
        await click(button(dx, ui.en.vs_dx_add));
        expect(dx.querySelector('.dxbox').textContent).toContain(ui.en.vs_dx_empty);
        await type(dx.querySelector('.dxbox input'), 'M');
        expect(dx.querySelector('.dxbox').textContent).not.toContain(ui.en.vs_dx_empty);

        const rx = await mount(Visit, base({ tab: 'r' }));
        await click(rx.querySelector('.dxbox button.btn'));
        expect(rx.querySelector('.dxbox').textContent).toContain(ui.en.vs_rx_drug_first);
    });

    it('the alert keeps the name of its drug when another row is removed', async () => {
        const el = await mount(Visit, base({ tab: 'r', prescriptions: ['Panadol', 'Augmentin'].map((drug) => ({ drug, dose: '', frequency: '', duration: '' })), alerts: { 1: [{ type: 'family', word: 'penicillin' }] } }));
        await click(el.querySelector('.rx button.ib'));
        expect(el.querySelector('.note.bad').textContent).toContain('Augmentin');
    });
});

describe('the patient at the top', () => {
    const top = async (patient, locale = 'en') => { reset(); ctx.locale = locale; return (await mount(Visit, base({ patient: { ...base().patient, ...patient }, features: { insurance: true } }))).textContent; };

    it('says the allergy, that there is none, or that nobody asked', async () => {
        expect(await top({ allergies: 'Penicillin' })).toContain('Penicillin');
        expect(await top({ allergies: null, no_known_allergies: true })).toContain(ui.en.pt_no_allergy);
        const not = await top({ allergies: null, no_known_allergies: false });
        expect(not).toContain(ui.en.pt_allergy_not_asked);
        expect(not).not.toContain(ui.en.pt_no_allergy);
    });

    it('says the age of a baby in months, and the insurer in Arabic', async () => {
        expect(await top({ age: 0, age_in: { n: 3, unit: 'month' } })).toContain('3 months');
        expect(await top({ age: 47 })).toMatch(/Omar Nabil\s+47 years/);                 // a space between the name and the age
        const insured = { payer_type: 'insurance', insurer_name: 'MedNet Egypt', insurer_name_ar: 'ميدنت مصر' };
        expect(await top(insured, 'ar')).toContain('ميدنت مصر');
        expect(await top({ ...insured, insurer_name_ar: null }, 'ar')).toContain('MedNet Egypt');
    });
});
});

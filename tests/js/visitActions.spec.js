// @vitest-environment jsdom
// Vero Clinics — doctor's visit screen behaviour tests (run: npm test)
// Location: tests/js/visitActions.spec.js
// What happens while the doctor works: notes and prescriptions that save by themselves, the list of services with its
// live total, diagnoses, lab/radiology orders, vitals, and finishing. A finished visit must be locked.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Visit } = await import('@/Pages/Visits/Show.vue');

const base = (over = {}) => ({
    visit: { id: 5, status: 'open', date: '2026-11-02', chief_complaint: 'Headache', examination: '', plan: '', follow_up_days: null, sick_leave_days: 0, finished_at: null, queue_status: 'inconsult', queue_entry_id: 3,
        doctor: { id: 1, name: 'Dr. Layla Hamdy', specialty: 'Cardiology', specialty_ar: 'القلب' } },
    patient: { id: 7, code: 'P-10007', name: 'Omar Nabil', name_ar: 'عمر نبيل', gender: 'M', age: 47, allergies: 'Penicillin', chronic_conditions: null, blood_group: 'O+', payer_type: 'cash', insurer_name: null },
    vitals: null, diagnoses: [], prescriptions: [], alerts: [],
    services: [{ service_id: 1, name: 'General consultation', name_ar: 'كشف عام', quantity: 1, unit_price: 450, total: 450 }, { service_id: 5, name: 'ECG', name_ar: 'رسم قلب', quantity: 2, unit_price: 300, total: 600 }],
    orders: [], catalog: [{ id: 1, code: 'S01', name: 'General consultation', name_ar: 'كشف عام', price: 450, category: 'cons' }, { id: 18, code: 'S18', name: 'CBC', name_ar: 'صورة دم', price: 180, category: 'lab' }, { id: 23, code: 'S23', name: 'Chest X-ray', name_ar: 'أشعة', price: 350, category: 'rad' }],
    previous: null, features: { lab: true, radiology: true, insurance: false }, currency: 'EGP', clinic: { name: 'Vero', name_ar: 'فيرو', branch: null }, follow_up_choices: [7, 14, 30], sick_leave_choices: [0, 1, 2, 3], tab: 'c', ...over });
const api = { patch: vi.fn(), put: vi.fn(), get: vi.fn(), post: vi.fn() };
const once = expect.objectContaining({ timeout: 20000 });                        // no request waits for ever
const total = (el) => [...el.querySelectorAll('.row.mt .b')].map((e) => e.textContent).find((x) => x.includes('EGP'));
const qtyBoxes = (el) => [...el.querySelectorAll('input.qty')];

beforeEach(() => {
    reset(); vi.useFakeTimers();
    for (const f of Object.values(api)) f.mockReset();
    api.patch.mockResolvedValue({ data: {} }); // Like the real server: saving the services answers with the services as they now stand; saving a prescription answers with its alerts.
    api.put.mockImplementation(async (url, payload) => {
        if (url.endsWith('/services')) {
            const price = { 1: 450, 5: 300, 18: 180, 23: 350 }; const names = { 1: 'General consultation', 5: 'ECG', 18: 'CBC', 23: 'Chest X-ray' };
            return { data: { services: payload.items.map((i) => ({ service_id: i.service_id, name: names[i.service_id], name_ar: names[i.service_id], quantity: i.quantity, unit_price: price[i.service_id], total: price[i.service_id] * i.quantity })) } };
        }
        return { data: { alerts: {} } };
    }); api.get.mockResolvedValue({ data: { drugs: [], diagnoses: [] } }); api.post.mockResolvedValue({ data: {} });
    window.axios = api;
});
afterEach(() => vi.useRealTimers());

describe('notes save by themselves', () => {
    it('waits about a second after the last key, then saves once', async () => {
        const el = await mount(Visit, base());
        const complaint = el.querySelector('textarea');
        await type(complaint, 'Headache for 3 days');
        await vi.advanceTimersByTimeAsync(500);
        expect(api.patch).not.toHaveBeenCalled();
        await type(complaint, 'Headache for 3 days, worse at night');
        await vi.advanceTimersByTimeAsync(1000);
        expect(api.patch).toHaveBeenCalledTimes(1);
        expect(api.patch.mock.calls[0][0]).toBe('/visits/5');
        expect(api.patch.mock.calls[0][1]).toMatchObject({ chief_complaint: 'Headache for 3 days, worse at night', follow_up_days: null });
    });

    it('says Saving, then Saved with the time', async () => {
        api.patch.mockResolvedValue({ data: { saved_at: '12:41' } });
        const el = await mount(Visit, base());
        await type(el.querySelector('textarea'), 'x');
        expect(el.textContent).toContain(ui.en.vs_saving);
        await vi.advanceTimersByTimeAsync(1000); await tick();
        expect(el.textContent).toContain(ui.en.vs_saved.replace(':time', '12:41'));
    });

    it('choosing a follow-up sends the number of days; choosing none sends nothing', async () => {
        const el = await mount(Visit, base());
        const follow = [...el.querySelectorAll('select')].find((s) => [...s.options].some((o) => o.value === '14'));
        await pick(follow, '14');
        await vi.advanceTimersByTimeAsync(1000);
        expect(api.patch.mock.calls[0][1].follow_up_days).toBe(14);
        await pick(follow, '');
        await vi.advanceTimersByTimeAsync(1000);
        expect(api.patch.mock.calls[1][1].follow_up_days).toBeNull();
    });

    it('a failed save is tried again with the next change instead of being lost', async () => {
        api.patch.mockRejectedValueOnce(new Error('offline')).mockResolvedValue({ data: {} });
        const el = await mount(Visit, base());
        await type(el.querySelector('textarea'), 'first');
        await vi.advanceTimersByTimeAsync(1000); await tick();
        await type(el.querySelector('textarea'), 'second');
        await vi.advanceTimersByTimeAsync(1000); await tick();
        expect(api.patch).toHaveBeenCalledTimes(2);
        expect(api.patch.mock.calls[1][1].chief_complaint).toBe('second');
    });
});

describe('services and the live total', () => {
    const billing = (over = {}) => base({ tab: 'b', ...over });

    it('the total is the sum of quantity x price: 450 + 2 x 300 = 1,050', async () => {
        const el = await mount(Visit, billing());
        expect(total(el)).toBe('1,050 EGP');
    });

    it('typing a quantity updates the line and the total at once, and saves', async () => {
        const el = await mount(Visit, billing());
        await type(qtyBoxes(el)[1], '3');                                  // 450 + 3 x 300 = 1,350
        expect(total(el)).toBe('1,350 EGP');
        await vi.advanceTimersByTimeAsync(1000);
        expect(api.put).toHaveBeenCalledWith('/visits/5/services', { items: [{ service_id: 1, quantity: 1 }, { service_id: 5, quantity: 3 }], touched: ['5'] }, once);
    });

    it('adding a service adds a line; adding it again raises its quantity', async () => {
        const el = await mount(Visit, billing());
        const list = el.querySelector('select.inp.sm');
        await pick(list, '18'); await click(button(el, ui.en.vs_add));
        expect(qtyBoxes(el).length).toBe(3);
        expect(total(el)).toBe('1,230 EGP');                              // + CBC 180
        await pick(list, '18'); await click(button(el, ui.en.vs_add));
        expect(qtyBoxes(el).length).toBe(3);
        expect(total(el)).toBe('1,410 EGP');                              // CBC twice
    });

    it('removing a line lowers the total; removing all shows the empty message', async () => {
        const el = await mount(Visit, billing());
        await click(el.querySelectorAll('button.ib[aria-label]')[1]);     // the ECG
        expect(total(el)).toBe('450 EGP');
        await click(el.querySelector('button.ib[aria-label]'));
        expect(total(el)).toBe('0 EGP');
        expect(el.textContent).toContain(ui.en.vs_svc_none);
    });

    it('takes in the server\'s version of the lines after a save', async () => {
        api.put.mockResolvedValue({ data: { services: [{ service_id: 1, name: 'General consultation', name_ar: 'كشف عام', quantity: 1, unit_price: 500, total: 500 }] } });
        const el = await mount(Visit, billing());
        await type(qtyBoxes(el)[1], '3');
        await vi.advanceTimersByTimeAsync(1000); await tick();
        expect(total(el)).toBe('500 EGP');                                // the server repriced and dropped a line
    });
});

describe('prescription', () => {
    const rxTab = (over = {}) => base({ tab: 'r', ...over });
    const addDrug = async (el, name) => { await type(el.querySelector('.dxbox input'), name); await click(el.querySelector('.dxbox button.btn')); };

    it('adds a drug as an empty row to fill in, and saves only rows that have a drug name', async () => {
        const el = await mount(Visit, rxTab());
        expect(el.textContent).toContain(ui.en.vs_rx_empty);
        await addDrug(el, 'Ibuprofen 400 mg');
        expect(el.querySelectorAll('.rx input[aria-label]').length).toBe(4);
        await type(el.querySelectorAll('.rx input[aria-label]')[1], '1 tab');
        await vi.advanceTimersByTimeAsync(1000);
        expect(api.put).toHaveBeenCalledWith('/visits/5/prescriptions', { items: [{ drug: 'Ibuprofen 400 mg', dose: '1 tab', frequency: '', duration: '' }], touched: ['Ibuprofen 400 mg#1'] }, once);
    });

    it('ignores an empty or spaces-only drug name', async () => {
        const el = await mount(Visit, rxTab());
        await addDrug(el, '   ');
        expect(el.querySelectorAll('.rx input[aria-label]').length).toBe(0);
    });

    it('offers drugs written before as you type, and a click adds one', async () => {
        api.get.mockResolvedValue({ data: { drugs: ['Paracetamol 500 mg', 'Panadol'] } });
        const el = await mount(Visit, rxTab());
        await type(el.querySelector('.dxbox input'), 'Pa');
        await vi.advanceTimersByTimeAsync(250); await tick();
        expect(api.get).toHaveBeenCalledWith('/drugs/search', { params: { q: 'Pa' } });
        await click(el.querySelectorAll('.ptresults button')[0]);
        expect(el.querySelector('.rx input[aria-label]').value).toBe('Paracetamol 500 mg');
    });

    it('shows the allergy alert the server sends back after a save', async () => {
        api.put.mockResolvedValue({ data: { alerts: { 0: [{ type: 'family', word: 'penicillin' }] } } });
        const el = await mount(Visit, rxTab());
        await addDrug(el, 'Amoxicillin 500 mg');
        await vi.advanceTimersByTimeAsync(1000); await tick(); await tick();
        expect(el.querySelector('.note.bad').textContent).toContain(ui.en.vs_alert);
        expect(el.querySelector('.note.bad').textContent).toContain('Amoxicillin 500 mg');
    });

    it('the prescription paper opens, prints (and tells the server it was printed), and closes with the cross or Close', async () => {
        const printed = vi.spyOn(window, 'print').mockImplementation(() => {});
        window.axios.post = vi.fn().mockResolvedValue({});
        const el = await mount(Visit, rxTab({ prescriptions: [{ drug: 'Panadol', dose: '1', frequency: '', duration: '' }] }));
        await click(button(el, ui.en.vs_rx_print));
        expect(el.querySelector('.mdl')).not.toBeNull();
        await click(button(el.querySelector('.mdl'), ui.en.vs_rx_print_btn));
        expect(window.axios.post).toHaveBeenCalledWith('/visits/5/prescription/printed');
        expect(printed).toHaveBeenCalled();
        await click(el.querySelector('.mdl .ib'));
        expect(el.querySelector('.mdl')).toBeNull();
        await click(button(el, ui.en.vs_rx_print));
        await click(button(el.querySelector('.mdl'), ui.en.close));
        expect(el.querySelector('.mdl')).toBeNull();
        printed.mockRestore();
    });

    it('removing the only drug leaves the empty message', async () => {
        const el = await mount(Visit, rxTab({ prescriptions: [{ drug: 'Panadol', dose: '', frequency: '', duration: '' }] }));
        await click(el.querySelector('.rx button.ib'));
        expect(el.textContent).toContain(ui.en.vs_rx_empty);
    });
});

describe('diagnosis', () => {
    const dx = (el) => el.querySelectorAll('.dxbox input');
    it('adds a diagnosis with its code, and does nothing for a blank one', async () => {
        const el = await mount(Visit, base());
        await click(button(el, ui.en.vs_dx_add));
        expect(lastCall('/visits/5/diagnoses')).toBeUndefined();
        await type(dx(el)[0], 'Essential hypertension'); await type(dx(el)[1], 'I10');
        await click(button(el, ui.en.vs_dx_add));
        expect(lastCall('/visits/5/diagnoses').data).toEqual({ name: 'Essential hypertension', code: 'I10' });
    });

    it('the Enter key adds it too', async () => {
        const el = await mount(Visit, base());
        await type(dx(el)[0], 'Migraine');
        dx(el)[0].dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true })); await tick();
        expect(lastCall('/visits/5/diagnoses').data).toMatchObject({ name: 'Migraine' });
    });

    it('clears the boxes only once the server has accepted it', async () => {
        const el = await mount(Visit, base());
        await type(dx(el)[0], 'Migraine');
        await click(button(el, ui.en.vs_dx_add));
        expect(dx(el)[0].value).toBe('Migraine');
        lastCall('/visits/5/diagnoses').options.onSuccess(); await tick();
        expect(dx(el)[0].value).toBe('');
    });

    it('removing a diagnosis calls its own address', async () => {
        const el = await mount(Visit, base({ diagnoses: [{ id: 11, name: 'Migraine', code: 'G43' }] }));
        const remove = el.querySelector('.chips button[aria-label], .chips .x, .chips button');
        await click(remove);
        expect(lastCall('/visits/5/diagnoses/11').method).toBe('delete');
    });
});

describe('lab and radiology orders', () => {
    it('ticking an order saves the list of ordered services; ticking again takes it off', async () => {
        const el = await mount(Visit, base({ tab: 'o' }));
        const rows = el.querySelectorAll('button.ordrow');
        await click(rows[0]);                                             // CBC
        await vi.advanceTimersByTimeAsync(1000);
        expect(api.put).toHaveBeenLastCalledWith('/visits/5/orders', { service_ids: [18], touched: ['18'] }, once);
        await click(rows[1]);                                             // chest X-ray
        await vi.advanceTimersByTimeAsync(1000);
        expect(api.put).toHaveBeenLastCalledWith('/visits/5/orders', { service_ids: [18, 23], touched: ['23'] }, once);
        await click(rows[0]);
        await vi.advanceTimersByTimeAsync(1000);
        expect(api.put).toHaveBeenLastCalledWith('/visits/5/orders', { service_ids: [23], touched: ['18'] }, once);
    });
});

describe('vitals', () => {
    it('opens the form, sends what was typed, and closes only after the server accepts', async () => {
        const el = await mount(Visit, base());
        await click(button(el, ui.en.vs_vitals_edit));
        const form = el.querySelector('form');
        const [sys, dia, pulse] = form.querySelectorAll('input');
        await type(sys, '148'); await type(dia, '92'); await type(pulse, '76');
        await submit(form);
        expect(lastCall('/visits/5/vitals').data).toMatchObject({ bp_systolic: 148, bp_diastolic: 92, pulse: 76 });
        expect(el.querySelector('form')).not.toBeNull();
        lastCall('/visits/5/vitals').options.onSuccess(); await tick();
        expect(el.querySelector('form')).toBeNull();
    });
});

describe('finishing and reopening', () => {
    it('Finish saves anything waiting first, then finishes the visit', async () => {
        const el = await mount(Visit, base());
        await type(el.querySelector('textarea'), 'Last minute note');
        await click(button(el, ui.en.vs_finish)); await vi.advanceTimersByTimeAsync(10); await tick();
        expect(api.patch).toHaveBeenCalledTimes(1);
        expect(lastCall('/visits/5/finish')).toBeTruthy();
    });

    it('shows the reason the server gave for refusing to finish', async () => {
        ctx.errors = { visit: 'Add at least one service first' };
        const el = await mount(Visit, base());
        expect(el.textContent).toContain('Add at least one service first');
    });

    it('a finished visit is locked: fields disabled, no saving, no Finish, and a way to reopen', async () => {
        const el = await mount(Visit, base({ visit: { ...base().visit, status: 'finished', finished_at: '13:05' } }));
        expect(el.querySelector('textarea').disabled).toBe(true);
        expect(button(el, ui.en.vs_finish)).toBeUndefined();
        expect(button(el, ui.en.vs_vitals_edit)).toBeUndefined();
        await click(button(el, ui.en.vs_reopen));
        expect(lastCall('/visits/5/reopen')).toBeTruthy();
        el.querySelector('textarea').disabled = false;
        await type(el.querySelector('textarea'), 'sneaky');
        await vi.advanceTimersByTimeAsync(2000);
        expect(api.patch).not.toHaveBeenCalled();
    });

    it('a finished visit hides the add-service controls and the remove buttons', async () => {
        const el = await mount(Visit, base({ tab: 'b', visit: { ...base().visit, status: 'finished', finished_at: '13:05' } }));
        expect(el.querySelector('select.inp.sm')).toBeNull();
        expect(el.querySelectorAll('button.ib[aria-label]').length).toBe(0);
        expect(qtyBoxes(el).every((q) => q.disabled)).toBe(true);
    });
});

describe('Arabic', () => {
    it('shows the same total in Western digits', async () => {
        ctx.locale = 'ar';
        const el = await mount(Visit, base({ tab: 'b' }));
        expect(total(el)).toBe('1,050 EGP');
        // every figure in the table (quantities, prices, line totals) stays in Western digits
        const figures = [...el.querySelectorAll('td.num')].map((c) => c.textContent).join(' ');
        expect(figures).toMatch(/450/);
        expect(/[\u0660-\u0669]/.test(figures)).toBe(false);
    });
});

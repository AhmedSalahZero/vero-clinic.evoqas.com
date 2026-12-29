// @vitest-environment jsdom
// Vero Clinics — what somebody who works in one branch sees of the other branches (run: npm test)
// Location: tests/js/branchLock.spec.js
// Nothing is offered that the server would refuse: a visit of another branch is read only and never saves by itself, an invoice of
// another branch is a line without a link, and a doctor of another branch is not offered for booking.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, mount, reset, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const PAGES = import.meta.glob('../../resources/js/Pages/{Queue,Investigations,Appointments,Claims,Invoices,Packages,Patients,Visits}/{Index,Show}.vue');
const page = async (name) => (await PAGES[`../../resources/js/Pages/${name}.vue`]()).default;
const helio = { name: 'Heliopolis', name_ar: 'مصر الجديدة' };
const links = (el) => [...el.querySelectorAll('a')].map((a) => a.getAttribute('href'));
const has = (el, key) => [...el.querySelectorAll('button')].some((b) => b.textContent.trim() === ui.en[key]);

beforeEach(() => { reset(); vi.useFakeTimers({ now: new Date('2026-11-02T09:00:00') }); });
afterEach(() => vi.useRealTimers());

describe('a visit of another branch', () => {
    const visit = (over = {}) => ({
        visit: { id: 5, status: 'open', date: '2026-11-02', chief_complaint: 'Headache', examination: '', plan: '', follow_up_days: null, sick_leave_days: 0, doctor: { id: 1, name: 'Dr. Layla' } },
        patient: { id: 7, code: 'P-7', name: 'Omar', gender: 'M', age: 47, payer_type: 'cash' }, vitals: null, diagnoses: [{ id: 1, name: 'Migraine', code: null }], prescriptions: [{ drug: 'Panadol', dose: '', frequency: '', duration: '' }], alerts: [],
        services: [{ service_id: 1, name: 'Visit', quantity: 1, unit_price: 450, total: 450 }], orders: [], catalog: [{ id: 18, name: 'CBC', price: 180, category: 'lab' }], previous: null, features: { lab: true, radiology: false, insurance: false },
        currency: 'EGP', clinic: { name: 'Vero', branch: helio }, follow_up_choices: [7], sick_leave_choices: [0, 1], tab: 'c', can_edit: false, ...over });

    it('names the branch, locks every field and saves nothing', async () => {
        const api = { patch: vi.fn(), put: vi.fn(), get: vi.fn(), post: vi.fn() };
        window.axios = api;
        const Visit = await page('Visits/Show');
        for (const tab of ['c', 'o', 'r', 'b']) {
            const el = await mount(Visit, visit({ tab }));
            expect(el.querySelector('[data-other-branch]').textContent).toContain('Heliopolis');
            const fields = [...el.querySelectorAll('input, textarea, select')];
            expect(fields.every((f) => f.disabled)).toBe(true);
            for (const k of ['vs_finish', 'vs_reopen', 'vs_vitals_edit', 'vs_dx_add', 'vs_rx_add']) expect(has(el, k), k).toBe(false);
            for (const b of el.querySelectorAll('.ordrow')) await click(b);
            expect(el.textContent).toContain(ui.en.vs_status_open);
        }
        await vi.advanceTimersByTimeAsync(3000);
        for (const f of [api.patch, api.put, api.post]) expect(f).not.toHaveBeenCalled();
    });

    it('a finished one has no reopen button either, and one of the own branch has', async () => {
        const Visit = await page('Visits/Show');
        const done = { visit: { ...visit().visit, status: 'finished' } };
        expect(has(await mount(Visit, visit(done)), 'vs_reopen')).toBe(false);
        const own = await mount(Visit, visit({ ...done, can_edit: true }));
        expect(has(own, 'vs_reopen')).toBe(true);
        expect(own.querySelector('[data-other-branch]')).toBeNull();
    });
});

describe('the queue of a doctor who moved', () => {
    it('names the branch of the patient and offers no check-in there', async () => {
        const who = { id: 3, code: 'P-3', name: 'Salma', phone: '0100' }, doctor = { id: 4, name: 'Dr. Moved' };
        const queue = (elsewhere) => ({ entries: [{ id: 1, status: 'waiting', arrived_at: '2026-11-02T10:00:00Z', arrived: '10:00', walkin: true, patient: who, doctor, service: null, elsewhere }],
            expected: [{ id: 2, time: '11:00', late: false, patient: who, doctor, service: null, elsewhere }], tiles: { waiting: 1, longest: 0, inconsult: 0, billing: 0, done: 0 }, doctors: [], services: [], now: Date.now(), can_clinical: true, can_invoices: false, prefill: null });
        const Queue = await page('Queue/Index');
        const there = await mount(Queue, queue(helio));
        expect([...there.querySelectorAll('[data-elsewhere]')].map((x) => x.textContent)).toEqual(['Heliopolis', 'Heliopolis']);
        expect(has(there, 'qu_checkin')).toBe(false);
        const here = await mount(Queue, queue(null));
        expect(here.querySelector('[data-elsewhere]')).toBeNull();
        expect(has(here, 'qu_checkin')).toBe(true);
    });
});

describe('a test of another branch', () => {
    const lab = (over = {}) => ({
        inv: { id: 5, kind: 'lab', number: 'LB-5', name: 'CBC', status: 'requested', patient: { id: 3, code: 'P-3', name: 'Salma' }, results: [], files: [], external: false, charged_at: null, requested_date: '2026-11-02', requested: '10:00', from_visit: true, visit_date: '2026-11-02' },
        previous: null, suppliers: [], steps: ['requested', 'sample', 'released'], can_start: false, can_write: false, can_reopen: false, can_delete: false, base: '/lab', branch: helio, ...over });

    it('names the branch and says what to do while it is not finished', async () => {
        const Show = await page('Investigations/Show');
        const el = await mount(Show, lab());
        const note = el.querySelector('[data-other-branch]').textContent;
        expect(note).toContain('Heliopolis');
        expect(note).toContain(`. ${ui.en.lx_other_branch_open}`);
        expect(el.querySelector('[data-not-charged]')).toBeNull();

        const done = await mount(Show, lab({ inv: { ...lab().inv, status: 'released' } }));
        expect(done.querySelector('[data-other-branch]').textContent).not.toContain(ui.en.lx_other_branch_open);

        const own = await mount(Show, lab({ branch: null }));
        expect(own.querySelector('[data-other-branch]')).toBeNull();
        expect(own.querySelector('[data-not-charged]')).not.toBeNull();
    });
});

describe('the patient file', () => {
    const file = (over = {}) => ({
        patient: { id: 3, code: 'P-3', name: 'Salma', gender: 'F', age: 30, phone: '0100', payer_type: 'cash', registered: '2026-01-01' }, tabs: ['ov', 'tl', 'bill'], tab: 'bill', can_clinical: true, documents: [], can_invoices: true, show_due: true,
        invoices: [{ id: 1, number: 'INV-1', date: '2026-11-01', status: 'issued', total: 300, patient_share: 300, insurer_share: 0, currency: 'EGP', due: 200, elsewhere: helio },
            { id: 2, number: 'INV-2', date: '2026-11-01', status: 'cancelled', total: 300, patient_share: 300, insurer_share: 0, currency: 'EGP', due: null, elsewhere: helio },
            { id: 3, number: 'INV-3', date: '2026-11-01', status: 'issued', total: 90, patient_share: 90, insurer_share: 0, currency: 'EGP', due: 0, elsewhere: null }],
        packages: [{ id: 9, number: 'PK-9', name: 'Laser', used: 1, total: 6, status: 'active', elsewhere: helio }],
        credit: { balance: 300, can_receive: true, has_shift: true, currencies: { main: 'EGP', extra: [] }, sources: { rows: [{ date: '2026-11-03', kind: 'used', number: 'RC-2', amount: -50, reference: 'INV-9', branch: helio }, { date: '2026-11-02', kind: 'advance', number: 'RC-1', amount: 350, reference: 'INV-1', branch: { name: 'Maadi' } }], older: 0 } }, ...over });

    it('an invoice of another branch is a line with the branch and the balance, and no link', async () => {
        const el = await mount(await page('Patients/Show'), file());
        expect(links(el)).not.toContain('/invoices/1');
        expect(links(el)).toContain('/invoices/3');
        expect(links(el)).toContain('/packages/9');
        expect([...el.querySelectorAll('[data-due]')].map((d) => d.textContent.trim())).toEqual(['200 EGP', '—', '0 EGP']);
        expect([...el.querySelectorAll('[data-elsewhere]')].map((x) => x.textContent)).toEqual(['Heliopolis', 'Heliopolis', 'Heliopolis']);
        const from = el.querySelector('[data-credit-sources]').textContent;
        for (const word of [ui.en.pc_src_advance, 'Maadi', 'INV-1', '350', ui.en.pc_src_used, 'INV-9', '-50']) expect(from).toContain(word);
        expect(from).not.toContain(ui.en.pc_older.replace(':n', '0'));
        const long = await mount(await page('Patients/Show'), file({ credit: { ...file().credit, sources: { ...file().credit.sources, older: 3 } } }));
        expect(long.querySelector('[data-credit-sources]').textContent).toContain(ui.en.pc_older.replace(':n', '3'));
    });

    it('is as it was for somebody who is not limited to a branch', async () => {
        const el = await mount(await page('Patients/Show'), file({ show_due: false, invoices: file().invoices.map((i) => ({ ...i, elsewhere: null, due: null })), packages: [], credit: { ...file().credit, balance: 0, sources: { rows: [], older: 0 } } }));
        expect(links(el)).toContain('/invoices/1');
        expect(el.querySelector('[data-due], [data-elsewhere], [data-credit-sources]')).toBeNull();
    });

    it('the search names the branch of a patient from elsewhere, also one with no branch', async () => {
        const row = (id, elsewhere) => ({ id, name: `P${id}`, code: `P-${id}`, gender: 'M', payer_type: 'cash', visits: 0, elsewhere });
        const el = await mount(await page('Patients/Index'), { patients: { data: [row(1, null), row(2, helio), row(3, { name: null, name_ar: null })], links: [] }, filters: { q: 'P', payer: '' }, counts: { all: 1 }, tiles: { total: 1, new: 0, insured: 0, allergy: null }, insurance_on: false });
        expect([...el.querySelectorAll('[data-elsewhere]')].map((x) => x.textContent)).toEqual(['Heliopolis', ui.en.pt_no_branch]);
    });
});

describe('packages, claims, invoices, assets', () => {
    it('a package of another branch keeps the session button and loses the rest', async () => {
        const pkg = { id: 1, number: 'PK-1', name: 'Laser', status: 'active', state: 'active', patient: { id: 3, name: 'Salma', code: 'P-3' }, used: 1, total: 6, price: 1800, paid: 1800, value: 1800, discount: 0, vat: 0, recognized: 300, released: 0, unearned: 1500, sold_on: '2026-11-01', time_up: true, can_session: true, next_value: 300 };
        const props = (over) => ({ package: pkg, sessions: [{ id: 1, number: 1, performed_on: '2026-11-01', value: 300, status: 'given' }], invoice: { id: 5, number: 'INV-5', can_open: false }, entries: [], doctors: [], can: { session: true, manage: false }, currency: 'EGP', branch: helio, ...over });
        const Pkg = await page('Packages/Show');
        const el = await mount(Pkg, props());
        expect([has(el, 'pk_record'), has(el, 'pk_cancel'), has(el, 'pk_expire'), has(el, 'pk_void')]).toEqual([true, false, false, false]);
        expect(links(el)).not.toContain('/invoices/5');
        expect(el.querySelector('[data-other-branch]').textContent).toContain('Heliopolis');
        const own = await mount(Pkg, props({ branch: null, invoice: { id: 5, number: 'INV-5', can_open: true }, can: { session: true, manage: true } }));
        expect([has(own, 'pk_cancel'), links(own).includes('/invoices/5'), own.querySelector('[data-other-branch]')]).toEqual([true, true, null]);
    });

    it('a package waiting for its branch to use the money says so in place of the session button', async () => {
        const pkg = { id: 1, number: 'PK-1', name: 'Laser', status: 'active', state: 'partial', patient: { id: 3, name: 'Salma', code: 'P-3' }, used: 3, total: 6, allowed: 3, blocked_unpaid: true, can_session: false, price: 1800, paid: 900, value: 1800, discount: 0, vat: 0, recognized: 0, released: 0, unearned: 0, sold_on: '2026-11-01' };
        const props = (credit_waiting) => ({ package: pkg, sessions: [], invoice: { id: 5, number: 'INV-5', can_open: false }, entries: [], doctors: [], can: { session: true, manage: false }, currency: 'EGP', branch: helio, credit_waiting });
        const Pkg = await page('Packages/Show');
        const waits = ui.en.bl_package_unpaid_elsewhere.replace(':allowed', '3').replace(':total', '6');
        expect((await mount(Pkg, props(true))).textContent).toContain(waits);
        const plain = await mount(Pkg, props(false));
        expect(plain.textContent).not.toContain(waits);
        expect(plain.textContent).toContain(ui.en.pk_allowed.replace(':n', '3'));
    });

    it('the aging tab leaves out the comparison with the books when there is none', async () => {
        const aging = (difference) => ({ rows: [], buckets: {}, total: 240, unclaimed: 0, ledger: difference === null ? null : 240, difference });
        const props = (d) => ({ claims: { data: [], links: [] }, filters: { q: '', status: '' }, tab: 'aging', counts: {}, tiles: { sent: 0, approved: 0, rejected: 0, collected: 0, avg_days: null }, insurers: [], aging: aging(d), currency: 'EGP', can_money: true });
        const Claims = await page('Claims/Index');
        expect((await mount(Claims, props(null))).querySelector('.note')).toBeNull();
        expect((await mount(Claims, props(0))).querySelector('.note.ok')).not.toBeNull();
    });

    it('an unpaid invoice says that the patient has credit, and only that one', async () => {
        const row = (id, patient_credit) => ({ id, number: `INV-${id}`, date: '2026-11-01', status: 'issued', pay_status: 'unpaid', total: 300, patient_share: 300, insurer_share: 0, insurer_due: 0, paid: 0, due: 300, currency: 'EGP', patient: { id, code: 'P', name: 'Omar' }, patient_credit });
        const el = await mount(await page('Invoices/Index'), { invoices: { data: [row(1, 300), row(2, 0)], links: [] }, filters: { q: '', status: '' }, counts: {}, tiles: { invoiced: 0, drafts: 0, patients: 0, insurers: 0 }, currency: 'EGP' });
        expect([...el.querySelectorAll('[data-patient-credit]')].map((x) => x.textContent)).toEqual([ui.en.inv_has_credit.replace(':amount', '300')]);
    });
});

describe('booking', () => {
    const doc = (id, name, over = {}) => ({ id, name, color: 'c1', windows: [['09:00', '17:00']], works: true, branch_id: 1, bookable: true, ...over });
    const doctors = [doc(7, 'Dr. Visiting', { branch_id: 2, bookable: false }), doc(8, 'Dr. Ours')];
    const patient = { id: 3, code: 'P-3', name: 'Salma', phone: '0100', payer_type: 'cash' };
    const props = (over = {}) => ({ date: '2026-11-02', today: '2026-11-02', view: 'day', week_days: [], doctors, hours: { from: 9, to: 11 }, noshows: [{ id: 4, time: '09:00', patient, doctor: { id: 7, name: 'Dr. Visiting' }, doctor_id: 7 }],
        appointments: [{ id: 1, doctor_id: 7, date: '2026-11-02', time: '09:00', duration: 20, status: 'booked', patient, branch_id: 1 }], waiting: [], services: [], branch_list: [{ id: 1, name: 'Maadi' }], branch_locked: true, ...over });
    const box = () => document.querySelector('.mdl');
    const names = () => [...box().querySelector('select').options].map((o) => o.textContent.trim());
    beforeEach(() => { window.axios = { get: vi.fn().mockResolvedValue({ data: { ok: true, problems: [], slots: [] } }) }; });

    it('a doctor of another branch takes no new appointment, and there is no branch to choose', async () => {
        const Page = await page('Appointments/Index');
        const el = await mount(Page, props());
        await click(el.querySelectorAll('.cl')[0]);
        expect(box()).toBeNull();
        await click(button(el, ui.en.ap_book));
        expect(names()).toEqual(['Dr. Ours']);
        expect(box().textContent).not.toContain(ui.en.ap_branch);
    });

    const asked = async () => { await vi.advanceTimersByTimeAsync(500); return window.axios.get.mock.calls.map((c) => c[1].params.doctor_id); };

    it('booking a missed patient again does not put another doctor in place of theirs', async () => {
        const el = await mount(await page('Appointments/Index'), props());
        await click(button(el, ui.en.ap_rebook));
        expect([names(), box().querySelector('select').value, await asked()]).toEqual([['Dr. Ours'], '', []]);
        expect(button(box(), ui.en.ap_book_btn).disabled).toBe(true);
    });

    it('a patient who waits for a doctor of a branch that is not shown keeps that doctor', async () => {
        const waiting = (doctor_id) => props({ branch_locked: false, doctors: [doctors[1]], noshows: [], current_branch: 1, branch_list: [{ id: 1, name: 'Maadi' }, { id: 2, name: 'Heliopolis' }],
            waiting: [{ id: 5, patient, doctor_id, doctor: doctor_id ? { id: doctor_id, name: 'Dr. Visiting', branch_id: 2 } : null }] });
        const Page = await page('Appointments/Index');
        await click(button(await mount(Page, waiting(7)), ui.en.ap_offer));
        const chosen = () => [...box().querySelectorAll('select')].map((x) => x.selectedOptions[0]?.textContent.trim());
        expect([names(), chosen()[0], await asked()]).toEqual([['Dr. Ours', 'Dr. Visiting'], 'Dr. Visiting', [7]]);
        expect(chosen()).toContain('Heliopolis');   // booked where the doctor works, not in the branch picked at the top
        expect(chosen()).not.toContain('Maadi');

        // for any doctor it starts from the first one
        reset();
        window.axios.get.mockClear();
        await click(button(await mount(Page, waiting(null)), ui.en.ap_offer));
        expect([box().querySelector('select').value, await asked()]).toEqual(['8', [8]]);
        expect(chosen()).toContain('Maadi');
    });

    it('a booking and a missed one of another branch name it, and there is no check-in', async () => {
        const Page = await page('Appointments/Index');
        const open = async (elsewhere) => {
            const p = props({ can_checkin: true });
            const el = await mount(Page, { ...p, today: p.date, appointments: p.appointments.map((a) => ({ ...a, date: p.date, status: 'booked', elsewhere })), noshows: p.noshows.map((n) => ({ ...n, elsewhere })) });
            const missed = el.querySelector('.listrow [data-elsewhere]')?.textContent;
            await click(el.querySelector('.ap'));

            return { missed, box: box().querySelector('dd[data-elsewhere]')?.textContent, checkin: has(box(), 'ap_checkin') };
        };

        expect(await open(helio)).toEqual({ missed: 'Heliopolis', box: 'Heliopolis', checkin: false });
        reset();
        expect(await open(null)).toEqual({ missed: undefined, box: undefined, checkin: true });
    });

    it('an appointment that is there keeps its doctor when it is moved', async () => {
        const el = await mount(await page('Appointments/Index'), props());
        await click(el.querySelector('.ap'));
        await click(button(document.body, ui.en.ap_reschedule));
        expect([names(), box().querySelector('select').value]).toEqual([['Dr. Visiting', 'Dr. Ours'], '7']);
    });

    it('somebody who is not limited still chooses the branch and any doctor', async () => {
        const el = await mount(await page('Appointments/Index'), props({ branch_locked: false, doctors: doctors.map((d) => ({ ...d, bookable: true })) }));
        await click(button(el, ui.en.ap_book));
        expect(names()).toEqual(['Dr. Visiting', 'Dr. Ours']);
        expect(box().textContent).toContain(ui.en.ap_branch);
    });

    it('with nobody to book, the button is off', async () => {
        const el = await mount(await page('Appointments/Index'), props({ doctors: [doctors[0]] }));
        expect(button(el, ui.en.ap_book).disabled).toBe(true);
    });
});

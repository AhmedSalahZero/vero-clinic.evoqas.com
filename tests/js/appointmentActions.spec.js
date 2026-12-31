// @vitest-environment jsdom
// Vero Clinics — appointments behaviour tests (run: npm test)
// Location: tests/js/appointmentActions.spec.js
// The day calendar and the booking window: moving between days and weeks, clicking a slot, the live "is this time free?"
// check, free-time suggestions, cancelling, no-shows, the waiting list and re-booking.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Cal } = await import('@/Pages/Appointments/Index.vue');

const pat = { id: 7, code: 'P-10007', name: 'Salma Adel', name_ar: 'سلمى عادل', phone: '0100 123 4567', payer_type: 'cash', insurer_name: null };
const insured = { ...pat, id: 8, name: 'Omar Nabil', name_ar: 'عمر نبيل', payer_type: 'insurance', insurer_name: 'MedNet' };
const doc = (id, over = {}) => ({ id, name: `Dr. Doc ${id}`, name_ar: null, branch_id: null, is_active: true, specialty: 'Cardiology', specialty_ar: 'القلب', color: 'c2', slot_minutes: 20, windows: [['09:00', '17:00']], on_leave: false, works: true, ...over });
const days = ['2026-10-31', '2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'].map((date, k) => ({ date, dow: (6 + k) % 7 }));
const appt = (over = {}) => ({ id: 5, doctor_id: 1, date: '2026-11-02', time: '10:00', duration: 40, status: 'booked', notes: null, reminder: true, branch_id: 1, service_id: 3, service: { name: 'ECG', name_ar: 'رسم قلب' }, patient: pat, ...over });
const props = (over = {}) => ({
    date: '2026-11-02', today: '2026-11-02', view: 'day', week_days: days, doctors: [doc(1), doc(2, { windows: [['09:00', '13:00']] }), doc(3, { windows: [], on_leave: true, works: false })], hours: { from: 9, to: 17 }, week: null,
    appointments: [appt()], noshows: [], waiting: [], services: [{ id: 3, name: 'ECG', name_ar: 'رسم قلب', duration_minutes: 40 }, { id: 4, name: 'Consultation', name_ar: 'كشف', duration_minutes: 20 }],
    branch_list: [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }, { id: 2, name: 'Zayed', name_ar: 'زايد' }], current_branch: null, insurance_on: false, prefill: null, can_checkin: true, ...over });
const box = () => document.querySelector('.mdl');
const get = vi.fn();
const answer = (over = {}) => ({ data: { ok: true, problems: [], slots: ['09:00', '09:20', '09:40'], ...over } });
const cell = (el, doctorIndex, hour) => el.querySelectorAll('.cal .cl')[(hour - 9) * 3 + doctorIndex];
const time = () => box().querySelector('input[type=time]');
const sel = (label) => [...box().querySelectorAll('.fld')].find((f) => f.querySelector('label')?.textContent === label).querySelector('select,input');

beforeEach(() => {
    reset(); vi.useFakeTimers(); vi.setSystemTime(new Date('2026-11-02T11:00:00'));
    get.mockReset();
    get.mockImplementation(async (url) => (url === '/appointments/availability' ? answer() : { data: { patients: [pat, insured] } }));
    window.axios = { get };
});
afterEach(() => vi.useRealTimers());

describe('moving between days and weeks', () => {
    it('Next and Previous move one day; in the week view they move seven', async () => {
        const el = await mount(Cal, props());
        await click(el.querySelector('button[aria-label="' + ui.en.next + '"]'));
        expect(lastCall('/appointments').data).toEqual({ date: '2026-11-03' });
        await click(el.querySelector('button[aria-label="' + ui.en.previous + '"]'));
        expect(lastCall('/appointments').data).toEqual({ date: '2026-11-01' });
        reset();
        const week = await mount(Cal, props({ view: 'week' }));
        await click(week.querySelector('button[aria-label="' + ui.en.next + '"]'));
        expect(lastCall('/appointments').data).toEqual({ date: '2026-11-09', view: 'week' });
    });

    it('goes across a month end and a year end', async () => {
        const el = await mount(Cal, props({ date: '2026-11-30' }));
        await click(el.querySelector('button[aria-label="' + ui.en.next + '"]'));
        expect(lastCall('/appointments').data.date).toBe('2026-12-01');
        reset();
        const ny = await mount(Cal, props({ date: '2026-12-31' }));
        await click(ny.querySelector('button[aria-label="' + ui.en.next + '"]'));
        expect(lastCall('/appointments').data.date).toBe('2027-01-01');
    });

    it('the Today button shows only away from today, and returns to it', async () => {
        const here = await mount(Cal, props());
        expect(button(here, ui.en.ap_today)).toBeUndefined();
        reset();
        const away = await mount(Cal, props({ date: '2026-11-09' }));
        await click(button(away, ui.en.ap_today));
        expect(lastCall('/appointments').data.date).toBe('2026-11-02');
    });

    it('picking a date, and switching between Day and Week, keep the date', async () => {
        const el = await mount(Cal, props());
        const input = el.querySelector('input[type=date]');
        input.value = '2026-12-25'; input.dispatchEvent(new Event('change')); await tick();
        expect(lastCall('/appointments').data).toEqual({ date: '2026-12-25' });
        await click(button(el, ui.en.ap_view_week));
        expect(lastCall('/appointments').data).toEqual({ date: '2026-11-02', view: 'week' });
    });

    it('in the week view a day\'s count opens that day', async () => {
        const el = await mount(Cal, props({ view: 'week', appointments: [], week: { 1: { '2026-11-03': 12, '2026-11-04': 3 } } }));
        const cells = [...el.querySelectorAll('button.daycell')];
        expect(cells.filter((c) => c.classList.contains('warn')).length).toBe(1);   // more than 9 is busy
        await click(cells.find((c) => c.textContent === '12'));
        expect(lastCall('/appointments').data).toEqual({ date: '2026-11-03' });
    });
});

describe('clicking the calendar', () => {
    it('an empty working hour opens the booking window for that doctor at that hour', async () => {
        const el = await mount(Cal, props());
        await click(cell(el, 0, 14));
        expect(box()).not.toBeNull();
        expect(sel(ui.en.ap_doctor).value).toBe('1');
        expect(time().value).toBe('14:00');
    });

    it('an hour that starts mid-hour offers the real start: a 09:30 start opens at 09:30', async () => {
        const el = await mount(Cal, props({ doctors: [doc(1, { windows: [['09:30', '17:00']] })] }));
        await click(el.querySelectorAll('.cal .cl')[0]);
        expect(time().value).toBe('09:30');
    });

    it.each([
        ['a break in the middle of the hour', [['09:00', '13:20'], ['13:40', '17:00']], '13:00'],
        ['a break that starts with the hour', [['09:00', '13:00'], ['13:40', '17:00']], '13:40'],
        ['two breaks, the first with the hour', [['09:00', '13:00'], ['13:10', '13:20'], ['13:40', '17:00']], '13:10'],
    ])('the first free time of the hour is offered: %s', async (_, windows, first) => {
        const el = await mount(Cal, props({ doctors: [doc(1, { windows })], appointments: [] }));
        await click(el.querySelectorAll('.cal .cl')[4]);
        expect(time().value).toBe(first);
    });

    it('hours outside a doctor\'s day, and a doctor on leave, cannot be clicked', async () => {
        const el = await mount(Cal, props());
        expect(cell(el, 1, 15).classList.contains('off')).toBe(true);
        await click(cell(el, 1, 15));                                       // doctor 2 finishes at 13:00
        expect(box()).toBeNull();
        await click(cell(el, 2, 10));                                       // doctor 3 is on leave
        expect(box()).toBeNull();
    });

    it('the book button is off when there is no doctor', async () => {
        const el = await mount(Cal, props({ doctors: [] }));
        expect(button(el, ui.en.ap_book).disabled).toBe(true);
        expect(el.textContent).toContain(ui.en.ap_no_doctors);
    });

    it('clicking an appointment opens its details, not a new booking', async () => {
        const el = await mount(Cal, props());
        await click(el.querySelector('button.ap'));
        expect(box().textContent).toContain(ui.en.ap_details);
        expect(box().textContent).toContain('Salma Adel');
        expect(box().querySelector('form')).toBeNull();
    });

    it('arriving from "save and book" opens the booking window for that patient', async () => {
        await mount(Cal, props({ prefill: pat }));
        expect(box().textContent).toContain('Salma Adel');
    });
});

describe('an appointment\'s details', () => {
    const open = async (over = {}, extra = {}) => { const el = await mount(Cal, props({ appointments: [appt(over)], ...extra })); await click(el.querySelector('button.ap')); return el; };

    it('today\'s booked appointment can be checked in', async () => {
        await open();
        await click(button(box(), ui.en.ap_checkin));
        expect(lastCall('/queue/checkin').data).toEqual({ appointment_id: 5 });
    });

    it('another day\'s appointment cannot be checked in, and a role without check-in does not see the button', async () => {
        await open({ date: '2026-11-09' }, { date: '2026-11-09', today: '2026-11-02' });
        expect(button(box(), ui.en.ap_checkin)).toBeUndefined();
        reset();
        await open({}, { can_checkin: false });
        expect(button(box(), ui.en.ap_checkin)).toBeUndefined();
    });

    it('"mark as no-show" appears only once the appointment time has passed', async () => {
        await open({ time: '12:00' });                                      // now is 11:00
        expect(button(box(), ui.en.ap_mark_noshow)).toBeUndefined();
        reset();
        await open({ time: '10:00' });
        await click(button(box(), ui.en.ap_mark_noshow));
        expect(lastCall('/appointments/5/noshow')).toBeTruthy();
        await lastCall('/appointments/5/noshow').options.onSuccess(); await tick();      // the server answered: the window closes
        expect(box()).toBeNull();
    });

    it('cancelling asks for a reason box, can be backed out of, and sends the reason', async () => {
        await open();
        await click(button(box(), ui.en.ap_cancel_appt));
        expect(box().querySelector('.fld input')).not.toBeNull();
        await click(button(box(), ui.en.ap_keep));
        expect(box().querySelector('.fld input')).toBeNull();
        await click(button(box(), ui.en.ap_cancel_appt));
        await type(box().querySelector('.fld input'), 'Patient is travelling');
        await click(button(box(), ui.en.ap_confirm_cancel));
        expect(lastCall('/appointments/5/cancel').data).toEqual({ reason: 'Patient is travelling' });
        await lastCall('/appointments/5/cancel').options.onSuccess(); await tick();      // the server answered: the window closes
        expect(box()).toBeNull();
    });

    it('an arrived patient shows the note and a link to the queue, and no cancel button', async () => {
        await open({ status: 'arrived' });
        expect(box().textContent).toContain(ui.en.ap_arrived_note);
        expect(box().querySelector('a[href="/queue"]')).not.toBeNull();
        expect(button(box(), ui.en.ap_cancel_appt)).toBeUndefined();
    });

    it('Reschedule opens the booking window filled in with this appointment', async () => {
        await open();
        await click(button(box(), ui.en.ap_reschedule));
        expect(box().textContent).toContain(ui.en.ap_form_edit);
        expect(time().value).toBe('10:00');
        expect(sel(ui.en.ap_duration).value).toBe('40');
    });
});

describe('waiting list and no-shows', () => {
    it('adding to the waiting list needs a patient first, then sends the doctor (or "any doctor") and a note', async () => {
        const el = await mount(Cal, props());
        await click(button(el, ui.en.ap_waiting_add));
        expect(button(box(), ui.en.save).disabled).toBe(true);
        await type(box().querySelector('.sch input'), 'Sal'); await vi.advanceTimersByTimeAsync(300); await tick();
        await click(box().querySelector('[role=option] button'));
        expect(button(box(), ui.en.save).disabled).toBe(false);
        await type([...box().querySelectorAll('.fld')].find((f) => f.querySelector('label')?.textContent === ui.en.ap_waiting_note).querySelector('input'), 'Wants an earlier slot');
        await submit(box());
        expect(lastCall('/appointments/waiting').data).toEqual({ patient_id: 7, doctor_id: '', note: 'Wants an earlier slot' });
        await lastCall('/appointments/waiting').options.onSuccess(); await tick();       // the server answered: the window closes
        expect(box()).toBeNull();
    });

    it('Offer opens a booking for that waiting patient, and removing deletes the entry', async () => {
        const waiting = [{ id: 4, note: 'Earlier please', doctor_id: 2, doctor: { name: 'Dr. Doc 2', name_ar: null }, patient: { ...pat, id: 9, name: 'Hala Samir', name_ar: 'هالة' } }];
        const el = await mount(Cal, props({ waiting }));
        await click(el.querySelector('button[aria-label="' + ui.en.ap_waiting_remove + '"]'));
        expect(lastCall('/appointments/waiting/4').method).toBe('delete');
        await click(button(el, ui.en.ap_offer));
        expect(box().textContent).toContain('Hala Samir');
        expect(sel(ui.en.ap_doctor).value).toBe('2');
    });

    it('a no-show can be marked as called, or re-booked with the same patient and doctor', async () => {
        const noshows = [{ id: 9, time: '09:20', called: false, doctor_id: 2, doctor: { name: 'Dr. Doc 2', name_ar: null }, patient: pat }];
        const el = await mount(Cal, props({ noshows }));
        expect(el.querySelector('a[href="tel:0100 123 4567"]')).not.toBeNull();
        await click(button(el, ui.en.ap_mark_called));
        expect(lastCall('/appointments/9/called')).toBeTruthy();
        await click(button(el, ui.en.ap_rebook));
        expect(box().textContent).toContain('Salma Adel');
        expect(sel(ui.en.ap_doctor).value).toBe('2');
    });

    it('a called no-show shows "called" instead of the call buttons', async () => {
        const noshows = [{ id: 9, time: '09:20', called: true, doctor_id: 2, doctor: { name: 'Dr. Doc 2', name_ar: null }, patient: pat }];
        const el = await mount(Cal, props({ noshows }));
        expect(el.textContent).toContain(ui.en.ap_called);
        expect(button(el, ui.en.ap_mark_called)).toBeUndefined();
    });
});

describe('booking window: is this time free?', () => {
    const open = async (extra = {}) => { const el = await mount(Cal, props(extra)); await click(cell(el, 0, 10)); return el; };
    const settle = async () => { await vi.advanceTimersByTimeAsync(250); await tick(); await tick(); };
    const askedFor = () => get.mock.calls.filter((c) => c[0] === '/appointments/availability').map((c) => c[1].params);

    it('asks the server about the doctor, day, time and length — once, after a short pause', async () => {
        await open();
        expect(askedFor().length).toBe(0);
        await settle();
        expect(askedFor()).toEqual([{ doctor_id: 1, date: '2026-11-02', time: '10:00', duration: 20 }]);
    });

    it('says the time is free, and offers the free times as buttons; a click picks one', async () => {
        await open(); await settle();
        expect(box().textContent).toContain(ui.en.ap_free);
        const chips = [...box().querySelectorAll('.chips .chip')].map((c) => c.textContent);
        expect(chips).toEqual(['09:00', '09:20', '09:40']);
        await click([...box().querySelectorAll('.chips .chip')][2]);
        expect(time().value).toBe('09:40');
    });

    it('explains what is wrong when the time cannot be booked', async () => {
        get.mockImplementation(async () => answer({ ok: false, problems: [{ code: 'doctor_busy', message: 'The doctor already has a visit then.' }], slots: ['11:00'] }));
        await open(); await settle();
        expect(box().querySelector('.note').textContent).toContain('The doctor already has a visit then.');
        expect(box().textContent).not.toContain(ui.en.ap_free);
    });

    it('says so when there are no free times at all', async () => {
        get.mockImplementation(async () => answer({ ok: false, problems: [{ code: 'day_off', message: 'Day off' }], slots: [] }));
        await open(); await settle();
        expect(box().textContent).toContain(ui.en.ap_no_free);
    });

    it('with no time chosen yet, the first free time is filled in', async () => {
        const el = await mount(Cal, props());
        await click(button(el, ui.en.ap_book));
        expect(time().value).toBe('');
        await settle();
        expect(time().value).toBe('09:00');
    });

    it('an answer that arrives late never replaces a newer one', async () => {
        let slow;
        get.mockImplementationOnce(() => new Promise((r) => { slow = () => r(answer({ ok: false, problems: [{ code: 'x', message: 'OLD ANSWER' }], slots: [] })); }));
        await open();
        await vi.advanceTimersByTimeAsync(250);                                // first question sent, no answer yet
        await type(time(), '10:20');
        await settle();                                                        // second question, answered
        slow(); await tick(); await tick();
        expect(box().textContent).not.toContain('OLD ANSWER');
        expect(box().textContent).toContain(ui.en.ap_free);
    });
});

describe('booking window: choices that follow each other', () => {
    const open = async (extra = {}) => { const el = await mount(Cal, props(extra)); await click(cell(el, 0, 10)); return el; };

    it('a service brings its usual length', async () => {
        await open();
        await pick(sel(ui.en.ap_service), '3');
        expect(sel(ui.en.ap_duration).value).toBe('40');
        await pick(sel(ui.en.ap_service), '4');
        expect(sel(ui.en.ap_duration).value).toBe('20');
    });

    it('a doctor who belongs to one branch moves the booking to that branch', async () => {
        const doctors = [doc(1), doc(2, { branch_id: 2 })];
        const el = await mount(Cal, props({ doctors }));
        await click(cell(el, 0, 10));
        await pick(sel(ui.en.ap_doctor), '2');
        expect(sel(ui.en.ap_branch).value).toBe('2');
    });

    it('the length list is in order and always includes an unusual length already in use', async () => {
        const odd = await mount(Cal, props({ appointments: [appt({ duration: 25 })] }));
        await click(odd.querySelector('button.ap'));
        await click(button(box(), ui.en.ap_reschedule));
        const lengths = [...sel(ui.en.ap_duration).options].map((o) => Number(o.value));
        expect(lengths).toContain(25);
        expect(lengths).toEqual([...lengths].sort((x, y) => x - y));
        expect(lengths.indexOf(25)).toBe(lengths.indexOf(20) + 1);
    });

    it('an insured patient brings the insurance reminder when insurance is on, and a cash patient does not', async () => {
        await mount(Cal, props({ insurance_on: true, prefill: insured }));
        expect(box().textContent).toContain(ui.en.ap_insurance_note);
        reset();
        await mount(Cal, props({ insurance_on: true, prefill: pat }));
        expect(box().textContent).not.toContain(ui.en.ap_insurance_note);
        reset();
        await mount(Cal, props({ insurance_on: false, prefill: insured }));
        expect(box().textContent).not.toContain(ui.en.ap_insurance_note);
    });
});

describe('booking window: saving', () => {
    it('Book stays off until there is a patient and a time', async () => {
        const el = await mount(Cal, props());
        await click(cell(el, 0, 10));
        const book = button(box(), ui.en.ap_book_btn);
        expect(book.disabled).toBe(true);                                   // the time is set, but no patient
        await type(box().querySelector('.sch input'), 'Sal'); await vi.advanceTimersByTimeAsync(300); await tick();
        await click(box().querySelector('[role=option] button'));
        expect(button(box(), ui.en.ap_book_btn).disabled).toBe(false);
        await type(time(), '');
        expect(button(box(), ui.en.ap_book_btn).disabled).toBe(true);
    });

    it('a new booking is sent with POST with everything chosen; the window closes after the server accepts', async () => {
        await mount(Cal, props({ prefill: pat }));
        await type(time(), '10:20');
        await pick(sel(ui.en.ap_service), '3');
        await type(box().querySelector('textarea'), 'First visit');
        await click(box().querySelector('span.sw'));                         // reminder off
        await submit(box());
        expect(lastCall('/appointments').method).toBe('post');
        expect(lastCall('/appointments').data).toMatchObject({ patient_id: 7, doctor_id: 1, time: '10:20', date: '2026-11-02', duration_minutes: 40, service_id: 3, notes: 'First visit', reminder: false });
        expect(box()).not.toBeNull();
        lastCall('/appointments').options.onSuccess(); await tick();
        expect(box()).toBeNull();
    });

    it('changing an appointment uses PATCH to its own address, cannot swap the patient, and ignores itself in the free check', async () => {
        const el = await mount(Cal, props());
        await click(el.querySelector('button.ap'));
        await click(button(box(), ui.en.ap_reschedule));
        expect(box().querySelector('.sch input')).toBeNull();                // the patient is fixed
        await type(time(), '10:40');
        await vi.advanceTimersByTimeAsync(250); await tick();
        expect(get.mock.calls.at(-1)[1].params.except).toBe(5);
        await submit(box());
        expect(lastCall('/appointments/5').method).toBe('patch');
        expect(lastCall('/appointments/5').data).toMatchObject({ time: '10:40', patient_id: 7 });
    });

    it('an offer from the waiting list carries the waiting entry\'s number', async () => {
        const waiting = [{ id: 4, note: null, doctor_id: 1, doctor: { name: 'Dr. Doc 1', name_ar: null }, patient: pat }];
        const el = await mount(Cal, props({ waiting }));
        await click(button(el, ui.en.ap_offer));
        await type(time(), '10:00');
        await submit(box());
        expect(lastCall('/appointments').data.waiting_id).toBe(4);
    });
});

describe('Arabic', () => {
    it('shows the date and times in Western digits', async () => {
        ctx.locale = 'ar';
        const el = await mount(Cal, props());
        expect(el.querySelector('.hd + .hd, .cal').textContent).not.toMatch(/[٠-٩]/);
        expect(el.querySelector('.cal .tm').textContent).toBe('09:00');
        expect(el.querySelector('button.ap').textContent).toContain('10:00');
    });
});

describe('short appointments and short breaks', () => {
    const px = (el, k) => parseFloat(el.style[k]);
    const one = (id, time, duration, over = {}) => appt({ id, time, duration, ...over });

    it('ten-minute cards do not cover each other, and an ordinary day keeps its size', async () => {
        const el = await mount(Cal, props({ appointments: [one(1, '10:00', 10), one(2, '10:10', 10), one(3, '10:20', 10)] }));
        const cards = [...el.querySelectorAll('button.ap')];
        for (let k = 1; k < 3; k++) expect(px(cards[k - 1], 'top') + px(cards[k - 1], 'height')).toBeLessThanOrEqual(px(cards[k], 'top'));
        expect(px(cards[0], 'paddingBlock')).toBe(0);                     // or the letters are cut
        expect([...new Set([...el.querySelectorAll('.cal .cl, .cal .tm')].map((c) => c.style.height))]).toEqual(['150px']);
        reset();
        const usual = await mount(Cal, props({ appointments: [one(1, '10:00', 20), one(2, '10:20', 20), one(3, '10:10', 20, { doctor_id: 2 })] }));
        expect(usual.querySelector('.cal .cl').style.height).toBe('64px');
    });

    it('a no-show does not make the day longer', async () => {
        const el = await mount(Cal, props({ appointments: [one(1, '10:00', 10, { status: 'noshow' }), one(2, '10:10', 10), one(3, '10:30', 10)] }));
        expect(el.querySelector('.cal .cl').style.height).toBe('64px');
        expect(el.querySelectorAll('button.ap').length).toBe(3);
    });

    it('the break inside an hour is hatched, and a click there opens after it', async () => {
        const el = await mount(Cal, props({ appointments: [], doctors: [doc(1, { windows: [['09:30', '13:00'], ['13:40', '17:00']] }), doc(2), doc(3)] }));
        const strips = (h) => [...cell(el, 0, h).querySelectorAll('.gap')].map((g) => [px(g, 'top'), Math.round(px(g, 'height'))]);
        expect(strips(9)).toEqual([[0, 32]]);
        expect(strips(13)).toEqual([[0, 43]]);
        expect(strips(10)).toEqual([]);
        await click(cell(el, 0, 13));
        expect(time().value).toBe('13:40');
    });
});

describe('what was switched off or has already started', () => {
    const change = async (el) => { await click(el.querySelector('button.ap')); await click(button(document.body, ui.en.ap_reschedule)); };
    const options = (label) => [...sel(label).options].map((o) => o.textContent.trim());

    it('the service and the branch of the appointment stay in the window, marked', async () => {
        const el = await mount(Cal, props({ services: [{ id: 4, name: 'Consultation', name_ar: 'كشف', duration_minutes: 20 }], branch_list: [{ id: 2, name: 'Zayed', name_ar: 'زايد' }], appointments: [appt({ branch: { name: 'Maadi', name_ar: 'المعادي' } })] }));
        await change(el);
        expect(options(ui.en.ap_service)).toContain(`ECG · ${ui.en.sv_inactive}`);
        expect(options(ui.en.ap_branch)).toContain(`Maadi · ${ui.en.inactive}`);
        expect([sel(ui.en.ap_service).value, sel(ui.en.ap_branch).value]).toEqual(['3', '1']);
    });

    it('a new booking does not offer them, and the server says why under the field', async () => {
        ctx.page = { get errors() { return { service_id: 'Not offered any more', branch_id: 'Not active' }; } };   // a new answer each time: a window does not repeat what was refused before it
        const el = await mount(Cal, props({ branch_list: [{ id: 2, name: 'Zayed', name_ar: 'زايد' }] }));
        await click(button(el, ui.en.ap_book));
        expect(options(ui.en.ap_branch)).toEqual(['Zayed']);
        expect(box().textContent).toContain('Not offered any more');
        expect(box().textContent).toContain('Not active');
    });

    it('a note can be written after the hour has started; another hour is checked again', async () => {
        get.mockImplementation(async () => answer({ ok: false, problems: [{ code: 'past', message: 'gone by' }], slots: [] }));
        const el = await mount(Cal, props());
        await change(el); await vi.advanceTimersByTimeAsync(1000); await tick();
        expect(box().textContent).not.toContain('gone by');
        await type(time(), '10:30'); await vi.advanceTimersByTimeAsync(1000); await tick();
        expect(box().textContent).toContain('gone by');
    });

    it('offering a slot with a doctor who was switched off leaves the doctor empty', async () => {
        const el = await mount(Cal, props({ waiting: [{ id: 4, note: null, doctor_id: 9, doctor: { id: 9, name: 'Gone', name_ar: null, branch_id: null, bookable: false }, patient: pat }] }));
        await click(button(el, ui.en.ap_offer));
        expect(sel(ui.en.ap_doctor).value).toBe('');
    });
});

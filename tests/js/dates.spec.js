// @vitest-environment jsdom
// Vero Clinics — dates and subscription renewal tests (run: npm test)
// Location: tests/js/dates.spec.js
// Two traps these tests close for good:
//  1) "today" on a form must be the clinic's day. At 00:30 on 1 November in Cairo it is 1 November — not 31 October.
//     (That matters for accounting: a payment at 00:30 on the 1st must not fall into the month before, which may be closed.)
//  2) adding months must not spill over: 31 January + 1 month is 28 February, not 3 March.
process.env.TZ = 'Africa/Cairo';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, lastCall, mount, reset, submit, ui } from './helpers.js';
import { addMonths, parseDate, toDateString, today } from '@/lib/format';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const at = (isoUtc) => { vi.useFakeTimers(); vi.setSystemTime(new Date(isoUtc)); };
beforeEach(reset);
afterEach(() => vi.useRealTimers());

describe('the time zone of these tests', () => {
    it('is Cairo, two hours ahead of UTC in winter', () => {
        expect(new Date('2026-11-02T10:00:00Z').getHours()).toBe(12);
    });
});

describe('today()', () => {
    it('is the clinic\'s day at 00:30 in Cairo, even though UTC is still the day before', () => {
        at('2026-10-31T22:30:00Z');                                          // = 00:30 on 1 November in Cairo
        expect(today()).toBe('2026-11-01');
        expect(new Date().toISOString().slice(0, 10)).toBe('2026-10-31');     // what the screens used to use
    });

    it('is the same day at midday', () => {
        at('2026-11-02T10:00:00Z');
        expect(today()).toBe('2026-11-02');
    });

    it('is still the old day at 23:30', () => {
        at('2026-11-01T21:30:00Z');                                          // = 23:30 on 1 November in Cairo
        expect(today()).toBe('2026-11-01');
    });
});

describe('toDateString and parseDate', () => {
    it('round-trip a plain date in any time zone', () => {
        for (const d of ['2026-01-01', '2026-02-28', '2026-12-31', '2028-02-29']) expect(toDateString(parseDate(d))).toBe(d);
    });

    it('read the date part of a longer ISO text without shifting the day', () => {
        expect(toDateString(parseDate('2026-11-02T00:00:00.000000Z'))).toBe('2026-11-02');
    });

    it('pad single digits', () => {
        expect(toDateString(new Date(2026, 2, 5))).toBe('2026-03-05');
    });
});

describe('addMonths', () => {
    const add = (from, n) => toDateString(addMonths(parseDate(from), n));
    it('moves a normal date by whole months', () => {
        expect(add('2026-11-02', 1)).toBe('2026-12-02');
        expect(add('2026-11-02', 3)).toBe('2027-02-02');
        expect(add('2026-11-02', 12)).toBe('2027-11-02');
    });

    it('stops at the last day of a shorter month', () => {
        expect(add('2026-01-31', 1)).toBe('2026-02-28');
        expect(add('2028-01-31', 1)).toBe('2028-02-29');                     // a leap year
        expect(add('2026-08-31', 6)).toBe('2027-02-28');
        expect(add('2026-03-31', 1)).toBe('2026-04-30');
        expect(add('2026-05-31', 1)).toBe('2026-06-30');
    });

    it('crosses the year end', () => {
        expect(add('2026-12-15', 1)).toBe('2027-01-15');
        expect(add('2026-12-31', 2)).toBe('2027-02-28');
    });
});

describe('forms that start with today\'s date', () => {
    it('a claim payment recorded just after midnight on the 1st is dated the 1st', async () => {
        at('2026-10-31T22:30:00Z');
        const { default: Claim } = await import('@/Pages/Claims/Show.vue');
        const patient = { code: 'P-1', name: 'Salma Adel', name_ar: 'سلمى' };
        const claim = { id: 1, number: 'CL-1', status: 'approved', reference: null, submitted_on: '2026-10-20', responded_on: '2026-10-25', claimed: 912, approved: 912, paid: 0, withheld: 0, written_off: 0, payable: 912, rejected_left: 0, insurer: { id: 1, name: 'MedNet', name_ar: 'ميدنت', credit_terms_days: 30 } };
        const el = await mount(Claim, { claim, lines: [], payments: [], writeoffs: [], entries: [], pay_default: { gross: 912, withheld: 8 }, can: { pay: true }, methods: ['transfer'], currency: 'EGP' });
        await click(button(el, ui.en.cl_pay));
        expect(document.querySelector('.mdl input[type=date]').value).toBe('2026-11-01');
        await submit(document.querySelector('.mdl'));
        expect(lastCall('/claims/1/pay').data.received_on).toBe('2026-11-01');
    });

    it('a package session recorded just after midnight on the 1st is dated the 1st', async () => {
        at('2026-10-31T22:30:00Z');
        const { default: Packages } = await import('@/Pages/Packages/Index.vue');
        const sold = { id: 9, number: 'PK-1', name: 'Laser', name_ar: 'ليزر', status: 'active', patient: { id: 3, code: 'P-1', name: 'Salma', name_ar: 'سلمى', phone: '1' }, sessions: 6, used: 1, remaining: 5, can_session: true, price: 4500, unearned: 3750, expires_on: null };
        const paged = { data: [sold], links: [], from: 1, to: 1, total: 1, current_page: 1, last_page: 1, per_page: 25, prev_page_url: null, next_page_url: null };
        const el = await mount(Packages, { packages: paged, filters: { q: '', status: '' }, tab: 'sold', counts: { all: 1, active: 1, partial: 0, completed: 0, expired: 0, cancelled: 0 }, tiles: { active: 1, sessions: 5, unearned: 3750 }, templates: [], services: [], doctors: [], can_manage: true, need_payment: false, currency: 'EGP' });
        await click(button(el, ui.en.pk_record));
        expect(document.querySelector('.mdl input[type=date]').value).toBe('2026-11-01');
    });
});

describe('subscription renewal screen', () => {
    const rows = (over = {}) => [{ id: 1, name: 'Vero', name_ar: 'فيرو', currency: 'EGP', users: 12, max_users: 40, price_per_user: 150, monthly_total: 6000, ends_at: '2026-12-01', days_left: 30, lapsed: false, expiring: false, is_active: true, history: [], ...over }];
    const open = async (row) => {
        const { default: Subs } = await import('@/Pages/Platform/Subscriptions.vue');
        const el = await mount(Subs, { rows: [row], tiles: { orgs: 1, active: 1, expiring: 0, lapsed: 0, mrr: 6000 }, warn_days: 7 });
        await click(button(el, ui.en.renew_subscription));
        return el;
    };
    const end = () => document.querySelector('.mdl input[type=date]');
    const plus = (n) => click(button(document.body, ui.en.plus_months.replace(':n', n)));

    it('extends from the current end date while it is still ahead', async () => {
        at('2026-11-02T10:00:00Z');
        await open(rows()[0]);
        expect(end().value).toBe('2026-12-01');
        await plus(1); expect(end().value).toBe('2027-01-01');
        await plus(12); expect(end().value).toBe('2027-12-01');
    });

    it('counts from today when the subscription has already lapsed', async () => {
        at('2026-11-02T10:00:00Z');
        await open(rows({ ends_at: '2026-09-15', lapsed: true })[0]);
        await plus(3);
        expect(end().value).toBe('2027-02-02');
    });

    it('a month-end date does not spill over: ending 31 January, +1 month is 28 February', async () => {
        at('2026-11-02T10:00:00Z');
        await open(rows({ ends_at: '2027-01-31' })[0]);
        await plus(1);
        expect(end().value).toBe('2027-02-28');
    });

    it('sends the new terms to the organization\'s own address', async () => {
        at('2026-11-02T10:00:00Z');
        await open(rows()[0]);
        await plus(1);
        await submit(document.querySelector('.mdl'));
        expect(lastCall('/platform/subscriptions/1').method).toBe('patch');
        expect(lastCall('/platform/subscriptions/1').data).toMatchObject({ max_users: 40, price_per_user: 150, subscription_ends_at: '2027-01-01' });
    });
});

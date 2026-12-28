// @vitest-environment jsdom
// Vero Clinics — new / edit organization form behaviour tests (run: npm test)
// Location: tests/js/organizationForm.spec.js
// The platform owner's page for a customer: live monthly total (checked against tests/Fixtures/subscription_cases.json,
// the same answer sheet the server uses), module switches that depend on each other, presets, and the end-date shortcuts.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { button, click, ctx, lastCall, mount, reset, submit, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Form } = await import('@/Pages/Platform/OrganizationCreate.vue');
const sheet = JSON.parse(readFileSync('tests/Fixtures/subscription_cases.json', 'utf8'));

const features = [
    { key: 'lab', icon: 'flask', en: 'Laboratory', ar: 'المعمل', desc_en: '', desc_ar: '' }, { key: 'inventory', icon: 'box', en: 'Inventory', ar: 'المخزون', desc_en: '', desc_ar: '' },
    { key: 'dispense', icon: 'pill', en: 'Dispensing', ar: 'الصرف', desc_en: '', desc_ar: '' }, { key: 'vat', icon: 'cash', en: 'VAT', ar: 'الضريبة', desc_en: '', desc_ar: '' },
];
const presets = { dental: { name: 'Smile Dental', name_ar: 'سمايل', features: { lab: false, inventory: true, dispense: false, vat: true } }, general: { name: 'City Clinic', name_ar: 'سيتي', features: { lab: true, inventory: false, dispense: false, vat: false } } };
const props = (over = {}) => ({ features, presets, default_end: '2026-12-01', needs_password: true, ...over });
const field = (el, label) => [...el.querySelectorAll('.fld')].find((f) => f.querySelector('label')?.textContent.startsWith(label)).querySelector('input,select');
const total = (el) => el.querySelector('.sumtotal .big').childNodes[0].textContent;
const switchFor = (el, name) => el.querySelector(`button.sw[aria-label="${name}"]`);
const on = (el, name) => switchFor(el, name).getAttribute('aria-checked') === 'true';

beforeEach(reset);
afterEach(() => vi.useRealTimers());

describe('the monthly total', () => {
    for (const c of sheet.totals) {
        it(`${c.users} users at ${c.price} = ${c.total}`, async () => {
            const el = await mount(Form, props());
            await type(field(el, ui.en.users_bought), String(c.users));
            await type(field(el, ui.en.price_per_user), String(c.price));
            expect(total(el)).toBe(new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 }).format(c.total));
        });
    }

    it('starts at 5 users and no price, so the total is 0 until a price is typed', async () => {
        const el = await mount(Form, props());
        expect(field(el, ui.en.users_bought).value).toBe('5');
        expect(total(el)).toBe('0');
    });

    it('treats an empty or nonsense field as 0, never "NaN"', async () => {
        const el = await mount(Form, props());
        await type(field(el, ui.en.price_per_user), '100'); await type(field(el, ui.en.users_bought), '');
        expect(total(el)).toBe('0');
        expect(el.textContent).not.toContain('NaN');
    });
});

describe('modules', () => {
    it('a new organization starts with every module on', async () => {
        const el = await mount(Form, props());
        for (const f of features) expect(on(el, f.en), f.key).toBe(true);
    });

    it('switching Dispensing on switches Inventory on too (it needs stock)', async () => {
        const el = await mount(Form, props());
        await click(button(el, ui.en.clear_all));
        await click(switchFor(el, 'Dispensing'));
        expect(on(el, 'Dispensing')).toBe(true);
        expect(on(el, 'Inventory')).toBe(true);
    });

    it('switching Inventory off switches Dispensing off too', async () => {
        const el = await mount(Form, props());
        await click(switchFor(el, 'Inventory'));
        expect(on(el, 'Inventory')).toBe(false);
        expect(on(el, 'Dispensing')).toBe(false);
    });

    it('"select all" and "clear all" act on every module', async () => {
        const el = await mount(Form, props());
        await click(button(el, ui.en.clear_all));
        for (const f of features) expect(on(el, f.en)).toBe(false);
        await click(button(el, ui.en.select_all));
        for (const f of features) expect(on(el, f.en)).toBe(true);
    });

    it('a preset fills the name and sets the modules', async () => {
        const el = await mount(Form, props());
        await click(button(el, 'Smile Dental'));
        expect(field(el, ui.en.name_en).value).toBe('Smile Dental');
        expect(on(el, 'Laboratory')).toBe(false);
        expect(on(el, 'Inventory')).toBe(true);
        expect(on(el, 'VAT')).toBe(true);
    });
});

describe('the end date shortcuts', () => {
    const today = (iso) => { vi.useFakeTimers(); vi.setSystemTime(new Date(`${iso}T09:00:00`)); };

    it('+1, +3, +6 and +12 months are counted from today for a new organization', async () => {
        today('2026-11-02');
        const el = await mount(Form, props());
        const end = field(el, ui.en.subscription_ends);
        for (const [n, expected] of [[1, '2026-12-02'], [3, '2027-02-02'], [6, '2027-05-02'], [12, '2027-11-02']]) {
            await click(button(el, ui.en.plus_months.replace(':n', n)));
            expect(end.value, `+${n}`).toBe(expected);
        }
    });

    it('opens with the default end date the server suggested', async () => {
        const el = await mount(Form, props());
        expect(field(el, ui.en.subscription_ends).value).toBe('2026-12-01');
    });

    it('when editing, a future end date is extended from where it ends, not from today', async () => {
        today('2026-11-02');
        const company = { id: 4, name: 'Smile', name_ar: 'سمايل', currency: 'EGP', clinic_type: 'dental', features: { lab: true, inventory: true, dispense: false, vat: true }, max_users: 5, price_per_user: 150, subscription_ends_at: '2027-03-15' };
        const el = await mount(Form, props({ company, admin: { name: 'Mona', email: 'm@x.test' }, active_users: 2 }));
        await click(button(el, ui.en.plus_months.replace(':n', 1)));
        expect(field(el, ui.en.subscription_ends).value).toBe('2027-04-15');
    });

    it('when editing, an end date already in the past is extended from today', async () => {
        today('2026-11-02');
        const company = { id: 4, name: 'Smile', name_ar: 'سمايل', currency: 'EGP', clinic_type: 'dental', features: { lab: true }, max_users: 5, price_per_user: 150, subscription_ends_at: '2026-09-01' };
        const el = await mount(Form, props({ company, admin: null }));
        await click(button(el, ui.en.plus_months.replace(':n', 1)));
        expect(field(el, ui.en.subscription_ends).value).toBe('2026-12-02');
    });

    it('a month-end date never jumps into the month after: 31 January + 1 month is 28 February', async () => {
        today('2026-01-31');
        const el = await mount(Form, props());
        await click(button(el, ui.en.plus_months.replace(':n', 1)));
        expect(field(el, ui.en.subscription_ends).value).toBe('2026-02-28');
    });

    it('31 August + 6 months is 28 February (the next February has no 31st)', async () => {
        today('2026-08-31');
        const el = await mount(Form, props());
        await click(button(el, ui.en.plus_months.replace(':n', 6)));
        expect(field(el, ui.en.subscription_ends).value).toBe('2027-02-28');
    });
});

describe('saving', () => {
    it('a new organization is created with POST, with the modules, users, price, end date and admin account', async () => {
        const el = await mount(Form, props());
        await type(field(el, ui.en.name_en), 'Nile Clinic');
        await type(field(el, ui.en.price_per_user), '120');
        await submit(el.querySelector('form'));
        const call = lastCall('/platform/organizations');
        expect(call.method).toBe('post');
        expect(call.data).toMatchObject({ name: 'Nile Clinic', max_users: 5, price_per_user: 120, subscription_ends_at: '2026-12-01', currency: 'EGP' });
        expect(call.data.features).toEqual({ lab: true, inventory: true, dispense: true, vat: true });
    });

    it('an existing organization is saved with PATCH to its own address and keeps its values', async () => {
        const company = { id: 4, name: 'Smile', name_ar: 'سمايل', currency: 'EGP', clinic_type: 'dental', features: { lab: false, inventory: true, dispense: false, vat: true }, max_users: 8, price_per_user: 99.5, subscription_ends_at: '2027-03-15' };
        const el = await mount(Form, props({ company, admin: { name: 'Mona', email: 'm@x.test' }, active_users: 3 }));
        expect(total(el)).toBe('796');                                       // 8 x 99.5
        await submit(el.querySelector('form'));
        expect(lastCall('/platform/organizations/4').method).toBe('patch');
        expect(lastCall('/platform/organizations/4').data).toMatchObject({ max_users: 8, price_per_user: 99.5, owner_email: 'm@x.test' });
    });

    it('cannot lower the users below the number already active', async () => {
        const company = { id: 4, name: 'Smile', name_ar: 'سمايل', currency: 'EGP', clinic_type: 'dental', features: {}, max_users: 8, price_per_user: 99.5, subscription_ends_at: '2027-03-15' };
        const el = await mount(Form, props({ company, admin: null, active_users: 6 }));
        expect(field(el, ui.en.users_bought).min).toBe('6');
    });
});

describe('Arabic', () => {
    it('shows the total in Western digits', async () => {
        ctx.locale = 'ar';
        const el = await mount(Form, props());
        await type(field(el, ui.ar.users_bought), '10'); await type(field(el, ui.ar.price_per_user), '150');
        expect(total(el)).toBe('1,500');
    });
});

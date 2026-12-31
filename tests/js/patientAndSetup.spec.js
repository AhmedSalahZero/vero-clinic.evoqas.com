// @vitest-environment jsdom
// Vero Clinics — patient form, settings and set-up wizard behaviour tests (run: npm test)
// Location: tests/js/patientAndSetup.spec.js
// The patient form's live duplicate check; the settings tabs (currencies typed as "USD, EUR", branches); and the
// three-step set-up wizard with its module switches.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: PatientForm } = await import('@/Pages/Patients/Form.vue');
const { default: Settings } = await import('@/Pages/Settings/Index.vue');
const { default: Wizard } = await import('@/Pages/Setup/Wizard.vue');

const get = vi.fn();
beforeEach(() => { reset(); vi.useFakeTimers(); get.mockReset(); get.mockResolvedValue({ data: { matches: [] } }); window.axios = { get }; });
afterEach(() => vi.useRealTimers());

describe('patient form: duplicate check', () => {
    const props = (over = {}) => ({ patient: null, can_clinical: true, insurance_on: true, insurers: [{ id: 1, name: 'MedNet', name_ar: 'ميدنت', type: 'insurance' }], can_manage_insurers: true, sources: ['walkin', 'referral'], blood_groups: ['A+', 'O+'], after_actions: { book: true, checkin: true }, ...over });
    const field = (el, label) => [...el.querySelectorAll('.fld')].find((f) => f.querySelector('label')?.textContent.startsWith(label)).querySelector('input,select,textarea');
    const settle = async () => { await vi.advanceTimersByTimeAsync(500); await tick(); await tick(); };
    const asked = () => get.mock.calls.filter((c) => c[0] === '/patients/check-duplicate').map((c) => c[1].params);

    it('asks nothing for a short phone, short name or short ID', async () => {
        const el = await mount(PatientForm, props());
        await type(field(el, ui.en.pt_l_mobile), '010012'); await type(field(el, ui.en.pt_l_name_en), 'Sal');
        await settle();
        expect(asked().length).toBe(0);
        expect(el.textContent).toContain(ui.en.pt_dup_wait);
    });

    it('asks once, after a pause, when the phone has seven digits (spaces and dashes do not count)', async () => {
        const el = await mount(PatientForm, props());
        await type(field(el, ui.en.pt_l_mobile), '0100'); await vi.advanceTimersByTimeAsync(200);
        await type(field(el, ui.en.pt_l_mobile), '0100-123-4'); await vi.advanceTimersByTimeAsync(200);
        expect(asked().length).toBe(0);
        await settle();
        expect(asked().length).toBe(1);
        expect(asked()[0]).toMatchObject({ phone: '0100-123-4', exclude: undefined });
    });

    it('a name of four letters, or an ID of five digits, is enough to check', async () => {
        const el = await mount(PatientForm, props());
        await type(field(el, ui.en.pt_l_name_en), 'Salma'); await settle();
        expect(asked().length).toBe(1);
        reset(); get.mockClear();
        const el2 = await mount(PatientForm, props());
        await type(field(el2, ui.en.pt_l_nid), '29901'); await settle();
        expect(asked().length).toBe(1);
    });

    it('lists the possible duplicates with the reason and a link, or says none were found', async () => {
        get.mockResolvedValue({ data: { matches: [{ id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', phone: '0100 123 4567', reason: 'phone', url: '/patients/3' }] } });
        const el = await mount(PatientForm, props());
        await type(field(el, ui.en.pt_l_mobile), '01001234567'); await settle();
        expect(el.textContent).toContain(ui.en.pt_dup_possible);
        expect(el.textContent).toContain(ui.en.pt_dup_phone);
        expect(el.querySelector('a[href="/patients/3"]')).not.toBeNull();
        get.mockResolvedValue({ data: { matches: [] } });
        await type(field(el, ui.en.pt_l_mobile), '01009998888'); await settle();
        expect(el.textContent).toContain(ui.en.pt_dup_none);
    });

    it('going back under the minimum clears the list again', async () => {
        get.mockResolvedValue({ data: { matches: [{ id: 3, code: 'P-1', name: 'Salma', name_ar: null, phone: '1', reason: 'name', url: '/patients/3' }] } });
        const el = await mount(PatientForm, props());
        await type(field(el, ui.en.pt_l_name_en), 'Salma'); await settle();
        expect(el.textContent).toContain(ui.en.pt_dup_possible);
        await type(field(el, ui.en.pt_l_name_en), 'Sal'); await settle();
        expect(el.textContent).not.toContain(ui.en.pt_dup_possible);
        expect(el.textContent).toContain(ui.en.pt_dup_wait);
    });

    it('a failed check never blocks saving the patient', async () => {
        get.mockRejectedValue(new Error('offline'));
        const el = await mount(PatientForm, props());
        await type(field(el, ui.en.pt_l_mobile), '01001234567'); await settle();
        await submit(el.querySelector('form'));
        expect(lastCall('/patients').method).toBe('post');
    });

    it('an answer that arrives late never replaces a newer one', async () => {
        let slow;
        get.mockImplementationOnce(() => new Promise((r) => { slow = () => r({ data: { matches: [{ id: 1, code: 'P-1', name: 'OLD MATCH', name_ar: null, phone: '1', reason: 'phone', url: '/patients/1' }] } }); }));
        const el = await mount(PatientForm, props());
        await type(field(el, ui.en.pt_l_mobile), '01001234567'); await settle();
        get.mockResolvedValue({ data: { matches: [] } });
        await type(field(el, ui.en.pt_l_mobile), '01009998888'); await settle();
        slow(); await tick(); await tick();
        expect(el.textContent).not.toContain('OLD MATCH');
    });

    it('when editing, the patient is checked at once and never matched against themselves', async () => {
        await mount(PatientForm, props({ patient: { id: 3, name: 'Salma Adel', name_ar: null, gender: 'F', phone: '01001234567', payer_type: 'cash' } }));
        await tick(); await tick();
        expect(asked()[0]).toMatchObject({ phone: '01001234567', exclude: 3 });
    });
});

describe('patient form: what is chosen and what is changed', () => {
    const file = { id: 3, name: 'Salma Adel', name_ar: null, gender: 'F', phone: '0100 123 4567', payer_type: 'cash', blood_group: 'A-', allergies: 'Penicillin', no_known_allergies: false, address: 'Dokki' };
    const props = (over = {}) => ({ patient: null, can_clinical: true, insurance_on: true, insurers: [{ id: 1, name: 'MedNet', type: 'insurance' }, { id: 2, name: 'Nile Engineering', type: 'corporate' }], can_manage_insurers: true, sources: [], blood_groups: ['A+', 'A-'], after_actions: {}, ...over });
    const box = (el, label) => [...el.querySelectorAll('.fld')].find((f) => f.textContent.includes(label)).querySelector('input, select');
    const none = (el) => el.querySelector('[data-no-allergy] .cb');
    beforeEach(() => { reset(); window.axios = { get: vi.fn().mockResolvedValue({ data: { matches: [] } }) }; });

    it('the gender is chosen, never taken as male', async () => {
        const el = await mount(PatientForm, props());
        await submit(el.querySelector('form'));
        expect(lastCall('/patients').data.gender).toBe('');
        await pick(box(el, ui.en.pt_l_gender), 'F');
        await submit(el.querySelector('form'));
        expect(lastCall('/patients').data.gender).toBe('F');
    });

    it('the list of companies follows the kind that pays', async () => {
        const el = await mount(PatientForm, props());
        const offered = () => [...box(el, ui.en.pt_l_insurer).options].slice(1).map((o) => o.textContent);
        await click(button(el, ui.en.pt_pay_insurance));
        expect(offered()).toEqual(['MedNet']);
        await pick(box(el, ui.en.pt_l_insurer), '1');
        await click(button(el, ui.en.pt_pay_corporate));
        expect(offered()).toEqual(['Nile Engineering']);
        await submit(el.querySelector('form'));
        expect(lastCall('/patients').data).toMatchObject({ payer_type: 'corporate', insurer_id: '' });

        const only = await mount(PatientForm, props({ insurers: [{ id: 1, name: 'MedNet', type: 'insurance' }] }));
        await click(button(only, ui.en.pt_pay_corporate));
        expect(only.textContent).toContain(ui.en.pt_no_insurers);
    });

    it('the minus of a blood group stays on its side, and the plain letters are sent', async () => {
        const el = await mount(PatientForm, props({ patient: file }));
        const list = box(el, ui.en.pt_l_blood);
        expect([...list.options].map((o) => o.textContent)).toEqual(['?', 'A+\u200E', 'A-\u200E']);
        expect(list.value).toBe('A-');
    });

    it('a written allergy and "none known" never stand together', async () => {
        const el = await mount(PatientForm, props({ patient: file }));
        await click(none(el));
        expect(box(el, ui.en.pt_l_allergies).value).toBe('');
        await submit(el.querySelector('form'));
        expect(lastCall('/patients/3').data).toMatchObject({ allergies: '', no_known_allergies: true, was: { allergies: 'Penicillin', no_known_allergies: false } });
        await type(box(el, ui.en.pt_l_allergies), 'Latex');
        expect(none(el).getAttribute('aria-checked')).toBe('false');
    });

    it('sends what the changed boxes held, and saves again after the other text was shown', async () => {
        const live = reactive(props({ patient: file }));
        const el = await mount(PatientForm, live);
        await type(box(el, ui.en.pt_l_address), 'Maadi');
        await submit(el.querySelector('form'));
        expect(lastCall('/patients/3').data.was).toEqual({ address: 'Dokki' });

        lastCall('/patients/3').options.onError({ phone: 'too short' }); await tick(); await tick();
        await submit(el.querySelector('form'));
        expect(lastCall('/patients/3').data.was).toEqual({ address: 'Dokki' });               // another reason: nothing was seen

        live.patient = { ...file, address: 'Giza', allergies: 'Latex' };
        lastCall('/patients/3').options.onError({ address: 'x', clash: 'address' }); await tick(); await tick();
        await submit(el.querySelector('form'));
        expect(lastCall('/patients/3').data).toMatchObject({ address: 'Maadi', was: { address: 'Giza' } });
        expect(lastCall('/patients/3').data.was).not.toHaveProperty('allergies');
    });
});

describe('patient form: payer and saving', () => {
    const props = (over = {}) => ({ patient: null, can_clinical: true, insurance_on: true, insurers: [], can_manage_insurers: true, sources: [], blood_groups: [], after_actions: {}, ...over });

    it('cash is the default; choosing insurance with no insurers set up says so and links to adding one', async () => {
        const el = await mount(PatientForm, props());
        await click(button(el, ui.en.pt_pay_insurance));
        expect(el.textContent).toContain(ui.en.pt_no_insurers);
        expect(el.querySelector('a[href="/insurers/create"]')).not.toBeNull();
        reset();
        const nomanage = await mount(PatientForm, props({ can_manage_insurers: false }));
        await click(button(nomanage, ui.en.pt_pay_insurance));
        expect(nomanage.querySelector('a[href="/insurers/create"]')).toBeNull();
    });

    it('Save, Save and book, and Save and check in each tell the server what to do next', async () => {
        const el = await mount(PatientForm, props({ after_actions: { book: true, checkin: true } }));
        await click(button(el, ui.en.pt_save_book));
        expect(lastCall('/patients').data.after).toBe('book');
        await click(button(el, ui.en.pt_save_checkin));
        expect(lastCall('/patients').data.after).toBe('checkin');
        await submit(el.querySelector('form'));
        expect(lastCall('/patients').data.after).toBe('save');
    });

    it('the extra save buttons appear only when the role may do those things', async () => {
        const el = await mount(PatientForm, props({ after_actions: {} }));
        expect(button(el, ui.en.pt_save_book)).toBeUndefined();
        expect(button(el, ui.en.pt_save_checkin)).toBeUndefined();
    });

    it('an existing patient is saved with PATCH to their own address', async () => {
        const el = await mount(PatientForm, props({ patient: { id: 3, name: 'Salma Adel', name_ar: null, gender: 'F', phone: '', payer_type: 'cash' } }));
        await submit(el.querySelector('form'));
        expect(lastCall('/patients/3').method).toBe('patch');
    });
});

describe('settings', () => {
    const company = { id: 1, name: 'Vero Clinic', name_ar: 'فيرو', currency: 'EGP', commercial_register: null, tax_number: null, phone: null, email: null };
    const settings = { vat_rate: 14, wht_sales: 1, wht_purchases: 5, extra_currencies: ['USD'] };
    const branch_list = [{ id: 1, name: 'Maadi', name_ar: 'المعادي', code: 'MD', address: 'Street 9', phone: '02 111', is_active: true }, { id: 2, name: 'Zayed', name_ar: 'زايد', code: 'ZY', address: null, phone: null, is_active: false }];
    const props = (over = {}) => ({ company, settings, features: { branches: true }, branch_list, branch_limit: { used: 1, max: 3 }, currency_locked: false, ...over });
    const tab = (el, k) => click(button(el, ui.en['tab_' + k]));
    const currencies = (el) => el.querySelector('input[placeholder="USD, EUR"]');

    it('opens on the organization tab; the tabs switch what is shown', async () => {
        const el = await mount(Settings, props());
        expect(el.textContent).toContain(ui.en.name_en);
        await tab(el, 'branches');
        expect(el.textContent).toContain('Maadi');
        await tab(el, 'accounting');
        expect(el.textContent).toContain(ui.en.vat_rate);
    });

    it('extra currencies typed as text become a list in capitals without repeats, and a wrong code is sent so the server can refuse it', async () => {
        const el = await mount(Settings, props());
        await tab(el, 'accounting');
        await type(currencies(el), 'usd, eur; gbp، USD  sar ,, Euro');
        await submit(el.querySelector('form'));
        expect(lastCall('/settings/accounting').data.extra_currencies).toEqual(['USD', 'EUR', 'GBP', 'SAR', 'EURO']);
    });

    it('a refused currency is explained under its box', async () => {
        ctx.page = { errors: { 'extra_currencies.1': ui.en.currency_code_hint } };
        const el = await mount(Settings, props());
        await tab(el, 'accounting');
        expect(currencies(el).closest('.fld').textContent).toContain(ui.en.currency_code_hint);
    });

    it.each(['en', 'ar'])('the four choices that did nothing are gone and one line says how the books work (%s)', async (lang) => {
        ctx.locale = lang;
        const el = await mount(Settings, props());
        await click(button(el, ui[lang].tab_accounting));
        expect(el.querySelectorAll('form select').length).toBe(0);
        expect(el.textContent).toContain(ui[lang].books_rules_hint);
    });

    it.each([[false, 2], [true, 0]])('with withholding on = %s its hint is shown %i times', async (wht, times) => {
        const el = await mount(Settings, props({ features: { branches: true, vat: true, wht } }));
        await tab(el, 'accounting');
        expect(el.textContent.split(ui.en.wht_off_hint).length - 1).toBe(times);
    });

    it('starts with the currencies already chosen, and an empty box clears them', async () => {
        const el = await mount(Settings, props());
        await tab(el, 'accounting');
        expect(currencies(el).value).toBe('USD');
        await type(currencies(el), '');
        await submit(el.querySelector('form'));
        expect(lastCall('/settings/accounting').data.extra_currencies).toEqual([]);
    });

    it('the main currency is locked once anything is posted', async () => {
        const open = await mount(Settings, props());
        await tab(open, 'accounting');
        expect(open.querySelector('input[maxlength="3"]').disabled).toBe(false);
        reset();
        const locked = await mount(Settings, props({ currency_locked: true }));
        await tab(locked, 'accounting');
        expect(locked.querySelector('input[maxlength="3"]').disabled).toBe(true);
        expect(locked.textContent).toContain(ui.en.currency_locked);
    });

    it('saves the tax and accounting choices to their own address', async () => {
        const el = await mount(Settings, props());
        await tab(el, 'accounting');
        const vat = [...el.querySelectorAll('.fld')].find((f) => f.querySelector('label')?.textContent.startsWith(ui.en.vat_rate)).querySelector('input');
        await type(vat, '15');
        await submit(el.querySelector('form'));
        expect(lastCall('/settings/accounting').method).toBe('patch');
        expect(lastCall('/settings/accounting').data).toMatchObject({ vat_rate: 15, wht_sales: 1, currency: 'EGP' });
    });

    it('saves the organization details with PATCH', async () => {
        const el = await mount(Settings, props());
        await submit(el.querySelector('form'));
        expect(lastCall('/settings/organization').method).toBe('patch');
        expect(lastCall('/settings/organization').data.name).toBe('Vero Clinic');
    });

    it('the branch window can be closed with its cross, with Cancel, and its other fields are sent', async () => {
        const el = await mount(Settings, props());
        await tab(el, 'branches');
        await click(button(el, ui.en.add_branch));
        await click(document.querySelector('.mdl .ib'));
        expect(document.querySelector('.mdl')).toBeNull();
        await click(button(el, ui.en.add_branch));
        const field = (label) => [...document.querySelectorAll('.mdl .fld')].find((f) => f.querySelector('label')?.textContent === label).querySelector('input');
        await type(document.querySelector('.mdl input[required]'), 'Nasr City');
        await type(field(ui.en.name_ar), 'مدينة نصر'); await type(field(ui.en.code), 'NC'); await type(field(ui.en.phone), '02 555'); await type(field(ui.en.address), 'Street 1');
        await submit(document.querySelector('.mdl'));
        expect(lastCall('/settings/branches').data).toMatchObject({ name: 'Nasr City', name_ar: 'مدينة نصر', code: 'NC', phone: '02 555', address: 'Street 1' });
        await click(button(document.querySelector('.mdl'), ui.en.cancel));
        expect(document.querySelector('.mdl')).toBeNull();
    });

    it('adding a branch is POST; editing one opens it filled in and uses PATCH; closing happens after success', async () => {
        const el = await mount(Settings, props());
        await tab(el, 'branches');
        await click(button(el, ui.en.add_branch));
        await type(document.querySelector('.mdl input[required]'), 'Zayed 2');
        await submit(document.querySelector('.mdl'));
        expect(lastCall('/settings/branches').method).toBe('post');
        expect(lastCall('/settings/branches').data.name).toBe('Zayed 2');
        lastCall('/settings/branches').options.onSuccess(); await tick();
        expect(document.querySelector('.mdl')).toBeNull();
        await click(button(el, ui.en.edit));
        expect(document.querySelector('.mdl input[required]').value).toBe('Maadi');
        await submit(document.querySelector('.mdl'));
        expect(lastCall('/settings/branches/1').method).toBe('patch');
    });

    it('a branch can be switched off or on', async () => {
        const el = await mount(Settings, props());
        await tab(el, 'branches');
        await click(button(el, ui.en.deactivate));
        expect(lastCall('/settings/branches/1/toggle-active').method).toBe('patch');
        await click(button(el, ui.en.reactivate));
        expect(lastCall('/settings/branches/2/toggle-active')).toBeTruthy();
    });

    it('without the multiple-branches module, adding a branch is off and the page explains why', async () => {
        const el = await mount(Settings, props({ features: { branches: false } }));
        await tab(el, 'branches');
        expect(button(el, ui.en.add_branch).disabled).toBe(true);
        expect(el.textContent).toContain(ui.en.branches_off_note);
    });
});

describe('set-up wizard', () => {
    const catalog = [{ key: 'inventory', icon: 'box', en: 'Inventory', ar: 'المخزون', desc_en: '', desc_ar: '' }, { key: 'dispense', icon: 'pill', en: 'Dispensing', ar: 'الصرف', desc_en: '', desc_ar: '' }];
    const props = (over = {}) => ({ company: { id: 5, name: 'Vero', name_ar: 'فيرو', clinic_type: 'general', country: 'EG', currency: 'EGP', completed: false }, settings: { default_language: 'en', vat_rate: 14, wht_sales: 1, wht_purchases: 5 },
        features: { inventory: false, dispense: false }, catalog, currency_locked: false, for_platform: false, start_step: 1, ...over });
    const current = (el) => el.querySelector('.stepper .on').dataset.n;

    it('step 1 saves and moves on only after the server accepts', async () => {
        const el = await mount(Wizard, props());
        expect(current(el)).toBe('1');
        await submit(el.querySelector('form'));
        expect(lastCall('/setup/step/1').data).toMatchObject({ name: 'Vero', currency: 'EGP', country: 'EG' });
        expect(current(el)).toBe('1');
        lastCall('/setup/step/1').options.onSuccess(); await tick();
        expect(current(el)).toBe('2');
    });

    it('an organization admin only sees the modules, and goes on to step 3 without changing them', async () => {
        const el = await mount(Wizard, props({ start_step: 2 }));
        expect(el.querySelectorAll('button.sw').length).toBe(0);
        await click(button(el, ui.en.continue_btn));
        expect(current(el)).toBe('3');
    });

    it('the platform owner can switch modules; Dispensing needs Inventory and Inventory off turns Dispensing off', async () => {
        const el = await mount(Wizard, props({ start_step: 2, for_platform: true }));
        const sw = (name) => el.querySelector(`button.sw[aria-label="${name}"]`);
        await click(sw('Dispensing'));
        expect(sw('Dispensing').getAttribute('aria-checked')).toBe('true');
        expect(sw('Inventory').getAttribute('aria-checked')).toBe('true');
        await click(sw('Inventory'));
        expect(sw('Inventory').getAttribute('aria-checked')).toBe('false');
        expect(sw('Dispensing').getAttribute('aria-checked')).toBe('false');
    });

    it('the platform owner\'s steps carry the organization\'s number', async () => {
        const el = await mount(Wizard, props({ for_platform: true }));
        await submit(el.querySelector('form'));
        expect(lastCall('/setup/step/1').data.company).toBe(5);
    });

    it('Back goes back a step, and Finish saves the tax choices', async () => {
        const el = await mount(Wizard, props({ start_step: 3 }));
        await click(button(el, ui.en.back));
        expect(current(el)).toBe('2');
        await click(button(el, ui.en.continue_btn));
        await submit(el.querySelector('form'));
        expect(lastCall('/setup/step/3').data).toEqual({ vat_rate: 14, wht_sales: 1, wht_purchases: 5 });
    });

    it.each(['en', 'ar'])('step 3 has no choice that does nothing, and says how the books work (%s)', async (lang) => {
        ctx.locale = lang;
        const el = await mount(Wizard, props({ start_step: 3 }));
        expect(el.querySelectorAll('form select').length).toBe(0);
        expect(el.textContent).toContain(ui[lang].books_rules_hint);
    });

    it('a rate says when its module is off, and says nothing when it is on', async () => {
        const off = await mount(Wizard, props({ start_step: 3 }));
        expect(off.textContent).toContain(ui.en.vat_off_hint);
        expect(off.textContent.split(ui.en.wht_off_hint).length - 1).toBe(2);
        const on = await mount(Wizard, props({ start_step: 3, features: { vat: true, wht: true } }));
        expect(on.textContent).not.toContain(ui.en.vat_off_hint);
        expect(on.textContent).not.toContain(ui.en.wht_off_hint);
    });

    it('says when set-up was already completed', async () => {
        const el = await mount(Wizard, props({ company: { ...props().company, completed: true } }));
        expect(el.textContent).toContain(ui.en.setup_already_done);
    });
});

describe('Arabic', () => {
    it('settings show in Arabic', async () => {
        ctx.locale = 'ar';
        const el = await mount(Settings, { company: { id: 1, name: 'V', name_ar: 'فيرو', currency: 'EGP' }, settings: { extra_currencies: [], vat_rate: 14, wht_sales: 0, wht_purchases: 0 }, features: { branches: true }, branch_list: [], branch_limit: { used: 0, max: null }, currency_locked: false });
        expect(el.textContent).toContain(ui.ar.tab_accounting);
    });
});

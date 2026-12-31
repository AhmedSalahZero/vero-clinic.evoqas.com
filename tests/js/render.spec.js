// @vitest-environment jsdom
// Vero Clinics — screens render tests (run: npm test)
// Location: tests/js/render.spec.js
// Opens the main screens in English and Arabic and checks the words and direction.
import { describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import { readFileSync } from 'node:fs';

const unq = (s) => s.replace(/\\'/g, "'");
const words = (lang) => Object.fromEntries([...readFileSync(`lang/${lang}/ui.php`, 'utf8').matchAll(/^\s*'([a-z0-9_]+)'\s*=>\s*'((?:[^'\\]|\\.)*)'\s*,/gm)].map((m) => [m[1], unq(m[2])]));
const ui = { en: words('en'), ar: words('ar') };

const state = { locale: 'en' };
const nav = [{ en: 'Overview', ar: 'نظرة عامة', items: [
    { id: 'home', icon: 'grid', en: 'Dashboard', ar: 'لوحة التحكم', href: '/dashboard', count: null },
    { id: 'patients', icon: 'users', en: 'Patients', ar: 'المرضى', href: '/m/patients', count: null },
] }];
const owner = { name: 'Dr. Karim Nassar', role_en: 'Organization Owner', role_ar: 'مالك المنشأة', company: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو الطبية', currency: 'EGP', features: { lab: true, inventory: false } } };

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue');
    const { answerLater } = await import('./press.js');
    const link = vue.defineComponent({ props: ['href'], setup: (p, { slots, attrs }) => () => vue.h('a', { href: p.href, ...attrs }, slots.default?.()) });
    // When run by pressEverything.spec.js, the server "answers" every request, so the steps after saving run too.
    const call = (url, data, options) => { if (globalThis.__PRESS) answerLater(options ?? data); };
    const send = (url, options) => { if (globalThis.__PRESS) answerLater(options); };
    return {
        Head: vue.defineComponent({ setup: () => () => null }),
        Link: link,
        router: { post: call, patch: call, put: call, delete: call, get: call, visit: call, replace: (o) => call(o.url, null, o), reload: (o) => call(null, null, o), on() {} },
        usePage: () => ({ url: '/dashboard', props: { locale: state.locale, dir: state.locale === 'ar' ? 'rtl' : 'ltr', ui: ui[state.locale], nav, auth: { user: owner }, branches: { list: [{ id: 1, name: 'Main' }] }, flash: {} } }),
        useForm: (data) => vue.reactive({ ...data, errors: {}, processing: false, post: send, patch: send, put: send, delete: send, get: send, reset() {}, clearErrors() {}, setError() {}, transform() { return this; } }),
    };
});

const mount = async (component, props = {}) => {
    const el = document.createElement('div');
    document.body.appendChild(el);
    const app = createApp({ render: () => h(component, props) });
    if (globalThis.__PRESS) app.config.errorHandler = (e, instance, info) => globalThis.__PRESS.noteCrash('a screen', e, instance, info);
    app.mount(el);
    el.__app = app;
    await nextTick();
    const html = el.innerHTML;                                   // what the screen first showed: the checks below use this
    if (globalThis.__PRESS) {
        await globalThis.__PRESS.watching(async () => {
            await globalThis.__PRESS.pressAll(el); globalThis.__PRESS.leave(el);
            const again = document.createElement('div');                // a second, fresh copy used from the bottom of the screen upwards
            document.body.appendChild(again);
            const app2 = createApp({ render: () => h(component, props) });
            app2.config.errorHandler = (e, instance, info) => globalThis.__PRESS.noteCrash('a screen', e, instance, info);
            app2.mount(again); await nextTick();
            again.__app = app2; await globalThis.__PRESS.pressAll(again, { backwards: true }); globalThis.__PRESS.leave(again);
            const third = document.createElement('div');                // and a third copy used in a order where the Cancel buttons come first
            document.body.appendChild(third);
            const app3 = createApp({ render: () => h(component, props) });
            app3.config.errorHandler = (e, instance, info) => globalThis.__PRESS.noteCrash('a screen', e, instance, info);
            app3.mount(third); await nextTick();
            third.__app = app3; await globalThis.__PRESS.pressAll(third, { backwards: 'cancel' }); globalThis.__PRESS.leave(third);
            const fourth = document.createElement('div');               // and a fourth copy used in an order where the close cross comes first
            document.body.appendChild(fourth);
            const app4 = createApp({ render: () => h(component, props) });
            app4.config.errorHandler = (e, instance, info) => globalThis.__PRESS.noteCrash('a screen', e, instance, info);
            app4.mount(fourth); await nextTick();
            fourth.__app = app4; await globalThis.__PRESS.pressAll(fourth, { backwards: 'cross' }); globalThis.__PRESS.leave(fourth);
            const fifth = document.createElement('div');                // and a fifth copy used in a shuffled order
            document.body.appendChild(fifth);
            const app5 = createApp({ render: () => h(component, props) });
            app5.config.errorHandler = (e, instance, info) => globalThis.__PRESS.noteCrash('a screen', e, instance, info);
            app5.mount(fifth); await nextTick();
            fifth.__app = app5; await globalThis.__PRESS.pressAll(fifth, { backwards: 'random' }); globalThis.__PRESS.leave(fifth);
        });
    }
    return html;
};

describe('dashboard', () => {
    it('greets by first name without the title, and lists what the role can open (English)', async () => {
        state.locale = 'en';
        const { default: Dashboard } = await import('@/Pages/Dashboard.vue');
        const html = await mount(Dashboard, { platform: null });
        expect(html).toContain('Karim');
        expect(html).not.toContain('Dr. Karim');
        expect(html).toContain('Organization Owner');
        expect(html).toContain('Patients');
        expect(html).toContain(ui.en.feat_lab);
    });

    it('speaks Arabic', async () => {
        state.locale = 'ar';
        const { default: Dashboard } = await import('@/Pages/Dashboard.vue');
        const html = await mount(Dashboard, { platform: null });
        expect(html).toContain('مالك المنشأة');
        expect(html).toContain('المرضى');
        expect(html).toContain('مجموعة فيرو الطبية');
    });
});

describe('sign-in', () => {
    it('shows the form in both languages', async () => {
        const { default: Login } = await import('@/Pages/Auth/Login.vue');
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const html = await mount(Login, { canResetPassword: true });
            expect(html).toContain(ui[lang].welcome_back);
            expect(html).toContain('type="password"');
            expect(html).toContain('/forgot-password');
        }
    });
});

describe('sidebar', () => {
    it('shows the menu, the clinic name and a collapse button', async () => {
        state.locale = 'en';
        const { default: Sidebar } = await import('@/Components/Sidebar.vue');
        const html = await mount(Sidebar);
        expect(html).toContain('Vero Clinic Group');
        expect(html).toContain('Patients');
        expect(html).toContain('side-toggle');
    });
});


describe('administration screens', () => {
    const roles = [{ value: 'doctor', en: 'Doctor', ar: 'طبيب' }, { value: 'cashier', en: 'Cashier', ar: 'أمين الصندوق' }];
    const paged = (data) => ({ data, total: data.length, from: 1, to: data.length, prev_page_url: null, next_page_url: null });

    it('users: lists people, shows the invited badge and the users in use (both languages)', async () => {
        const { default: Users } = await import('@/Pages/Users/Index.vue');
        const users = paged([
            { id: 1, name: 'Nadia Samir', email: 'nadia@x.test', role: 'doctor', branch_id: null, language: 'en', is_active: true, pending: true, screens: 6, last_login_at: null, is_me: false },
            { id: 2, name: 'Karim', email: 'k@x.test', role: 'cashier', branch_id: 1, language: 'ar', is_active: false, pending: false, screens: null, last_login_at: '2 days ago', is_me: false },
        ]);
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const html = await mount(Users, { users, filters: { q: '', role: '', status: '' }, roles, branch_list: [{ id: 1, name: 'Main', name_ar: 'الرئيسي' }], limit: { used: 2, max: 10 } });
            expect(html).toContain('Nadia Samir');
            expect(html).toContain(ui[lang].invited);
            expect(html).toContain(ui[lang].inactive);
            expect(html).toContain(ui[lang].add_user);
            expect(html).toContain(ui[lang].resend_invitation);
            expect(html).toContain(ui[lang].users_in_use.replace(':used', '2').replace(':max', '10'));
            expect(html).toContain(ui[lang].full_access);
        }
    });

    it('roles: shows the matrix with the module-off marker', async () => {
        const { default: Roles } = await import('@/Pages/Roles/Index.vue');
        state.locale = 'en';
        const html = await mount(Roles, {
            roles, counts: { doctor: 3 },
            groups: [{ en: 'Diagnostics', ar: 'التشخيص', items: [{ id: 'lab', en: 'Laboratory', ar: 'المعمل', roles: ['doctor'], off: true, feature: 'lab' }] }],
        });
        expect(html).toContain('Laboratory');
        expect(html).toContain(ui.en.module_off);
        expect(html).toContain('3 ' + ui.en.people);
    });

    it('settings: opens on the organization tab and has the three tabs', async () => {
        const { default: Settings } = await import('@/Pages/Settings/Index.vue');
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const html = await mount(Settings, {
                company: { id: 1, name: 'Vero', name_ar: 'فيرو', currency: 'EGP', commercial_register: null, tax_number: null, phone: null, email: null, country: 'EG' },
                settings: { vat_rate: 14, wht_sales: 1, wht_purchases: 1, rounding: 'two', fiscal_year_start: 1, posting_mode: 'auto', period_lock: 'monthly', default_language: 'en' },
                features: { branches: true, vat: true, wht: true }, branch_list: [], branch_limit: { used: 1, max: null }, currency_locked: false,
            });
            for (const k of ['tab_org', 'tab_branches', 'tab_accounting']) expect(html).toContain(ui[lang][k]);
            expect(html).toContain(ui[lang].commercial_register);
        }
    });

    it('setup wizard: starts on step one with the three-step bar', async () => {
        const { default: Wizard } = await import('@/Pages/Setup/Wizard.vue');
        state.locale = 'en';
        const html = await mount(Wizard, {
            company: { id: 1, name: 'Vero', name_ar: null, clinic_type: 'general', country: 'EG', currency: 'EGP', completed: false },
            settings: { vat_rate: 14, wht_sales: 1, wht_purchases: 1, rounding: 'two', fiscal_year_start: 1, posting_mode: 'auto', period_lock: 'monthly', default_language: 'en' },
            features: { lab: true }, catalog: [{ key: 'lab', icon: 'flask', en: 'Laboratory', ar: 'المعمل', desc_en: '', desc_ar: '' }], currency_locked: false, for_platform: false,
        });
        for (const k of ['setup_step_1', 'setup_step_2', 'setup_step_3']) expect(html).toContain(ui.en[k].replace('&', '&amp;'));
        expect(html).not.toMatch(/country_[a-z]+</);   // no untranslated key leaks onto the screen
        expect(html).toContain(ui.en.save_and_continue);
        expect(html).not.toContain(ui.en.finish_setup);
    });

    it('setup wizard: an organization admin sees the modules but cannot switch them', async () => {
        const { default: Wizard } = await import('@/Pages/Setup/Wizard.vue');
        const props = {
            company: { id: 1, name: 'Vero', name_ar: null, clinic_type: 'general', country: 'EG', currency: 'EGP', completed: false },
            settings: { vat_rate: 14, wht_sales: 1, wht_purchases: 1, rounding: 'two', fiscal_year_start: 1, posting_mode: 'auto', period_lock: 'monthly', default_language: 'en' },
            features: { lab: true, radiology: false },
            catalog: [{ key: 'lab', icon: 'flask', en: 'Laboratory', ar: 'المعمل', desc_en: '', desc_ar: '' }, { key: 'radiology', icon: 'scan', en: 'Radiology', ar: 'الأشعة', desc_en: '', desc_ar: '' }],
            currency_locked: false, start_step: 2,
        };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const admin = await mount(Wizard, { ...props, for_platform: false });
            expect(admin).toContain(ui[lang].modules_set_by_platform);
            expect(admin).toContain(ui[lang].module_included);
            expect(admin).toContain(ui[lang].module_not_included);
            expect(admin).not.toContain('role="switch"');
            const platform = await mount(Wizard, { ...props, for_platform: true });
            expect(platform).toContain('role="switch"');
            expect(platform).not.toContain(ui[lang].modules_set_by_platform);
        }
    });

    it('audit log: shows lines, translated event names, and the platform column only for the platform owner', async () => {
        const { default: Audit } = await import('@/Pages/Audit/Index.vue');
        state.locale = 'ar';
        const logs = paged([{ id: 1, event: 'user.invited', description: 'Invited Nadia', user: 'Karim', ip: '1.2.3.4', at: '2026-11-02 10:00', company: { name: 'Vero', name_ar: 'فيرو' } }]);
        const clinic = await mount(Audit, { logs, filters: { event: '', user: '', company: '', from: '', to: '' }, events: ['user.invited'], people: [], companies: null, platform: false, export: '/audit-log/export' });
        expect(clinic).toContain(ui.ar.ev_user_invited);
        expect(clinic).toContain('Invited Nadia');
        expect(clinic).not.toContain('>' + ui.ar.organization + '</th>');
        const platform = await mount(Audit, { logs, filters: { event: '', user: '', company: '', from: '', to: '' }, events: ['user.invited'], people: [], companies: [], platform: true, export: '/platform/activity/export' });
        expect(platform).toContain('فيرو');
        // An empty list: nothing recorded at all, or nothing that matches what was chosen.
        const none = (filters) => mount(Audit, { logs: paged([]), filters: { event: '', user: '', company: '', from: '', to: '', ...filters }, events: [], people: [], companies: null, platform: false, export: '/x' });
        expect(await none({})).toContain(ui.ar.no_activity);
        const filtered = await none({ from: '2024-01-01' });
        expect(filtered).toContain(ui.ar.no_activity_match);
        expect(filtered).not.toContain(ui.ar.no_activity);
    });

    it('subscriptions: shows users, price, the monthly total and the end date', async () => {
        const { default: Subs } = await import('@/Pages/Platform/Subscriptions.vue');
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const html = await mount(Subs, {
                rows: [{ id: 1, name: 'Vero', name_ar: 'فيرو', currency: 'EGP', users: 12, max_users: 40, price_per_user: 150, monthly_total: 6000, ends_at: '2026-12-01', days_left: 30, lapsed: false, expiring: false, is_active: true, history: [] }],
                tiles: { orgs: 1, active: 1, expiring: 0, lapsed: 0, mrr: 6000 }, warn_days: 7,
            });
            expect(html).toContain('12 / 40');
            expect(html).toContain('6,000');
            expect(html).toContain('2026-12-01');
            expect(html).toContain(ui[lang].sub_active);
            expect(html).toContain(ui[lang].renew_subscription);
        }
    });

    it('organizations: lists terms and has Enter and the new-organization link', async () => {
        const { default: Orgs } = await import('@/Pages/Platform/Organizations.vue');
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const html = await mount(Orgs, {
                companies: paged([{ id: 1, name: 'Vero', name_ar: 'فيرو', currency: 'EGP', clinic_type: 'general', is_active: true, users_count: 7, max_users: 10, price_per_user: 150, monthly_total: 1500, ends_at: '2026-12-01', days_left: 20, lapsed: false, branches_count: 2, features_on: 9, setup_done: true, delete_info: { users: 4, branches: 2, entries: 31 } }]),
                warn_days: 7,
            });
            expect(html).toContain('1,500');
            expect(html).toContain(ui[lang].enter_org);
            expect(html).toContain(ui[lang].delete_org);
            expect(html).not.toContain(ui[lang].delete_forever);   // the confirmation only opens on request
            expect(html).toContain('/platform/organizations/create');
            expect(html).toContain('/platform/organizations/1/edit');
            expect(html).not.toMatch(/plan_[a-z]+</);
        }
    });

    it('new organization: a full page with users, price, end date and the admin account', async () => {
        const { default: Create } = await import('@/Pages/Platform/OrganizationCreate.vue');
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const html = await mount(Create, {
                features: [{ key: 'lab', icon: 'flask', en: 'Laboratory', ar: 'المعمل', desc_en: '', desc_ar: '' }],
                presets: { dental: { name: 'Smile', name_ar: 'سمايل', features: { lab: false } } },
                default_end: '2026-12-01', needs_password: true,
            });
            for (const k of ['org_details', 'modules_title', 'subscription_terms', 'org_admin', 'users_bought', 'monthly_total', 'create_organization_btn']) {
                expect(html, k).toContain(ui[lang][k]);
            }
            expect(html).toContain('type="password"');
            expect(html).not.toContain('mb-back');   // not a pop-up
        }
        const invited = await mount(Create, { features: [], presets: {}, default_end: '2026-12-01', needs_password: false });
        expect(invited).not.toContain('type="password"');
        expect(invited).toContain(ui.ar.org_admin_invite_note);
    });

    it('edit organization: the same page, filled in with the saved values', async () => {
        const { default: Edit } = await import('@/Pages/Platform/OrganizationEdit.vue');
        const props = {
            company: { id: 7, name: 'Smile Dental', name_ar: 'سمايل', clinic_type: 'dental', currency: 'EGP', features: { lab: true }, max_users: 8, price_per_user: 120, subscription_ends_at: '2027-01-31' },
            admin: { name: 'Dr. Dina', email: 'dina@smile.test' }, active_users: 3, currency_locked: true,
            features: [{ key: 'lab', icon: 'flask', en: 'Laboratory', ar: 'المعمل', desc_en: '', desc_ar: '' }], presets: {}, default_end: '2026-12-01', needs_password: true,
        };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const html = await mount(Edit, props);
            expect(html).toContain(ui[lang].edit_organization);
            expect(html).toContain(ui[lang].save_changes);
            expect(html).toContain('Smile Dental');
            expect(html).toContain('Dr. Dina');   // the admin's name is shown in the summary
            expect(html).toContain('2027-01-31');
            expect(html).toContain(ui[lang].currency_locked);
            expect(html).not.toContain(ui[lang].try_profile);          // ready-made profiles are for new organizations only
            expect(html).not.toContain(ui[lang].create_organization_btn);
            expect(html).not.toContain('mb-back');
        }
    });

    it('patients: list with the payer filter, and the new-patient and profile pages (both languages)', async () => {
        const { default: List } = await import('@/Pages/Patients/Index.vue');
        const { default: Form } = await import('@/Pages/Patients/Form.vue');
        const { default: Show } = await import('@/Pages/Patients/Show.vue');
        const row = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', gender: 'F', age: 31, phone: '0100 123 4567', payer_type: 'insurance', insurer_name: 'MedNet' };
        const patient = { ...row, date_of_birth: '1995-02-01', email: null, national_id: null, source: 'google', address: null, member_number: 'M-77', card_expiry: '2027-01-01',
            registered: '2026-10-01', emergency_contact: 'Omar', emergency_details: 'Brother 0101', branch: { name: 'Maadi', name_ar: 'المعادي' }, allergies: 'Penicillin', chronic_conditions: 'Hypertension', surgeries: null, family_history: null, blood_group: 'O+' };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const list = await mount(List, { patients: paged([row]), filters: { q: '', payer: '' }, counts: { all: 1, cash: 0, insurance: 1, corporate: 0 }, tiles: { total: 1, new: 1, insured: 1, allergy: 2 }, insurance_on: true });
            expect(list).toContain('P-10003');
            expect(list).toContain(lang === 'en' ? 'Salma Adel' : 'سلمى عادل');
            expect(list).toContain(ui[lang].pt_new);
            expect(list).toContain(ui[lang].pt_f_corporate);
            expect(list).toContain('rowlink');

            const form = await mount(Form, { patient: null, can_clinical: true, insurance_on: true, sources: ['walkin', 'google'], blood_groups: ['A+', 'O+'], after_actions: { book: true, checkin: false } });
            for (const k of ['pt_card_personal', 'pt_card_pays', 'pt_card_medical', 'pt_card_dup', 'pt_save', 'pt_save_book']) expect(form, k).toContain(ui[lang][k]);
            expect(form).not.toContain(ui[lang].pt_save_checkin);   // that screen does not exist yet
            expect(form).not.toContain('mb-back');

            const editForm = await mount(Form, { patient: { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: null, gender: 'F', phone: '0100', payer_type: 'insurance' }, can_clinical: true, insurance_on: true, sources: [], blood_groups: [], after_actions: {} });
            expect(editForm).toContain(ui[lang].pt_payer_edit_note);
            expect(editForm).not.toContain(ui[lang].pt_pays_direct);

            const reception = await mount(Form, { patient: null, can_clinical: false, insurance_on: false, sources: [], blood_groups: [], after_actions: {} });
            expect(reception).not.toContain(ui[lang].pt_l_allergies);   // clinical fields are for clinical staff
            expect(reception).not.toContain(ui[lang].pt_card_pays);     // no insurance module → no "who pays"

            const payers = [
                { id: 2, payer_type: 'insurance', insurer_name: 'MedNet', member_number: 'M-77', card_expiry: '2027-01-01', starts_on: '2026-10-01', ends_on: null, note: 'New job', by: 'Salma', current: true },
                { id: 1, payer_type: 'cash', insurer_name: null, member_number: null, card_expiry: null, starts_on: '2025-03-05', ends_on: '2026-09-30', note: null, by: 'Hany', current: false },
            ];
            const show = await mount(Show, { patient, tabs: ['ov', 'tl', 'mh', 'bill', 'doc'], tab: 'ov', can_clinical: true, documents: [], payers, can_change_payer: true, insurance_on: true, can_book: true, upcoming: [{ id: 3, date: '2026-11-02', time: '10:00', duration: 20, status: 'booked', doctor: 'Dr. Layla Hamdy', service: null }] });
            expect(show).toContain('/appointments?patient=3');
            expect(show).toContain('2026-11-02');
            expect(show).toContain(ui[lang].pt_payer_change);
            expect(show).toContain(ui[lang].pt_payer_history);
            expect(show).toContain('2025-03-05');
            expect(show).toContain(ui[lang].pt_payer_current);
            expect(show).not.toContain('mb-back');   // the change window opens only on request
            expect(show).toContain('Penicillin');
            for (const k of ['ov', 'tl', 'mh', 'bill', 'doc']) expect(show).toContain(ui[lang]['pt_tab_' + k].replace('&', '&amp;'));

            const limited = await mount(Show, { patient: { ...patient, allergies: undefined, chronic_conditions: undefined, blood_group: undefined }, tabs: ['ov', 'bill'], tab: 'ov', can_clinical: false, documents: [], payers, can_change_payer: false, insurance_on: true });
            expect(limited).not.toContain(ui[lang].pt_payer_change);   // no permission, no button
            expect(limited).not.toContain('Penicillin');
            expect(limited).not.toContain('>' + ui[lang].pt_tab_doc + '</button>');
        }
    });

    it('appointments: the day calendar, the week, the waiting list and the no-show follow-up (both languages)', async () => {
        const { default: Cal } = await import('@/Pages/Appointments/Index.vue');
        const pat = { id: 7, code: 'P-10007', name: 'Salma Adel', name_ar: 'سلمى عادل', phone: '0100 123 4567', payer_type: 'cash', insurer_name: null };
        const doctors = [
            { id: 1, name: 'Dr. Layla Hamdy', name_ar: null, branch_id: null, is_active: true, specialty: 'Cardiology', specialty_ar: 'القلب', color: 'c2', slot_minutes: 20, windows: [['09:00', '17:00']], on_leave: false, works: true },
            { id: 2, name: 'Dr. Mona Sabry', name_ar: null, branch_id: null, is_active: true, specialty: 'Dermatology', specialty_ar: 'الجلدية', color: 'c3', slot_minutes: 20, windows: [], on_leave: true, works: false },
        ];
        const days = ['2026-10-31', '2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'].map((date, k) => ({ date, dow: (6 + k) % 7 }));
        const base = {
            date: '2026-11-02', today: '2026-11-01', view: 'day', week_days: days, doctors, hours: { from: 9, to: 17 }, week: null, services: [], branch_list: [], current_branch: null, insurance_on: false, prefill: null,
            appointments: [{ id: 5, doctor_id: 1, date: '2026-11-02', time: '10:00', duration: 40, status: 'booked', notes: null, reminder: true, branch_id: 1, service_id: 3, service: { name: 'ECG', name_ar: 'رسم قلب' }, patient: pat }],
            noshows: [{ id: 9, time: '09:20', called: false, doctor_id: 1, doctor: { name: 'Dr. Layla Hamdy', name_ar: null }, patient: pat }],
            waiting: [{ id: 4, note: 'Wants an earlier slot', doctor_id: null, doctor: null, patient: { ...pat, id: 8, name: 'Omar Nabil', name_ar: 'عمر نبيل' } }],
        };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const day = await mount(Cal, base);
            expect(day).toContain('class="cal"');
            expect(day).toContain(lang === 'en' ? 'Salma Adel' : 'سلمى عادل');
            expect(day).toContain('10:00');
            expect(day).toContain('Dr. Layla Hamdy');
            expect(day).toContain(ui[lang].ap_on_leave);                       // the doctor who is away
            for (const k of ['ap_book', 'ap_waiting', 'ap_noshows', 'ap_legend_hint', 'ap_view_day', 'ap_view_week']) expect(day, k).toContain(ui[lang][k]);
            expect(day).toContain(lang === 'en' ? 'Omar Nabil' : 'عمر نبيل');
            expect(day).toContain(ui[lang].ap_offer);
            expect(day).toContain('tel:0100 123 4567');
            expect(day).toContain(ui[lang].ap_today);                            // we are not on today
            expect(day).toContain('2026');
            expect(day).not.toContain('mb-back');                                // no window until asked for

            const week = await mount(Cal, { ...base, view: 'week', appointments: [], week: { 1: { '2026-11-02': 3 } } });
            expect(week).not.toContain('class="cal"');
            expect(week).toContain('daycell');
            expect(week).toContain('>3<');

            const opened = await mount(Cal, { ...base, prefill: pat });
            expect(opened).toContain('mb-back');
            expect(opened).toContain(ui[lang].ap_form_title);
            expect(opened).toContain(ui[lang].ap_book_btn);
            expect(opened).toContain(ui[lang].ap_reminder_hint);

            const none = await mount(Cal, { ...base, doctors: [], appointments: [], noshows: [], waiting: [] });
            expect(none).toContain(ui[lang].ap_no_doctors);
            expect(none).toContain(ui[lang].ap_waiting_empty);
            expect(none).toContain(ui[lang].ap_noshows_empty);
        }
    });

    it('invoices: the list, a draft being worked on, the issued invoice with its entry, and a cancelled one (both languages)', async () => {
        const { default: Index } = await import('@/Pages/Invoices/Index.vue');
        const { default: Show } = await import('@/Pages/Invoices/Show.vue');
        const pat = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', phone: '0100 123 4567' };
        const row = (id, number, status, total, ps, is) => ({ id, number, date: '2026-11-02', status, patient: pat, doctor: 'Dr. Layla Hamdy', insurer: is ? { name: 'MedNet', name_ar: 'ميدنت' } : null, total, patient_share: ps, insurer_share: is, currency: 'EGP' });
        const paged = (data) => ({ data, links: [], from: 1, to: data.length, total: data.length, current_page: 1, last_page: 1, per_page: 25, prev_page_url: null, next_page_url: null });
        const line = (id, name, nameAr, qty, price, covered = true, needs = false) => ({ id, service_id: id, name, name_ar: nameAr, quantity: qty, unit_price: price, standard_price: price, covered, needs_approval: needs, approval_number: null, taxable: false, amount: qty * price, discount: 0, vat: 0, total: qty * price });
        const inv = (over = {}) => ({ id: 5, number: 'INV-2026-11-00001', status: 'issued', invoice_date: '2026-11-02', visit_id: 9, patient: pat, doctor: { id: 1, name: 'Dr. Layla Hamdy' },
            insurer: { id: 1, name: 'MedNet', name_ar: 'ميدنت', type: 'insurance' }, contract: { id: 2, name: '2026' }, currency: 'EGP', exchange_rate: 1, total_foreign: null, subtotal: 1000, discount_type: 'percent',
            discount_value: 0, discount_amount: 0, discount_percent: 0, discount_reason: null, discount_approved: false, vat_rate: 14, vat_amount: 140, total: 1140, copay_percent: 20, patient_share: 228,
            insurer_share: 912, wht_rate: 1, wht_amount: 8, notes: null, issued_at: '2026-11-02 10:00', cancelled_at: null, cancel_reason: null, ...over });
        const entry = { id: 1, number: 'JV-2026-11-00001', date: '2026-11-02', memo: 'Invoice', reverses: null, reason: null, lines: [
            { code: '1100', name: 'Patient receivables', name_ar: 'مدينو المرضى', debit: 228, credit: 0 }, { code: '1110', name: 'Insurer receivables', name_ar: 'مدينو التأمين', debit: 912, credit: 0 },
            { code: '4040', name: 'Dermatology revenue', name_ar: 'إيراد الجلدية', debit: 0, credit: 1000 }, { code: '2100', name: 'VAT payable', name_ar: 'ضريبة مستحقة', debit: 0, credit: 140 }] };
        const showBase = { can: { edit: false, delete: false, change_issued: true, cancel_draft: false, approve_discount: false }, catalog: [{ id: 1, code: 'S01', name: 'General consultation', name_ar: 'كشف عام', category: 'cons', price: 450, taxable: false }],
            currencies: { main: 'EGP', extra: ['USD'], rates: { USD: 50 } }, clinic: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو', tax_number: '512-377-401', phone: '+20 2 2345 6789', email: null, branch: { name: 'Maadi', name_ar: 'المعادي' } }, my_limit: 10, problems: {} };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const list = await mount(Index, { invoices: paged([row(5, 'INV-2026-11-00001', 'issued', 1140, 228, 912), row(6, null, 'draft', 450, 450, 0), row(7, 'INV-2026-11-00002', 'cancelled', 300, 300, 0)]), filters: { q: '', status: '' },
                counts: { all: 3, draft: 1, issued: 1, cancelled: 1 }, tiles: { invoiced: 1140, drafts: 1, patients: 228, insurers: 912 }, currency: 'EGP' });
            expect(list).toContain('INV-2026-11-00001');
            expect(list).toContain(ui[lang].inv_no_number);
            for (const k of ['draft', 'issued', 'cancelled']) expect(list, k).toContain(ui[lang]['inv_status_' + k]);
            expect(list).toContain('1,140');
            expect(list).toContain(ui[lang].inv_t_insurers);
            expect(list).not.toContain('mb-back');

            const issued = await mount(Show, { ...showBase, invoice: inv(), lines: [line(1, 'Laser session', 'جلسة ليزر', 1, 1000)], entries: [entry] });
            expect(issued).toContain('INV-2026-11-00001');
            expect(issued).toContain('512-377-401');                                    // the clinic's tax number on the paper
            expect(issued).toContain('JV-2026-11-00001');                               // the accounting entry
            expect(issued).toContain('1,140');
            expect(issued).toContain('228');
            expect(issued).toContain('912');
            expect(issued).toContain(ui[lang].inv_wht_row);
            expect(issued).toContain(ui[lang].inv_back_to_draft);
            expect(issued).toContain(ui[lang].inv_cancel);
            expect(issued).not.toContain('btn green');                                   // no "issue" button: it is already issued
            expect(issued).not.toContain(ui[lang].inv_add_service);                     // no editing without going back to draft

            const draft = await mount(Show, { ...showBase, can: { edit: true, delete: false, change_issued: false, cancel_draft: true, approve_discount: true },
                invoice: inv({ status: 'draft', discount_amount: 150, discount_percent: 15, discount_reason: 'Staff', total: 990 }), lines: [line(1, 'MRI knee', 'رنين على الركبة', 1, 3200, true, true)], entries: [],
                problems: { approvals: 'These services need the insurer’s approval number first' } });
            expect(draft).toContain(ui[lang].inv_draft_hint);
            expect(draft).toContain('btn green');                                        // the "issue invoice" button
            expect(draft).toContain(ui[lang].inv_add_service);
            expect(draft).toContain(ui[lang].inv_needs_approval);
            expect(draft).toContain(ui[lang].inv_discount_approve);
            expect(draft).toContain(ui[lang].inv_problems);
            expect(draft).toContain('approval number');
            expect(draft).toContain(ui[lang].inv_draft_has_number.replace(':number', 'INV-2026-11-00001'));   // a numbered draft keeps its number
            expect(draft).toContain(ui[lang].inv_entry_none);
            expect(draft).toContain(ui[lang].inv_currency);                              // an extra currency is available

            const cancelled = await mount(Show, { ...showBase, can: { edit: false, delete: false, change_issued: false, cancel_draft: false, approve_discount: false },
                invoice: inv({ status: 'cancelled', cancelled_at: '2026-11-03 09:00', cancel_reason: 'Patient left' }), lines: [line(1, 'Laser session', 'جلسة ليزر', 1, 1000)], entries: [entry, { ...entry, id: 2, number: 'JV-2026-11-00002', reverses: 1, reason: 'cancelled' }] });
            expect(cancelled).toContain('Patient left');
            expect(cancelled).toContain(ui[lang].inv_entry_reversal);
            expect(cancelled).toContain('JV-2026-11-00002');
            expect(cancelled).not.toContain('btn green');
        }
    });

    it('cashier: opening a shift, the open shift with its tiles and receipts, and the other open shifts (both languages)', async () => {
        const { default: Cashier } = await import('@/Pages/Cashier/Index.vue');
        const pat = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل' };
        const shift = { id: 1, number: 'SH-2026-11-00001', cashier: 'Hany Ragab', cashier_id: 7, opened_at: '08:00', opened_date: '2026-11-02', opening_float: 2000, branch: { name: 'Maadi', name_ar: 'المعادي' },
            totals: { by_method: { cash: 28450, card: 44300, wallet: 5200, transfer: 2000 }, cash_in: 28450, cash_out: 0, expected: 30450 } };
        const payments = [{ id: 1, time: '09:10', number: 'RC-2026-11-00001', type: 'payment', method: 'cash', status: 'posted', amount: 450, patient: pat },
            { id: 2, time: '09:30', number: 'RC-2026-11-00002', type: 'payment', method: 'card', status: 'voided', amount: 300, patient: pat }, { id: 3, time: '10:00', number: 'RC-2026-11-00003', type: 'refund', method: 'cash', status: 'posted', amount: 50, patient: pat }];
        const previous = [{ id: 9, number: 'SH-2026-10-00030', cashier: 'Hany Ragab', closed_at: '2026-10-30 20:00', expected: 5000, counted: 4950, variance: -50 }, { id: 8, number: 'SH-2026-10-00029', cashier: 'Mona', closed_at: '2026-10-29 20:00', expected: 5000, counted: 5020, variance: 20 }];
        const base = { payments: [], previous, others: [], denominations: [200, 100, 50, 20, 10, 5, 1, 0.5, 0.25], currency: 'EGP', is_manager: true };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const closed = await mount(Cashier, { ...base, shift: null });
            expect(closed).toContain(ui[lang].cs_open_title);
            expect(closed).toContain(ui[lang].cs_float);
            expect(closed).toContain('SH-2026-10-00030');
            expect(closed).toContain('-50');                                           // last shift was short
            expect(closed).not.toContain(ui[lang].cs_close);                           // nothing to close yet
            expect(closed).not.toContain('mb-back');

            const open = await mount(Cashier, { ...base, shift, payments, others: [{ ...shift, id: 2, number: 'SH-2026-11-00002', cashier: 'Mona', totals: { ...shift.totals, expected: 900 } }] });
            expect(open).toContain('SH-2026-11-00001');
            expect(open).toContain('30,450');                                          // expected in the drawer
            expect(open).toContain(ui[lang].cs_t_float.replace(':n', '2,000'));
            expect(open).toContain('RC-2026-11-00001');
            expect(open).toContain(ui[lang].py_voided);                                // the voided receipt is marked
            expect(open).toContain(ui[lang].py_t_refund);
            expect(open).toContain(ui[lang].py_m_card);
            expect(open).toContain(ui[lang].cs_close);
            expect(open).toContain(ui[lang].cs_others);                                // a manager sees the other open shifts
            expect(open).toContain('SH-2026-11-00002');
            expect(open).not.toContain(ui[lang].cs_open_btn);                          // no "open shift" button: one is open
        }
    });

    it('receipt and credit note papers (both languages)', async () => {
        const { default: Receipt } = await import('@/Pages/Payments/Receipt.vue');
        const { default: Note } = await import('@/Pages/CreditNotes/Show.vue');
        const patient = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل' };
        const clinic = { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو', tax_number: '512-377-401', phone: '+20 2 2345 6789' };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const receipt = await mount(Receipt, { payment: { id: 1, number: 'RC-2026-11-00001', type: 'payment', status: 'posted', method: 'cash', currency: 'USD', exchange_rate: 52, amount_foreign: 20, amount: 1040, cleared: 1000, fx: 40,
                reference: 'TX-1', paid_at: '2026-11-02 10:00', by: 'Hany Ragab', shift: 'SH-2026-11-00001', void_reason: null }, patient, invoice: { id: 5, number: 'INV-2026-11-00001', total: 1000, patient_share: 1000, paid: 1000, credited: 0, due: 0 },
                credit: 50, main_currency: 'EGP', clinic });
            expect(receipt).toContain('RC-2026-11-00001');
            expect(receipt).toContain('512-377-401');
            expect(receipt).toContain('1,040');
            expect(receipt).toContain(ui[lang].py_amount_in.replace(':code', 'USD'));       // the foreign amount and rate are shown
            expect(receipt).toContain(ui[lang].py_fx);
            expect(receipt).toContain(ui[lang].py_credit_left);
            expect(receipt).toContain('INV-2026-11-00001');
            expect(receipt).toContain(ui[lang].py_m_cash);

            const voided = await mount(Receipt, { payment: { id: 1, number: 'RC-2026-11-00001', type: 'advance', status: 'voided', method: 'card', currency: 'EGP', exchange_rate: 1, amount_foreign: null, amount: 500, cleared: 500, fx: 0,
                reference: null, paid_at: '2026-11-02 10:00', by: null, shift: null, void_reason: 'Wrong patient' }, patient, invoice: null, credit: 0, main_currency: 'EGP', clinic });
            expect(voided).toContain(ui[lang].py_voided);
            expect(voided).toContain('Wrong patient');
            expect(voided).not.toContain(ui[lang].py_credit_left);

            const note = await mount(Note, { note: { id: 1, number: 'CN-2026-11-00001', date: '2026-11-02', reason: 'Patient declined', subtotal: 1500, discount: 150, vat: 189, total: 1539, settlement: 'credit', refund_amount: 450 },
                lines: [{ name: 'Laser session', name_ar: 'جلسة ليزر', quantity: 1, amount: 1500, discount: 150, vat: 189 }], invoice: { id: 5, number: 'INV-2026-11-00001' }, patient, main_currency: 'EGP', clinic });
            expect(note).toContain('CN-2026-11-00001');
            expect(note).toContain('Patient declined');
            expect(note).toContain('1,539');
            expect(note).toContain(ui[lang].cn_settle_credit);
            expect(note).toContain(ui[lang].inv_vat_plain);
        }
    });

    it('invoice with money: receipts, the balance, the buttons that depend on the shift, credit notes and the void window (both languages)', async () => {
        const { default: Show } = await import('@/Pages/Invoices/Show.vue');
        const pat = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', phone: '0100' };
        const line = { id: 11, service_id: 1, name: 'General consultation', name_ar: 'كشف عام', quantity: 2, unit_price: 500, standard_price: 500, covered: true, needs_approval: false, approval_number: null, taxable: false, amount: 1000, discount: 0, vat: 0, total: 1000 };
        const inv = { id: 5, number: 'INV-2026-11-00001', status: 'issued', invoice_date: '2026-11-02', visit_id: null, patient: pat, doctor: null, insurer: null, contract: null, currency: 'EGP', exchange_rate: 1, total_foreign: null,
            subtotal: 1000, discount_type: 'percent', discount_value: 0, discount_amount: 0, discount_percent: 0, discount_reason: null, discount_approved: false, vat_rate: 14, vat_amount: 0, total: 1000, copay_percent: null,
            patient_share: 1000, insurer_share: 0, wht_rate: 0, wht_amount: 0, notes: null, issued_at: '2026-11-02 10:00', cancelled_at: null, cancel_reason: null };
        const payment = (id, number, type, method, amount, status = 'posted', can_void = true) => ({ id, number, type, method, status, currency: 'EGP', exchange_rate: 1, amount_foreign: null, amount, cleared: amount, fx: 0, paid_at: '2026-11-02 10:05', by: 'Hany', void_reason: null, can_void });
        const base = { invoice: inv, lines: [line], entries: [], problems: {}, can: { edit: false, delete: false, change_issued: false, cancel_draft: false, approve_discount: false }, catalog: [],
            currencies: { main: 'EGP', extra: ['USD'], rates: { USD: 50 } }, clinic: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو', tax_number: null, phone: null, email: null, branch: null }, my_limit: 10 };
        const billing = { paid: 400, credited: 100, due: 500, pay_status: 'partial', payments: [payment(1, 'RC-2026-11-00001', 'payment', 'cash', 400), payment(2, 'RC-2026-11-00002', 'payment', 'card', 300, 'voided', false)],
            credit_notes: [{ id: 1, number: 'CN-2026-11-00001', date: '2026-11-02', total: 100, reason: 'One session less', settlement: 'none', refund: 0 }], credited_quantity: { 11: 0 }, patient_credit: 250,
            shift: { id: 1, number: 'SH-2026-11-00001' }, can_collect: true, can_credit_note: true, refund_limit: 500, unlimited_refunds: false };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const withShift = await mount(Show, { ...base, billing });
            expect(withShift).toContain(ui[lang].py_payments);
            expect(withShift).toContain(ui[lang].py_status_partial);
            expect(withShift).toContain('RC-2026-11-00001');
            expect(withShift).toContain(ui[lang].py_voided);                           // the voided receipt is marked
            expect(withShift).toContain(ui[lang].py_void);                             // and the live one can be voided
            expect(withShift).toContain(ui[lang].py_collect);
            expect(withShift).toContain(ui[lang].cn_new);
            expect(withShift).toContain('CN-2026-11-00001');
            expect(withShift).toContain('One session less');
            expect(withShift).toContain('500');                                        // the balance
            expect(withShift).not.toContain(ui[lang].py_open_shift);                   // there is a shift, nothing to open

            const noShift = await mount(Show, { ...base, billing: { ...billing, shift: null, payments: [], credit_notes: [] } });
            expect(noShift).toContain(ui[lang].py_open_shift);                         // a link to the cashier to open one
            expect(noShift).toContain(ui[lang].py_none);

            const paid = await mount(Show, { ...base, billing: { ...billing, due: 0, pay_status: 'paid', can_collect: false, can_credit_note: false } });
            expect(paid).toContain(ui[lang].py_status_paid);
            expect(paid).not.toContain(ui[lang].py_collect);
            expect(paid).not.toContain(ui[lang].cn_new);

            const draft = await mount(Show, { ...base, invoice: { ...inv, status: 'draft', number: null }, can: { ...base.can, edit: true }, billing: { ...billing, pay_status: null } });
            expect(draft).not.toContain(ui[lang].py_payments);                         // no payments on a draft
        }
    });

    it('the dashboard puts a cash difference in front of the managers (both languages)', async () => {
        const { default: Dashboard } = await import('@/Pages/Dashboard.vue');
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const alerts = [{ id: 1, kind: 'cash_variance', severity: 'danger', at: '2026-11-02 20:00', data: { shift_id: 1, number: 'SH-2026-11-00001', cashier: 'Hany Ragab', variance: -50, expected: 2450, counted: 2400 } },
                { id: 2, kind: 'cash_variance', severity: 'warning', at: '2026-11-02 21:00', data: { shift_id: 2, number: 'SH-2026-11-00002', cashier: 'Mona', variance: 20, expected: 100, counted: 120 } }];
            const html = await mount(Dashboard, { platform: null, alerts });
            expect(html).toContain(ui[lang].al_title);
            expect(html).toContain(ui[lang].al_cash_variance.replace(':number', 'SH-2026-11-00001'));
            expect(html).toContain(ui[lang].al_short.replace(':n', '50'));
            expect(html).toContain(ui[lang].al_over.replace(':n', '20'));
            expect(html).toContain('Hany Ragab');
            expect(html).toContain(ui[lang].al_ack);

            const none = await mount(Dashboard, { platform: null, alerts: [] });
            expect(none).not.toContain(ui[lang].al_title);
        }
    });

    it('claims: the list with its tiles, the aging, and the batch window (both languages)', async () => {
        const { default: Claims } = await import('@/Pages/Claims/Index.vue');
        const insurer = { name: 'MedNet Insurance', name_ar: 'ميدنت للتأمين' };
        const row = (id, number, status, claimed, over = {}) => ({ id, number, date: '2026-11-02', status, reference: null, insurer, invoices: 3, claimed, approved: 0, paid: 0, written_off: 0, payable: 0, rejected_left: 0, note: null, ...over });
        const paged = (data) => ({ data, links: [], from: 1, to: data.length, total: data.length, current_page: 1, last_page: 1, per_page: 25, prev_page_url: null, next_page_url: null });
        const base = { filters: { q: '', status: '' }, tab: 'claims', counts: { all: 4, draft: 0, submitted: 1, pending: 0, approved: 1, rejected: 1, settled: 1, cancelled: 0 },
            tiles: { sent: 12000, approved: 38400, rejected: 6200, rejected_count: 1, collected: 54000, avg_days: 38 }, insurers: [{ id: 1, name: 'MedNet Insurance', name_ar: 'ميدنت للتأمين', claimable: 3 }],
            aging: null, currency: 'EGP', can_money: true };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const list = await mount(Claims, { ...base, claims: paged([row(1, 'CL-2026-11-00001', 'submitted', 12000), row(2, 'CL-2026-11-00002', 'approved', 38400, { payable: 38400 }),
                row(3, 'CL-2026-11-00003', 'rejected', 6200, { rejected_left: 6200, note: 'Missing approval number' }), row(4, 'CL-2026-11-00004', 'settled', 54000, { paid: 54000 })]) });
            expect(list).toContain('CL-2026-11-00001');
            for (const k of ['submitted', 'approved', 'rejected', 'settled']) expect(list, k).toContain(ui[lang]['cl_status_' + k]);
            expect(list).toContain('Missing approval number');                       // the reason a claim was rejected
            expect(list).toContain(ui[lang].cl_fix.replace('&', '&amp;'));          // a button on the rejected claim
            expect(list).toContain(ui[lang].cl_record_payment);                      // and on the approved one
            expect(list).toContain(ui[lang].cl_t_avg.replace(':n', '38'));
            expect(list).toContain(ui[lang].cl_t_rejected_note.replace(':n', '1'));
            expect(list).toContain('38.4K');
            expect(list).not.toContain('mb-back');

            const noMoney = await mount(Claims, { ...base, can_money: false, claims: paged([row(2, 'CL-2026-11-00002', 'approved', 38400, { payable: 38400 })]) });
            expect(noMoney).not.toContain(ui[lang].cl_record_payment);               // the front desk does not record the insurer's money

            const aging = { as_of: '2026-11-02', buckets: ['current', 'd1_30', 'd31_60', 'd61_90', 'over_90'], total: 9000, unclaimed: 4000, ledger: 9000, difference: 0,
                rows: [{ insurer, total: 9000, buckets: { current: 3000, d1_30: 2000, d31_60: 1000, d61_90: 0, over_90: 3000 } }], totals: { current: 3000, d1_30: 2000, d31_60: 1000, d61_90: 0, over_90: 3000 } };
            const aged = await mount(Claims, { ...base, tab: 'aging', claims: paged([]), aging });
            expect(aged).toContain('MedNet Insurance'.length ? (lang === 'en' ? 'MedNet Insurance' : 'ميدنت للتأمين') : '');
            for (const b of aging.buckets) expect(aged, b).toContain(ui[lang]['cl_age_' + b]);
            expect(aged).toContain('9,000');
            expect(aged).toContain(ui[lang].cl_aging_ledger.replace(':ledger', '9,000 EGP'));        // it agrees with the ledger
            expect(aged).toContain(ui[lang].cl_aging_unclaimed.replace(':n', '4,000 EGP'));
            expect(aged).not.toContain(ui[lang].cl_t_sent);                           // the claims tiles belong to the other tab

            const off = await mount(Claims, { ...base, tab: 'aging', claims: paged([]), aging: { ...aging, difference: 150, ledger: 9150 } });
            expect(off).toContain(ui[lang].cl_aging_diff.replace(':n', '150'));        // a difference is shown, not hidden
        }
    });

    it('a claim: its invoices, payments and entries, and the buttons that depend on its status and the role (both languages)', async () => {
        const { default: Claim } = await import('@/Pages/Claims/Show.vue');
        const patient = { code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل' };
        const line = (id, number, over = {}) => ({ id, state: 'open', claimed: 912, approved: 912, paid: 0, withheld: 0, written_off: 0, reason: null, payable: 912, rejected_left: 0, outstanding: 912,
            invoice: { id: id + 10, number, date: '2026-11-02', wht_amount: 8, patient }, can_release: false, can_writeoff: true, ...over });
        const claim = (status, over = {}) => ({ id: 1, number: 'CL-2026-11-00001', status, reference: 'INS-4411', notes: null, submitted_on: '2026-11-02', responded_on: '2026-11-03', claimed: 1312, approved: 912, paid: 0, withheld: 0,
            written_off: 0, payable: 912, rejected_left: 400, insurer: { id: 1, name: 'MedNet Insurance', name_ar: 'ميدنت للتأمين', credit_terms_days: 30 }, ...over });
        const can = (over = {}) => ({ edit: false, submit: false, pending: false, respond: false, pay: false, writeoff: true, void: true, resubmit: false, delete: false, ...over });
        const base = { lines: [line(1, 'INV-2026-11-00001'), line(2, 'INV-2026-11-00002', { claimed: 400, approved: 0, payable: 0, rejected_left: 400, outstanding: 400, reason: 'Not covered', can_release: true })],
            payments: [], writeoffs: [], entries: [], pay_default: { gross: 912, withheld: 8 }, can: can(), methods: ['transfer', 'cheque'], currency: 'EGP' };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const approved = await mount(Claim, { ...base, claim: claim('approved'), can: can({ pay: true }) });
            expect(approved).toContain('CL-2026-11-00001');
            expect(approved).toContain(ui[lang].cl_status_approved);
            expect(approved).toContain('INV-2026-11-00002');
            expect(approved).toContain('Not covered');                                // the rejection reason on its invoice
            expect(approved).toContain(ui[lang].cl_release);                          // the rejected one can be taken out
            expect(approved).toContain(ui[lang].cl_pay);
            expect(approved).toContain('btn line xs');                                // the write-off button
            expect(approved).not.toContain(ui[lang].cl_submit);
            expect(approved).not.toContain(ui[lang].cl_respond);
            expect(approved).toContain(ui[lang].cl_rejected_left);
            expect(approved).toContain(ui[lang].cl_entries_none);

            const draft = await mount(Claim, { ...base, claim: claim('draft', { responded_on: null, submitted_on: null }), lines: [line(1, 'INV-2026-11-00001', { approved: null, payable: 912, can_writeoff: false })], can: can({ edit: true, submit: true, delete: true, writeoff: false, void: false }) });
            expect(draft).toContain(ui[lang].cl_submit);
            expect(draft).toContain(ui[lang].cl_add_invoices);
            expect(draft).toContain(ui[lang].cl_delete);
            expect(draft).toContain(ui[lang].cl_remove);
            expect(draft).not.toContain(ui[lang].cl_pay);
            expect(draft).not.toContain('btn line xs');                               // no write-off before it is sent

            const sent = await mount(Claim, { ...base, claim: claim('submitted', { responded_on: null }), can: can({ pending: true, respond: true }) });
            expect(sent).toContain(ui[lang].cl_mark_pending);
            expect(sent).toContain(ui[lang].cl_respond);

            const rejected = await mount(Claim, { ...base, claim: claim('rejected', { payable: 0 }), can: can({ resubmit: true }) });
            expect(rejected).toContain(ui[lang].cl_resubmit);

            const paid = await mount(Claim, { ...base, claim: claim('settled', { paid: 912, withheld: 8, payable: 0, rejected_left: 0 }), can: can(),
                payments: [{ id: 1, number: 'IP-2026-11-00001', received_on: '2026-11-04', method: 'transfer', reference: 'TRX-1', gross: 912, withheld: 8, net: 904, status: 'posted', void_reason: null, by: 'Hany' },
                    { id: 2, number: 'IP-2026-11-00002', received_on: '2026-11-04', method: 'cheque', reference: null, gross: 100, withheld: 1, net: 99, status: 'voided', void_reason: 'Wrong claim', by: 'Hany' }],
                writeoffs: [{ id: 1, invoice: 'INV-2026-11-00002', amount: 400, reason: 'Insurer will not pay', by: 'Mona', date: '2026-11-05' }],
                entries: [{ id: 1, number: 'JV-2026-11-00009', date: '2026-11-04', memo: 'Claim payment IP-2026-11-00001', reverses: null, lines: [
                    { code: '1010', name: 'Bank', name_ar: 'البنك', debit: 904, credit: 0 }, { code: '1160', name: 'Withholding tax receivable', name_ar: 'ضريبة خصم مدينة', debit: 8, credit: 0 }, { code: '1110', name: 'Insurer receivables', name_ar: 'مدينو التأمين', debit: 0, credit: 912 }] }] });
            expect(paid).toContain('IP-2026-11-00001');
            expect(paid).toContain('TRX-1');
            expect(paid).toContain('904');                                            // what reached the bank
            expect(paid).toContain(ui[lang].py_voided);
            expect(paid).toContain(ui[lang].cl_m_cheque);
            expect(paid).toContain('Insurer will not pay');                           // the write-off and its reason
            expect(paid).toContain('JV-2026-11-00009');
            expect(paid).toContain('1160');                                           // the withholding tax receivable
            expect(paid).toContain(ui[lang].cl_void);
        }
    });

    it('the invoice page shows what the insurer owes and where it is in a claim (both languages)', async () => {
        const { default: Show } = await import('@/Pages/Invoices/Show.vue');
        const pat = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', phone: '0100' };
        const inv = { id: 5, number: 'INV-2026-11-00001', status: 'issued', invoice_date: '2026-11-02', visit_id: null, patient: pat, doctor: null, insurer: { id: 1, name: 'MedNet Insurance', name_ar: 'ميدنت للتأمين', type: 'insurance' },
            contract: { id: 2, name: '2026' }, currency: 'EGP', exchange_rate: 1, total_foreign: null, subtotal: 1000, discount_type: 'percent', discount_value: 0, discount_amount: 0, discount_percent: 0, discount_reason: null,
            discount_approved: false, vat_rate: 14, vat_amount: 140, total: 1140, copay_percent: 20, patient_share: 228, insurer_share: 912, wht_rate: 1, wht_amount: 8, notes: null, issued_at: '2026-11-02 10:00', cancelled_at: null, cancel_reason: null };
        const line = { id: 11, service_id: 1, name: 'Laser session', name_ar: 'جلسة ليزر', quantity: 1, unit_price: 1000, standard_price: 1000, covered: true, needs_approval: false, approval_number: null, taxable: true, amount: 1000, discount: 0, vat: 140, total: 1140 };
        const billing = (insurer) => ({ paid: 0, credited: 0, due: 228, pay_status: 'unpaid', payments: [], credit_notes: [], credited_quantity: {}, patient_credit: 0, shift: null, can_collect: false, can_credit_note: true, refund_limit: 500, unlimited_refunds: false, insurer });
        const base = { invoice: inv, lines: [line], entries: [], problems: {}, can: { edit: false, delete: false, change_issued: false, cancel_draft: false, approve_discount: false }, catalog: [],
            currencies: { main: 'EGP', extra: [], rates: {} }, clinic: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو', tax_number: null, phone: null, email: null, branch: null }, my_limit: 10 };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const free = await mount(Show, { ...base, billing: billing({ share: 912, credited: 0, paid: 0, written_off: 0, due: 912, wht_amount: 8, claim: null, can_open_claims: true }) });
            expect(free).toContain(ui[lang].inv_insurer_card);
            expect(free).toContain(ui[lang].inv_not_claimed);
            expect(free).toContain(ui[lang].inv_ins_due);
            expect(free).toContain(ui[lang].inv_ins_wht);
            expect(free).not.toContain(ui[lang].inv_open_claim);

            const inClaim = await mount(Show, { ...base, billing: billing({ share: 912, credited: 0, paid: 500, written_off: 12, due: 400, wht_amount: 8, claim: { id: 9, number: 'CL-2026-11-00001', status: 'approved' }, can_open_claims: true }) });
            expect(inClaim).toContain(ui[lang].inv_in_claim);
            expect(inClaim).toContain(ui[lang].cl_status_approved);
            expect(inClaim).toContain(ui[lang].inv_open_claim);
            expect(inClaim).toContain(ui[lang].inv_ins_paid);
            expect(inClaim).toContain(ui[lang].inv_ins_written_off);

            const noAccess = await mount(Show, { ...base, billing: billing({ share: 912, credited: 0, paid: 0, written_off: 0, due: 912, wht_amount: 8, claim: { id: 9, number: 'CL-2026-11-00001', status: 'submitted' }, can_open_claims: false }) });
            expect(noAccess).not.toContain(ui[lang].inv_open_claim);                   // a person without the claims screen gets no link to it

            const self = await mount(Show, { ...base, invoice: { ...inv, insurer: null }, billing: billing(null) });
            expect(self).not.toContain(ui[lang].inv_insurer_card);
        }
    });

    it('packages: the sold list with its tiles, what is for sale, and the windows that stay closed (both languages)', async () => {
        const { default: Packages } = await import('@/Pages/Packages/Index.vue');
        const pat = (n, nAr) => ({ id: 3, code: 'P-10003', name: n, name_ar: nAr });
        const row = (id, number, state, used, o = {}) => ({ id, number, name: 'Laser — 6 sessions', name_ar: 'ليزر — ٦ جلسات', status: state === 'partial' ? 'active' : state, state, patient: pat('Salma Adel', 'سلمى عادل'), used, total: 6,
            price: 2052, paid: 2052, sold_on: '2026-11-02', expires_on: '2027-05-01', time_up: false, unearned: 1800, allowed: 6, next_value: 300, blocked_unpaid: false, can_session: state === 'active', invoice_id: 5, ...o });
        const paged = (data) => ({ data, links: [], from: 1, to: data.length, total: data.length, current_page: 1, last_page: 1, per_page: 25, prev_page_url: null, next_page_url: null });
        const base = { filters: { q: '', status: '' }, tab: 'sold', counts: { all: 5, active: 1, partial: 1, completed: 1, expired: 1, cancelled: 1 }, tiles: { active: 2, sessions: 9, unearned: 3600 },
            templates: [{ id: 1, name: 'Laser — 6 sessions', name_ar: 'ليزر — ٦ جلسات', sessions: 6, price: 1800, validity_days: 180, is_active: true, notes: null, service: { id: 1, name: 'Laser session', name_ar: 'جلسة ليزر', price: 300, category: 'derm' }, regular_price: 1800 },
                { id: 2, name: 'Peel — 4', name_ar: null, sessions: 4, price: 1500, validity_days: null, is_active: false, notes: null, service: { id: 2, name: 'Peel', name_ar: 'تقشير', price: 500, category: 'derm' }, regular_price: 2000 }],
            services: [{ id: 1, code: 'S01', name: 'Laser session', name_ar: 'جلسة ليزر', price: 300, category: 'derm' }], doctors: [{ id: 2, name: 'Dr. Layla Hamdy' }], can_manage: true, need_payment: true, currency: 'EGP' };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const sold = await mount(Packages, { ...base, packages: paged([row(1, 'PK-2026-11-00001', 'active', 2), row(2, 'PK-2026-11-00002', 'partial', 0, { paid: 1026, allowed: 3 }),
                row(3, 'PK-2026-11-00003', 'completed', 6, { can_session: false, unearned: 0 }), row(4, 'PK-2026-11-00004', 'expired', 1, { can_session: false, time_up: false }),
                row(5, 'PK-2026-11-00005', 'active', 1, { time_up: true, can_session: false })]) });
            expect(sold).toContain('PK-2026-11-00001');
            for (const k of ['active', 'partial', 'completed', 'expired']) expect(sold, k).toContain(ui[lang]['pk_state_' + k]);
            expect(sold).toContain(ui[lang].pk_record);                                  // the button to give a session
            expect(sold).toContain(ui[lang].pk_time_up);
            expect(sold).toContain(ui[lang].pk_t_unearned_note);
            expect(sold).toContain('3.6K');
            expect(sold).toContain('1,026');                                             // paid so far of the price
            expect(sold).not.toContain('mb-back');                                       // no window opens by itself

            const blocked = await mount(Packages, { ...base, packages: paged([row(2, 'PK-2026-11-00002', 'partial', 3, { paid: 1026, allowed: 3, can_session: false, blocked_unpaid: true })]) });
            expect(blocked).not.toContain(ui[lang].pk_record);
            expect(blocked).toContain(ui[lang].pk_allowed.replace(':n', '3'));          // why the session cannot be given

            const catalog = await mount(Packages, { ...base, tab: 'catalog', packages: paged([]) });
            expect(catalog).toContain(lang === 'en' ? 'Laser — 6 sessions' : 'ليزر — ٦ جلسات');
            expect(catalog).toContain(ui[lang].pk_cat_regular.replace(':amount', '1,800'));
            expect(catalog).toContain(ui[lang].pk_cat_saving.replace(':n', '25'));       // 1,500 against 2,000
            expect(catalog).toContain(ui[lang].pk_cat_off);                              // the one not for sale
            expect(catalog).toContain(ui[lang].pk_never);
            expect(catalog).toContain(ui[lang].pk_cat_edit);
            expect(catalog).toContain(ui[lang].pk_cat_new);

            const desk = await mount(Packages, { ...base, tab: 'catalog', can_manage: false, packages: paged([]) });
            expect(desk).not.toContain(ui[lang].pk_cat_edit);                            // the front desk does not change what is for sale
        }
    });

    it('a package: its sessions, the unearned value and what may be done (both languages)', async () => {
        const { default: Pkg } = await import('@/Pages/Packages/Show.vue');
        const patient = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل' };
        const pkg = (state, o = {}) => ({ id: 1, number: 'PK-2026-11-00001', name: 'Laser — 6 sessions', name_ar: 'ليزر — ٦ جلسات', status: state, state, patient, used: 2, total: 6, price: 1846.8, paid: 1846.8, sold_on: '2026-11-02',
            expires_on: '2027-05-01', time_up: false, unearned: 1200, allowed: 6, next_value: 300, blocked_unpaid: false, can_session: state === 'active', invoice_id: 5, value: 1800, discount: 180, vat: 226.8,
            recognized: 600, released: 0, category: 'derm', closed_at: null, cancel_reason: null, ...o });
        const sessions = [{ id: 1, number: 1, performed_on: '2026-11-02', doctor: 'Dr. Layla Hamdy', value: 300, notes: 'First pass', status: 'given', by: 'Hany', void_reason: null },
            { id: 2, number: 2, performed_on: '2026-11-04', doctor: null, value: 300, notes: null, status: 'given', by: 'Hany', void_reason: null },
            { id: 3, number: 3, performed_on: '2026-11-05', doctor: null, value: 300, notes: null, status: 'voided', by: 'Hany', void_reason: 'Wrong patient' }];
        const entries = [{ id: 1, number: 'JV-2026-11-00004', date: '2026-11-02', memo: 'Session 1 of PK-2026-11-00001', reverses: null, lines: [{ code: '2300', name: 'Patient credits & advances', name_ar: 'أرصدة وسلف المرضى', debit: 300, credit: 0 }, { code: '4040', name: 'Dermatology revenue', name_ar: 'إيراد الجلدية', debit: 0, credit: 300 }] }];
        const base = { sessions, invoice: { id: 5, number: 'INV-2026-11-00001', status: 'issued', patient_share: 1846.8, paid: 1846.8, credited: 0, due: 0 }, entries, doctors: [{ id: 2, name: 'Dr. Layla Hamdy' }], can: { session: true, manage: true }, currency: 'EGP' };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const active = await mount(Pkg, { ...base, package: pkg('active') });
            expect(active).toContain('PK-2026-11-00001');
            expect(active).toContain(ui[lang].pk_session_n.replace(':n', '1'));
            expect(active).toContain('Dr. Layla Hamdy');
            expect(active).toContain('Wrong patient');                                   // an undone session keeps its reason
            expect(active).toContain(ui[lang].pk_unearned);
            expect(active).toContain('1,200');
            expect(active).toContain(ui[lang].pk_discount);
            expect(active).toContain('JV-2026-11-00004');
            expect(active).toContain(ui[lang].pk_record);                                // give another session
            expect(active).toContain(ui[lang].pk_cancel);
            expect(active).not.toContain(ui[lang].pk_expire);                            // there is still time

            const late = await mount(Pkg, { ...base, package: pkg('active', { time_up: true, can_session: false }) });
            expect(late).toContain(ui[lang].pk_expire);                                  // time is up: the rest can become revenue
            expect(late).toContain(ui[lang].pk_time_up);

            const cancelled = await mount(Pkg, { ...base, package: pkg('cancelled', { released: 1231.2, cancel_reason: 'Moving abroad', unearned: 0 }) });
            expect(cancelled).toContain(ui[lang].pk_state_cancelled);
            expect(cancelled).toContain(ui[lang].pk_credit_released);
            expect(cancelled).toContain('1,231.2');
            expect(cancelled).toContain('Moving abroad');
            expect(cancelled).not.toContain(ui[lang].pk_cancel);                         // already cancelled
            expect(cancelled).not.toContain(ui[lang].pk_record);

            const desk = await mount(Pkg, { ...base, package: pkg('active'), can: { session: true, manage: false } });
            expect(desk).toContain(ui[lang].pk_record);
            expect(desk).not.toContain(ui[lang].pk_cancel);                              // the front desk gives sessions but does not cancel
        }
    });

    it('the invoice editor offers packages and shows their sessions (both languages)', async () => {
        const { default: Show } = await import('@/Pages/Invoices/Show.vue');
        const pat = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', phone: '0100' };
        const inv = { id: 5, number: null, status: 'draft', invoice_date: '2026-11-02', visit_id: null, patient: pat, doctor: null, insurer: null, contract: null, currency: 'EGP', exchange_rate: 1, total_foreign: null,
            subtotal: 1800, discount_type: 'percent', discount_value: 0, discount_amount: 0, discount_percent: 0, discount_reason: null, discount_approved: false, vat_rate: 14, vat_amount: 252, total: 2052, copay_percent: null,
            patient_share: 2052, insurer_share: 0, wht_rate: 0, wht_amount: 0, notes: null, issued_at: null, cancelled_at: null, cancel_reason: null };
        const line = { id: 11, service_id: null, package_id: 7, package_sessions: 6, name: 'Laser — 6 sessions', name_ar: 'ليزر — ٦ جلسات', quantity: 1, unit_price: 1800, standard_price: 1800, covered: false, needs_approval: false, approval_number: null, taxable: true, amount: 1800, discount: 0, vat: 252, total: 2052 };
        const base = { invoice: inv, lines: [line], entries: [], problems: {}, can: { edit: true, delete: true, change_issued: false, cancel_draft: false, approve_discount: false },
            catalog: [{ id: 1, code: 'S01', name: 'General consultation', name_ar: 'كشف عام', category: 'cons', price: 450, taxable: false }], packages: [{ id: 7, name: 'Laser — 6 sessions', name_ar: 'ليزر — ٦ جلسات', sessions: 6, price: 1800, taxable: true }],
            currencies: { main: 'EGP', extra: [], rates: {} }, clinic: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو', tax_number: null, phone: null, email: null, branch: null }, my_limit: 10 };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const draft = await mount(Show, base);
            expect(draft).toContain(ui[lang].inv_add_package);                           // the packages are offered next to the services
            expect(draft).toContain(ui[lang].inv_pkg_sessions.replace(':n', '6'));      // and the number of sessions is shown on the line
            expect(draft).toContain('2,052');
            expect(draft).not.toContain('role="switch"');                                // a package has no "covered" switch: the patient pays it

            const none = await mount(Show, { ...base, packages: [] });
            expect(none).not.toContain(ui[lang].inv_add_package);                        // a clinic without packages sees none
        }
    });

    it('insurers: the cards, the insurer page with its contracts, and the contract with its price list (both languages)', async () => {
        const { default: Index } = await import('@/Pages/Insurers/Index.vue');
        const { default: Show } = await import('@/Pages/Insurers/Show.vue');
        const { default: Contract } = await import('@/Pages/Insurers/ContractForm.vue');
        const { default: InsurerForm } = await import('@/Pages/Insurers/Form.vue');
        const insurers = [
            { id: 1, name: 'MedNet', name_ar: 'ميدنت', type: 'insurance', is_active: true, credit_terms_days: 45, credit_limit: 500000, patients: 12, contracts: 2, copay: 20, contract: '2026', outstanding: 120000 },
            { id: 2, name: 'Acme Industries', name_ar: null, type: 'corporate', is_active: true, credit_terms_days: 30, credit_limit: null, patients: 3, contracts: 0, copay: null, contract: null, outstanding: 0 },
        ];
        const insurer = { ...insurers[0], tax_number: '512-377-401', contact_name: 'Hala', phone: '0100', email: 'a@b.test', notes: null };
        const contracts = [
            { id: 7, name: '2027', starts_on: '2027-01-01', ends_on: null, copay: 25, unlisted_covered: false, lines: 4, state: 'upcoming' },
            { id: 6, name: '2026', starts_on: '2026-01-01', ends_on: '2026-12-31', copay: 20, unlisted_covered: true, lines: 9, state: 'active' },
        ];
        const services = [
            { id: 1, code: 'S01', name: 'General consultation', name_ar: 'كشف عام', category: 'cons', standard: 450, listed: true, price: 400, covered: true, needs_approval: false },
            { id: 2, code: 'S24', name: 'MRI knee', name_ar: 'رنين على الركبة', category: 'rad', standard: 3200, listed: true, price: null, covered: true, needs_approval: true },
            { id: 3, code: 'S17', name: 'Botulinum treatment', name_ar: 'علاج بالبوتوكس', category: 'derm', standard: 3500, listed: false, price: null, covered: true, needs_approval: false },
        ];
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const list = await mount(Index, { insurers, currency: 'EGP', today: '2026-11-01' });
            expect(list).toContain(lang === 'en' ? 'MedNet' : 'ميدنت');
            expect(list).toContain('Acme Industries');
            expect(list).toContain(ui[lang].ins_copay.replace(':n', '20'));
            expect(list).toContain(ui[lang].ins_no_contract);              // the corporate client has no contract yet
            expect(list).toContain(ui[lang].ins_type_corporate);
            expect(list).toContain(ui[lang].ins_no_limit);
            expect(list).toContain('120,000');
            expect(list).toContain('/insurers/1');
            expect(await mount(Index, { insurers: [], currency: 'EGP', today: '2026-11-01' })).toContain(ui[lang].ins_none);

            const page = await mount(Show, { insurer, contracts, currency: 'EGP' });
            expect(page).toContain('2027');
            expect(page).toContain('/contracts/7/edit');
            expect(page).toContain(ui[lang].ins_c_state_upcoming);
            expect(page).toContain(ui[lang].ins_c_state_active);
            expect(page).toContain(ui[lang].ins_unlisted_no);
            expect(page).toContain(ui[lang].ins_c_open_ended);
            expect(page).not.toContain(ui[lang].ins_contract_none);        // there is an active contract: no warning
            expect(await mount(Show, { insurer, contracts: [contracts[0]], currency: 'EGP' })).toContain(ui[lang].ins_contract_none);   // only an upcoming one: nothing active today

            const form = await mount(Contract, { insurer, contract: null, services, categories: ['cons', 'rad', 'derm'], currency: 'EGP', today: '2026-11-01' });
            for (const k of ['ins_cf_terms', 'ins_cf_prices', 'ins_cf_col_covered', 'ins_cf_col_approval', 'ins_cf_unlisted']) expect(form, k).toContain(ui[lang][k]);
            expect(form).toContain('MRI knee'.length ? (lang === 'en' ? 'MRI knee' : 'رنين على الركبة') : '');
            expect(form).toContain('3,200');
            expect(form).toContain(ui[lang].ins_cf_listed_n.replace(':n', '2'));   // two of the three are on the list

            const edit = await mount(Contract, { insurer, contract: { id: 6, name: '2026', starts_on: '2026-01-01', ends_on: '2026-12-31', copay_percent: 20, unlisted_covered: true, notes: null, is_active: true }, services, categories: ['cons'], currency: 'EGP', today: '2026-11-01' });
            expect(edit).toContain(ui[lang].ins_cf_title_edit);

            const add = await mount(InsurerForm, { insurer: null, currency: 'EGP' });
            for (const k of ['ins_l_name', 'ins_l_terms', 'ins_l_limit', 'ins_hint_limit']) expect(add, k).toContain(ui[lang][k]);
            const change = await mount(InsurerForm, { insurer: { ...insurer, is_active: true }, currency: 'EGP' });
            expect(change).toContain(ui[lang].ins_l_active);
            expect(add).not.toContain(ui[lang].ins_l_active + '</');         // the on/off switch exists only when editing
        }
    });

    it('visit: the banner, notes, diagnosis, vitals with marks, prescription with the allergy alert, services and the paper (both languages)', async () => {
        const { default: Visit } = await import('@/Pages/Visits/Show.vue');
        const base = {
            visit: { id: 5, status: 'open', date: '2026-11-02', chief_complaint: 'Headache', examination: 'Alert', plan: 'Low-salt diet', follow_up_days: 30, sick_leave_days: 0, finished_at: null, queue_status: 'inconsult', queue_entry_id: 3,
                doctor: { id: 1, name: 'Dr. Layla Hamdy', specialty: 'Cardiology', specialty_ar: 'القلب' } },
            patient: { id: 7, code: 'P-10007', name: 'Omar Nabil', name_ar: 'عمر نبيل', gender: 'M', age: 47, allergies: 'Penicillin', chronic_conditions: 'Hypertension', blood_group: 'O+', payer_type: 'insurance', insurer_name: 'MedNet' },
            vitals: { bp_systolic: 148, bp_diastolic: 92, pulse: 76, temperature: 36.8, spo2: 98, weight: 82, height: 173, bmi: 27.4, by: 'Nadia', at: '12:28', flags: { bp: 'warn', pulse: 'ok', temperature: 'ok', spo2: 'ok', bmi: 'warn' } },
            diagnoses: [{ id: 1, name: 'Essential hypertension', code: 'I10' }],
            prescriptions: [{ drug: 'Amoxicillin 500 mg', dose: '1 cap', frequency: 'Every 8 hours', duration: '7 days' }, { drug: 'Paracetamol', dose: '500 mg', frequency: 'When needed', duration: '3 days' }],
            alerts: { 0: [{ type: 'family', word: 'penicillin' }] },
            services: [{ service_id: 1, name: 'General consultation', name_ar: 'كشف عام', quantity: 1, unit_price: 450, total: 450 }, { service_id: 5, name: 'ECG', name_ar: 'رسم قلب', quantity: 2, unit_price: 300, total: 600 }],
            orders: [{ service_id: 18, kind: 'lab', name: 'CBC', name_ar: 'صورة دم كاملة' }],
            catalog: [{ id: 18, code: 'S18', name: 'CBC', name_ar: 'صورة دم كاملة', price: 180, category: 'lab' }, { id: 23, code: 'S23', name: 'Chest X-ray', name_ar: 'أشعة على الصدر', price: 350, category: 'rad' }],
            previous: { id: 2, date: '2026-09-15', complaint: 'Cough', diagnoses: ['Allergic rhinitis'] },
            features: { lab: true, radiology: true, insurance: true }, currency: 'EGP', clinic: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو', branch: { name: 'Maadi', name_ar: 'المعادي' } },
            follow_up_choices: [7, 14, 30, 60, 90], sick_leave_choices: [0, 1, 2, 3, 5, 7, 10, 14], tab: 'c',
        };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const c = await mount(Visit, base);
            expect(c).toContain(lang === 'en' ? 'Omar Nabil' : 'عمر نبيل');
            expect(c).toContain('Penicillin');                          // the allergy in the banner
            expect(c).toContain('Essential hypertension');
            expect(c).toContain('I10');
            expect(c).toContain('148/92');                              // the vitals
            expect(c).toMatch(/vstat warn/);                            // …with the blood pressure marked
            expect(c).toContain(ui[lang].vs_finish);
            expect(c).toContain(ui[lang].vs_vitals_edit);
            expect(c).toContain('2026-09-15');                          // the last visit
            expect(c).toContain(ui[lang].vs_dx_hint);
            for (const k of ['vs_tab_c', 'vs_tab_o', 'vs_tab_r', 'vs_tab_b']) expect(c, k).toContain(ui[lang][k].replace('&', '&amp;'));
            expect(c).not.toContain('mb-back');

            const r = await mount(Visit, { ...base, tab: 'r' });
            expect(r).toContain(ui[lang].vs_alert);                     // penicillin family alert on the amoxicillin row
            expect(r).toContain('Amoxicillin 500 mg');
            expect(r).toContain(ui[lang].vs_rx_print);
            expect(r).toContain(ui[lang].vs_rx_hint);

            const b = await mount(Visit, { ...base, tab: 'b' });
            expect(b).toContain('General consultation'.slice(0, 7) === 'General' && lang === 'en' ? 'General consultation' : 'كشف عام');
            expect(b).toContain('1,050');                               // 450 + 2 × 300

            const o = await mount(Visit, { ...base, tab: 'o' });
            expect(o).toContain(lang === 'en' ? 'Chest X-ray' : 'أشعة على الصدر');
            expect(o).toContain(ui[lang].vs_orders_later);
            const none = await mount(Visit, { ...base, tab: 'o', features: { lab: false, radiology: false, insurance: false } });
            expect(none).toContain(ui[lang].vs_orders_none);

            const done = await mount(Visit, { ...base, visit: { ...base.visit, status: 'finished', finished_at: '13:05' } });
            expect(done).toContain(ui[lang].vs_finished_note);
            expect(done).toContain(ui[lang].vs_reopen);
            expect(done).not.toContain(ui[lang].vs_finish);
            expect(done).not.toContain(ui[lang].vs_vitals_edit);        // finished = read-only

            const nothing = await mount(Visit, { ...base, vitals: null, previous: null, diagnoses: [], alerts: [] });
            expect(nothing).toContain(ui[lang].vs_vitals_none);
            expect(nothing).toContain(ui[lang].vs_last_none);
        }
    });

    it('patient profile: the timeline, recent visits, blood-pressure chart and recent medicines', async () => {
        const { default: Show } = await import('@/Pages/Patients/Show.vue');
        const patient = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', gender: 'F', age: 31, phone: '0100', payer_type: 'cash', insurer_name: null, date_of_birth: null, email: null, national_id: null, source: null, address: null, member_number: null, card_expiry: null, registered: '2026-10-01', emergency_contact: null, emergency_details: null, branch: null, allergies: null, chronic_conditions: 'Hypertension', surgeries: null, family_history: null, blood_group: 'O+' };
        const history = {
            visits: [{ id: 9, date: '2026-10-20', status: 'finished', doctor: 'Dr. Layla Hamdy', complaint: 'Headache', plan: 'Low-salt diet', follow_up_days: 30, sick_leave_days: 2, diagnoses: ['Essential hypertension'], drugs: ['Amlodipine'], services: 1, bp: '148/92' }],
            bp_trend: [{ date: '2026-09-01', sys: 150, dia: 95, pulse: 80 }, { date: '2026-10-20', sys: 148, dia: 92, pulse: 76 }],
            medications: [{ drug: 'Amlodipine 5 mg', dose: '1 tab', frequency: 'Once daily', duration: '30 days', date: '2026-10-20' }],
        };
        const base = { patient, tabs: ['ov', 'tl', 'mh', 'bill', 'doc'], tab: 'ov', can_clinical: true, documents: [], summary: { visits: 4, last_visit: '2026-10-20' }, history };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const ov = await mount(Show, base);
            expect(ov).toContain('2026-10-20');
            expect(ov).toContain('Essential hypertension');
            expect(ov).toContain('<svg class="chart"');                   // the blood-pressure chart
            expect(ov).toContain('148');
            expect(ov).toContain('Amlodipine 5 mg');
            expect(ov).toContain(ui[lang].pt_bp_trend);

            const tl = await mount(Show, { ...base, tab: 'tl' });
            expect(tl).toContain('class="tl"');
            expect(tl).toContain('/visits/9');
            expect(tl).toContain('148/92');
            expect(tl).toContain(ui[lang].pt_tl_sick.replace(':n', '2'));

            const empty = await mount(Show, { ...base, history: { visits: [], bp_trend: [], medications: [] }, summary: { visits: 0, last_visit: null } });
            expect(empty).toContain(ui[lang].pt_bp_none);
            expect(empty).toContain(ui[lang].pt_empty_visits);
            expect(empty).not.toContain('<svg class="chart"');

            const front = await mount(Show, { ...base, can_clinical: false, history: null, tabs: ['ov', 'bill'] });
            expect(front).not.toContain(ui[lang].pt_bp_trend);            // the front desk sees no clinical history
            expect(front).not.toContain('Amlodipine');
        }
    });

    it('queue: the board with its five columns, the wait times, the expected list and the walk-in window (both languages)', async () => {
        const { default: Queue } = await import('@/Pages/Queue/Index.vue');
        const pat = (id, en, ar) => ({ id, code: 'P-1000' + id, name: en, name_ar: ar, phone: '0100 123 456' + id, payer_type: 'cash', insurer_name: null });
        const NOW = Date.parse('2026-11-02T10:00:00Z');
        const at = (min) => new Date(NOW - min * 60000).toISOString();
        const entry = (id, status, minutes, p, walkin = false) => ({ id, status, arrived_at: at(minutes), arrived: '09:00', walkin, appointment_id: walkin ? null : 5, patient: p, doctor: { id: 1, name: 'Dr. Layla Hamdy', name_ar: null }, service: { name: 'ECG', name_ar: 'رسم قلب' } });
        const base = {
            entries: [entry(1, 'waiting', 35, pat(1, 'Salma Adel', 'سلمى عادل')), entry(2, 'waiting', 9, pat(2, 'Omar Nabil', 'عمر نبيل'), true), entry(3, 'vitals', 5, pat(3, 'Hala Samir', 'هالة سمير')),
                entry(4, 'inconsult', 20, pat(4, 'Karim Nassar', 'كريم نصار')), entry(5, 'billing', 3, pat(5, 'Mina Gerges', 'مينا جرجس')), entry(6, 'done', 50, pat(6, 'Nadia Fathy', 'نادية فتحي'))],
            tiles: { waiting: 2, longest: 35, inconsult: 1, billing: 1, done: 1 },
            expected: [{ id: 9, time: '10:30', late: true, patient: pat(7, 'Walid Tawfik', 'وليد توفيق'), doctor: { id: 1, name: 'Dr. Layla Hamdy', name_ar: null }, service: null }],
            doctors: [{ id: 1, name: 'Dr. Layla Hamdy', name_ar: null, specialty: 'Cardiology', specialty_ar: 'القلب', branch_id: null }], services: [], now: NOW, prefill: null,
        };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const html = await mount(Queue, base);
            for (const k of ['waiting', 'vitals', 'inconsult', 'billing', 'done']) expect(html, k).toContain(ui[lang]['qu_col_' + k]);
            for (const k of ['waiting', 'vitals', 'inconsult', 'billing']) expect(html, k).toContain(ui[lang]['qu_act_' + k].replace('>', '&gt;'));
            expect(html).toContain(ui[lang].qu_walkin);
            expect(html).toContain(ui[lang].qu_min.replace(':n', '35'));                              // 35 minutes waited
            expect(html).toMatch(/neg[^>]*>[^<]*35/);                                                  // …shown in red (more than 20)
            expect(html).not.toMatch(/neg[^>]*>[^<]*9\b/);                                              // 9 minutes is fine
            expect(html).toContain(ui[lang].qu_tile_longest.replace(':n', '35'));
            expect(html).toContain(ui[lang].qu_walkin_badge);
            expect(html).toContain(lang === 'en' ? 'Salma Adel' : 'سلمى عادل');
            expect(html).toContain(ui[lang].qu_expected);
            expect(html).toContain(ui[lang].qu_late);
            expect(html).toContain(ui[lang].qu_checkin);
            expect(html).toContain('/patients/1');
            expect(html).not.toContain('mb-back');                                                     // the walk-in window opens on request

            const walkin = await mount(Queue, { ...base, prefill: pat(8, 'New Person', 'شخص جديد') });
            expect(walkin).toContain('mb-back');
            expect(walkin).toContain(ui[lang].qu_form_title);
            expect(walkin).toContain(ui[lang].qu_checkin_btn);

            const empty = await mount(Queue, { ...base, entries: [], expected: [], doctors: [], tiles: { waiting: 0, longest: 0, inconsult: 0, billing: 0, done: 0 } });
            expect(empty).toContain(ui[lang].qu_empty);
            expect(empty).toContain(ui[lang].qu_expected_none);
            expect(empty).toContain(ui[lang].qu_no_doctors);
        }
    });

    it('user form: the "sees patients" option for an owner or manager, and the schedule that comes with it', async () => {
        const { default: Form } = await import('@/Pages/Users/Form.vue');
        const week = [0, 1, 2, 3, 4, 5, 6].map((d) => ({ day: d, on: d !== 5, from: '09:00', to: '17:00', break_from: null, break_to: null }));
        const base = {
            roles: [{ value: 'owner', en: 'Organization Owner', ar: 'مالك المنشأة' }, { value: 'receptionist', en: 'Receptionist', ar: 'موظف استقبال' }],
            branch_list: [], limit: { used: 1, max: 5 }, needs_password: true, groups: [], role_defaults: { owner: [], receptionist: [] },
            can_see_patients_roles: ['owner', 'branch_manager'], leaves: [], slot_choices: [10, 15, 20, 30, 45, 60],
            doctor: { specialty: null, specialty_ar: null, color: 'c1', slot_minutes: 20, schedule: week },
        };
        const owner = (flag) => ({ id: 3, name: 'Dr. Karim', email: 'k@x.test', phone: null, role: 'owner', sees_patients: flag, branch_id: null, language: 'en', permissions: [], is_me: false });
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const off = await mount(Form, { ...base, user: owner(false) });
            expect(off).toContain(ui[lang].us_sees_patients);
            expect(off).not.toContain(ui[lang].ds_card);                     // not a doctor: no schedule

            const on = await mount(Form, { ...base, user: owner(true) });
            expect(on).toContain(ui[lang].us_sees_patients);
            expect(on).toContain(ui[lang].ds_card);                          // sees patients: the doctor's schedule appears

            const other = await mount(Form, { ...base, user: { ...owner(false), role: 'receptionist' } });
            expect(other).not.toContain(ui[lang].us_sees_patients);          // the option exists only for an owner or manager
        }
    });

    it('services: the list with categories and margin, and the add page (both languages)', async () => {
        const { default: List } = await import('@/Pages/Services/Index.vue');
        const { default: Form } = await import('@/Pages/Services/Form.vue');
        const cats = ['cons', 'proc', 'dent', 'derm', 'lab', 'rad', 'vac'];
        const rows = [
            { id: 1, code: 'S01', category: 'cons', name: 'General consultation', name_ar: 'كشف عام', price: 450, cost: null, margin: null, duration_minutes: 20, taxable: false, is_active: true },
            { id: 2, code: 'S17', category: 'derm', name: 'Botulinum treatment', name_ar: 'علاج بالبوتوكس', price: 3500, cost: 1400, margin: 60, duration_minutes: 30, taxable: true, is_active: false },
        ];
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const list = await mount(List, { services: paged(rows), filters: { q: '', category: '' }, categories: cats, counts: { all: 2, cons: 1, proc: 0, dent: 0, derm: 1, lab: 0, rad: 0, vac: 0 }, currency: 'EGP', vat_on: true, vat_rate: 14 });
            expect(list).toContain('S17');
            expect(list).toContain('60%');
            expect(list).toContain('3,500');
            expect(list).toContain('14%');
            expect(list).toContain(ui[lang].sv_new);
            expect(list).toContain(ui[lang].sv_inactive);
            for (const c of cats) expect(list).toContain(ui[lang]['sv_cat_' + c].replace('&', '&amp;'));

            const noVat = await mount(List, { services: paged(rows), filters: { q: '', category: '' }, categories: cats, counts: { all: 2 }, currency: 'EGP', vat_on: false, vat_rate: 14 });
            expect(noVat).not.toContain(ui[lang].sv_col_vat + '</th>');

            const form = await mount(Form, { service: null, categories: cats, currency: 'EGP', vat_on: true, vat_rate: 14 });
            for (const k of ['sv_card_service', 'sv_l_price', 'sv_l_duration', 'sv_l_taxable', 'sv_l_active']) expect(form, k).toContain(ui[lang][k]);
            expect(form).not.toContain('mb-back');
            const noVatForm = await mount(Form, { service: rows[0], categories: cats, currency: 'EGP', vat_on: false, vat_rate: 14 });
            expect(noVatForm).not.toContain(ui[lang].sv_l_taxable);
        }
    });

    it('user form: a doctor gets the schedule and leave sections, other roles do not', async () => {
        const { default: Form } = await import('@/Pages/Users/Form.vue');
        const week = [0, 1, 2, 3, 4, 5, 6].map((d) => ({ day: d, on: d !== 5, from: '09:00', to: '17:00', break_from: null, break_to: null }));
        const base = {
            roles: [{ value: 'doctor', en: 'Doctor', ar: 'طبيب' }, { value: 'receptionist', en: 'Receptionist', ar: 'موظف استقبال' }],
            branch_list: [], limit: { used: 1, max: 5 }, needs_password: true, groups: [], role_defaults: { doctor: [], receptionist: [] },
            doctor: { specialty: 'Cardiology', specialty_ar: 'القلب', color: 'c2', slot_minutes: 20, schedule: week },
            leaves: [{ id: 4, starts_on: '2026-12-20', ends_on: '2026-12-27', reason: 'Conference' }], slot_choices: [10, 15, 20, 30, 45, 60],
        };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const doctor = await mount(Form, { ...base, user: { id: 9, name: 'Dr. Layla', email: 'l@x.test', phone: null, role: 'doctor', branch_id: null, language: 'en', permissions: [], is_me: false } });
            for (const k of ['ds_card', 'ds_leave_card', 'ds_specialty', 'ds_slot', 'ds_leave_add']) expect(doctor, k).toContain(ui[lang][k]);
            expect(doctor).toContain('Conference');
            expect(doctor).toContain('2026-12-20');
            expect(doctor).toContain('type="time"');
            expect(doctor).toContain(ui[lang].ds_week_total.replace(':n', '144'));   // Saturday–Thursday, 24 slots a day

            const added = await mount(Form, { ...base, leaves: [], user: null });   // a new person starts as a receptionist
            expect(added).not.toContain(ui[lang].ds_card);

            const unsaved = await mount(Form, { ...base, user: { id: 9, name: 'N', email: 'n@x.test', phone: null, role: 'receptionist', branch_id: null, language: 'en', permissions: [], is_me: false } });
            expect(unsaved).not.toContain(ui[lang].ds_leave_card);
        }
    });

    it('user form: role, per-person screens, module-off marker and the summary', async () => {
        const { default: Form } = await import('@/Pages/Users/Form.vue');
        const base = {
            roles: [{ value: 'receptionist', en: 'Receptionist', ar: 'موظف استقبال' }, { value: 'owner', en: 'Organization Owner', ar: 'مالك المنشأة' }],
            branch_list: [], limit: { used: 2, max: 5 }, needs_password: true,
            groups: [{ en: 'Front desk', ar: 'الاستقبال', items: [{ id: 'patients', icon: 'users', en: 'Patients', ar: 'المرضى', off: false }, { id: 'lab', icon: 'flask', en: 'Laboratory', ar: 'المعمل', off: true }] }],
            role_defaults: { receptionist: ['patients', 'lab'], owner: [] },
        };
        for (const lang of ['en', 'ar']) {
            state.locale = lang;
            const html = await mount(Form, { ...base, user: null });
            expect(html).toContain(ui[lang].access_title);
            expect(html).toContain(ui[lang].module_off);
            expect(html).toContain(lang === 'en' ? 'Patients' : 'المرضى');
            expect(html).toContain(ui[lang].save_user);
            expect(html).toContain('type="password"');
            expect(html).not.toContain('mb-back');
        }
        state.locale = 'en';
        const edit = await mount(Form, { ...base, user: { id: 9, name: 'Salma', email: 's@x.test', phone: null, role: 'owner', branch_id: null, language: 'en', permissions: [], is_me: false } });
        expect(edit).toContain(ui.en.admin_full_access);   // an organization admin has every screen: nothing to tick
    });
});

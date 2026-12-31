// @vitest-environment jsdom
// Vero Clinics — the Back and Forward buttons of the browser (run: npm test)
// Location: tests/js/cameBack.spec.js
// The browser keeps a page as it was first sent. A box saved since then shows its old value, and the next save writes that old value back.
// This runs the real Inertia with a small server in memory: { address: page or status }.
import axios from 'axios';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, defineComponent, h } from 'vue';
import { createInertiaApp, router, useForm, usePage } from '@inertiajs/vue3';
import { fresh } from '@/lib/cameBack';
import Shell from '@/Layouts/ShellLayout.vue';
import { ui } from './helpers.js';

const user = { name: 'Dr. Karim Nassar', role: 'company_admin', role_en: 'Owner', role_ar: 'مالك', theme: 'light', company: { name: 'Vero', name_ar: 'فيرو', currency: 'EGP', features: {} } };
const shared = () => ({ locale: 'en', dir: 'ltr', ui: ui.en, nav: [], auth: { user }, support: {}, impersonating: null, branches: { list: [], current: null }, flash: {}, errors: {} });

let db, asked, hold, status, flash, errors, version;
const answerFor = (path) => {
    const url = path.split('?')[0];
    const f = flash, e = errors; flash = {}; errors = {};
    return { component: url.startsWith('/patients/') ? 'Patient' : 'List', url: path, version, props: { ...shared(), flash: f, errors: e, patient: { ...db[url] } } };
};
axios.defaults.adapter = async (config) => {
    const url = new URL(config.url, location.origin), path = url.pathname + url.search;
    asked.push(`${config.method} ${path}`);
    await hold?.(config);
    config.signal?.throwIfAborted?.();
    if (config.signal?.aborted) throw new axios.CanceledError();
    const code = status(config);
    if (code === 0) throw new axios.AxiosError('Network Error', 'ERR_NETWORK', config);
    if (code !== 200) { const r = { status: code, data: '<h1>NOT FOUND</h1>', headers: {}, config }; throw new axios.AxiosError('refused', 'ERR', config, null, r); }
    if (config.method === 'patch') Object.assign(db[url.pathname], JSON.parse(config.data));
    return { status: 200, data: JSON.stringify(answerFor(config.method === 'get' ? path : location.pathname + location.search)), headers: { 'x-inertia': 'true' }, config };
};

const Patient = defineComponent({
    layout: Shell,
    setup() {
        const p = usePage().props.patient, form = useForm({ allergies: p.allergies, address: p.address });
        const box = (k) => h('input', { id: k, value: form[k], onInput: (e) => (form[k] = e.target.value) });
        return () => h('form', [box('allergies'), box('address')]);
    },
});
const List = defineComponent({ layout: Shell, setup: () => () => h('p', { id: 'list' }, 'the list') });

const $ = (s) => document.querySelector(s);
const until = (what) => vi.waitFor(() => { if (!what()) throw new Error('did not happen'); }, { timeout: 2000 });
const locked = () => $('main').hasAttribute('inert');
const go = async (url, options = {}) => { await new Promise((onFinish) => router.visit(url, { ...options, onFinish })); await until(() => location.pathname + location.search === url); };
const save = (url, data) => new Promise((onFinish) => router.patch(url, data, { onFinish }));
const goBack = () => history.back();
let release;
const slow = () => { hold = () => new Promise((r) => (release = r)); };

const boot = async () => {
    document.body.innerHTML = '<div id="app"></div>';
    history.replaceState(null, '', '/list');
    await createInertiaApp({
        page: answerFor('/list'), resolve: (name) => ({ Patient, List })[name], progress: false,
        setup: ({ el, App, props, plugin }) => createApp({ render: () => h(App, props) }).use(plugin).mount(el),
    });
    await until(() => $('#list'));
};

window.scrollTo = () => {};
Element.prototype.scrollTo = () => {};
db = { '/patients/3': {}, '/patients/5': {} }; flash = {}; errors = {}; version = '1'; asked = []; status = () => 200;
await boot();

beforeEach(async () => {
    db = { '/patients/3': { allergies: '', address: 'Giza' }, '/patients/5': { allergies: 'Latex', address: 'Cairo' } };
    asked = []; hold = null; status = () => 200; flash = {}; errors = {};
    await go('/list'); await go('/patients/3');
});
afterEach(async () => { hold = null; release?.(); status = () => 200; await go('/list'); expect(fresh.value).toBe(''); });

describe('Back to a page that was saved since', () => {
    it('shows what is saved now, and saving another box keeps it', async () => {
        await save('/patients/3', { allergies: 'Penicillin' });
        await go('/list');
        db['/patients/3'].allergies = 'Penicillin, Latex';            // a colleague
        asked = [];
        goBack();
        await until(() => $('#allergies')?.value === 'Penicillin, Latex');
        await until(() => !locked());
        expect(asked).toEqual(['get /patients/3']);
        await save('/patients/3', { allergies: $('#allergies').value, address: 'Nile St' });
        expect(db['/patients/3']).toEqual({ allergies: 'Penicillin, Latex', address: 'Nile St' });
    });

    it('is locked until the answer, and says nothing', async () => {
        await go('/list'); slow(); goBack();
        await until(() => $('#allergies') && locked());
        expect($('[data-back]')).toBeNull();
        expect($('header').closest('[inert]')).toBeNull();            // the menu stays usable
        hold = null; release();
        await until(() => !locked());
    });

    it('works for Forward too', async () => {
        await go('/list'); goBack(); await until(() => $('#allergies') && !locked());
        await go('/patients/5'); goBack(); await until(() => location.pathname === '/patients/3' && !locked());
        db['/patients/5'].allergies = 'Iodine';
        history.forward();
        await until(() => $('#allergies').value === 'Iodine' && !locked());
    });

    it('a page the browser froze whole is asked for again', async () => {
        db['/patients/3'].allergies = 'Iodine';
        const e = new Event('pageshow'); e.persisted = true;
        window.dispatchEvent(e);
        await until(() => $('#allergies').value === 'Iodine' && !locked());
        window.dispatchEvent(new Event('pageshow'));                  // a normal opening
        expect(asked.filter((a) => a === 'get /patients/3').length).toBe(2);
    });

    it('a # in the address is not another page: nothing is asked and nothing typed is lost', async () => {
        asked = [];
        window.dispatchEvent(new PopStateEvent('popstate', { state: null }));
        $('#address').value = 'typed'; $('#address').dispatchEvent(new Event('input'));
        await new Promise((onFinish) => router.patch('/patients/3', {}, { preserveState: true, onFinish }));
        expect($('#address').value).toBe('typed');
        expect(asked).toEqual(['patch /patients/3']);
    });
});

describe('a page without a kept copy (the tab of a patient file)', () => {
    it('is asked for once, locked meanwhile, and built anew', async () => {
        history.replaceState({}, '', '/patients/3?tab=visits');
        await go('/patients/5');                                      // the same kind of page
        asked = []; slow(); goBack();
        await until(() => locked());
        hold = null; release();
        await until(() => !locked());
        expect($('#address').value).toBe('Giza');                     // not Cairo, the box of the other patient
        expect(asked).toEqual(['get /patients/3?tab=visits']);
    });
});

describe('the page does not come', () => {
    it('no connection: Try again opens it', async () => {
        await go('/list'); status = () => 0; goBack();
        await until(() => $('[data-back]'));
        expect($('[data-back]').textContent).toContain(ui.en.page_not_loaded);
        expect(locked()).toBe(true);
        status = () => 200; db['/patients/3'].allergies = 'Iodine';
        $('[data-back] button').click();
        await until(() => !locked());
        expect($('#allergies').value).toBe('Iodine');
        expect($('[data-back]')).toBeNull();
    });

    it.each([500, 503])('%i is Try again, without the error window', async (code) => {
        await go('/list'); status = () => code; goBack();
        await until(() => $('[data-back]'));
        expect($('[data-back] button').textContent).toContain(ui.en.try_again);
        expect($('iframe')).toBeNull();
    });

    it.each([404, 403])('%i has its own words and a way to the dashboard', async (code) => {
        await go('/list'); status = () => code; goBack();
        await until(() => $('[data-back]'));
        expect($('[data-back]').textContent).toContain(ui.en.page_gone);
        expect($('[data-back] button')).toBeNull();
        expect($('[data-back] a').getAttribute('href')).toBe('/dashboard');
        expect($('iframe')).toBeNull();
        expect(locked()).toBe(true);
    });

    it('no answer for 20 seconds says so, and a late answer still opens it', async () => {
        await go('/list'); slow();
        const timers = vi.spyOn(globalThis, 'setTimeout');
        goBack();
        await until(() => locked());
        const [say] = timers.mock.calls.find(([, ms]) => ms === 20000);
        timers.mockRestore();
        expect($('[data-back]')).toBeNull();
        say();
        await until(() => $('[data-back]'));
        hold = null; release();
        await until(() => !locked());
    });

    it('a page that comes with the reasons of a refused form is a page', async () => {
        await go('/list'); errors = { name: 'The name is required.' }; goBack();
        await until(() => $('#allergies') && !locked());
        expect($('[data-back]')).toBeNull();
    });
});

describe('something else is pressed while the page is loading', () => {
    it('another page: it opens and is not locked, and the first answer changes nothing', async () => {
        await go('/list'); slow(); goBack(); await until(() => locked());
        const late = release; hold = null;
        await go('/patients/5'); late();
        await new Promise((r) => setTimeout(r, 30));
        expect(locked()).toBe(false);
        expect($('#allergies').value).toBe('Latex');
    });

    it('Back again: only the last page is waited for', async () => {
        await go('/patients/5'); await go('/list'); slow(); goBack(); await until(() => locked());
        const late = release; hold = null; goBack();
        await until(() => location.pathname === '/patients/3' && $('#allergies')?.value === '' && !locked());
        late();
        await new Promise((r) => setTimeout(r, 30));
        expect(fresh.value).toBe('');
    });

    it('the language: the same page comes, unlocked, with the values of now', async () => {
        db['/patients/3'].allergies = 'old'; await go('/patients/3');
        await go('/list'); slow(); goBack(); await until(() => locked() && $('#allergies').value === 'old');
        db['/patients/3'].allergies = 'new'; const late = release; hold = null;
        router.post('/preferences', { language: 'ar' }, { preserveScroll: true, preserveState: true });
        await until(() => !locked()); late();
        expect($('#allergies').value).toBe('new');
    });

    it('a part of the page that refreshes by itself does not unlock it', async () => {
        await go('/list'); status = () => 0; goBack(); await until(() => $('[data-back]'));
        status = () => 200;
        await new Promise((onFinish) => router.reload({ only: ['patient'], onFinish }));
        expect(locked()).toBe(true);
        expect($('[data-back]')).not.toBeNull();
    });
});

describe('without Back nothing changes', () => {
    it('a refused save keeps what was typed, and an error page is shown as before', async () => {
        errors = { address: 'Too long.' };
        $('#address').value = 'typed'; $('#address').dispatchEvent(new Event('input'));
        await new Promise((onFinish) => router.patch('/patients/3', {}, { onFinish }));
        expect($('#address').value).toBe('typed');
        expect(locked()).toBe(false);
        status = () => 500; const shown = vi.fn((e) => e.preventDefault());
        document.addEventListener('inertia:invalid', shown, { once: true });
        await save('/patients/3', {});
        expect(shown).toHaveBeenCalledOnce();
        expect(fresh.value).toBe('');
    });
});

describe('messages', () => {
    it('Saved is not said a second time', async () => {
        flash = { success: 'Saved.' };
        await go('/patients/5');
        expect($('#toast').textContent).toContain('Saved.');
        flash = { success: 'Something newer.' };
        await go('/list');
        goBack();
        await until(() => $('#allergies') && !locked());
        expect($('#toast').textContent).toContain('Something newer.');
    });

    it('nor after Back from another site', async () => {
        vi.resetModules();
        const heard = {}, page = { props: { flash: { success: 'Saved.' }, errors: {} } };
        vi.doMock('@inertiajs/vue3', () => ({ usePage: () => page, router: { on: (n, f) => (heard[n] ??= []).push(f), visit: vi.fn() } }));
        vi.spyOn(performance, 'getEntriesByType').mockReturnValue([{ type: 'back_forward' }]);
        const { default: Toasts } = await import('@/Components/Toasts.vue');
        const { fresh: again } = await import('@/lib/cameBack');
        const el = document.createElement('div'), app = createApp({ render: () => h(Toasts) });
        app.mount(el);
        expect(el.querySelector('#toast').classList.contains('on')).toBe(false);
        const { router: r } = await import('@inertiajs/vue3');
        heard.navigate[0]();                                          // the kept page is on the screen
        expect(r.visit).toHaveBeenCalledOnce();
        heard.start.forEach((f) => f({ detail: { visit: {} } }));
        expect(again.value).toBe('loading');
        app.unmount(); vi.restoreAllMocks(); vi.doUnmock('@inertiajs/vue3');
    });
});

// Vero Clinics — shared set-up for the screen tests (not a test itself: vitest only runs *.spec.js).
// What it gives each screen test:
//   · a stand-in for Inertia that RECORDS what the screen sends to the server (ctx.calls);
//   · mount() to open a screen, click() / type() / pick() to act like a person, and
//   · the English and Arabic words (ui) so tests never hard-code a sentence.
import { createApp, h, nextTick } from 'vue';
import { readFileSync } from 'node:fs';

const unq = (s) => s.replace(/\\'/g, "'");
const words = (lang) => Object.fromEntries([...readFileSync(`lang/${lang}/ui.php`, 'utf8').matchAll(/^\s*'([a-z0-9_]+)'\s*=>\s*'((?:[^'\\]|\\.)*)'\s*,/gm)].map((m) => [m[1], unq(m[2])]));
export const ui = { en: words('en'), ar: words('ar') };

/** Shared, resettable state: the language, the page props the server would send, and every call the screen made. */
export const ctx = (globalThis.__vero ??= { locale: 'en', calls: [], page: {}, errors: {}, heard: {} });
export const reset = () => { ctx.locale = 'en'; ctx.calls = []; ctx.page = {}; ctx.errors = {}; ctx.heard = {}; document.body.innerHTML = ''; };

const owner = { name: 'Dr. Karim Nassar', role: 'company_admin', role_en: 'Organization Owner', role_ar: 'مالك المنشأة', company: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو الطبية', currency: 'EGP', features: {} } };

/** The body of vi.mock('@inertiajs/vue3', ...) — use:  vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock()) */
export async function inertiaMock() {
    const vue = await import('vue');
    const record = (method) => (url, data, options) => { ctx.calls.push({ method, url, data: JSON.parse(JSON.stringify(data ?? {})), options }); };
    const link = vue.defineComponent({ props: ['href'], setup: (p, { slots, attrs }) => () => vue.h('a', { href: p.href, ...attrs }, slots.default?.()) });
    return {
        Head: vue.defineComponent({ setup: () => () => null }),
        Link: link,
        router: { post: record('post'), patch: record('patch'), put: record('put'), delete: record('delete'), get: record('get'), visit: record('visit'), on: (name, fn) => { ctx.heard[name] = fn; return () => {}; }, replace: (options) => { ctx.calls.push({ method: 'replace', url: options.url, data: {}, options }); }, reload: (options) => { ctx.calls.push({ method: 'reload', url: '', data: {}, options }); } },
        usePage: () => ({ url: ctx.url ?? '/', props: { locale: ctx.locale, dir: ctx.locale === 'ar' ? 'rtl' : 'ltr', ui: ui[ctx.locale], nav: [], auth: { user: owner }, branches: { list: [{ id: 1, name: 'Main' }] }, flash: {}, errors: ctx.errors, ...ctx.page } }),
        useForm: (data) => {
            let start = JSON.parse(JSON.stringify(data));
            const out = () => (shape ? shape(snapshot(form)) : snapshot(form));
            let shape = null;
            // Like Inertia 2: after a good save (and the page's own onSuccess) reset() goes back to what is in the boxes now, not to the first values.
            const sent = (options) => ({ ...options, onSuccess(...args) { const out = options?.onSuccess?.(...args); start = snapshot(form); return out; } });
            const form = vue.reactive({
                ...JSON.parse(JSON.stringify(data)), errors: { ...ctx.errors }, processing: false,
                post(url, options) { ctx.calls.push({ method: 'post', url, data: out(), options: sent(options) }); },
                put(url, options) { ctx.calls.push({ method: 'put', url, data: out(), options: sent(options) }); },
                patch(url, options) { ctx.calls.push({ method: 'patch', url, data: out(), options: sent(options) }); },
                delete(url, options) { ctx.calls.push({ method: 'delete', url, data: out(), options: sent(options) }); },
                reset(...fields) { const fresh = JSON.parse(JSON.stringify(start)); Object.assign(form, fields.length ? Object.fromEntries(fields.map((f) => [f, fresh[f]])) : fresh); }, clearErrors() { form.errors = {}; },
                transform(fn) { shape = fn; return form; },
            });
            return form;
        },
    };
}
const snapshot = (form) => { const { errors, processing, ...rest } = JSON.parse(JSON.stringify(form)); return rest; };

/** Opens a screen and returns its live element. */
export async function mount(component, props = {}) {
    globalThis.__mounted?.push({ component, props, page: { ...ctx.page }, locale: ctx.locale, errors: { ...ctx.errors } });   // lets pressMore.spec.js open the same screen again
    const el = document.createElement('div');
    document.body.appendChild(el);
    const app = createApp({ render: () => h(component, props) });
    app.mount(el);
    el.__app = app;                                                   // lets the press tests close the screen again, like leaving the page
    await nextTick();
    return el;
}

export const tick = () => nextTick();
export const click = async (el) => { if (!el) throw new Error('click(): element not found'); el.click(); await nextTick(); };
export const type = async (input, value) => { if (!input) throw new Error('type(): field not found'); input.value = value; input.dispatchEvent(new Event('input', { bubbles: true })); await nextTick(); };
export const pick = async (select, value) => { if (!select) throw new Error('pick(): list not found'); select.value = value; select.dispatchEvent(new Event('change', { bubbles: true })); select.dispatchEvent(new Event('input', { bubbles: true })); await nextTick(); };
export const submit = async (form) => { form.dispatchEvent(new Event('submit', { cancelable: true })); await nextTick(); };

/** Finds a button by (part of) its text. */
export const button = (root, text) => [...root.querySelectorAll('button, a.btn')].find((b) => b.textContent.includes(text));
/** The last thing the screen sent to the server, optionally for one address. */
export const lastCall = (url) => [...ctx.calls].reverse().find((c) => !url || c.url === url || (url instanceof RegExp && url.test(c.url)));

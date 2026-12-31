// Opens a page the way the browser does: the real Inertia app with the real frame around it, and what the server really sent
// (tests/Fixtures/pages, written by tests/Feature/PagesForTheScreensTest.php). Only the server is made up: every request the page
// sends lands in `requests`, and serverSays() decides the answer. Not a test itself: vitest only runs *.spec.js.
import { readFileSync, readdirSync } from 'node:fs';
import { vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import axios from 'axios';
import { createInertiaApp } from '@inertiajs/vue3';
import ShellLayout from '@/Layouts/ShellLayout.vue';
import { ui } from '../helpers.js';

const FOLDER = 'tests/Fixtures/pages';
const files = readdirSync(FOLDER).filter((f) => f !== '_menus.json').map((f) => f.replace(/\.json$/, ''));
const menus = JSON.parse(readFileSync(`${FOLDER}/_menus.json`, 'utf8'));
const components = import.meta.glob('../../../resources/js/Pages/**/*.vue');
export { ui };

/** Every saved page, by file name. */
export const PAGES = files.filter((f) => !f.endsWith('.ar'));

/** What the server sent to a page, in a language, with the texts and the menu put back. */
export function pageData(name, locale = 'en') {
    const file = locale === 'ar' && files.includes(`${name}.ar`) ? `${name}.ar` : name;
    const page = JSON.parse(readFileSync(`${FOLDER}/${file}.json`, 'utf8'));
    const role = page.props.auth?.user?.role;
    if (page.props.auth?.user) page.props.auth.user.language = locale;
    page.props = { ...page.props, ui: ui[locale], nav: role ? menus[role] : [], csrf_token: 'x', locale, dir: locale === 'ar' ? 'rtl' : 'ltr' };
    return { version: null, ...page };
}

/** Every request the page sent: { method, url, data }. */
export const requests = [];
const silent = () => new Promise(() => {});
let answer = silent;
/** fn(request) gives { status, data, headers }. Without it the server has not answered yet. */
export const serverSays = (fn) => { answer = fn ?? silent; };

axios.defaults.adapter = (config) => {
    let data = config.data;
    if (typeof data === 'string') { try { data = JSON.parse(data); } catch { /* not JSON */ } }
    const request = { method: config.method.toUpperCase(), url: String(config.url).replace(/^https?:\/\/[^/]+/, ''), params: config.params, data, inertia: Boolean(config.headers?.['X-Inertia']) };
    requests.push(request);
    return Promise.resolve().then(() => answer(request)).then((r) => {
        const response = { status: r.status, statusText: '', data: r.data, headers: r.headers ?? {}, config, request: { responseURL: String(config.url) } };
        if (r.status >= 200 && r.status < 300) return response;
        throw new axios.AxiosError(`Request failed with status code ${r.status}`, 'ERR_BAD_REQUEST', config, response.request, response);
    });
};

/** The answer of Inertia after a refused form: the same page again, with the messages. */
export function samePage(name, { locale = 'en', errors = {} } = {}) {
    const page = pageData(name, locale);
    page.props.errors = errors;
    return { status: 200, headers: { 'x-inertia': 'true' }, data: page };
}

export async function settle(ms = 0) {
    for (let i = 0; i < 3; i++) { await nextTick(); await new Promise((r) => setTimeout(r, i ? 0 : ms)); }
}

let opened = null;
export function closePage() {
    opened?.unmount();
    opened = null;
    serverSays(null);
    vi.restoreAllMocks();
    document.body.innerHTML = '';
}

/** Opens a page. `problems` collects every error and warning of Vue and of the console. */
export async function openPage(name, { locale = 'en' } = {}) {
    closePage();
    await settle();                                                     // a page that saves by itself sends what is left on the way out: not a request of the next page
    requests.length = 0;
    const problems = [];
    const page = pageData(name, locale);
    localStorage.clear();
    window.history.replaceState({}, '', page.url);
    window.axios = axios;
    window.scrollTo = () => {};
    window.print = () => {};
    window.confirm = () => true;
    window.matchMedia ??= () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
    Element.prototype.scrollIntoView ??= () => {};
    Element.prototype.scrollTo ??= () => {};
    for (const kind of ['error', 'warn']) vi.spyOn(console, kind).mockImplementation((...a) => problems.push(a.map(String).join(' ').slice(0, 300)));

    const el = document.createElement('div');
    el.id = 'app';
    document.body.append(el);
    await createInertiaApp({
        page,
        resolve: async (n) => {
            const { default: component } = await components[`../../../resources/js/Pages/${n}.vue`]();
            if (component.layout === undefined && !n.startsWith('Auth/')) component.layout = ShellLayout;      // the same rule as resources/js/app.js
            return component;
        },
        setup({ App, props, plugin }) {
            opened = createApp({ render: () => h(App, props) }).use(plugin);
            opened.config.errorHandler = (e) => problems.push(`error: ${e.message}`);
            opened.mount(el);
        },
    });
    await settle();
    return { problems };
}

/** What a person reads: the texts, and the words of boxes, buttons and tooltips. */
export function textsOnScreen(root = document.body) {
    const out = [];
    const walk = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    while (walk.nextNode()) {
        const text = walk.currentNode.textContent.replace(/\s+/g, ' ').trim();
        if (text && !walk.currentNode.parentElement.closest('script, style')) out.push(text);
    }
    for (const node of root.querySelectorAll('[placeholder], [title], [aria-label], [alt]')) {
        for (const a of ['placeholder', 'title', 'aria-label', 'alt']) if (node.getAttribute(a)) out.push(node.getAttribute(a).trim());
    }
    return out;
}

const keys = new Set(Object.keys(ui.en).filter((k) => k.includes('_')));
/** The texts that a person must never see: a missing value, a wrong date, a key of the language file, a place left empty (:name). */
export function badTexts(root = document.body) {
    return [...new Set(textsOnScreen(root).filter((text) => /\bundefined\b|\bNaN\b|\bInvalid Date\b|\[object |\{\{|\bnull\b/.test(text)
        || /(^|[\s(«"])(ui|emails|auth|errors|validation)\.[a-z_]+/.test(text)
        || /(^|[\s(،,«"“])#?:[a-z][a-z_]*\b/.test(text)
        || text.split(/[\s.,:;()،]+/).some((word) => keys.has(word) || /^[a-z]{2,4}_[a-z0-9_]+$/.test(word))))];
}

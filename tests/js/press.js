// Vero Clinics — "press everything" helper for the screen tests (not a test itself: vitest only runs *.spec.js).
// A screen is opened with realistic data and then used like a very curious person would: every field is typed into, every
// option of every list chosen, every box ticked and every button pressed (also the ones inside pop-ups that open meanwhile).
// Anything that crashes while being used is collected and reported, so a screen that breaks when someone uses it fails the test.
import { nextTick } from 'vue';
import { vi } from 'vitest';

export const crashes = [];
export const noteCrash = (where, e, instance, info) => {
    const file = instance?.type?.__file?.split('resources/js/')[1] ?? '';
    const line = String(e?.stack ?? '').split('\n').find((l) => l.includes('resources/js')) ?? '';
    crashes.push(`${where}${file ? ` [${file}]` : ''}${info ? ` (${info})` : ''}: ${e?.message ?? e} ${line.trim()}`);
};

/** Browser things a test window does not have: printing, confirm boxes, opening windows, scrolling, and the server. */
export const stubBrowser = () => {
    window.print = () => {};
    window.confirm = () => true;
    window.alert = () => {};
    window.open = () => null;
    window.scrollTo = () => {};
    Element.prototype.scrollIntoView = () => {};
    // The app talks to the server for live searches and automatic saving. The specific tests answer those; here every such
    // question simply stays unanswered, so the screen is used without ever being fed an answer of the wrong shape.
    const later = () => new Promise(() => {});
    const patient = { id: 1, code: 'P-0001', name: 'Press Patient', name_ar: 'مريض تجريبي', phone: '0100000000', gender: 'male' };
    const answers = [                                                   // the few questions with a simple, well-known answer
        [/\/patients$/, () => ({ patients: [patient] })],
        [/claims\/claimable/, () => ({ invoices: [{ id: 1, number: 'INV-1', date: '2026-11-02', due: 100, patient }] })],
        [/diagnoses\/search/, () => ({ diagnoses: [{ id: 1, name: 'Influenza', code: 'J11' }] })],
        [/drugs\/search/, () => ({ drugs: ['Panadol'] })],
    ];
    const get = (url) => { const hit = answers.find(([re]) => re.test(String(url))); return hit ? Promise.resolve({ data: hit[1]() }) : later(); };
    window.axios = { get, post: later, put: later, patch: later, delete: later };
};

/** Runs `work` while listening for crashes that Vue reports to the console (a crash inside a button, a field or a drawing step). */
export async function watching(work) {
    const keepAxios = window.axios;
    stubBrowser();
    const spy = vi.spyOn(console, 'error').mockImplementation((...a) => {
        const text = a.map((x) => x?.message ?? String(x)).join(' ');
        if (/Not implemented|Could not parse CSS/i.test(text)) return;       // things a test window cannot do, not a fault of the screen
        crashes.push(`while using a screen: ${text.slice(0, 300)} ${String(a.find((x) => x?.stack)?.stack ?? '').split('\n').find((l) => l.includes('resources/js'))?.trim() ?? ''}`);
    });
    try { return await work(); } finally { spy.mockRestore(); window.axios = keepAxios; }
}


let seed = 7;
const rand = () => ((seed = (seed * 16807) % 2147483647) / 2147483647);      // always the same "random" order, so a failure can be repeated

const VALUE = { number: '7', date: '2026-11-02', time: '10:30', email: 'press@test.co', tel: '0100000000', password: 'Abcdef1234!', month: '2026-11', 'datetime-local': '2026-11-02T10:30', color: '#336699' };
const say = async (el, names) => { for (const n of names) el.dispatchEvent(new Event(n, { bubbles: true })); await nextTick(); };
// Vue keeps the click steps of an element under a hidden key; anything that has one can be clicked like a button
const hasClick = (x) => Object.getOwnPropertySymbols(x).some((k) => String(k) === 'Symbol(_vei)' && x[k]?.onClick);
const label = (b) => (b.textContent || b.getAttribute('aria-label') || b.className || b.tagName).trim().slice(0, 40);

const fill = async (f) => {
    try {
        if (f.tagName === 'SELECT') {
            for (const o of [...f.options].slice(0, 8)) { f.value = o.value; await say(f, ['input', 'change']); }
            return;
        }
        if (f.type === 'file') {                                              // choose a small picture, like a person picking a receipt
            Object.defineProperty(f, 'files', { value: [new File(['x'], 'press.png', { type: 'image/png' })], configurable: true });
            await say(f, ['change', 'input']);
            return;
        }
        if (f.type === 'checkbox' || f.type === 'radio') { f.click(); await nextTick(); return; }
        f.value = VALUE[f.type] ?? 'press test';
        await say(f, ['focus', 'input', 'change']);
        f.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));   // pressing Enter in the field
        f.dispatchEvent(new KeyboardEvent('keyup', { key: 'Enter', bubbles: true }));
        await say(f, ['blur']);
    } catch (e) { noteCrash(`typing into <${f.tagName.toLowerCase()} ${f.type ?? ''}>`, e); }
};

/** Types into and presses everything inside `root`, a few rounds so that pop-ups opened by one press are used too. */
export async function pressAll(root, { rounds = 7, backwards = false, seen = new WeakSet(), depth = 0 } = {}) {
    const wasFake = vi.isFakeTimers();                                  // a test that already controls the clock keeps its clock
    if (!wasFake) vi.useFakeTimers();
    try {
        for (let r = 0; r < rounds; r++) {
            let did = 0;
            for (const f of [...root.querySelectorAll('input, textarea, select')]) {
                if (seen.has(f) || f.disabled || f.type === 'hidden') continue;
                seen.add(f); did++;
                await fill(f);
            }
            // a Save that stays grey because ticking one box un-ticked another (a "select all" box and the rows): tick what is left
            if ([...root.querySelectorAll('button[type=submit]')].some((b) => b.disabled)) {
                for (const c of [...root.querySelectorAll('input[type=checkbox]')]) { if (!c.checked && !c.disabled) { c.click(); await nextTick(); } }
            }
            await vi.advanceTimersByTimeAsync(1200);                       // search boxes wait a moment before they ask the server
            // everything that reacts to a click: buttons, and also rows, cards and cells that Vue gave a click step
            const pressable = [...root.querySelectorAll('*')].filter((x) => x.matches('button, [role=checkbox], [role=button], [role=switch], summary') || hasClick(x));
            // "cancel": the Cancel buttons of pop-ups are pressed before anything else (otherwise the cross or Save closes the pop-up first)
            const isCancel = (x) => !!x.closest('.mf') && x.matches('button:not([type=submit])') && !x.classList.contains('ib');
            // the grey backdrop closes a pop-up when clicked, so it is always pressed last, never before the pop-up's own buttons
            const isBack = (x) => x.classList.contains('mb-back');
            const turn0 = [...pressable.filter((x) => !isBack(x)), ...pressable.filter(isBack)];
            const isCross = (x) => x.classList.contains('ib') && !!x.closest('.mb-back');
            const turn = backwards === 'random' ? [...turn0].sort(() => rand() - 0.5) : backwards === 'cross' ? [...turn0.filter(isCross), ...turn0.filter((x) => !isCross(x))] : backwards === 'cancel' ? [...turn0.filter(isCancel), ...turn0.filter((x) => !isCancel(x))] : backwards ? [...turn0.filter((x) => !isBack(x))].reverse().concat(turn0.filter(isBack)) : turn0;
            // the cross, Cancel and the backdrop of a pop-up are kept for last: they are pressed only when everything else in the
            // screen has been used, otherwise they close the pop-up before its fields and Save have been tried
            const isCloser = (x) => !!x.closest('.mb-back') && (isCancel(x) || isBack(x) || x.classList.contains('ib'));
            const closersFirst = backwards === 'cancel' || backwards === 'cross';
            const closers = closersFirst ? [] : turn.filter(isCloser);
            for (const b of closersFirst ? turn : turn.filter((x) => !isCloser(x))) {
                if (seen.has(b) || !b.isConnected || b.disabled || b.closest('a')) continue;
                seen.add(b); did++;
                try { b.click(); await nextTick(); } catch (e) { noteCrash(`pressing "${label(b)}"`, e); }
                // a tab shows its own part of the screen: use that part completely before moving on to the next tab
                if (b.getAttribute?.('role') === 'tab' && depth < 1) await pressAll(root, { rounds: 4, backwards, seen, depth: depth + 1 });
            }
            if (!did) {
                for (const b of closers) {
                    if (seen.has(b) || !b.isConnected || b.disabled) continue;
                    seen.add(b); did++;
                    try { b.click(); await nextTick(); } catch (e) { noteCrash(`pressing "${label(b)}"`, e); }
                }
            }
            await vi.advanceTimersByTimeAsync(1200);
            if (!did) break;
        }
    } finally { if (!wasFake) vi.useRealTimers(); }
}

/** The answer the server gives after a successful save: lets "close the pop-up after saving" run. */
export const answerLater = (options) => {
    if (!options) return;
    Promise.resolve().then(async () => {
        for (const k of ['onBefore', 'onStart', 'onSuccess', 'onFinish']) {
            try { await options[k]?.({ props: {}, url: '/' }); } catch (e) { noteCrash(`the "${k}" step after the server answered`, e); }
        }
    });
};

/** Presses a freshly opened screen, lets the server "answer" every request it sent, then presses what that changed. */
export async function pressFresh(root, ctx, backwards = false) {
    const before = ctx.calls.length;
    await pressAll(root, { rounds: 6, backwards });
    for (const c of ctx.calls.slice(before)) {
        for (const k of ['onSuccess', 'onFinish']) {
            try { await c.options?.[k]?.({ props: {}, url: '/' }); } catch (e) { noteCrash(`the "${k}" step after the server answered ${c.url}`, e); }
        }
    }
    await nextTick();
    await pressAll(root, { rounds: 4, backwards });
    leave(root);
}

/** Leaves the screen, like closing the page: the "when the screen goes away" steps (stop timers, remove listeners) run. */
export const leave = (root) => { try { root.__app?.unmount(); } catch (e) { noteCrash('leaving a screen', e); } };

/** Opens again every screen that the tests of the current file opened (helpers.mount noted them), each with a few different
 *  data sets, and uses it hard: from the top, from the bottom, with Cancel first, with the close cross first, and in a shuffled order. */
/** Some parts of a screen only show in special situations (a second currency, several branches, prices that are switched on).
 *  The same data is opened again with that situation switched on, so those parts are used too. */
const two = [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }, { id: 2, name: 'Zayed', name_ar: 'زايد' }];
const situations = {
    'Expenses/Index': (p) => ({ ...p, branch_list: two }),
    'Statements/Issue': (p) => ({ ...p, branch_list: two }),
    'Invoices/Show': (p) => ({ ...p, currencies: { ...p.currencies, extra: ['USD', 'EUR'], rates: { USD: 48, EUR: 52 } }, invoice: { ...p.invoice, currency: 'USD', exchange_rate: 48 } }),
    'Patients/Show': (p) => ({ ...p, credit: { ...p.credit, currencies: { ...p.credit?.currencies, main: p.credit?.currencies?.main ?? 'EGP', extra: ['USD'], rates: { USD: 48 } } } }),
    'Insurers/ContractForm': (p) => ({ ...p, services: (p.services ?? []).map((s) => ({ ...s, listed: true, covered: false, needs_approval: false })) }),
};
export async function pressRecorded({ mount, ctx, reset, only = process.env.PRESS_ONLY, part = 0, parts = 1 }) {
    if (globalThis.__mounted) { globalThis.__recorded = globalThis.__mounted; globalThis.__mounted = null; }   // the first part takes the list; the others reuse it
    const list = globalThis.__recorded ?? [];
    const names = [...new Set(list.map((i) => i.component.__file ?? i.component.__name ?? '?'))].sort();
    const tried = new Map(); const same = new Set();
    for (const item of list) {
        const name = item.component.__file ?? item.component.__name ?? '?';
        if (names.indexOf(name) % parts !== part) continue;           // each part handles its own share of the screens
        if (only && !name.includes(only)) continue;                  // (for the developer: press only one screen)
        let key; try { key = name + JSON.stringify([item.props, item.locale, item.page]); } catch (e) { key = null; }
        if ((tried.get(name) ?? 0) >= 12 || (key && same.has(key))) continue;       // up to twelve different data sets per screen
        tried.set(name, (tried.get(name) ?? 0) + 1); if (key) same.add(key);
        const special = Object.entries(situations).find(([k]) => name.includes(k))?.[1];
        await watching(async () => {
            for (const how of [false, true, 'cancel', 'cross', 'random']) {
                for (const props of special ? [item.props, (() => { try { return special(item.props); } catch (e) { return null; } })()] : [item.props]) {
                    if (!props) continue;
                    reset(); Object.assign(ctx, { page: item.page, locale: item.locale, errors: item.errors });
                    const el = await mount(item.component, props);
                    await pressFresh(el, ctx, how);
                }
            }
        });
        reset();
    }
    return tried.size;
}

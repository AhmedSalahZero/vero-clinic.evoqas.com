// Finds every form of a page by using it: presses every button, fills what opens, sends it, and lets the server refuse every box it
// knows (tests/Fixtures/refusals.json, written by tests/Feature/RefusalsForTheScreensTest.php). Not a test itself.
import { readFileSync } from 'node:fs';
import { nextTick } from 'vue';
import { openPage, requests, samePage, serverSays, settle, textsOnScreen } from './app.js';

const saved = JSON.parse(readFileSync('tests/Fixtures/refusals.json', 'utf8'));

/** One entry for each address: { "POST /expenses": { boxes, typed: { name: ['empty', 'too long'] }, pattern } }. */
export const FORMS = {};
for (const { method, uri, boxes, typed } of Object.values(saved)) {
    const id = `${method} ${uri}`;
    FORMS[id] ??= { method, boxes: [], typed: {}, pattern: new RegExp(`^${uri.replace(/\{[^}]+\}/g, '[^/]+')}$`) };
    FORMS[id].boxes = [...new Set([...FORMS[id].boxes, ...boxes])].sort();
    Object.assign(FORMS[id].typed, typed);
}
const verb = (r) => (r.data instanceof FormData ? r.data.get('_method') : r.data?._method)?.toUpperCase() ?? r.method;
const formOf = (r) => {
    const path = r.url.split('?')[0];
    const fits = Object.keys(FORMS).filter((id) => FORMS[id].method === verb(r) && FORMS[id].pattern.test(path));
    return fits.sort((a, b) => (a.match(/\{/g)?.length ?? 0) - (b.match(/\{/g)?.length ?? 0))[0];         // the address without {id} wins
};

const buttons = () => [...document.querySelectorAll('button, [role=button], a[href="#"]')].filter((b) => !b.disabled && !b.closest('.sidebar, .topbar, aside, header.top'));
/** The same button in every row counts once: its data-test or data-act says what it is, or else its words without numbers. */
const nameOf = (b) => `${b.className}|${(b.getAttribute('data-test') || b.getAttribute('data-act') || `${b.getAttribute('title') ?? ''}|${b.textContent.trim()}`).replace(/[0-9A-Z]+-\d+|\d+/g, '#')}`.slice(0, 120);

/** The words written in a box => how many letters the box lets a person write. */
const limits = new Map();
const flat = (data, at = '') => Object.entries(data instanceof FormData ? Object.fromEntries([...data].map(([k, v]) => [k.replace(/\[(\w+)\]/g, '.$1'), v])) : data ?? {})
    .flatMap(([k, v]) => (v && typeof v === 'object' && !(v instanceof File) ? flat(v, `${at}${k}.`) : [[`${at}${k}`.replace(/\.\d+(?=\.|$)/g, '.0'), v]]));

/** Writes something in every empty box, as a person in a hurry would. */
async function fill() {
    for (let round = 0; round < 2; round++) {
        for (const box of document.querySelectorAll('input, select, textarea')) {
            if (box.disabled || box.readOnly || box.closest('.toolbar, .topbar, .sidebar')) continue;
            if (box.type === 'file') {
                if (!box.files?.length) Object.defineProperty(box, 'files', { configurable: true, value: [new File(['x'], 'paper.pdf', { type: 'application/pdf' })] });
                box.dispatchEvent(new Event('change', { bubbles: true }));
            } else if (box.tagName === 'SELECT') {
                if (!box.value) { const o = [...box.options].find((x) => x.value && !x.disabled); if (o) { box.value = o.value; box.dispatchEvent(new Event('change', { bubbles: true })); } }
            } else if (!['checkbox', 'radio', 'button', 'submit'].includes(box.type) && !box.value) {
                const words = `Some words ${limits.size + 1}`;
                if (box.type === 'text' || box.tagName === 'TEXTAREA') limits.set(words, box.maxLength > 0 ? box.maxLength : Infinity);
                box.value = { number: '1', date: '2026-11-02', month: '2026-11', time: '10:00', email: 'a@example.test' }[box.type] ?? (box.inputMode === 'decimal' || box.inputMode === 'numeric' ? '1' : words);
                box.dispatchEvent(new Event('input', { bubbles: true }));
                box.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
        await nextTick();
    }
}

/** What the page did: writes its results into `found`: { form: the refused boxes whose message nobody can see }. */
async function look(name, found) {
    await settle();
    const forms = requests.filter((r) => r.method !== 'GET' && formOf(r));
    const sent = forms.find((r) => r.inertia) ?? forms[0];                                        // a page that saves by itself also sends what was left on the way out
    if (!sent) return requests.some((r) => r.method !== 'GET');
    await settle();
    const text = textsOnScreen().join('\n');
    const id = formOf(sent);
    const stopped = new Set(flat(sent.data).filter(([, v]) => limits.get(v) < 5000).map(([k]) => k));       // nobody can write a text that is too long there
    const asked = new Set(flat(sent.data).map(([k]) => k));                                                        // a box that this window does not have is not judged
    // the notice at the bottom says the first reason: a box refused alone is always told there (the sign-in pages have no such notice)
    const told = /<<.+>>/.test(document.querySelector('#toast.on')?.textContent ?? '');
    const hidden = told ? [] : Object.entries(FORMS[id].typed).filter(([b, why]) => b !== 'token' && asked.has(b) && !text.includes(`<<${b}>>`) && !(stopped.has(b) && why.every((w) => w === 'too long'))).map(([b, why]) => `${b} (${why.join(', ')})`);
    if (!found[id] || hidden.length < found[id].hidden.length) found[id] = { page: name, hidden };
    return true;
}

/** Pages with one long form and no windows: only sent, their many buttons are not pressed one by one. */
const ONLY_SENT = ['users.'];

export async function explore(name, found, pressed = new Set()) {
    const start = async () => {
        await openPage(name);
        serverSays((r) => {
            if (r.method === 'GET') return { status: 200, data: {}, headers: {} };
            const id = formOf(r);
            const errors = Object.fromEntries((FORMS[id]?.boxes ?? []).map((b) => [b, `<<${b}>>`]));
            return r.inertia ? samePage(name, { errors }) : { status: 422, data: { message: Object.values(errors)[0], errors: Object.fromEntries(Object.entries(errors).map(([k, v]) => [k, [v]])) } };
        });
    };
    const submitAll = async (path) => {
        const count = document.querySelectorAll('form').length;
        for (let i = 0; i < count; i++) {
            if (i) { await start(); await walk(path); await fill(); }
            document.querySelectorAll('form')[i]?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            await look(name, found);
        }
        return count;
    };
    const walk = async (path) => { for (const wanted of path) { buttons().find((b) => nameOf(b) === wanted)?.click(); await settle(); } };

    await start();
    const first = [...new Set(buttons().map(nameOf))];
    await fill();
    await submitAll([]);
    if (ONLY_SENT.some((n) => name.startsWith(n))) return;
    for (const one of first) {
        if (pressed.has(one)) continue;
        pressed.add(one);
        await start();
        await walk([one]);
        if (await look(name, found)) continue;
        await fill();
        const next = [...new Set(buttons().map(nameOf))].filter((n) => !first.includes(n)).slice(0, 12);      // a window has fewer buttons than that
        await submitAll([one]);
        for (const two of next) {
            if (pressed.has(`${one}>${two}`)) continue;
            pressed.add(`${one}>${two}`);
            await start();
            await walk([one]);
            await fill();
            buttons().find((b) => nameOf(b) === two)?.click();
            await look(name, found);
        }
    }
}

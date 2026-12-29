// More shared steps, on top of kit.mjs: fill a form by the words of its labels, save and read the answer, look into the database.
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { as, check, results, shot, text } from './kit.mjs';

const ROOT = fileURLToPath(new URL('..', import.meta.url));

export const DEMO = Object.fromEntries(['owner', 'branch', 'doctor', 'cardio', 'derma', 'nurse', 'reception', 'cashier', 'pharmacy', 'lab', 'accountant', 'hr', 'auditor'].map((k) => [k, `${k}@veroclinics.test`]));
export const PLATFORM = process.env.SUPER_ADMIN_EMAIL || execFileSync('php', ['artisan', 'tinker', '--execute=echo config("app.super_admin_email");'], { cwd: ROOT, encoding: 'utf8' }).trim();
const words = (lang, file = 'ui') => JSON.parse(execFileSync('php', ['-r', `echo json_encode(require 'lang/${lang}/${file}.php');`], { cwd: ROOT, encoding: 'utf8', maxBuffer: 1e8 }));
/** The words of the screens, so a changed wording does not break a journey: T.save, AR.save. */
export const T = words('en'), AR = words('ar');
export const say = (words, with_ = {}) => Object.entries(with_).reduce((s, [k, v]) => s.replaceAll(`:${k}`, v), words);

/** Dates of the story, in the time of the machine the server runs on. */
export const day = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
export const NOW = new Date(), TODAY = day(NOW), THIS = TODAY.slice(0, 7);
export const BEFORE = day(new Date(NOW.getFullYear(), NOW.getMonth() - 1, 1)).slice(0, 7);

/** Rows straight from the scratch database, to prove what was really saved. */
export const sql = (query) => execFileSync('mysql', ['-h', process.env.DB_HOST, '-P', process.env.DB_PORT, '-u', process.env.DB_USERNAME, '--batch', '--raw', '--default-character-set=utf8mb4', process.env.DB_DATABASE, '-e', query], { encoding: 'utf8' })
    .trim().split('\n').slice(1).map((l) => l.split('\t'));
export const one = (query) => sql(query)[0]?.[0] ?? null;
export const rows = (table) => Number(one(`select count(*) from ${table}`));

/** Every number in a text, thousands separators and the minus sign understood. */
export const numbers = (s) => (String(s).replace(/[\u200e\u200f\u2066-\u2069\u202a-\u202e]/g, '').replace(/[−–](?=\d)/g, '-').match(/-?\d[\d,]*(?:\.\d+)?/g) ?? []).map((n) => Number(n.replace(/,/g, '')));
export const near = (a, b) => Math.abs(Number(a) - b) < 0.005;
/** The checked amount is among the numbers the person sees there. */
export const sees = (name, seen, ...amounts) => { const all = numbers(seen); for (const a of amounts) check(`${name}: shows ${a}`, all.some((n) => near(n, a)), String(seen).replace(/\s+/g, ' ').slice(0, 300)); };

/** Nothing asked of the server is still on its way, for a quarter of a second. (Playwright's own "networkidle" is only told once per page load.) */
const busy = new WeakMap();
export function watch(page) {
    if (busy.has(page)) return busy.get(page);
    const now = new Set(); busy.set(page, now);
    page.on('request', (r) => { if (!/^(data|blob):/.test(r.url())) now.add(r); });
    for (const e of ['requestfinished', 'requestfailed']) page.on(e, (r) => now.delete(r));
    page.on('framenavigated', (f) => { if (f === page.mainFrame()) for (const r of now) if (!r.isNavigationRequest()) now.delete(r); });
    return now;
}
export async function settle(page, quiet = 250, most = 20000) {
    const now = watch(page), end = Date.now() + most;
    for (let calm = Date.now(); Date.now() < end;) { if (now.size) calm = Date.now(); else if (Date.now() - calm >= quiet) return; await page.waitForTimeout(40); }
}

/** Go somewhere from the menu, as people do. */
export async function menu(page, href) {
    const link = page.locator(`aside a[href$="${href}"], .side a[href$="${href}"], nav a[href$="${href}"]`).first();
    await link.click();
    await page.waitForURL((u) => u.pathname + u.search === href || u.pathname === href);
    await settle(page);
}
/** Follow a link inside the page to this address. */
export async function follow(page, href) {
    await page.locator(`main a[href$="${href}"]`).first().click();
    await page.waitForURL((u) => (u.pathname + u.search).endsWith(href));
    await settle(page);
}
export async function open(page, url) { await page.goto(url); await settle(page); }

/** The control under a label (exact words first, then a part of them). */
const bare = (s) => s.replace(/\s*\*\s*$/, '').trim();
export async function control(scope, label) {
    label = bare(label);
    const all = scope.locator('.fld');
    for (const exact of [true, false]) {
        const n = await all.count();
        for (let i = 0; i < n; i++) {
            const words = bare(await all.nth(i).locator('label').first().innerText({ timeout: 500 }).catch(() => ''));
            if (exact ? words === label : words.includes(label)) return all.nth(i).locator('input,select,textarea').first();
        }
    }
    throw new Error(`no field "${label}"`);
}
export async function put(scope, values) {
    for (const [label, value] of Object.entries(values)) {
        const c = await control(scope, label);
        const kind = await c.evaluate((e) => (e.tagName === 'SELECT' ? 'select' : e.type));
        if (kind === 'select') {
            const options = await c.locator('option').evaluateAll((o) => o.map((x) => [x.value, x.textContent.trim()]));
            const hit = options.find(([, t]) => t === String(value)) ?? options.find(([, t]) => t.includes(String(value))) ?? options.find(([v]) => v === String(value));
            if (!hit) throw new Error(`"${label}" does not offer "${value}": ${options.map((o) => o[1]).join(' | ')}`);
            await c.selectOption(hit[0]);
        } else if (kind === 'checkbox') await c.setChecked(!!value);
        else if (kind === 'file') await c.setInputFiles(value);
        else await c.fill(String(value));
    }
}

/** Press a button that saves: what went to the server, what came back, and what the person is told. */
export async function save(page, button, { twice = false } = {}) {
    const sent = [];
    const seen = (r) => { if (r.method() !== 'GET') sent.push(`${r.method()} ${new URL(r.url()).pathname}`); };
    const errorsBefore = page.failed?.length ?? 0;
    page.on('request', seen);
    await page.evaluate(() => { const t = document.querySelector('#toast'); if (t) { t.classList.remove('on'); t.querySelector('span').textContent = ''; } });
    const b = typeof button === 'string' ? page.getByRole('button', { name: button, exact: true }).last() : button;
    if (twice) await b.dblclick(); else await b.click();
    await settle(page, 350);
    page.off('request', seen);
    return { sent, refused: await page.locator('#toast.err, #toast.error, #toast.bad').count() > 0, toast: (await page.locator('#toast span').innerText().catch(() => '')).trim(), errors: await page.locator('.err').allInnerTexts(), url: new URL(page.url()).pathname, failed: (page.failed ?? []).slice(errorsBefore) };
}

/** One part of a story: when it breaks, it is written down with a picture, and the next part still runs.
 *  JOURNEY_CONTINUE=1 goes on with the last story from the first part that did not pass (for writing a journey). */
const OUT = process.env.JOURNEY_SHOTS || `${ROOT}storage/e2e-run`, KEPT = `${OUT}/story.json`;
export const story = process.env.JOURNEY_CONTINUE && existsSync(KEPT) ? JSON.parse(readFileSync(KEPT, 'utf8')) : { done: [], tag: String(Date.now()).slice(-6) };
export async function part(name, page, run) {
    if (story.done.includes(name)) return true;
    console.log(`\n== ${name}`);
    const t = Date.now(), badBefore = bad();
    try { await run(); } catch (e) {
        check(`${name}: went to the end`, false, e.message.split('\n').slice(0, 3).join(' '));
        const p = typeof page === 'function' ? page() : page;
        if (p) { console.log(`   at ${p.url()}`); await p.screenshot({ path: `${OUT}/stopped-${name.replace(/[^a-z0-9]+/gi, '-').toLowerCase()}.png`, fullPage: true }).catch(() => {}); }
        if (process.env.JOURNEY_CONTINUE) { console.log('stopped here'); process.exit(1); }
        return false;
    }
    console.log(`   (${Math.round((Date.now() - t) / 1000)}s)`);
    if (bad() === badBefore) story.done.push(name);
    writeFileSync(KEPT, JSON.stringify(story));
    return true;
}
const DUPLICATE = words('en', 'errors').duplicate_submission;
const bad = () => results.filter(([ok]) => !ok).length;
/** Checks that a save went through: one request, no error shown, and the notice of the screen. */
export function saved(name, r, { once = true } = {}) {
    check(`${name}: saved`, r.errors.length === 0 && r.failed.length === 0 && r.sent.length > 0 && r.toast !== DUPLICATE && (!once || r.sent.length === 1), JSON.stringify(r));
    return r;
}
/** Sign out of the remembered session is not needed: every address has its own. A person of any clinic, in English unless told. */
export async function person(email, opt = {}) {
    const p = await as(email, { lang: 'en', ...opt });
    p.setDefaultTimeout(12000); watch(p);
    p.on('dialog', (d) => d.accept());
    return p;
}
/** Choose a patient in the search box of a window or a form. */
export async function pick(scope, name) {
    const box = scope.locator(`input[placeholder="${T.ap_patient_search}"], input[placeholder="${AR.ap_patient_search}"]`).last();
    await box.fill(name.slice(0, 8));
    await scope.locator('.ptresults button', { hasText: name }).first().click();
}

/** The platform owner makes a clinic from the form; returns the address of its owner. */
export async function newClinic(page, { name, nameAr, email, users = 14, price = 100, ends }) {
    await open(page, '/platform/organizations/create');
    const form = page.locator('main form').last();
    await put(form, { [T.name_en]: name, [T.name_ar]: nameAr });
    await form.getByRole('button', { name: T.select_all }).first().click();
    const n = form.locator('input[type=number]');
    await n.nth(0).fill(String(users)); await n.nth(1).fill(String(price));
    await form.locator('input[type=date]').first().fill(ends);
    await put(form, { [T.full_name]: `Owner of ${name}`, [T.confirm_password]: process.env.JOURNEY_PASSWORD });
    await form.locator('input[type=email]').last().fill(email);
    await form.locator('input[type=password]').first().fill(process.env.JOURNEY_PASSWORD);
    return form;
}

/** What a page offers: fields and buttons. For writing a journey, not for checking one. */
export async function describe(page, sel = 'main') {
    return page.locator(sel).first().evaluate((root) => {
        const out = [];
        for (const e of root.querySelectorAll('.fld, button, a.btn, input, select, textarea, h1, h2, h3')) {
            if (!e.offsetParent && e.type !== 'file') continue;
            if (/^H/.test(e.tagName)) { out.push(`# ${e.innerText.trim()}`); continue; }
            if (e.matches('.fld')) { const c = e.querySelector('input,select,textarea'); out.push(`[${e.querySelector('label')?.innerText.trim()}] ${c ? c.tagName.toLowerCase() + ':' + (c.type ?? '') : '-'} = ${c?.value ?? ''}${c?.tagName === 'SELECT' ? '  {' + [...c.options].slice(0, 12).map((o) => o.text.trim()).join(' | ') + '}' : ''}`); continue; }
            if (e.matches('input,select,textarea')) { if (!e.closest('.fld')) out.push(`  loose ${e.tagName.toLowerCase()}:${e.type} ph=${e.placeholder ?? ''} name=${e.name} aria=${e.getAttribute('aria-label') ?? ''} val=${e.value}${e.tagName === 'SELECT' ? ' {' + [...e.options].slice(0, 12).map((o) => o.text.trim()).join(' | ') + '}' : ''}`); continue; }
            out.push(`  (${e.tagName === 'A' ? 'link ' + e.getAttribute('href') : 'button' + (e.disabled ? ' off' : '') + (e.type === 'submit' ? ' submit' : '')}) ${e.innerText.trim().replace(/\s+/g, ' ') || e.getAttribute('aria-label') || e.title || '?'}`);
        }
        return out.join('\n');
    });
}
export { check, shot, text };

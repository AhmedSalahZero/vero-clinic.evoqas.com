// Every address that writes (read from the routes, not typed by hand): a good save, the same save twice at the same moment, a refused save,
// and the same request from somebody without the right. The requests go out of a signed-in page, the way the screens send them.
// What is pressed on the screen itself is in journeys.mjs, import.mjs and saves-screen.mjs; the last lines of the output name the rest.
import { execFileSync } from 'node:child_process';
import { readFileSync, statSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { BASE, guest } from './kit.mjs';
import { BEFORE, DEMO, NOW, PLATFORM, THIS, TODAY, check, day, one, person, sql } from './steps.mjs';

const ROOT = fileURLToPath(new URL('..', import.meta.url));
const routes = JSON.parse(execFileSync('php', ['artisan', 'route:list', '--json'], { cwd: ROOT, encoding: 'utf8', maxBuffer: 1e8 }))
    .flatMap((r) => String(r.method).split('|').filter((m) => ['POST', 'PUT', 'PATCH', 'DELETE'].includes(m)).map((m) => `${m} ${r.uri}`));

const TAG = String(Date.now()).slice(-6), PASS = process.env.JOURNEY_PASSWORD;
const last = (table, where = '1=1') => one(`select max(id) from ${table} where ${where}`);
const C1 = one("select id from companies where name='Vero Clinic Group'");
const mine = (table, where = '1=1') => last(table, `company_id=${C1} and ${where}`);
const ahead = (n) => day(new Date(NOW.getTime() + n * 864e5)), ago = (n) => ahead(-n);
/** The next day people work on, at least n days from now. */
const workday = (n) => { const d = new Date(NOW.getTime() + n * 864e5); while ([5, 6].includes(d.getDay())) d.setDate(d.getDate() + 1); return day(d); };
const pages = {}, BUILD = `${ROOT}public/build/manifest.json`; let built = statSync(BUILD).mtimeMs;
const pageOf = async (who) => (pages[who] ??= await person(who === 'platform' ? PLATFORM : DEMO[who] ?? who));

/** One request the way the screen sends it (an Inertia visit or, with json: true, the screen's own axios). */
async function send(who, method, path, body = {}, { file, json, at } = {}, times = 1) {
    // the screens were built again meanwhile: an old page would only be told to reload
    if (statSync(BUILD).mtimeMs !== built) { built = statSync(BUILD).mtimeMs; for (const old of Object.values(pages)) await old.reload(); }
    const p = await pageOf(who);
    return p.evaluate(async ({ method, path, body, file, json, at, times }) => {
        const token = () => decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        const version = (JSON.parse(document.querySelector('#app')?.dataset.page ?? 'null') ?? JSON.parse(document.querySelector('script[data-page]')?.textContent ?? '{}')).version;
        if (at) history.replaceState(history.state, '', at);
        const one = async () => {
            const headers = { 'X-XSRF-TOKEN': token(), Accept: json ? 'application/json' : 'text/html, application/xhtml+xml', 'X-Requested-With': 'XMLHttpRequest' };
            if (!json) { headers['X-Inertia'] = 'true'; headers['X-Inertia-Version'] = version ?? ''; }
            let data = JSON.stringify(body), verb = method;
            if (file) {
                data = new FormData();
                const add = (k, v) => { if (v !== null && typeof v === 'object') Object.entries(v).forEach(([i, x]) => add(`${k}[${i}]`, x)); else if (v !== null && v !== undefined) data.append(k, v === true ? '1' : v === false ? '0' : v); };
                Object.entries(body).forEach(([k, v]) => add(k, v));
                data.append(file[0], new File([Uint8Array.from(atob(file[2]), (c) => c.charCodeAt(0))], file[1]));
            } else headers['Content-Type'] = 'application/json';
            const r = await fetch(path, { method: verb, headers, body: verb === 'DELETE' && !Object.keys(body).length ? undefined : data });
            const raw = await r.text();
            let d = null; try { d = JSON.parse(raw); } catch { /* an error page */ }
            return { status: r.status, url: new URL(r.url).pathname, errors: d?.props?.errors ?? (r.status === 422 ? d?.errors : null) ?? {}, flash: d?.props?.flash ?? {}, page: d?.component ?? null, message: d?.message ?? null };
        };
        return Promise.all(Array.from({ length: times }, one));
    }, { method, path, body, file, json, at, times });
}
const PDF = Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF').toString('base64');
const pdf = (field) => [field, `paper-${Math.random().toString(36).slice(2, 7)}.pdf`, PDF];

const done = new Set();
const source = (vue) => readFileSync(`${ROOT}resources/js/${vue}.vue`, 'utf8');
/** Is there a place on the page that shows this error? (errors.name, errors['x'], or a list of all of them) */
const shows = (vue, key) => {
    const s = [vue].flat().map(source).join('\n'), k = key.replace(/\.\d+\./g, '.X.'), top = key.split('.')[0], end = key.split('.').pop();
    return /Object\.values\([^)]*errors|v-for="\(?[\w, ]+\)? in \w*[eE]rrors"/.test(s) || new RegExp(`<FieldError [^>]*of="${top}"|errors(?:\\(\\))?\\??\\.${top}\\b|errors\\??\\.?\\[['"\`]${top.replace(/[.]/g, '\\.')}`).test(s) || (k !== top && new RegExp(`<FieldError [^>]*:of="[^"]*(?:${end}\`|kind)"`).test(s)) || (k !== top && new RegExp(`errors\\??\\.?\\[[^\\]]*${end}`).test(s)) || new RegExp(`err\\(['"\`][^)]*${end}`).test(s);
};
/**
 * case: uri as in the routes; by, deny: people; path, body: functions; count: [table, where] grows by one; after: [query, value];
 * bad: a body that must be refused with these keys; vue: the page that must show them.
 */
async function route(uri, c) {
    const [method] = uri.split(' ');
    done.add(uri);
    try {
        const path = c.path ? c.path() : `/${uri.split(' ')[1]}`;
        const opt = { json: c.json, at: c.at };
        const count = () => (c.count ? Number(one(`select count(*) from ${c.count[0]} where ${c.count[1] ?? '1=1'}`)) : 0);
        const state = () => (c.after ? one(c.after[0]) : null);
        const body = c.body ? c.body() : {};
        for (const who of c.deny === false ? [] : [c.deny ?? 'pharmacy'].flat()) {
            const n = count(), s = state();
            const [r] = await send(who, method, path, body, { ...opt, file: c.file });
            check(`${uri}: ${who} is refused`, ([403, 404].includes(r.status) || /cannot do this/.test(Object.values(r.errors).flat().join())) && count() === n && state() === s, `${JSON.stringify(r).slice(0, 300)} rows ${n}→${count()} state ${s}→${state()}`);
        }
        for (const [bad, keys] of c.bad ?? []) {
            const n = count();
            const [r] = await send(c.by, method, path, bad === null ? {} : { ...body, ...bad }, opt);
            const got = Object.keys(r.errors);
            check(`${uri}: refused without a good ${keys.join(', ')}`, keys.every((k) => got.some((g) => g === k || g.startsWith(`${k}.`))) && count() === n, `${JSON.stringify(r).slice(0, 400)} rows ${n}→${count()}`);
            for (const key of got) if (c.vue) { const ok = shows(c.vue, key); check(`${uri}: the page has a place for the message of ${key}`, ok, `${[c.vue].flat().join(', ')} never shows errors.${key}: ${[r.errors[key]].flat()[0]}`); }
        }
        if (c.refusedOnly) { check(`${uri}: nothing changed`, String(state()) === String(c.after[1]), state()); return; }
        const n = count(), audits = Number(one('select coalesce(max(id),0) from audit_logs'));
        const answers = await send(c.by, method, path, body, { ...opt, file: c.file }, c.twice === false ? 1 : 2);
        // of two at once either may carry the notice "already saved": the rows and the state below tell what was really kept
        const good = answers.filter((r) => r.status < 400 && (c.count || !Object.keys(r.errors).length) && (c.count || c.after || !r.flash?.error));
        check(`${uri}: saved`, good.length >= 1, JSON.stringify(answers).slice(0, 700));
        if (c.count) check(`${uri}: one row, although it was sent twice`, count() === n + (c.rows ?? 1), `rows ${n}→${count()}`);
        if (c.after) check(`${uri}: what the database holds now`, String(state()) === String(c.after[1]), `${state()}, not ${c.after[1]}; the answers: ${JSON.stringify(answers.map((r) => [r.status, r.url, r.errors, r.flash])).slice(0, 500)}`);
        const written = sql(`select event, count(*) from audit_logs where id>${audits} group by event, subject_type, subject_id, description having count(*)>1`);
        if (c.twice !== false && !c.many) check(`${uri}: done once in the audit trail`, written.length === 0, JSON.stringify(written));
        for (const r of answers) if (r.status >= 500) check(`${uri}: no server error`, false, JSON.stringify(r));
        if (c.then) await c.then();
    } catch (e) { check(`${uri}: went to the end`, false, e.message.split('\n')[0]); }
}
const only = process.env.ONLY ? new RegExp(process.env.ONLY) : null;
const R = async (uri, c) => { if (!only || only.test(uri)) await route(uri, c); else done.add(uri); };
const reason = [['reason', '']].map(([k]) => [{ [k]: '' }, [k]]);

export { ahead, ago, BEFORE, C1, last, mine, one, PASS, pdf, R, reason, send, sql, TAG, THIS, TODAY, workday, pageOf, DEMO, NOW, check, routes, done, only, BASE, guest, person, day };

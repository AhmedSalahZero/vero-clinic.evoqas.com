// Every screen as every person who may open it, desktop and phone, Arabic and English: nothing failed, cut, overlapping, untranslated or upside down.
// And the same addresses as the people who may not. For the first person of each screen its tabs and windows are opened too (nothing is saved).
//   node e2e/screens.mjs                 JOURNEY_ROLES=owner,doctor  JOURNEY_PAGES=patients,claim  narrow it down
import { as, check, finish, guest, OUT, SIZES } from './kit.mjs';
import { hiddenEnd, layout } from './layout.mjs';
import { GUEST, PEOPLE, files, missing, pages, prepare, records } from './pages.mjs';

await prepare(as);
const ids = records();
const only = (name) => process.env[name]?.split(',').filter(Boolean);
const PAGES = pages(ids).filter((p) => !only('JOURNEY_PAGES') || only('JOURNEY_PAGES').includes(p.name));
const ROLES = Object.keys(PEOPLE).filter((r) => !only('JOURNEY_ROLES') || only('JOURNEY_ROLES').includes(r));
const LANGS = only('JOURNEY_LANGS') ?? ['ar', 'en'];

const left = missing(ids);
check('every address and every screen of the app is in e2e/pages.mjs', left.length === 0, left.join(', '));
const empty = Object.entries(ids).filter(([, id]) => !id).map(([k]) => k);
check('there is a record for every address', empty.length === 0, empty.join(', '));

const problems = new Map();   // problem → where it was seen
const note = (where, list) => list.forEach((b) => problems.set(b, [...(problems.get(b) ?? []), where]));
const size = async (page, s) => { await page.setViewportSize(SIZES[s]); await page.waitForTimeout(350); };

/** Measure what is on the screen now in both sizes, with a picture of each. */
async function look(page, where, lang, { inside = null, picture = true } = {}) {
    for (const s of ['d', 'm']) {
        await size(page, s);
        const bad = [...await layout(page, lang, inside), ...(s === 'm' && !inside ? await hiddenEnd(page) : [])];
        check(`${where} ${s}: drawn right`, bad.length === 0, bad.join(' | '));
        note(`${where} ${s}`, bad);
        if (picture) await page.screenshot({ path: `${OUT}/${where.replaceAll(' ', '-')}-${s}.png`, fullPage: !inside });
    }
    await size(page, 'd');
}
const quiet = (page, where) => {
    const bad = [...page.failed, ...page.console.filter((c) => !c.startsWith('Failed to load resource'))];
    check(`${where}: no error`, bad.length === 0, bad.join(' | '));
    note(where, bad);
    page.failed.length = 0; page.console.length = 0;
};
const open = async (page, path) => { await page.goto(path); await page.waitForLoadState('networkidle'); await page.evaluate(() => document.fonts.ready); };

/** The tabs and the windows of the screen. Saving is blocked, so a button that saves at once does nothing. */
async function inside(page, p, where, lang) {
    await page.route('**/*', (route) => (route.request().method() === 'GET' ? route.fallback() : route.abort()));
    page.on('dialog', (d) => (d.type() === 'beforeunload' ? d.accept() : d.dismiss()).catch(() => {}));       // the visit asks before what was not saved is left
    const tabs = await page.locator('main .tabs button').count();
    for (let i = 0; i < tabs; i++) {
        await page.locator('main .tabs button').nth(i).click();
        await page.waitForLoadState('networkidle');
        if (i) await look(page, `${where} tab${i + 1}`, lang);
    }
    for (let tab = 0; tab < Math.max(tabs, 1); tab++) {
        const done = new Set(), kinds = {};
        for (let round = 0; round < 25; round++) {
            await open(page, p.path);
            await page.evaluate(() => { window.print = () => {}; });
            if (tabs) { await page.locator('main .tabs button').nth(tab).click(); await page.waitForLoadState('networkidle'); }
            let hit = null;
            for (const b of await page.locator('main button:visible:not([type=submit]):not(.chip):not(.tabs button):not(.seg button):not([disabled])').all()) {
                const key = (await b.innerText({ timeout: 400 }).catch(() => '')).trim() + '|' + (await b.getAttribute('class', { timeout: 400 }).catch(() => ''));
                if (done.has(key)) continue;
                done.add(key);
                const kind = key.split('|').pop();
                if ((kinds[kind] = (kinds[kind] ?? 0) + 1) > 6) continue;   // the bookings of a day all open the same window
                await b.click({ timeout: 2000 }).catch(() => {});
                await page.waitForTimeout(150);
                if (await page.locator('.mdl').count()) { hit = key.split('|')[0]; break; }
                if (new URL(page.url()).pathname !== p.path.split('?')[0]) break;
            }
            if (hit !== null) await look(page, `${where} window ${tab + 1}.${done.size}`, lang, { inside: '.mdl' });
            else if (new URL(page.url()).pathname === p.path.split('?')[0]) break;
        }
    }
    await page.unroute('**/*');
    page.failed.length = 0; page.console.length = 0;
}

async function person(role) {
    const mine = PAGES.filter((p) => p.who.includes(role));
    for (const lang of LANGS) {
        const page = await as(PEOPLE[role], { lang });
        const todo = [...mine];
        const work = async (page) => { for (let p; (p = todo.shift());) {
            const where = `${p.name} ${role} ${lang}`, first = p.who[0] === role;
            await open(page, p.path);
            const shown = await page.evaluate(() => JSON.parse(document.querySelector('#app')?.dataset.page ?? '{}').component);
            check(`${where}: opens`, shown === p.screen, `${shown ?? await page.locator('body').innerText()}`.slice(0, 120));
            quiet(page, where);
            if (shown !== p.screen) continue;
            await look(page, where, lang, { picture: first || p.name === 'dashboard' });
            if (first) await inside(page, p, where, lang);
        } };
        const more = await Promise.all(mine.length > 40 ? [1, 2].map(() => as(PEOPLE[role], { lang })) : []);
        await Promise.all([page, ...more].map(work));
        await Promise.all(more.map((m) => m.context().close()));
        if (lang === LANGS[0]) {
            for (const p of [...PAGES, ...(only('JOURNEY_PAGES') ? [] : files(ids))]) {
                const answer = await page.request.get(p.path, { maxRedirects: 0 });
                if (!p.who.includes(role)) check(`${role} may not open ${p.path}`, answer.status() === 403 || (answer.status() === 302 && p.uri === 'setup'), answer.status());
                else if (p.kind) {
                    const type = `${answer.headers()['content-type']} ${answer.headers()['content-disposition'] ?? ''}`;
                    check(`${role} gets ${p.path}`, answer.status() === 200 && type.includes(p.kind), `${answer.status()} ${type}`);
                }
            }
        }
        await page.context().close();
    }
}

// three people at a time, the ones with many screens in three tabs; one person is never signed in twice, the language is kept on the person
const line = [...ROLES];
await Promise.all([1].map(async () => { for (let r; (r = line.shift());) await person(r); }));

if (!only('JOURNEY_PAGES') && !only('JOURNEY_ROLES')) {
    for (const lang of LANGS) for (const g of GUEST) {
        const page = await guest();
        await open(page, '/login');
        await page.evaluate((l) => window.axios.post('/locale', { locale: l, language: l }), lang);
        await open(page, g.path);
        const where = `${g.name} guest ${lang}`;
        if (g.name === 'verify') { check(`${where}: without a sign-up goes back to sign in`, /login|verify-email/.test(page.url()), page.url()); }
        quiet(page, where);
        await look(page, where, lang);
        await page.context().close();
    }
    const page = await guest();
    for (const p of [...PAGES, ...files(ids)]) {
        const answer = await page.request.get(p.path, { maxRedirects: 0, headers: { Accept: 'text/html' } });
        check(`nobody signed in may not open ${p.path}`, answer.status() === 302 && /login/.test(answer.headers().location), answer.status());
    }
}

console.log('\n── problems and where ──');
for (const [b, where] of [...problems].sort((a, c) => c[1].length - a[1].length)) console.log(`${where.length}x  ${b}\n      ${where.slice(0, 6).join(', ')}`);
await finish();

// Everything on the screens that does not save: search, filters, tabs, pages, dates, Excel, printing, downloads, the keyboard, dark colours and what stays on the device.
// What there is to try is read from the screen files: a search box, a filter, a pager, an Excel or a print button that no step below used fails at the end.
//   node e2e/actions.mjs        JOURNEY_PARTS=lists,excel  narrows it down (lists periods tabs excel print downloads keyboard dark device digits)
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { as, BASE, check, finish, guest, OUT, SIZES } from './kit.mjs';
import { columns as columnsOff, contrast, layout, nameless } from './layout.mjs';
import { db, pages, PEOPLE, prepare, records, ROOT } from './pages.mjs';

await prepare(as);
const ids = records(), PAGES = pages(ids), PARTS = process.env.JOURNEY_PARTS?.split(',');
// each part signs in as its own copy of the owner: the language and the colours are kept on the person, and the parts run side by side
const NAMES = ['lists-ar', 'lists-en', 'periods', 'tabs', 'excel-ar', 'excel-en', 'print-ar', 'print-en', 'downloads', 'keyboard', 'dark', 'device', 'digits'];
const OWNER = Object.fromEntries(NAMES.map((n) => [n, `owner.${n}@veroclinics.test`]));
const columns = db('show columns from users').map((c) => c.Field).filter((c) => c !== 'id');
for (const email of Object.values(OWNER)) db(`insert into users (${columns.join(', ')}) select ${columns.map((c) => (c === 'email' ? `'${email}'` : c === 'name' ? `'${email.split('@')[0].replace('.', ' ')}'` : c)).join(', ')} from users where email = '${PEOPLE.owner}' and not exists (select 1 from users u where u.email = '${email}')`);
const num = (sql) => Number(Object.values(db(sql)[0])[0]);
mkdirSync(`${OUT}/files`, { recursive: true });

// ── what was tried, by screen file ──
const tried = new Set(), did = (screen, what) => tried.add(`${screen} ${what}`);
const WHAT = { search: /class="sch"/, pager: /<Pager/, tabs: /class="tabs"/, filter: /router\.get\(|replace: true/, excel: /<ExportButtons|export: 'xlsx'/, print: /window\.print|<ExportButtons/ };
const there = () => {
    const walk = (d) => readdirSync(d, { withFileTypes: true }).flatMap((f) => (f.isDirectory() ? walk(`${d}/${f.name}`) : [`${d}/${f.name}`]));
    return walk(`${ROOT}resources/js/Pages`).filter((f) => f.endsWith('.vue')).flatMap((f) => {
        const code = readFileSync(f, 'utf8'), screen = f.split('/js/Pages/')[1].replace('.vue', '');
        return Object.entries(WHAT).filter(([, rule]) => rule.test(code)).map(([what]) => `${screen} ${what}`);
    });
};

// ── one action: from the middle of the page, and the page stays where it was ──
const busy = new WeakMap();   // page → [answers still awaited, when the last one started or ended]
const watch = (page) => {
    const b = [0, Date.now()]; busy.set(page, b);
    page.on('request', () => { b[0]++; b[1] = Date.now(); });
    for (const e of ['requestfinished', 'requestfailed']) page.on(e, () => { b[0] = Math.max(0, b[0] - 1); b[1] = Date.now(); });
};
/** Until the answers are in and nothing new was asked for a moment. */
const calm = async (page) => {
    if (!busy.has(page)) watch(page);
    const b = busy.get(page); b[1] = Date.now();
    for (const end = Date.now() + 15000; Date.now() < end && (b[0] > 0 || Date.now() - b[1] < 220);) await page.waitForTimeout(30);
};
const open = async (page, path) => { if (!busy.has(page)) watch(page); await page.goto(path); await page.waitForLoadState('networkidle'); };
const middle = (el) => el.evaluate((e) => {   // under the bar at the top, and under the patient's banner that stays there too
    const go = (space) => window.scrollTo({ top: e.getBoundingClientRect().top + window.scrollY - space, behavior: 'instant' });
    go(90);
    const b = e.getBoundingClientRect(), seen = document.elementFromPoint(b.x + b.width / 2, b.y + b.height / 2);
    if (seen && !e.contains(seen) && !seen.contains(e)) go(280);
    return window.scrollY;
});
async function act(page, name, el, run, { wait = 0, moves = false } = {}) {
    const y = await middle(el);
    await run(el);
    if (wait) await page.waitForTimeout(wait);
    await calm(page);
    for (let was = -1, now; (now = await page.evaluate(() => window.scrollY)) !== was; was = now) await page.waitForTimeout(120);   // the page scrolls slowly
    const [now, most] = await page.evaluate(() => [window.scrollY, document.documentElement.scrollHeight - window.innerHeight]);
    if (!moves) check(`${name}: the page stays where it was`, Math.abs(now - Math.min(y, Math.max(most, 0))) <= 3, `was at ${Math.round(y)}, now at ${Math.round(now)}`);
    check(`${name}: no error`, page.failed.length === 0, page.failed.join(', '));
    page.failed.length = 0;
}
const listTop = (page) => page.locator('main .pager').evaluate((p) => Math.round(p.parentElement.getBoundingClientRect().top));
const atTop = async (page) => { const y = await listTop(page); return y >= 60 && y < 700; };   // under the bar at the top
const main = (page) => page.locator('main').innerText();
const other = (a, b) => { const x = a.split('\n'), y = b.split('\n'), i = x.findIndex((l, k) => l !== y[k]); return i < 0 ? '' : `"${x[i]}" became "${y[i]}"`; };
const same = async (page, name) => {   // reload, and away and back
    const before = await main(page), url = page.url();
    await page.reload(); await page.waitForLoadState('networkidle');
    let now = await main(page);
    check(`${name}: the same after a reload`, now === before && page.url() === url, `${page.url()} ${other(before, now)}`);
    await page.goto('/dashboard'); await page.goBack(); await page.waitForLoadState('networkidle');
    now = await main(page);
    check(`${name}: the same after going away and back`, now === before && page.url() === url, `${page.url()} ${other(before, now)}`);
};
const rows = (page) => page.locator('main .tbl').first().locator('tbody tr').evaluateAll((r) => r.filter((x) => x.cells.length > 1).map((x) => x.innerText));
const head = (r) => r.split('\t')[0];   // the last visit of a person moves while the test runs
const total = async (page) => { const p = page.locator('main .pager span').first(); return await p.count() ? Number((await p.innerText()).replaceAll(',', '').match(/\d+/g).at(-1)) : (await rows(page)).length; };

// ── 1. the lists ──────────────────────────────────────────────────────
// [screen, address, who, [what is typed, how many the database has], ...]
const has = (table, columns, word, more = '1 = 1') => num(`select count(*) from ${table} where (${columns.map((c) => `${c} like '%${word}%'`).join(' or ')}) and ${more}`);
const LISTS = [
    ['Patients/Index', '/patients', 'owner', ['Sharkawy', () => has('patients', ['name'], 'Sharkawy')], ['الشرقاوي', () => has('patients', ['name_ar'], 'الشرقاوي')], ['010055500', () => has('patients', ['phone'], '010055500')], ['Lp007', () => 1]],
    ['Invoices/Index', '/invoices', 'owner', ['LIST-i-01', () => has('invoices', ['number'], 'LIST-i-01')], ['Lp007', () => num("select count(*) from invoices i join patients p on p.id = i.patient_id where p.code = 'Lp007'")]],
    ['Services/Index', '/services', 'owner', ['procedure 1', () => has('services', ['name'], 'procedure 1')], ['إجراء بسيط 2', () => has('services', ['name_ar'], 'إجراء بسيط 2')]],
    ['Investigations/Index', '/lab', 'owner', ['Lp011', () => num("select count(*) from investigations i join patients p on p.id = i.patient_id where p.code = 'Lp011' and kind = 'lab'")]],
    ['Investigations/Index', '/radiology', 'owner', ['RD-1', () => has('investigations', ['number'], 'RD-1', "kind = 'rad'")]],
    ['Employees/Index', '/employees', 'owner', ['Sharkawy', () => has('employees', ['name'], 'Sharkawy', "status = 'active'")]],
    ['Claims/Index', '/claims', 'owner', ['LIST-c-02', () => has('claims', ['number'], 'LIST-c-02')]],
    ['Packages/Index', '/packages', 'owner', ['LIST-p-03', () => has('patient_packages', ['number'], 'LIST-p-03')]],
    ['Expenses/Index', '/expenses', 'owner', ['LIST-e-03', () => has('expenses', ['number'], 'LIST-e-03')]],
    ['Money/Index', '/money', 'owner', ['LIST-m-03', () => has('money_movements', ['number'], 'LIST-m-03')]],
    ['Bills/Index', '/bills', 'owner', ['LIST-s-03', () => has('supplier_bills', ['number'], 'LIST-s-03')]],
    ['Assets/Index', '/assets', 'owner', ['bed 1', () => has('fixed_assets', ['name'], 'bed 1', "status = 'active'")]],
    ['Users/Index', '/users', 'owner', ['list-1', () => has('users', ['email'], 'list-1')]],
    ['Audit/Index', '/audit-log', 'owner'], ['Audit/Index', '/platform/activity', 'super_admin'],
];
const lists = async (lang) => {
    for (const [screen, path, who, ...terms] of LISTS) {
        const page = await as(who === 'owner' ? OWNER[`lists-${lang}`] : PEOPLE[who], { lang }), name = `${path} ${lang}`;
        await open(page, path);
        const box = page.locator('main .sch input').first();
        const all = await total(page);
        for (const [word, count] of terms) {
            await act(page, `${name} search "${word}"`, box, (b) => b.pressSequentially(word, { delay: 15 }), { wait: 450 });
            const want = count(), got = await total(page);
            check(`${name} search "${word}": ${want} found`, got === want && want > 0, got);
            check(`${name} search "${word}": the address keeps it, the box keeps the word and the cursor`, new URL(page.url()).searchParams.get('q') === word && await box.inputValue() === word && await box.evaluate((b) => document.activeElement === b), page.url());
            if (word === terms[0][0]) await same(page, `${name} search`);
            await box.fill(''); await page.waitForTimeout(450); await calm(page);
            check(`${name}: an empty search brings all back`, await total(page) === all, await total(page));
        }
        if (terms.length) {
            did(screen, 'search');
            await box.fill('zzzz-nobody'); await page.waitForTimeout(450); await calm(page);
            check(`${name}: nothing found says so`, (await rows(page)).length === 0 && await page.locator('main .tbl tbody td').first().innerText() !== '' && !page.failed.length, page.failed.join());
            await page.screenshot({ path: `${OUT}/none-${path.replaceAll('/', '')}-${lang}.png` });
            await open(page, path);
        }
        // the filter buttons with a count: the list has that many
        const chips = page.locator('main .chips .chip:visible');
        for (let i = 0; i < await chips.count(); i++) {
            const chip = chips.nth(i), word = (await chip.innerText()).replace(/\s+/g, ' ');
            if (!await page.locator('main .toolbar').count()) break;
            await act(page, `${name} filter "${word}"`, chip, (c) => c.click());
            check(`${name} filter "${word}": is marked`, /\bon\b/.test(await chip.getAttribute('class')));
            const n = await chip.locator('.n').count() ? Number((await chip.locator('.n').innerText()).replaceAll(',', '')) : null;
            if (n !== null) check(`${name} filter "${word}": shows as many as it says`, await total(page) === n, await total(page));
            if (i === 1) await same(page, `${name} filter "${word}"`);
        }
        await open(page, path);
        const fields = page.locator('main .toolbar select, main .toolbar input[type=date]');
        for (let i = 0; i < await fields.count(); i++) {
            const field = fields.nth(i), pick = await field.evaluate((f) => (f.tagName === 'SELECT' ? f.options[1]?.value : null));
            await act(page, `${name} field ${i + 1}`, field, (f) => (pick !== null ? f.selectOption(pick) : f.fill(new Date().toISOString().slice(0, 10))));
            check(`${name} field ${i + 1}: is in the address`, new URL(page.url()).search !== '', page.url());
        }
        if (await fields.count()) await same(page, `${name} fields`);
        did(screen, 'filter');
        // the next page and back
        await open(page, path);
        const count = await total(page), first = await rows(page), pager = page.locator('main .pager a');
        check(`${name}: has a second page to try`, await pager.count() === 1, `${count} rows`);
        if (await pager.count()) {
            await act(page, `${name} next page`, pager.last(), (p) => p.click(), { moves: true });
            check(`${name} next page: starts at the top of the list`, await atTop(page), await listTop(page));
            const second = await rows(page);
            check(`${name} next page: other rows, same count`, second.length > 0 && !second.some((r) => first.includes(r) && !path.includes('a')) && second.join() !== first.join() && await total(page) === count, second.length);
            check(`${name} next page: is in the address`, new URL(page.url()).searchParams.get('page') === '2', page.url());
            await same(page, `${name} next page`);
            await page.locator('main .pager a').first().click(); await calm(page);
            check(`${name} previous page: the first rows again`, (await rows(page)).map(head).join() === first.map(head).join());
            did(screen, 'pager');
        }
        await page.context().close();
    }
    if (lang === 'en') return;
    // from a found row to its page and back: the search is still there
    const page = await as(OWNER['lists-ar'], { lang: 'ar' });
    await open(page, '/patients');
    await page.fill('main .sch input', 'Sharkawy'); await page.waitForTimeout(450); await calm(page);
    await page.locator('main .tbl tbody tr').nth(8).click(); await page.waitForURL(/patients\/\d+/); await calm(page);
    await page.goBack(); await page.waitForURL(/q=Sharkawy/); await calm(page);
    check('back from a patient: the search is still there', await page.inputValue('main .sch input') === 'Sharkawy' && (await rows(page)).every((r) => !/Fouad|فؤاد/.test(r)));
    await open(page, '/reports');
    await act(page, 'reports centre search', page.locator('main .sch input'), (b) => b.fill('ميزان'), { wait: 100 });
    check('reports centre search: finds the trial balance', await page.locator('[data-report]').count() === 1, await page.locator('[data-report]').count());
    await page.fill('main .sch input', 'zzzz'); check('reports centre: nothing found says so', await page.locator('[data-none]').count() === 1);
    did('Reports/Index', 'search');
    await page.context().close();
};

// ── 2. periods, months, tabs kept in the address ──────────────────────
const button = (page, text) => page.getByRole('button', { name: text, exact: true }).first();
const periods = async () => {
    const page = await as(OWNER.periods, { lang: 'en' });
    // [screen, address, name, what to press, what the address must hold after]
    const steps = [
        ['Dashboards/Owner', '/dashboard', 'year to date', '[data-period-btn=ytd]', /period=ytd/], ['Dashboards/Owner', '/dashboard?period=ytd', 'this month', '[data-period-btn=month]', /period=month/],
        ['Aging/Index', '/aging', 'insurers', '[data-test=ag-tab-insurers]', /tab=insurers/], ['Aging/Index', '/aging', 'suppliers', '[data-test=ag-tab-suppliers]', /tab=suppliers/],
        ['Tax/Index', '/tax', 'withholding', '[data-test=tx-tab-wht]', /tab=wht/], ['Tax/Index', '/tax', 'month before', '[data-test=tx-prev]', /month=\d{4}-\d\d/], ['Tax/Index', '/tax', 'month after', '[data-test=tx-next]', /month=\d{4}-\d\d/],
        ['MonthEnd/Index', '/month-end', 'year before', '[data-test=me-prev]', /year=\d{4}/], ['MonthEnd/Index', '/month-end', 'year after', '[data-test=me-next]', /year=\d{4}/], ['MonthEnd/Index', '/month-end', 'March', '[data-test=me-month-3]', /month=\d{4}-03/],
        ...['month', 'last_month', 'quarter', 'year', 'last_year'].map((k) => ['Statements/Index', '/statements', k, `[data-test=st-preset-${k}]`, /from=.*to=/]), ...['bs', 'cf', 'pl'].map((k) => ['Statements/Index', '/statements', `tab ${k}`, `[data-test=st-tab-${k}]`, new RegExp(`tab=${k}`)]),
        ...['month', 'last_month', 'quarter', 'year', 'last_year'].map((k) => ['Reports/Analysis', '/reports/revenue', k, `[data-preset=${k}]`, /from=.*to=/]), ['Reports/Analysis', '/reports/revenue?from=2026-03-01&to=2026-04-30', 'another report', '[data-tab=cash]', /cash\?.*from=2026-03-01&to=2026-04-30/],
        ['Appointments/Index', '/appointments', 'week', '.seg button:nth-child(2)', /view=week/], ['Appointments/Index', '/appointments', 'next day', '.datenav .ib:last-of-type', /date=/], ['Appointments/Index', '/appointments', 'day before', '.datenav .ib:first-of-type', /date=/],
        ['Attendance/Index', '/attendance', 'month before', '[data-act=prev]', /month=/], ['Attendance/Index', '/attendance', 'month after', '[data-act=next]', /month=/],
        ['Claims/Index', '/claims', 'ageing', '.tabs button:nth-child(2)', /tab=aging/], ['Packages/Index', '/packages', 'catalogue', '.tabs button:nth-child(2)', /tab=catalog/],
    ];
    for (const [screen, path, name, sel, want] of steps) {
        await open(page, path);
        const before = await main(page), el = page.locator(`main ${sel}`).first();
        if (!await el.count()) { check(`${path} ${name}: is there`, false, sel); continue; }
        await act(page, `${path} ${name}`, el, (b) => b.click());
        check(`${path} ${name}: is in the address`, want.test(decodeURIComponent(page.url())), page.url());
        if (!/^(this month|pl|month|tab pl|quarter)$/.test(name)) check(`${path} ${name}: the page changed`, await main(page) !== before);
        await same(page, `${path} ${name}`);
        did(screen, 'filter'); if (/tabs button/.test(sel)) did(screen, 'tabs');
    }
    // fields with an Apply button, or that apply at once
    for (const [screen, path, from, to, apply] of [['Auditor/Journal', '/auditor/journal', '[data-test=au-from]', '[data-test=au-to]', 'button[type=submit]'], ['Auditor/Ledger', '/auditor/ledger', '[data-test=au-from]', '[data-test=au-to]', 'button[type=submit]'], ['Auditor/Statement', '/auditor/ledger/1010', '[data-test=au-from]', '[data-test=au-to]', 'button[type=submit]'],
        ['Auditor/Trial', '/auditor/trial', null, '[data-test=au-as-of]', 'button[type=submit]'], ['Statements/Index', '/statements', '[data-test=st-from]', '[data-test=st-to]', '[data-test=st-apply]'], ['Reports/Analysis', '/reports/revenue', '[name=from]', '[name=to]', null]]) {
        await open(page, path);
        if (from) await page.locator(`main ${from}`).fill('2026-11-01');
        await calm(page);
        if (apply) { await page.locator(`main ${to}`).fill('2026-11-30'); await act(page, `${path} November`, page.locator(`main ${apply}`).first(), (b) => b.click()); }
        else await act(page, `${path} November`, page.locator(`main ${to}`), (b) => b.fill('2026-11-30'));
        check(`${path} November: is in the address`, /2026-11-30/.test(page.url()) && (!from || /2026-11-01/.test(page.url())), page.url());
        await same(page, `${path} November`);
        if (from) { const back = [await page.locator(`main ${from}`).inputValue(), await page.locator(`main ${to}`).inputValue()]; check(`${path} November: the fields show it`, back.join() === '2026-11-01,2026-11-30', back.join()); }
        did(screen, 'filter');
    }
    // the journal: search, kind, next page
    await open(page, '/auditor/journal');
    await page.fill('[data-test=au-q]', 'JE-LIST-1'); await act(page, 'journal search', page.locator('main button[type=submit]'), (b) => b.click());
    const from = await page.inputValue('[data-test=au-from]'), want = has('journal_entries', ['number'], 'JE-LIST-1', `date >= '${from}'`);
    check('journal search: finds the entries', await total(page) === want && want > 0, `${await total(page)} of ${want}`);
    await open(page, `/auditor/journal?from=2026-01-01`);
    const first = await rows(page);
    await act(page, 'journal next page', page.locator('main .pager a').last(), (b) => b.click(), { moves: true });
    check('journal next page: starts at the top of the list', await atTop(page), await listTop(page));
    check('journal next page: other rows', (await rows(page)).join() !== first.join() && /from=2026-01-01/.test(page.url()), page.url());
    did('Auditor/Journal', 'search'); did('Auditor/Journal', 'pager');
    // issuing statements starts from the period on the screen
    await open(page, '/statements?from=2026-11-01&to=2026-11-30&tab=pl');
    await page.click('[data-test=st-issue]'); await page.waitForURL(/issue/); await calm(page);
    const dates = await page.locator('main input[type=date]').evaluateAll((f) => f.map((x) => x.value));
    check('issuing statements keeps the period that was on the screen', dates.join() === '2026-11-01,2026-11-30', dates.join());
    await page.context().close();
};

// ── 3. tabs that stay on the page ─────────────────────────────────────
const tabs = async () => {
    const page = await as(OWNER.tabs, { lang: 'ar' });
    for (const [screen, path] of [['Patients/Show', `/patients/${ids.patient}`], ['Visits/Show', `/visits/${ids.visit}`], ['Doctors/Index', '/doctors'], ['Assets/Index', '/assets'], ['Attendance/Index', '/attendance'], ['Settings/Index', '/settings']]) {
        await open(page, path);
        const all = page.locator('main .tabs button'), seen = [];
        for (let i = 0; i < await all.count(); i++) {
            const name = `${path} tab "${(await all.nth(i).innerText()).trim()}"`;
            await act(page, name, all.nth(i), (b) => b.click());
            check(`${name}: is marked`, /\bon\b/.test(await all.nth(i).getAttribute('class')));
            seen.push(await main(page));
        }
        check(`${path}: every tab shows something else`, seen.length > 1 && new Set(seen).size === seen.length, seen.length);
        await page.reload(); await page.waitForLoadState('networkidle');
        check(`${path}: a reload stays on the tab`, await main(page) === seen.at(-1), `opened "${await page.locator('main .tabs button.on').innerText()}"`);
        did(screen, 'tabs');
    }
    await open(page, '/bills'); await act(page, 'suppliers tab', page.locator('[data-test=px-tab-suppliers]'), (b) => b.click());
    check('suppliers tab: lists the suppliers', await page.locator('[data-test=px-supplier]').count() === num('select count(*) from suppliers'));
    await page.context().close();
};

// ── 4. Excel: the file against the screen ─────────────────────────────
/** Sheets of a real .xlsx file, read without the app's own reader: [{ name, rtl, rows }] */
const xlsx = (path) => JSON.parse(execFileSync('python3', ['-I', '-c', `
import sys, zipfile, json, re
from xml.etree import ElementTree as E
z = zipfile.ZipFile(sys.argv[1]); n = {'m': 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'}
shared = [''.join(t.text or '' for t in s.iter('{%s}t' % n['m'])) for s in E.fromstring(z.read('xl/sharedStrings.xml')).findall('m:si', n)] if 'xl/sharedStrings.xml' in z.namelist() else []
names = [s.get('name') for s in E.fromstring(z.read('xl/workbook.xml')).find('m:sheets', n)]
out = []
for i, name in enumerate(names):
    x = E.fromstring(z.read('xl/worksheets/sheet%d.xml' % (i + 1))); rows = []
    for r in x.iter('{%s}row' % n['m']):
        row = []
        for c in r.findall('m:c', n):
            v = c.find('m:v', n); k = c.get('t'); s = ''.join(t.text or '' for t in c.iter('{%s}t' % n['m']))
            row.append(s if k == 'inlineStr' else shared[int(v.text)] if k == 's' else None if v is None else float(v.text) if k in (None, 'n') else v.text)
        rows.append(row)
    out.append({'name': name, 'rtl': any(v.get('rightToLeft') == '1' for v in x.iter('{%s}sheetView' % n['m'])), 'rows': rows})
print(json.dumps(out))`, path]).toString());
const download = async (page, el, name) => {
    const [d] = await Promise.all([page.waitForEvent('download', { timeout: 20000 }), el.click()]);
    const path = `${OUT}/files/${name}-${d.suggestedFilename()}`;
    await d.saveAs(path);
    return path;
};
const amounts = (s) => [...s.replaceAll('−', '-').matchAll(/-?\d[\d,]*(?:\.\d+)?/g)].map((m) => Number(m[0].replaceAll(',', '')));
/** The rows on the screen: what names them, and the amounts in their number columns. */
const drawn = (page, sel = 'main .tbl tbody tr') => page.locator(sel).evaluateAll((r) => r.filter((x) => x.cells.length > 1).map((x) => ({ key: (x.querySelector('a, b, .b') ?? x.cells[0]).innerText.trim().split('\n')[0], text: x.innerText, nums: [...x.cells].filter((c) => c.classList.contains('num')).map((c) => c.innerText.split('\n')[0]) })));

const excel = async (lang) => {
    {
        const page = await as(OWNER[`excel-${lang}`], { lang });
        const list = [['Expenses/Index', '/expenses'], ['Expenses/Index', '/expenses?q=LIST-e-03'], ['Bills/Index', '/bills'], ['Bills/Index', '/bills?q=LIST-s-03'], ['Money/Index', '/money'], ['Money/Index', '/money?q=LIST-m-03'], ['Auditor/Journal', '/auditor/journal'], ['Auditor/Ledger', '/auditor/ledger'], ['Auditor/Statement', '/auditor/ledger/1010'], ['Auditor/Trial', '/auditor/trial'], ['Auditor/Chart', '/auditor/chart'],
            ...['patients', 'insurers', 'suppliers'].map((k) => ['Aging/Index', `/aging?tab=${k}`])];
        for (const [screen, path] of list) {
            const name = `${path} ${lang} Excel`;
            await open(page, path);
            const y = await page.evaluate(() => { window.scrollTo({ top: 60, behavior: 'instant' }); return window.scrollY; });
            const [sheet] = xlsx(await download(page, page.locator('[data-test=export-excel]'), `list-${lang}`));
            check(`${name}: the page stays as it was`, await page.evaluate(() => window.scrollY) === y && new URL(page.url()).pathname + new URL(page.url()).search === path, page.url());
            check(`${name}: right to left in Arabic only`, sheet.rtl === (lang === 'ar'));
            const on = (await drawn(page)).filter((r) => r.key && !/^(الإجمالي|Total|رصيد (أول|آخر) الفترة|Opening|Closing|Balance at)/.test(r.key));
            const lost = on.filter((r) => { const want = r.nums.flatMap(amounts); return !sheet.rows.some((f) => f.some((c) => typeof c === 'string' && c.includes(r.key)) && want.every((n) => f.some((c) => typeof c === 'number' && Math.abs(c - n) < 0.006))); });
            check(`${name}: every row of the screen is in it with the same amounts`, on.length > 0 && lost.length === 0, lost.slice(0, 3).map((r) => `${r.key} ${r.nums}`).join(' | ') || 'no rows on the screen');
            const start = sheet.rows.findIndex((r, i) => i > 1 && r.length === 0) + 2, inFile = sheet.rows.slice(start).length;
            const want = await page.locator('main .pager').count() ? await total(page) : on.length;
            const extra = /ledger\/|trial|aging/.test(path) ? 1 : 0;   // the opening balance, or the totals, are a row of the file
            check(`${name}: as many rows as the list has`, Math.abs(inFile - extra - want) === 0, `${inFile} in the file, ${want} on the screen`);
            const words = sheet.rows.flat().filter((c) => typeof c === 'string');
            const raw = words.filter((c) => /^[a-z]+(_[a-z0-9]+)*$/.test(c) || /^[a-z]{2}_/.test(c));
            check(`${name}: no code word where a word belongs`, raw.length === 0, [...new Set(raw)].join(', '));
            if (lang === 'ar') { const plain = sheet.rows.slice(0, start).flat().filter((c) => typeof c === 'string' && /[A-Za-z]/.test(c)); check(`${name}: title and headings are Arabic`, plain.length === 0, plain.join(', ')); }
            did(screen, 'excel');
        }
        for (const k of ['revenue', 'visits', 'patients', 'doctors', 'insurance', 'lab', 'cash', 'people']) {
            const name = `/reports/${k} ${lang} Excel`;
            await open(page, `/reports/${k}?from=2026-01-01&to=${new Date().toLocaleDateString('en-CA')}`);
            const sheets = xlsx(await download(page, page.locator('[data-act=excel]'), `report-${lang}`)), all = sheets.flatMap((s) => s.rows);
            check(`${name}: right to left in Arabic only`, sheets.every((s) => s.rtl === (lang === 'ar')));
            const tiles = await page.locator('[data-kpi]').evaluateAll((t) => t.map((x) => ({ key: x.querySelector('.l').innerText.trim(), nums: [x.querySelector('.v').innerText] })));
            const lines = (await drawn(page, 'main [data-block=table] tbody tr')).map((r) => ({ ...r, key: r.text.split('\t')[0].trim() }));
            const lost = [...tiles, ...lines].filter((r) => { const want = r.nums.flatMap(amounts); return !all.some((f) => f.some((c) => typeof c === 'string' && c.trim() === r.key) && want.every((n) => f.some((c) => typeof c === 'number' && Math.abs(Math.abs(c) - Math.abs(n)) < 0.051))); });
            check(`${name}: figures and tables are the same as on the screen`, tiles.length > 0 && lost.length === 0, lost.slice(0, 4).map((r) => `${r.key}: ${r.nums}`).join(' | '));
            const charts = await page.locator('main [data-block]:not([data-block=kpis]):not([data-block=table])').evaluateAll((c) => c.map((x) => x.dataset.key));
            const raw = [...new Set(all.flat().filter((c) => typeof c === 'string' && /^[a-z]+(_[a-z0-9]+)+$/.test(c)))];
            check(`${name}: no code word where a word belongs`, raw.length === 0, raw.join(', '));
            if (charts.length) console.log(`      (${name}: charts that are not in the file: ${charts.join(', ')})`);
            did('Reports/Analysis', 'excel');
        }
        await page.context().close();
    }
};

// ── 5. printing ───────────────────────────────────────────────────────
const print = async (lang) => {
    const PAPERS = [['Invoices/Show', 'invoice'], ['Invoices/Show', 'invoice-insured'], ['Payments/Receipt', 'receipt'], ['CreditNotes/Show', 'credit-note'], ['Doctors/Statement', 'commission'], ['Investigations/Report', 'test-report'], ['Payroll/Slips', 'payslips'], ['Statements/Pack', 'statement-pack'], ['Visits/Show', 'visit'],
        ['Reports/Analysis', 'report-revenue'], ['Aging/Index', 'aging-patients'], ['Auditor/Trial', 'trial'], ['Auditor/Journal', 'journal'], ['Auditor/Ledger', 'ledger'], ['Auditor/Chart', 'chart'], ['Auditor/Statement', 'ledger-account'], ['Expenses/Index', 'expenses'], ['Bills/Index', 'bills'], ['Money/Index', 'money']];
    {
        const page = await as(OWNER[`print-${lang}`], { lang });
        await page.addInitScript(() => { window.printed = 0; window.print = () => { window.printed++; }; });
        await page.route('**/prescription/printed', (r) => r.fulfill({ json: {} }));
        for (const [screen, key] of PAPERS) {
            const p = PAGES.find((x) => x.name === key), name = `${key} ${lang} print`;
            await open(page, p.path);
            if (key === 'visit') {
                await page.locator('main .tabs button').nth(2).click();
                const b = page.locator('main .btn', { hasText: lang === 'ar' ? /طباعة|معاينة/ : /print|preview/i }).first();
                if (await b.count()) { await b.click(); await page.waitForTimeout(300); }
                await page.locator('.mdl .mf .btn').last().click();
            } else await page.locator('main button', { hasText: /طباعة|PDF|Print/i }).first().click();
            await page.waitForFunction(() => window.printed, null, { timeout: 15000 }).catch(() => {});   // a list is loaded whole first
            check(`${name}: opens the printer window once`, await page.evaluate(() => window.printed) === 1, await page.evaluate(() => window.printed));
            await page.setViewportSize({ width: 794, height: 1123 }); await page.emulateMedia({ media: 'print' }); await page.waitForTimeout(150);
            const bars = await page.evaluate(() => [...document.querySelectorAll('.side, .top, .bnav, .ph .acts, button, .btn, .toolbar, .pager a')].filter((e) => e.checkVisibility() && e.getBoundingClientRect().width).map((e) => `${e.className} ${e.innerText.trim().slice(0, 20)}`));
            check(`${name}: no menus or buttons on the paper`, bars.length === 0, [...new Set(bars)].slice(0, 6).join(' | '));
            const bad = await layout(page, lang);
            check(`${name}: nothing cut on the paper`, bad.length === 0, bad.join(' | '));
            const wide = await page.locator('.tw:visible').evaluateAll((t) => t.filter((x) => x.scrollWidth - x.clientWidth > 2).map((x) => x.scrollWidth - x.clientWidth));
            check(`${name}: the table fits the paper`, wide.length === 0, `${wide}px wider`);
            const paper = await page.locator('.paper:visible').evaluateAll((e) => e.map((x) => Math.round(x.getBoundingClientRect().width)));
            check(`${name}: uses the width of the paper`, paper.every((w) => w > 794 * 0.7), `${paper[0]}px of 794`);
            if (await page.locator('.pager').count()) check(`${name}: prints the whole list, not one page of it`, (await rows(page)).length === await total(page), `${(await rows(page)).length} of ${await total(page)}`);
            await page.screenshot({ path: `${OUT}/print-${key}-${lang}.png`, fullPage: true });
            writeFileSync(`${OUT}/files/print-${key}-${lang}.pdf`, await page.pdf({ format: 'A4', printBackground: true }));
            await page.emulateMedia({ media: 'screen' }); await page.setViewportSize(SIZES.d);
            did(screen, 'print');
        }
        await page.context().close();
    }
};

// ── 6. downloads ──────────────────────────────────────────────────────
const downloads = async () => {
    const page = await as(OWNER.downloads, { lang: 'ar' }), head = (f) => readFileSync(f).subarray(0, 4).toString('latin1');
    for (const type of ['patients', 'services', 'opening']) {
        await open(page, `/imports/${type}`);
        const [sheet] = xlsx(await download(page, page.locator('[data-act=template]'), 'template'));
        check(`template ${type}: has headings`, sheet.rows[0]?.length > 1, JSON.stringify(sheet.rows[0]));
    }
    const papers = [[`/patients/${ids.patient}?tab=doc`, `main a[href*="/documents/"]`], [`/employees/${ids.employee}`, `main a[href*="/documents/"]`], [`/investigations/${ids.open}`, 'main a[href*="/files/"]'], ['/expenses?status=posted', 'main a[href$="/receipt"]'], [`/bills/${ids.paperbill}`, 'main a[href$="/receipt"]'], [`/auditor/closing/adjustments/${ids.adjustment}`, 'main a[href*="/files/"]']];
    for (const [path, sel] of papers) {
        await open(page, path);
        const link = page.locator(sel).first();
        if (!await link.count()) { check(`${path}: has its paper to download`, false, 'no link'); continue; }
        check(`${path}: its paper opens`, head(await download(page, link, 'paper')) === '%PDF');
    }
    await open(page, '/tax');
    const tax = xlsx(await download(page, page.locator('[data-test=tx-export]'), 'tax')), all = tax.flatMap((s) => s.rows);
    for (const k of ['taxable', 'exempt', 'charged', 'output', 'input', 'net', 'result']) {
        const n = amounts(await page.locator(`[data-test=tx-${k}]`).innerText())[0];
        check(`tax Excel: ${k} is ${n}, as on the screen`, all.some((r) => r.some((c) => typeof c === 'number' && Math.abs(Math.abs(c) - Math.abs(n)) < 0.006)), JSON.stringify(all.slice(0, 12)));
    }
    await open(page, `/statements/issued/${ids.issue}`);
    const pack = xlsx(await download(page, page.locator('main a[href*="/excel"]').first(), 'pack')), cells = pack.flatMap((s) => s.rows.flat()).filter((c) => typeof c === 'number');
    const shown = (await page.locator('main .num').allInnerTexts()).flatMap(amounts), lost = [...new Set(shown)].filter((n) => !cells.some((c) => Math.abs(Math.abs(c) - Math.abs(n)) < 0.006));
    check('statement pack Excel: every amount of the screen is in it', shown.length > 5 && lost.length === 0, lost.slice(0, 8).join(', '));
    // the clinic's data
    await open(page, '/data-export');
    const groups = await page.locator('[data-group]').evaluateAll((g) => g.map((x) => [x.dataset.key, Number(x.querySelector('[data-count]').innerText.replaceAll(',', ''))]));
    for (const c of await page.locator('[data-group] input').all()) await c.check();
    check('data export: medical records wait for the tick', await page.locator('[data-act=download]').count() === 0);
    await page.check('[data-confirm]');
    const zip = await download(page, page.locator('[data-act=download]'), 'data');
    const inZip = JSON.parse(execFileSync('python3', ['-I', '-c', "import sys, zipfile, csv, io, json; z = zipfile.ZipFile(sys.argv[1]); print(json.dumps({n: len(list(csv.reader(io.StringIO(z.read(n).decode('utf-8-sig'))))) - 1 for n in z.namelist() if n.endswith('.csv')}))", zip]).toString());
    check('data export: as many rows as the screen says', Object.values(inZip).reduce((a, b) => a + b, 0) === groups.reduce((a, [, n]) => a + n, 0), `${JSON.stringify(inZip)} / ${JSON.stringify(groups)}`);
    check('data export: all patients are in it', inZip['people/patients.csv'] === num('select count(*) from patients'), JSON.stringify(inZip));
    for (const [who, path] of [['owner', '/audit-log'], ['super_admin', '/platform/activity']]) {
        const p = await as(who === 'owner' ? OWNER.downloads : PEOPLE[who], { lang: 'ar' });
        await open(p, path);
        const count = await total(p), file = await download(p, p.locator('main .ph a.btn').first(), 'log');
        const lines = Number(execFileSync('python3', ['-I', '-c', "import sys, csv; print(len(list(csv.reader(open(sys.argv[1], encoding='utf-8-sig')))) - 1)", file]).toString());
        check(`${path} file: as many lines as the list`, Math.abs(lines - count) <= 1, `${lines} in the file, ${count} on the screen`);   // the download itself may write a line
        await p.context().close();
    }
    await page.context().close();
};

// ── 7. the keyboard ───────────────────────────────────────────────────
// icon: the calendar button inside a date box, which the browser marks by itself
const focused = (page) => page.evaluate(() => {
    const e = document.activeElement, s = getComputedStyle(e), b = e.getBoundingClientRect();
    return { icon: e.type === 'date' && !e.matches(':focus'), what: `${e.tagName} ${e.innerText?.trim().slice(0, 25) || e.name || e.getAttribute('aria-label') || e.placeholder || ''}`, body: e === document.body, window: !!e.closest('.mdl'), mark: (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) || s.boxShadow !== 'none', shown: b.width > 0 && b.right > 0 && b.left < innerWidth, look: s.outline + s.boxShadow + s.borderColor + s.backgroundColor };
});
const keyboard = async () => {
    const page = await as(OWNER.keyboard, { lang: 'ar' });
    for (const path of ['/patients', '/invoices', '/appointments', '/settings', '/expenses']) {
        await open(page, path);
        const none = [], lost = [];
        for (let i = 0; i < 70; i++) { await page.keyboard.press('Tab'); await page.waitForTimeout(8); const f = await focused(page); if (f.body) break; if (!f.mark && !f.icon) none.push(f.what); if (!f.shown) lost.push(f.what); }
        check(`${path}: the keyboard mark is seen on every stop`, none.length === 0, [...new Set(none)].slice(0, 6).join(' | '));
        check(`${path}: the keyboard never stops outside the screen`, lost.length === 0, [...new Set(lost)].slice(0, 6).join(' | '));
    }
    await page.setViewportSize(SIZES.m); await open(page, '/patients');
    const hidden = [];
    for (let i = 0; i < 12; i++) { await page.keyboard.press('Tab'); const f = await focused(page); if (!f.shown) hidden.push(f.what); }
    check('phone: the closed menu is skipped by the keyboard', hidden.length === 0, `${hidden.length} stops in the closed menu`);
    await page.setViewportSize(SIZES.d);
    // rows that open a page by a click: the keyboard gets there too
    for (const path of ['/patients', '/invoices', '/employees', '/claims', '/packages', '/assets', '/lab', '/bills', '/auditor/journal', '/auditor/ledger']) {
        await open(page, path);
        const row = page.locator('main .tbl tbody tr').first();
        check(`${path}: a row can be opened from the keyboard`, await row.count() > 0 && await row.evaluate((r) => r.tabIndex >= 0 || !!r.querySelector('a[href], button')));
    }
    // windows: Enter opens, the cursor goes in, Tab stays in, Esc closes, the cursor comes back
    for (const [path, open1] of [['/invoices', 'main .ph .btn'], ['/appointments', 'main .ph .btn:not(.line)'], ['/expenses', '[data-test=px-new]'], ['/claims', 'main .ph .btn']]) {
        await open(page, path);
        await page.locator(open1).first().focus(); await page.keyboard.press('Enter'); await page.waitForTimeout(300);
        check(`${path} window: Enter opens it`, await page.locator('.mdl').count() === 1);
        check(`${path} window: the cursor goes into it`, (await focused(page)).window, (await focused(page)).what);
        let out = null;
        for (let i = 0; i < 30 && !out; i++) { await page.keyboard.press('Tab'); const f = await focused(page); if (!f.window && !f.body) out = f.what; }
        check(`${path} window: Tab stays in it`, out === null, out);
        await page.keyboard.press('Escape'); await page.waitForTimeout(200);
        check(`${path} window: Esc closes it`, await page.locator('.mdl').count() === 0);
        if (!await page.locator('.mdl').count()) await page.locator(open1).first().click();
        const role = await page.locator('.mdl').count() ? await page.locator('.mdl').first().evaluate((m) => !!m.closest('[role=dialog]') || m.getAttribute('role') === 'dialog') : null;
        if (role !== null) check(`${path} window: is announced as a window`, role);
    }
    // the names of fields and buttons, on every screen
    const seen = new Map();
    for (const p of PAGES.filter((x) => x.who.includes('owner'))) { await open(page, p.path); for (const b of await nameless(page)) seen.set(b, [...(seen.get(b) ?? []), p.name]); const off = await columnsOff(page); check(`${p.name}: numbers stand under their headings`, off.length === 0, off.slice(0, 5).join(' | ')); }
    const kinds = {}; for (const [b, where] of seen) (kinds[b.split(':')[0]] ??= []).push(...where.map((w) => `${w} ${b.split(':').slice(1).join(':').trim()}`));
    for (const k of ['button or link without a name', 'picture without alt', 'field not tied to its label']) check(`all screens: no ${k}`, !kinds[k], `${kinds[k]?.length} times on ${new Set(kinds[k]?.map((x) => x.split(' ')[0])).size} screens, like ${kinds[k]?.slice(0, 6).join(' | ')}`);
    await page.context().close();
};

// ── 8. dark colours ───────────────────────────────────────────────────
const dark = async () => {
    const page = await as(OWNER.dark, { lang: 'ar' });
    await page.locator('.top .ib:has(svg)').last().click(); await calm(page);
    check('dark: the button turns it on and a reload keeps it', await page.getAttribute('html', 'data-theme') === 'dark' && await page.reload().then(() => page.getAttribute('html', 'data-theme')) === 'dark');
    for (const p of PAGES.filter((x) => x.who.includes('owner'))) {
        await open(page, p.path);
        const bad = await contrast(page);
        check(`dark ${p.name}: every text can be read`, bad.length === 0, bad.slice(0, 8).join(' | '));
        await page.screenshot({ path: `${OUT}/dark-${p.name}.png`, fullPage: true });
    }
    await open(page, '/patients'); await page.locator('.top .ib:has(svg)').last().click(); await calm(page);
    check('dark: and off again', await page.getAttribute('html', 'data-theme') === 'light');
    for (const p of PAGES.filter((x) => x.who.includes('owner'))) { await open(page, p.path); const bad = await contrast(page); check(`light ${p.name}: every text can be read`, bad.length === 0, bad.slice(0, 8).join(' | ')); }
    await page.context().close();
};

// ── 9. the installed app, and what stays on the device ────────────────
const device = async () => {
    const page = await as(PEOPLE.receptionist, { lang: 'ar' });
    const m = await (await page.request.get('/manifest.webmanifest')).json();
    check('app file: name, start, colours and a full screen', m.name && m.start_url?.startsWith('/') && m.display === 'standalone' && m.theme_color && m.background_color, JSON.stringify(m));
    for (const i of m.icons) { const r = await page.request.get(i.src); check(`app icon ${i.sizes} ${i.purpose}: is there`, r.status() === 200 && r.headers()['content-type'] === i.type, r.status()); }
    check('app icons: 192, 512 and one that can be masked', ['192x192', '512x512'].every((s) => m.icons.some((i) => i.sizes === s)) && m.icons.some((i) => i.purpose === 'maskable'));
    await open(page, `/patients/${ids.patient}`);
    const name = db(`select name, phone from patients where id = ${ids.patient}`)[0];
    check('service worker: is on', await page.evaluate(() => navigator.serviceWorker.ready.then((r) => !!r.active)));
    await page.reload(); await calm(page);
    const kept = () => page.evaluate(async () => {
        const cached = []; for (const k of await caches.keys()) for (const r of await (await caches.open(k)).keys()) cached.push(new URL(r.url).pathname);
        return { cached, local: JSON.stringify(localStorage), session: JSON.stringify(sessionStorage), bases: (await indexedDB.databases()).map((d) => d.name), state: JSON.stringify(history.state) };
    });
    const during = await kept();
    check('device: only pictures, fonts and program files are stored', during.cached.length > 0 && during.cached.every((u) => /^\/(build|images)\//.test(u) || /favicon|manifest/.test(u)), during.cached.filter((u) => !/^\/(build|images)\//.test(u)).join(', '));
    check('device: no patient in the storage of the browser', ![during.local, during.session].some((s) => s.includes(name.name) || s.includes(name.phone)), during.local + during.session);
    await page.locator('.top .user').click(); await page.locator('.pop .it').last().click(); await page.waitForURL(/login/); await calm(page);
    const after = await kept();
    check('signed out: no patient in the storage of the browser', ![after.local, after.session, after.state].some((s) => s?.includes(name.name) || s?.includes(name.phone)));
    await page.goBack(); await calm(page); await page.waitForTimeout(500);
    const seen = await page.locator('body').innerText();
    await page.screenshot({ path: `${OUT}/signed-out-back.png` });
    check('signed out: the Back button does not show the patient again', !seen.includes(name.name) && !seen.includes(name.phone), `${page.url()} shows ${seen.replace(/\s+/g, ' ').slice(0, 160)}`);
    await page.goto('/patients'); check('signed out: the address of the patients asks to sign in', /login/.test(page.url()), page.url());
    await page.context().close();
    // the sign-in page: language and direction without a reload, the choice kept after signing in
    const g = await guest(); await open(g, '/login');
    await g.locator('.lang button').last().click(); await calm(g);
    check('sign-in page: Arabic turns right to left at once', await g.getAttribute('html', 'dir') === 'rtl' && await g.getAttribute('html', 'lang') === 'ar', await g.getAttribute('html', 'dir'));
    await g.screenshot({ path: `${OUT}/login-switched-to-arabic.png` });
    await g.keyboard.press('Tab'); check('sign-in page: the keyboard mark is seen', (await focused(g)).mark, (await focused(g)).what);
    await g.context().close();
    // a phone has a way to change the language
    const phone = await as(PEOPLE.receptionist, { lang: 'en', size: 'm' });
    await open(phone, '/patients');
    let way = await phone.getByRole('button', { name: 'عربي' }).isVisible().catch(() => false);
    if (!way) { await phone.locator('.top .user').click(); way = await phone.locator('.pop').getByText('عربي').count() > 0; await phone.screenshot({ path: `${OUT}/phone-user-menu.png` }); await phone.keyboard.press('Escape'); }
    if (!way) { await phone.locator('.menu-btn').click(); await phone.waitForTimeout(400); way = await phone.locator('.side').getByText('عربي').count() > 0; await phone.screenshot({ path: `${OUT}/phone-menu.png` }); }
    check('phone: the language can be changed', way);
    await phone.context().close();
    // the name of the screen in the top bar
    const o = await as(OWNER.device, { lang: 'en' });
    for (const [path, want] of [['/patients', 'Patients'], ['/patients?q=a', 'Patients'], [`/patients/${ids.patient}`, 'Patients'], ['/invoices?status=draft', 'Invoices'], [`/invoices/${ids.invoice}`, 'Invoices'], ['/statements?tab=pl', 'Profit & loss']]) {
        await open(o, path); const said = (await o.locator('.crumb b').innerText()).trim();
        check(`top bar on ${path} says ${want}`, said === want, said);
    }
    // the branch button of the top bar and the number of branches in the menu, on every screen
    await open(o, '/patients');
    const menu = await o.locator('.side .org').innerText().catch(() => ''), lost = [], wrong = [];
    for (const p of PAGES.filter((x) => x.who.includes('owner'))) {
        await open(o, p.path);
        if (!await o.locator('.top').getByText(/All branches/).count()) lost.push(p.name);
        if (await o.locator('.side .org').innerText().catch(() => '') !== menu) wrong.push(p.name);
    }
    check('every screen: the branch button is in the top bar', lost.length === 0, lost.join(', '));
    check(`every screen: the menu says "${menu.split('\n').at(-1)}"`, wrong.length === 0, wrong.join(', '));
    await o.context().close();
};

// ── 10. a search typed in Arabic digits ───────────────────────────────
const digits = async () => {
    const ar = (s) => s.replace(/\d/g, (d) => '٠١٢٣٤٥٦٧٨٩'[d]);
    const page = await as(OWNER.digits, { lang: 'ar' });
    const { phone, code } = db("select phone, code from patients where code = 'Lp007'")[0], { number } = db("select number from invoices where number like 'LIST-i-007'")[0], n = db("select name_ar from patients where code = 'Lp012'")[0].name_ar;
    for (const [path, what, word] of [['/patients', 'whole phone', phone], ['/patients', 'last 4 of the phone', phone.slice(-4)], ['/patients', 'patient number', code], ['/patients', 'number in the name', n], ['/invoices', 'invoice number', number], ['/invoices', 'patient number', code], ['/expenses', 'expense number', 'LIST-e-007'], ['/bills', 'bill number', 'LIST-s-007'], ['/lab', 'patient number', code], ['/employees', 'employee number', 'Le007'], ['/services', 'service number', 'Ls007']]) {
        const count = async (w) => { await open(page, `${path}?q=${encodeURIComponent(w)}`); return total(page); };
        const latin = await count(word), arabic = await count(ar(word));
        check(`${path}: ${what} "${ar(word)}" finds the same as "${word}"`, latin > 0 && arabic === latin, `${latin} with 0-9, ${arabic} with ٠-٩`);
    }
    for (const url of ['/appointments/patients', '/billing/patients', '/lab/patients']) for (const [what, word] of [['whole phone', phone], ['patient number', code]]) {
        const count = async (w) => (await (await page.request.get(`${url}?q=${encodeURIComponent(w)}`)).json()).patients.length;
        const latin = await count(word), arabic = await count(ar(word));
        check(`${url} (choosing a patient): ${what} "${ar(word)}" finds the same as "${word}"`, latin > 0 && arabic === latin, `${latin} with 0-9, ${arabic} with ٠-٩`);
    }
    await page.context().close();
};

const run = { lists, periods, tabs, excel, print, downloads, keyboard, dark, device, digits };
const todo = NAMES.filter((n) => !PARTS || PARTS.includes(n.split('-')[0]));
await Promise.all([1, 2].map(async () => { for (let n; (n = todo.shift());) { const [name, lang] = n.split('-'); await run[name](lang).catch((e) => check(`${n}: finished`, false, e.stack.slice(0, 600))); } }));
if (!PARTS) { const left = there().filter((x) => !tried.has(x)); check('every search, filter, pager, tab, Excel and print of the screens was tried', left.length === 0, left.join(', ')); }
await finish();

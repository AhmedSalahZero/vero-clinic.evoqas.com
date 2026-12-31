// Decision B-1 as people meet it: a patient of Heliopolis walks into Maadi, pays, takes a session, and Heliopolis uses the money.
import { as, check, finish, openShift, shot, text } from './kit.mjs';

const ids = JSON.parse(process.env.JOURNEY_IDS);
const DESK = 'reception@veroclinics.test', CASHIER = 'cashier@veroclinics.test', MANAGER = 'branch-all@veroclinics.test', THERE = 'branch-helio@veroclinics.test', OWNER = 'owner@veroclinics.test', LAB = 'lab@veroclinics.test', DOCTOR = 'doctor@veroclinics.test';
const menu = async (page, href) => { await page.locator(`.side a[href$="${href}"], aside a[href$="${href}"], nav a[href$="${href}"]`).first().click(); await page.waitForURL((u) => u.pathname === href); await page.waitForLoadState('networkidle'); };
const count = (page, sel) => page.locator(sel).count();

// ── 1. the front desk of Maadi finds the patient, sees what is left, takes the money ─────────────
let p = await as(DESK);
await menu(p, '/patients');
check('desk: the list is of Maadi', !(await text(p)).includes('هاني فوزي'));
await p.fill('.sch input', 'هاني');
await p.waitForSelector('text=هاني فوزي');
check('desk: the search names the branch', (await p.locator('[data-elsewhere]').allInnerTexts()).includes('مصر الجديدة'));
await shot(p, '01-search-ar-d');
await p.click('text=هاني فوزي');
await p.waitForURL(/patients\/\d+/);
await shot(p, '02-file-ar-d');
await p.goto(`/patients/${ids.patient}?tab=bill`);
let due = await p.locator('[data-due]').allInnerTexts();
check('desk: 200 left on the first invoice, a dash on the cancelled one', due.some((d) => d.startsWith('200')) && due.includes('—'), due.join(' | '));
check('desk: the invoice of Heliopolis has no link', (await count(p, 'a[href^="/invoices/"]')) === 0);
await openShift(p);
await shot(p, '03-shift-ar-d', { full: false });
const advance = async (page, amount, reference, twice = false) => {
    await page.goto(`/patients/${ids.patient}?tab=bill`);
    await page.getByRole('button', { name: 'استلام دفعة مقدمة' }).click();
    await page.locator('.mdl input[type=number]').first().fill(String(amount));
    await page.locator('.mdl input:not([type=number])').last().fill(reference);
    const go = page.locator('.mdl button[type=submit]');
    twice ? await go.dblclick() : await go.click();
    await page.waitForSelector('.mdl', { state: 'detached' });
    await page.waitForLoadState('networkidle');
};
await advance(p, 200, 'INV-HELIO-1', true);
check('desk: a double click takes the money once', (await count(p, '[data-credit-sources] .row')) === 1 && /200/.test(await text(p, '[data-credit-sources]')), await text(p));
await shot(p, '04-credit-ar-d');
await p.reload();
check('desk: still there after a reload', (await count(p, '[data-credit-sources] .row')) === 1);

// ── 2. the package: refused with a clear message, until Heliopolis uses the money ─────────────────
const session = async (page) => {
    await page.goto(`/patients/${ids.patient}?tab=bill`);
    await page.click('a[href^="/packages/"]');
    await page.waitForURL(/packages\/\d+/);
    if (!(await count(page, '.btn.green'))) return page;
    await page.click('.btn.green');
    await Promise.all([page.waitForResponse((r) => /packages\/\d+$/.test(r.url()) && r.request().method() === 'GET'), page.locator('.mdl button[type=submit]').click()]);
    await page.waitForTimeout(300);
};
await session(p);
let said = await text(p);
check('desk: the session is refused, and the message says who has to act', said.includes('ويجب أن يخصمه فرع الباقة'), said);
await shot(p, '05-package-ar-d', { full: false });
check('desk: the package says which branch it is of', said.includes('باقة من مصر الجديدة'), said);
const buttons = async (page) => (await page.locator('main button').allInnerTexts()).join('|');
check('desk: no cancel button on it', !(await buttons(p)).includes('إلغاء الباقة'));

const c = await as(CASHIER);   // the cashier the owner gave the patients screen to
await openShift(c);
await advance(c, 900, 'INV-HELIO-PK');
check('cashier: the medical record stays closed', !(await text(c)).includes('Back pain'));
await shot(c, '06-cashier-credit-ar-d');

const h = await as(THERE);
await menu(h, '/invoices');
const badge = await h.locator('[data-patient-credit]').allInnerTexts();
check('Heliopolis: the list says the patient has 1,100', badge.length === 2 && badge.every((b) => b.includes('1,100')), badge.join('|'));
await shot(h, '07-invoices-ar-d');
const use = async (number, amount, also = null) => {
    await h.goto(`/invoices?q=${number}`);
    await h.click(`a:has-text("${number}")`);
    await h.waitForURL(/invoices\/\d+/);
    await h.waitForLoadState('networkidle');
    await h.locator('.btn.green').first().click();
    await h.waitForSelector('.mdl');
    check(`Heliopolis: ${number} shows what the money was paid for`, (await text(h, '.mdl [data-credit-sources]')).includes(number), await text(h, '.mdl'));
    await also?.();
    await shot(h, `08-use-${number}-ar-d`, { full: false });
    const n = h.locator('.mdl input[type=number]');
    await n.nth(0).fill(''); await n.last().fill(String(amount));
    await h.locator('.mdl button[type=submit]').click();
    await h.waitForSelector('.mdl', { state: 'detached' });
};
await openShift(h);
await use('INV-HELIO-PK', 900);   // the newer money first: what is left is of the older bill
await use('INV-HELIO-1', 200, async () => {
    const moves = await h.locator('.mdl [data-credit-sources] .row').allInnerTexts();
    check('Heliopolis: the credit left is seen to be of INV-HELIO-1, and the 900 as used', moves.length === 3 && /INV-HELIO-PK[\s\S]*-900/.test(moves[0]) && /INV-HELIO-1[\s\S]*200/.test(moves[2]), moves.join(' | '));
});
await h.goto('/invoices');
check('Heliopolis: nothing left to use', (await count(h, '[data-patient-credit]')) === 0);
await session(p);
said = await text(p);
check('desk: now the fourth session is recorded', said.includes('4 / 6'), said.slice(0, 400));
await shot(p, '09-session-ar-d');

// ── 3. the manager of Maadi: lists, typed addresses, the visit to read ───────────────────────────
const m = await as(MANAGER, { lang: 'en' });
const LISTS = ['/dashboard', '/invoices', '/bills', '/expenses', '/assets', '/assets?tab=financing', '/employees', '/attendance', '/claims', '/claims?tab=aging', '/doctors', '/packages', '/cashier', '/appointments', '/queue', '/lab', '/reports/doctors', '/reports/revenue'];
for (const url of LISTS) {
    await m.goto(url);
    await m.waitForLoadState('networkidle');
    const seen = await text(m);
    const leak = ['Patient of Heliopolis', 'Employee of Heliopolis', 'Device Heliopolis', 'Rent Heliopolis', 'Bank Heliopolis', 'Desk of Heliopolis', 'Cashier of Heliopolis'].filter((x) => seen.includes(x));
    check(`manager ${url}: nothing of Heliopolis`, leak.length === 0 && m.failed.length === 0, [...leak, ...m.failed].join(', '));
    m.failed.length = 0;
    await shot(m, `10-list${url.replace(/[^a-z]+/g, '-')}-en-d`);
}
for (const [kind, path] of [['Invoice', 'invoices'], ['SupplierBill', 'bills'], ['FixedAsset', 'assets'], ['Employee', 'employees'], ['Claim', 'claims'], ['Payment', 'payments'], ['CommissionStatement', 'commissions'], ['CreditNote', 'credit-notes']]) {
    const r = await m.goto(`/${path}/${ids.helio[kind]}`);
    check(`manager: /${path}/${ids.helio[kind]} typed by hand is not found`, r.status() === 404, String(r.status()));
}
m.failed.length = 0;
await m.goto(`/visits/${ids.visit}`);
await m.waitForLoadState('networkidle');
check('manager: the visit of Heliopolis says read only', (await text(m, '[data-other-branch]')).includes('Heliopolis'));
check('manager: no field to write in', (await m.locator('main textarea:enabled, main input:enabled, main select:enabled').count()) === 0);
await shot(m, '11-visit-en-d');
await m.goto(`/investigations/${ids.test}`);
check('manager: the test of Heliopolis has no button to write', (await count(m, '[data-act=start], [data-act=save], [data-act=release], [data-act=remove]')) === 0);
check('manager: the test names its branch and asks for a new request', /Heliopolis[\s\S]*new request/.test(await text(m, '[data-other-branch]')) && (await count(m, '[data-not-charged]')) === 0);
await shot(m, '12-test-en-d');

// booking: the doctor of Heliopolis is there for the appointment, not for a new one
await m.goto('/appointments');
await m.waitForLoadState('networkidle');
await m.getByRole('button', { name: 'Book again' }).or(m.getByRole('button', { name: /rebook/i })).first().click();
let docs = await m.locator('.mdl select').first().locator('option').allInnerTexts();
check('manager: booking again offers doctors of Maadi only', docs.length > 1 && !docs.some((d) => d.includes('Heliopolis')), docs.join('|'));
check('manager: no branch to choose', !(await text(m, '.mdl')).includes('Branch'));
check('manager: the doctor of Heliopolis is not replaced by another one', (await m.locator('.mdl select').first().inputValue()) === '' && (await m.locator('.mdl button[type=submit]').isDisabled()));
await shot(m, '13-rebook-en-d', { full: false });
await m.goto('/appointments');
await m.locator('.ap', { hasText: '15:00' }).first().click();
await m.locator('.mdl .mf .btn').last().click();
await m.waitForLoadState('networkidle');
docs = await m.locator('.mdl select').first().locator('option:checked').allInnerTexts();
check('manager: moving it keeps its doctor', docs[0]?.includes('Heliopolis'), docs.join('|'));
let next = new Date(Date.now() + 864e5); while ([5, 6].includes(next.getDay())) next = new Date(+next + 864e5);       // the doctor is off on Friday and Saturday
const tomorrow = next.toLocaleDateString('en-CA');
await m.locator('.mdl input[type=date]').fill(tomorrow);
await m.locator('.mdl input[type=time]').fill('15:20');
await m.waitForTimeout(600);
await shot(m, '14-move-en-d', { full: false });
await m.locator('.mdl button[type=submit]').click();
await m.waitForSelector('.mdl', { state: 'detached', timeout: 5000 }).catch(() => {});
await m.goto(`/appointments?date=${tomorrow}`);
await m.waitForLoadState('networkidle');
const moved = await text(m);
check('manager: moved to 15:20 tomorrow', moved.includes('15:20'), (await count(m, '.mdl')) ? await text(m, '.mdl') : 'not on the page');

// ── 4. the asset form, the lab technician, a doctor, the owner ───────────────────────────────────
await m.goto('/assets/create');
let opts = await m.locator('select[name=branch_id] option').allInnerTexts();
check('manager: a new asset is of Maadi', opts.length === 1 && opts[0] === 'Maadi', opts.join('|'));
await shot(m, '15-asset-form-en-d');
const lab = await as(LAB);
const r = await lab.goto(`/investigations/${ids.test}`);
check('lab: a test of Heliopolis is refused without the clinical record', r.status() === 403, String(r.status()));
const d = await as(DOCTOR);
await d.goto(`/visits/${ids.visit}`);
check('doctor: reads the visit of Heliopolis', (await count(d, '[data-other-branch]')) === 1 && (await d.locator('main textarea').first().inputValue()).includes('Back pain'));
await shot(d, '16-visit-doctor-ar-d');
const o = await as(OWNER);
await o.goto('/employees');
check('owner: sees both branches', (await text(o)).includes('Employee of Heliopolis') && (await text(o)).includes('Employee of Maadi'));
await o.goto('/assets');
check('owner: still has the depreciation tab', (await count(o, '[data-tab=depreciation]')) === 1);
await o.goto(`/patients/${ids.patient}?tab=bill`);
check('owner: the file is as it was, with links', (await count(o, 'a[href^="/invoices/"]')) >= 2 && (await count(o, '[data-due], [data-elsewhere]')) === 0);
await shot(o, '17-owner-file-ar-d');
await o.goto('/appointments');
await o.locator('.ph .btn').last().click();
check('owner: chooses the branch when booking', (await text(o, '.mdl')).includes('الفرع'));

// with Maadi picked at the top, a patient who waits for the doctor of Heliopolis keeps that doctor
await o.evaluate((id) => window.axios.post('/branch', { branch_id: id }), ids.maadi_id);
await o.goto(`/appointments?date=${new Date(Date.now() + 2 * 864e5).toLocaleDateString('en-CA')}`);   // a day he has no booking in Maadi, so he is not on the page
await o.waitForLoadState('networkidle');
const asked = o.waitForRequest((q) => q.url().includes('/appointments/availability'), { timeout: 5000 }).catch(() => null);
await o.locator('.listrow', { hasText: 'Patient of Heliopolis' }).getByRole('button', { name: 'عرض' }).first().click();
const about = new URL((await asked)?.url() ?? 'http://none').searchParams.get('doctor_id');
const shown = await o.locator('.mdl select').evaluateAll((all) => all.map((x) => x.selectedOptions[0]?.textContent.trim()));
check('owner: the window names that doctor and starts from his branch', shown.some((x) => x?.includes('Doctor of Heliopolis')) && shown.includes('مصر الجديدة') && !shown.includes('المعادي'), shown.join(' | '));
check('owner: offering a slot asks about the doctor the patient waits for', about === String(ids.helio.User), `${about} and not ${ids.helio.User}`);
await shot(o, '17-owner-offer-ar-d', { full: false });
await o.evaluate(() => window.axios.post('/branch', { branch_id: 0 }));

// ── after a move: the doctor, the cashier, the asset ─────────────────────────────────────────────
const mv = await as('doctor-moved@veroclinics.test');
await menu(mv, '/queue');
check('moved doctor: the patient waiting in Heliopolis is on his queue', (await text(mv)).includes('نادية سمير'));
check('moved doctor: both say the branch, and only the booking of Maadi has a check-in button', (await count(mv, '[data-elsewhere]')) === 2 && (await mv.locator('.listrow', { hasText: '16:00' }).locator('.btn').count()) === 0 && (await mv.locator('.listrow', { hasText: '16:30' }).locator('.btn').count()) === 1);
await shot(mv, '18-moved-queue-ar-d');
await menu(mv, '/appointments');
check('moved doctor: his booking of Heliopolis is on his calendar', (await text(mv)).includes('16:00 نادية سمير'), await text(mv));
await mv.locator('.ap', { hasText: '16:00' }).click();
check('moved doctor: the booking says its branch and offers no check-in here', (await text(mv, '.mdl')).includes('مصر الجديدة') && !(await text(mv, '.mdl')).includes('تسجيل الوصول'), await text(mv, '.mdl'));
await shot(mv, '18-moved-booking-ar-d', { full: false });
await shot(mv, '18-moved-calendar-ar-d');
await mv.goto(`/visits/${ids.done}`);
check('moved doctor: the finished visit is read only', (await count(mv, '[data-other-branch]')) === 1 && !(await text(mv, 'main')).includes('إعادة فتح') && (await mv.locator('main textarea:enabled').count()) === 0);
await shot(mv, '18-moved-visit-ar-d');
const till = await as('cashier-moved@veroclinics.test');
check('moved cashier: reminded of the shift left open', (await count(till, 'main a[href="/cashier"]')) > 0);
await shot(till, '18-moved-cashier-ar-d');
for (const [lang, word] of [['ar', 'مصر الجديدة'], ['en', 'Heliopolis']]) {
    const q = await as(lang === 'ar' ? DESK : MANAGER, { lang });   // two people, because the same press again within seconds is stopped
    await q.goto('/queue');
    await q.locator('.ph .btn').last().click();
    await q.locator('.mdl input').first().fill('Nadia');
    await q.locator('.mdl').getByText(lang === 'ar' ? 'نادية سمير' : 'Nadia Samir').first().click();
    if (!(await q.locator('.mdl select').first().inputValue())) await q.locator('.mdl select').first().selectOption({ index: 1 });
    await q.locator('.mdl button[type=submit]').click();
    await q.waitForSelector(`.mdl >> text=${word}`, { timeout: 5000 }).catch(() => {});
    check(`desk: refused with the name of the branch (${lang})`, (await text(q, '.mdl')).includes(word), await text(q, '.mdl'));
    await shot(q, `18-queue-refused-${lang}-d`, { full: false });
    await q.context().close();
}
// her booking of Maadi: refused from the queue and from the calendar (two people, because a repeated press is stopped for a few seconds)
const pressed = async (q, button, name) => {
    await button.click();
    await q.waitForSelector('#toast.on', { timeout: 5000 }).catch(() => {});
    check(`${name}: a refused booking names the branch`, /مصر الجديدة|Heliopolis/.test(await text(q, '#toast')), await text(q, '#toast'));
    await q.waitForTimeout(400);   // the message slides in
    await shot(q, `18-booking-refused-${name}`, { full: false });
};
const dk = await as(DESK);
await dk.goto('/queue');
await pressed(dk, dk.locator('.listrow', { hasText: '16:30' }).locator('.btn'), 'queue-ar-d');
await m.goto('/appointments');
await m.locator('.ap', { hasText: '16:30' }).click();
await pressed(m, m.locator('.mdl button', { hasText: 'Check in' }), 'calendar-en-d');

await m.goto(`/assets/${ids.bed}`);
check('manager: an asset Heliopolis paid for cannot be removed', (await count(m, '[data-card=remove]')) === 0);
await shot(m, '18-moved-asset-en-d');
await m.goto(`/assets/${ids.own}`);
check('manager: one of Maadi can', (await count(m, '[data-card=remove]')) === 1);

// ── 5. the changed screens on a phone and in the other language ──────────────────────────────────
// the language is saved on the person, so one language at a time for each, both sizes together
const manager = async (lang, size) => {
    const q = await as(MANAGER, { lang, size });
    for (const [name, url] of [['search', '/patients?q=Hany'], ['file', `/patients/${ids.patient}`], ['timeline', `/patients/${ids.patient}?tab=tl`], ['bill', `/patients/${ids.patient}?tab=bill`], ['visit', `/visits/${ids.visit}`], ['test', `/investigations/${ids.test}`], ['aging', '/claims?tab=aging'], ['assets', '/assets'], ['asset-form', '/assets/create'], ['calendar', '/appointments']]) {
        await q.goto(url);
        await shot(q, `20-${name}-${lang}-${size}`);
    }
    await q.goto(`/patients/${ids.patient}?tab=bill`);
    await q.click('a[href^="/packages/"]');
    await q.waitForURL(/packages/);
    await shot(q, `20-package-${lang}-${size}`);
    await q.context().close();
};
const invoices = async (lang, size) => {
    const q = await as(THERE, { lang, size });
    await q.goto('/invoices');
    await shot(q, `21-invoices-${lang}-${size}`);
    await q.context().close();
};
await Promise.all([
    (async () => { for (const lang of ['ar', 'en']) await Promise.all([manager(lang, 'm'), manager(lang, 'd')]); })(),
    (async () => { await invoices('ar', 'm'); await Promise.all([invoices('en', 'm'), invoices('en', 'd')]); })(),
]);
await finish();

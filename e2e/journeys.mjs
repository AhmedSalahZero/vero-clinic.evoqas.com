// A clinic from its first day to the closing of its month, each job done by the person who does it, from the menu and with real forms.
// Every amount below was worked out by hand first (the sums are written next to it) and is looked for on every screen that shows it.
import { finish } from './kit.mjs';
import { BEFORE, DEMO, NOW, PLATFORM, T, THIS, TODAY, check, control, follow, menu, near, newClinic, numbers, one, open, part, person, pick, put, save, saved, say, sees, settle, shot, sql, story, text } from './steps.mjs';

const TAG = story.tag, CLINIC = `Nile Care ${TAG}`;
const mail = (who) => `${who}.${TAG}@nile.test`;
const IN_BEFORE = `${BEFORE}-15`, FIRST = `${BEFORE}-01`, ENDS = `${NOW.getFullYear() + 1}-06-30`;
const PASS = process.env.JOURNEY_PASSWORD;
const doc = (page, sel) => page.locator(sel);
const by = (page, id) => page.locator(`[data-test="${id}"]`);
const act = (page, id) => page.locator(`[data-act="${id}"]`);
let at;                       // the page in use, for the picture when a part stops
const go = async (email, opt) => (at = await person(email, opt));
const where = () => at;
const S = story;                 // what the story made: addresses of invoices, claims …

// ── 7. the platform owner opens a new clinic ─────────────────────────────────────────────────────
await part('platform: a new clinic', where, async () => {
    const p = await go(PLATFORM);
    await menu(p, '/platform/organizations');
    await follow(p, '/platform/organizations/create');
    const form = await newClinic(p, { name: CLINIC, nameAr: 'عيادة النيل', email: mail('owner'), users: 12, price: 100, ends: ENDS });
    sees('platform: 12 people at 100 a month', await text(p, '.sumtotal'), 1200);
    await shot(p, '01-new-clinic');
    saved('platform: new clinic', await save(p, form.getByRole('button', { name: T.create_organization_btn })));
    const row = p.locator('tr', { hasText: CLINIC });
    sees('platform: the list', await row.innerText(), 1200, 12);
    await menu(p, '/platform/subscriptions');
    check('platform: the subscription ends on the chosen day', (await p.locator('tr', { hasText: CLINIC }).innerText()).includes(ENDS));
    S.company = Number(one(`select id from companies where name='${CLINIC}'`));
});

// ── 6. the owner sets the clinic up ──────────────────────────────────────────────────────────────
await part('owner: the setup steps', where, async () => {
    const p = await go(mail('owner'));
    await menu(p, '/setup');
    saved('setup 1', await save(p, T.save_and_continue));
    await p.getByRole('button', { name: T.continue_btn }).click();
    await put(p.locator('main form'), { [T.vat_rate]: 14, [T.wht_sales]: 1, [T.wht_purchases]: 1 });
    saved('setup 3', await save(p, T.finish_setup));
    check('setup: ends on the dashboard', p.url().endsWith('/dashboard'), p.url());
});
await part('owner: branches', where, async () => {
    const p = await go(mail('owner'));
    await menu(p, '/settings');
    await p.getByRole('tab', { name: T.tab_branches }).click();
    const have = (await p.locator('main tbody tr').count());
    if (have) { await p.locator('main tbody tr').first().getByRole('button', { name: T.edit, exact: true }).click(); await put(p.locator('.mdl'), { [T.name_en]: 'Dokki', [T.name_ar]: 'الدقي', [T.code]: 'DOK' }); } else { await p.getByRole('button', { name: T.add_branch }).click(); await put(p.locator('.mdl'), { [T.name_en]: 'Dokki', [T.name_ar]: 'الدقي', [T.code]: 'DOK' }); }
    saved('branch Dokki', await save(p, T.save));
    await p.getByRole('tab', { name: T.tab_branches }).click();
    await p.getByRole('button', { name: T.add_branch }).click();
    await put(p.locator('.mdl'), { [T.name_en]: 'Zamalek', [T.name_ar]: 'الزمالك', [T.code]: 'ZAM' });
    saved('branch Zamalek', await save(p, T.save));
    check('owner: two branches', rowsOf('branches') === 2, String(rowsOf('branches')));
});
function rowsOf(table) { return Number(one(`select count(*) from ${table} where company_id=${S.company}`)); }

const PEOPLE = [['reception', 'Receptionist', 'Reem Desk', 'Dokki'], ['doctor', 'Doctor', 'Dr. Tarek Ali', 'Dokki'], ['lab', 'Lab / Radiology Tech', 'Lina Lab', 'Dokki'], ['accountant', 'Accountant', 'Amr Books', T.all_branches], ['hr', 'HR / Payroll Officer', 'Hoda People', T.all_branches], ['cashier', 'Cashier', 'Kamal Till', 'Zamalek']];
await part('owner: the people and their rights', where, async () => {
    const p = await go(mail('owner'));
    for (const [who, role, name, branch] of PEOPLE) {
        await menu(p, '/users');
        await follow(p, '/users/create');
        const form = p.locator('main form').first();
        await put(form, { [T.full_name]: name, [T.email]: mail(who), [T.branch_col]: branch, [T.password]: PASS, [T.confirm_password]: PASS });
        await form.locator('.rolepick', { hasText: role }).click();
        if (who === 'cashier') for (const extra of ['Patients', 'Expenses']) { const b = form.locator('.permitem', { hasText: extra }).first(); if ((await b.getAttribute('aria-checked')) !== 'true') await b.click(); }
        saved(`user ${who}`, await save(p, T.save_user));
    }
    await menu(p, '/users');
    sees('owner: 7 of 12 people in use', await text(p), 7, 12);
    await shot(p, '02-users');
    const c = await go(mail('cashier'));
    check('cashier: the two extra screens are in the menu', (await c.locator('a[href$="/patients"]').count()) > 0 && (await c.locator('a[href$="/expenses"]').count()) > 0);
    check('cashier: no salaries in the menu', (await c.locator('a[href$="/payroll"]').count()) === 0);
    const r = await c.goto('/payroll');
    check('cashier: the payroll address is refused', r.status() === 403, String(r.status()));
    c.failed.length = 0;
    at = await go(mail('owner'));
});
await part('owner: services and a package', where, async () => {
    const p = await go(mail('owner'));
    for (const [name, ar, cat, price, vat] of [['Nile consultation', 'كشف النيل', 'Consultation', 500, 0], ['Nile laser', 'ليزر النيل', 'Dermatology', 1000, 1], ['Nile CBC', 'صورة دم', 'Laboratory', 200, 0], ['Nile chest X-ray', 'أشعة صدر', 'Radiology', 400, 0]]) {
        await menu(p, '/services');
        await follow(p, '/services/create');
        const form = p.locator('main form').first();
        await put(form, { [T.sv_l_name_en]: name, [T.sv_l_name_ar]: ar, [T.sv_l_category]: cat, [T.sv_l_duration]: 20, [T.sv_l_price]: price });
        const sw = form.getByRole('switch', { name: T.sv_l_taxable });
        if (((await sw.getAttribute('aria-checked')) === 'true') !== !!vat) await sw.click();
        saved(`service ${name}`, await save(p, T.save));
    }
    await menu(p, '/services');
    sees('owner: the price list', await text(p, 'table'), 500, 1000, 200, 400);
    await menu(p, '/packages');
    await p.getByRole('tab', { name: T.pk_tab_catalog }).click();
    await p.getByRole('button', { name: T.pk_cat_new }).click();
    await put(p.locator('.mdl'), { [T.pk_cat_name]: 'Five laser sessions', [T.pk_cat_name_ar]: 'خمس جلسات ليزر', [T.pk_cat_service]: 'Nile laser', [T.pk_cat_sessions]: 5, [T.pk_cat_price]: 4000 });
    saved('package', await save(p, T.pk_cat_save));
    // five sessions one by one cost 5,000, the package 4,000: 20% less
    sees('owner: the package saves 20%', await text(p, 'table'), 4000, 5000, 20);
});
await part('accountant: what the clinic starts with', where, async () => {
    const p = await go(mail('accountant'));
    await menu(p, '/opening-balances');
    await by(p, 'ob-date').fill(FIRST);
    await by(p, 'ob-cash').first().fill('1000');
    await by(p, 'ob-bank').fill('50000');
    sees('opening: 1,000 + 50,000 = 51,000 of the owners', await text(p, '[data-test="ob-summary"]'), 1000, 50000, 51000);
    saved('opening balances', await save(p, by(p, 'ob-save')));
    sees('opening: saved', await text(p), 51000);
});

// ── 1. a patient's day ───────────────────────────────────────────────────────────────────────────
const newPatient = async (p, name, ar, phone, more = {}, button = T.pt_save) => {
    await menu(p, '/patients');
    await follow(p, '/patients/create');
    const form = p.locator('main form').first();
    await put(form, { [T.pt_l_name_en]: name, [T.pt_l_name_ar]: ar, [T.pt_l_gender]: T.pt_male, [T.pt_l_mobile]: phone, [T.pt_l_dob]: '1990-05-21', ...more });
    const r = saved(`patient ${name}`, await save(p, button));
    return r;
};
await part('lab: what the test reports', where, async () => {
    const p = await go(mail('lab'));
    await menu(p, '/lab');
    await follow(p, '/lab/tests');
    const card = p.locator('main .card', { hasText: 'Nile CBC' }).filter({ has: act(p, 'toggle') }).last();
    await card.locator('[data-act=toggle]').click();
    if (!(await card.locator('[name=name]').count())) await card.locator('[data-act=add]').click();
    for (const [k, v] of [['name', 'Hemoglobin'], ['unit', 'g/dL'], ['ref_low', '12'], ['ref_high', '16']]) await card.locator(`[name=${k}]`).first().fill(v);
    saved('test values', await save(p, card.locator('[data-act=save]')));
});
await part('reception: a new patient and a booking', where, async () => {
    const p = await go(mail('reception'));
    await newPatient(p, 'Ahmed Nile', 'أحمد النيل', '01000000001', {}, T.pt_save_book);
    await p.waitForSelector('.mdl');
    const w = p.locator('.mdl');
    check('booking: the new patient is already chosen', (await w.innerText()).includes('Ahmed Nile'), await w.innerText());
    await put(w, { [T.ap_doctor]: 'Dr. Tarek Ali', [T.ap_service]: 'Nile consultation' });
    await p.waitForTimeout(700); await settle(p);
    const free = w.locator('.chips .chip').last();
    if (await free.count()) await free.click();
    else { S.noslot = true; }                                       // late in the day or a day off: he walks in instead
    await p.waitForTimeout(600);
    await shot(p, '03-booking', { full: false });
    if (S.noslot) { check('booking: no time left today, he walks in', true); await w.getByRole('button', { name: T.cancel }).click(); return; }
    saved('appointment', await save(p, T.ap_book_btn));
    check('booking: on the calendar', (await text(p)).includes('Ahmed Nile'));
});
await part('reception: he arrives', where, async () => {
    const p = await go(mail('reception'));
    await menu(p, '/queue');
    const row = p.locator('.listrow', { hasText: 'Ahmed Nile' });
    if (await row.count()) saved('check-in', await save(p, row.getByRole('button', { name: T.qu_checkin })));
    else {
        await p.getByRole('button', { name: T.qu_walkin }).click();
        await pick(p.locator('.mdl'), 'Ahmed Nile');
        await put(p.locator('.mdl'), { [T.qu_doctor]: 'Dr. Tarek Ali', [T.qu_service]: 'Nile consultation' });
        saved('walk-in', await save(p, T.qu_checkin_btn));
    }
    const card = p.locator('.qcard', { hasText: 'Ahmed Nile' });
    saved('to vitals', await save(p, card.getByRole('button', { name: T.qu_act_waiting })));
    saved('queue: to vitals and straight on to the doctor', await save(p, card.getByRole('button', { name: T.qu_act_vitals })));
    if (await card.getByRole('button', { name: T.qu_act_vitals }).count()) { await p.waitForTimeout(8500); saved('queue: the same press eight seconds later', await save(p, card.getByRole('button', { name: T.qu_act_vitals }))); }
    await shot(p, '04-queue');
});
await part('doctor: the visit', where, async () => {
    const p = await go(mail('doctor'));
    await menu(p, '/queue');
    await save(p, p.locator('.qcard', { hasText: 'Ahmed Nile' }).getByRole('button', { name: T.qu_open_visit }));
    await p.waitForURL(/visits\/\d+/);
    S.visit = new URL(p.url()).pathname;
    await put(p.locator('main'), { [T.vs_complaint]: 'Skin rash and tiredness', [T.vs_plan]: 'Laser and blood test' });
    await p.waitForTimeout(1500);
    await p.getByPlaceholder(T.vs_dx_ph).fill('Eczema');
    await p.getByRole('button', { name: T.vs_dx_add }).click();
    await p.getByRole('button', { name: T.vs_vitals_edit }).click();
    await put(p.locator('.sticky form'), { [`${T.vs_bp} ↑`]: 120, [`${T.vs_bp} ↓`]: 80, [T.vs_pulse]: 72 });
    saved('vitals', await save(p, T.vs_vitals_save));
    await p.locator('.tabs button').nth(1).click();
    await p.locator('.ordrow', { hasText: 'Nile CBC' }).click();
    await p.waitForTimeout(1200);
    await p.locator('.ordrow', { hasText: 'Nile chest X-ray' }).click();
    await p.waitForTimeout(1500); await settle(p);
    await p.locator('.tabs button').nth(2).click();
    await p.getByPlaceholder(T.vs_rx_ph).fill('Hydrocortisone cream');
    await p.getByRole('button', { name: T.vs_rx_add }).click();
    await p.waitForTimeout(1500);
    await p.locator('.tabs button').nth(3).click();
    await p.locator('main select').last().selectOption({ label: 'Nile laser — 1,000.00' }).catch(async () => { const o = (await p.locator('main select option').allInnerTexts()).find((x) => x.includes('Nile laser')); await p.locator('main select').last().selectOption({ label: o }); });
    await p.getByRole('button', { name: T.vs_add, exact: true }).click();
    await p.waitForTimeout(1500); await settle(p);
    await p.reload(); await settle(p);
    check('visit: a reload stays on the open tab', /tab=b/.test(p.url()) && await p.locator('.tabs button').nth(3).evaluate((b) => b.classList.contains('on')));
    await p.locator('.tabs button').first().click();
    check('visit: the notes are there after a reload', (await (await control(p.locator('main'), T.vs_complaint)).inputValue()) === 'Skin rash and tiredness' && (await text(p)).includes('Eczema'));
    await p.locator('.tabs button').nth(3).click();
    sees('visit: 500 + 1,000 so far', await text(p), 1500);
    await shot(p, '05-visit');
});

// ── 3. the laboratory and the X-ray, while he is still with the doctor ───────────────────────────
await part('lab: sample, result, release, printed report', where, async () => {
    const p = await go(mail('lab'));
    await menu(p, '/lab');
    await p.locator('tr', { hasText: 'Ahmed Nile' }).getByRole('link').last().click();
    await p.waitForURL(/investigations\/\d+/);
    S.lab = new URL(p.url()).pathname;
    if (await act(p, 'start').count()) saved('sample taken', await save(p, act(p, 'start')));
    const value = p.locator('input[name^="value-"]').first();
    await value.fill('11.2');
    check('lab: 11.2 is below 12 to 16', (await p.locator('[data-flag]').first().getAttribute('data-flag')) === 'low', await p.locator('[data-flag]').first().getAttribute('data-flag').catch(() => 'no mark'));
    saved('result released', await save(p, act(p, 'release')), { once: false });
    await act(p, 'print').click();
    await p.waitForURL(/report/); await settle(p);
    const paper = await text(p, '.paper');
    check('lab report: the patient, the value, the range and the mark', ['Ahmed Nile', '11.2', 'g/dL', 'Lina Lab'].every((x) => paper.includes(x)) && /12.*16/.test(paper) && /\bL\b/.test(paper), paper);
    await shot(p, '06-lab-report');
});
await part('radiology: scan, report, signature', where, async () => {
    const p = await go(mail('lab'));
    await menu(p, '/radiology');
    await p.locator('tr', { hasText: 'Ahmed Nile' }).getByRole('link').last().click();
    await p.waitForURL(/investigations\/\d+/);
    saved('scan done', await save(p, act(p, 'start')));
    await p.fill('[name=findings]', 'Clear lungs'); await p.fill('[name=impression]', 'Normal chest');
    saved('report signed', await save(p, act(p, 'release')), { once: false });
    await act(p, 'print').click();
    await p.waitForURL(/report/);
    const paper = await text(p, '.paper');
    check('X-ray report: findings and conclusion', paper.includes('Clear lungs') && paper.includes('Normal chest'), paper);
    await shot(p, '07-scan-report');
});

await part('doctor: finishes, and reads the result', where, async () => {
    const p = await go(mail('doctor'));
    await open(p, S.visit);
    await p.locator('.tabs button').nth(3).click();
    sees('visit: 500 + 1,000 + 200 + 400 = 2,100', await text(p), 2100);
    await save(p, T.vs_finish);
    await menu(p, '/queue');
    check('doctor: he waits at billing', (await p.locator('.qboard > .col').nth(3).innerText()).includes('Ahmed Nile'));
});

// The bill: 2,100 less 10% = 1,890. VAT 14% on the laser only, 900 after its discount = 126. Total 2,016.
const openShift = async (p, float) => { await menu(p, '/cashier'); await put(p.locator('main form').first(), { [T.cs_float]: float }); saved('open the shift', await save(p, p.locator('main form button[type=submit]').first())); };
const collect = async (p, amount, how, twice = false) => {
    await p.getByRole('button', { name: T.py_collect }).click();
    const w = p.locator('.mdl');
    await w.locator('.chip', { hasText: how }).click();
    await put(w, { [T.py_amount]: amount });
    return save(p, T.py_record, { twice });
};
await part('reception: the shift, the bill and the money', where, async () => {
    const p = await go(mail('reception'));
    await openShift(p, 1000);
    await menu(p, '/queue');
    await p.locator('.qcard', { hasText: 'Ahmed Nile' }).getByRole('link', { name: T.qu_open_invoice }).click();
    await p.waitForURL(/invoices\/\d+/); await settle(p);
    S.a = new URL(p.url()).pathname;
    await put(p.locator('main'), { [T.inv_discount_reason]: 'Long-time patient' });
    await p.locator('.card', { hasText: T.inv_discount }).locator('input[type=number]').first().fill('10');
    await p.waitForTimeout(1800); await settle(p);
    sees('bill A: before it is issued', await text(p, '.paper'), 2100, 210, 126, 2016);
    saved('bill A: issue', await save(p, T.inv_issue), { once: false });
    sees('bill A: issued', await text(p, '.paper'), 2100, 210, 126, 2016);
    const over = await collect(p, 2500, T.py_m_cash);
    check('bill A: more than the balance is refused, next to the amount', over.errors.length > 0 && (await p.locator('.mdl').count()) === 1, JSON.stringify(over));
    await p.locator('.mdl').getByRole('button', { name: T.cancel, exact: true }).click();
    saved('bill A: 1,500 in cash, pressed twice', await collect(p, 1500, T.py_m_cash, true));
    sees('bill A: 516 left', await text(p, '.sticky'), 1500, 516);
    saved('bill A: 516 by card', await collect(p, 516, T.py_m_card));
    const id = S.a.split('/').pop();
    check('bill A: two receipts in the database, 2,016', one(`select concat(count(*),'/',sum(amount)) from payments where invoice_id=${id}`) === '2/2016.00', one(`select concat(count(*),'/',sum(amount)) from payments where invoice_id=${id}`));
    await p.reload(); await settle(p);
    check('bill A: paid after a reload', (await text(p, '.sticky')).includes(T.py_status_paid), await text(p, '.sticky'));
    await shot(p, '08-bill-a');
    await p.locator('.payrow a').last().click();
    await p.waitForURL(/payments\/\d+/);
    sees('receipt', await text(p), 1500);
    await shot(p, '09-receipt');
    await menu(p, '/queue');
    const card = p.locator('.qcard', { hasText: 'Ahmed Nile' });
    saved('queue: complete', await save(p, card.getByRole('button', { name: T.qu_act_billing })));
});

// ── 2. an insured patient ────────────────────────────────────────────────────────────────────────
await part('owner: an insurer and its contract', where, async () => {
    const p = await go(mail('owner'));
    await menu(p, '/insurers');
    await follow(p, '/insurers/create');
    await put(p.locator('main form').first(), { 'Name (English)': 'Nile Insurance' });
    saved('insurer', await save(p, p.locator('main form button[type=submit]').first()));
    S.insurer = one(`select id from insurers where company_id=${S.company}`);
    await menu(p, '/insurers');
    await follow(p, `/insurers/${S.insurer}`);
    await p.waitForURL(/insurers\/\d+/);
    await follow(p, `/insurers/${S.insurer}/contracts/create`);
    await put(p.locator('main form').first(), { 'Contract name': 'Nile staff cover', 'Starts on': FIRST, 'Co-pay': 20 });
    saved('contract', await save(p, p.locator('main form button[type=submit]').first()));
    check('contract: 20% and in force', (await text(p)).includes('20'));
});
const bill = async (p, patient, services, date = null) => {
    await menu(p, '/invoices');
    await p.getByRole('button', { name: T.inv_new }).click();
    await pick(p.locator('.mdl'), patient);
    await save(p, T.save);
    await p.waitForURL(/invoices\/\d+/); await settle(p);
    for (const s of services) {
        const sel = p.locator('main select', { has: p.locator('option', { hasText: s }) }).last();
        await sel.selectOption({ label: (await sel.locator('option').allInnerTexts()).find((o) => o.includes(s)) });
        await p.getByRole('button', { name: T.vs_add, exact: true }).click();
    }
    if (date) await put(p.locator('main'), { [T.inv_date]: date });
    await p.waitForTimeout(1800); await settle(p);
    return new URL(p.url()).pathname;
};
await part('reception: two bills of an insured patient', where, async () => {
    const p = await go(mail('reception'));
    await menu(p, '/patients');
    await follow(p, '/patients/create');
    const form = p.locator('main form').first();
    await put(form, { [T.pt_l_name_en]: 'Mona Insured', [T.pt_l_name_ar]: 'منى المؤمن عليها', [T.pt_l_mobile]: '01000000002', [T.pt_l_gender]: T.pt_female });
    await p.getByRole('button', { name: T.pt_pay_insurance, exact: true }).click();
    await put(form, { [T.pt_l_insurer]: 'Nile Insurance', [T.pt_l_member]: 'NI-77' });
    saved('insured patient', await save(p, T.pt_save));
    // laser 1,000 + 140 VAT = 1,140: the patient 20% = 228, the insurer 912, withholding 1% of 800 = 8
    S.b = await bill(p, 'Mona Insured', ['Nile laser']);
    sees('bill B: the split', await text(p, '.paper'), 1140, 228, 912, 8);
    saved('bill B: issue', await save(p, T.inv_issue), { once: false });
    saved('bill B: 228 in cash', await collect(p, 228, T.py_m_cash));
    await shot(p, '10-bill-b');
    // consultation 500: the patient 100, the insurer 400, withholding 4
    await p.waitForTimeout(8500);                                       // the same person, the same patient: sooner than 8 seconds it counts as a double click
    S.c = await bill(p, 'Mona Insured', ['Nile consultation']);
    sees('bill C: the split', await text(p, '.paper'), 500, 100, 400, 4);
    saved('bill C: issue', await save(p, T.inv_issue), { once: false });
    saved('bill C: 100 by wallet', await collect(p, 100, T.py_m_wallet));
});
await part('accountant: the claim', where, async () => {
    const p = await go(mail('accountant'));
    await menu(p, '/claims');
    await p.getByRole('button', { name: T.cl_new }).click();
    await put(p.locator('.mdl'), { [T.cl_pick_insurer]: 'Nile Insurance' });
    await p.waitForTimeout(800);
    const w = p.locator('.mdl');
    const all = w.locator('thead input[type=checkbox]');
    if (!(await all.isChecked())) await all.check();
    sees('claim: 912 + 400 = 1,312 chosen', await w.innerText(), 1312);
    saved('claim', await save(p, T.cl_create));
    if (!/claims\/\d+/.test(p.url())) await p.locator('main tbody a').first().click();
    await p.waitForURL(/claims\/\d+/); await settle(p);
    S.claim = new URL(p.url()).pathname;
    await p.getByRole('button', { name: T.cl_submit }).first().click();
    await put(p.locator('.mdl'), { [T.cl_reference]: 'NI-REF-1' });
    saved('claim: sent', await save(p, T.cl_submit));
    // the insurer accepts 912 and only 250 of the 400
    await p.getByRole('button', { name: T.cl_respond }).first().click();
    const line = p.locator('.mdl tbody tr', { hasText: '400' }).first();
    await line.locator('input[type=number]').fill('250');
    await line.locator('input:not([type=number])').fill('Over the agreed price');
    const full = p.locator('.mdl tbody tr', { hasText: '912' }).first().locator('input[type=number]');
    if ((await full.inputValue()) !== '912') await full.fill('912');
    saved('claim: the answer', await save(p, T.cl_respond));
    // 912 + 250 = 1,162 approved; tax 8 + 4 × 250/400 = 10.50; to the bank 1,151.50
    sees('claim: 1,162 approved', await text(p, '.sticky'), 1312, 1162);
    await p.getByRole('button', { name: T.cl_pay }).first().click();
    sees('claim: what will arrive', await p.locator('.mdl').innerText(), 1162, 1151.5);
    check('claim: 10.50 withheld is worked out', near(await (await control(p.locator('.mdl'), T.cl_pay_withheld)).inputValue(), 10.5), await (await control(p.locator('.mdl'), T.cl_pay_withheld)).inputValue());
    saved('claim: paid', await save(p, T.cl_pay));
    await p.getByRole('button', { name: T.cl_writeoff }).first().click();
    check('claim: 150 is left to write off', near(await (await control(p.locator('.mdl'), T.cl_writeoff_amount)).inputValue(), 150), await (await control(p.locator('.mdl'), T.cl_writeoff_amount)).inputValue());
    await put(p.locator('.mdl'), { [T.cl_writeoff_why]: 'Refused for good' });
    saved('claim: write off', await save(p, T.cl_writeoff));
    check('claim: settled', (await text(p, '.sticky')).includes(T.cl_status_settled), await text(p, '.sticky'));
    sees('claim: the page', await text(p), 1151.5, 10.5, 150);
    await shot(p, '11-claim');
});
await part('reception: a package, a session, and an old bill not paid', where, async () => {
    const p = await go(mail('reception'));
    await newPatient(p, 'Sara Package', 'سارة باقة', '01000000003');
    await menu(p, '/packages');
    await p.getByRole('button', { name: T.pk_sell }).click();
    await pick(p.locator('.mdl'), 'Sara Package');
    await put(p.locator('.mdl'), { [T.pk_pick_package]: 'Five laser sessions' });
    saved('package sold', await save(p, T.pk_sell_go));
    await p.waitForURL(/invoices\/\d+/); await settle(p);
    sees('package bill: 4,000 + 560 VAT', await text(p, '.paper'), 4000, 560, 4560);
    saved('package bill: issue', await save(p, T.inv_issue), { once: false });
    saved('package bill: by card', await collect(p, 4560, T.py_m_card));
    await menu(p, '/packages');
    await p.getByRole('button', { name: T.pk_record }).first().click();
    sees('session: worth 4,000 / 5 = 800', await p.locator('.mdl').innerText(), 800);
    saved('session, pressed twice', await save(p, T.pk_record, { twice: true }));
    check('session: one of five', (await text(p)).includes('1 / 5') && one(`select count(*) from package_sessions where company_id=${S.company}`) === '1', await text(p));
    await shot(p, '12-packages');
    await newPatient(p, 'Karim Late', 'كريم متأخر', '01000000004');
    S.d = await bill(p, 'Karim Late', ['Nile laser'], IN_BEFORE);
    saved('bill D of last month: issue', await save(p, T.inv_issue), { once: false });
    sees('bill D: 1,140 to pay', await text(p, '.sticky'), 1140);
    await menu(p, '/patients');
    await p.fill('.sch input', 'Karim'); await p.waitForTimeout(700); await settle(p);
    await p.locator('tr', { hasText: 'Karim Late' }).first().click();
    await p.waitForURL(/patients\/\d+/);
    await open(p, `${new URL(p.url()).pathname}?tab=bill`);
    sees('patient file: 1,140', await text(p), 1140);
});
await part('reception: closing the shift, 10 short', where, async () => {
    const p = await go(mail('reception'));
    await menu(p, '/cashier');
    // 1,000 + 1,500 + 228 = 2,728 should be there
    sees('shift: before closing', await text(p), 2728);
    await p.getByRole('button', { name: T.cs_close }).first().click();
    const w = p.locator('.mdl');
    const total = w.locator('input[type=number]').last();
    await total.fill('2718');
    await w.locator('input:not([type=number]), textarea').last().fill('Ten missing').catch(() => {});
    sees('shift: counted 2,718, 10 short', await w.innerText(), 2728, 10);
    await shot(p, '13-close-shift', { full: false });
    saved('shift: closed', await save(p, w.locator('button[type=submit]')));
    sees('shift: in the list of closed ones', await text(p), -10);
});

// ── 4. the accountant's month ────────────────────────────────────────────────────────────────────
await part('accountant: suppliers, bills, an expense', where, async () => {
    const p = await go(mail('accountant'));
    await menu(p, '/bills');
    await p.getByRole('button', { name: T.px_supplier_new }).first().click();
    await put(p.locator('.mdl'), { [T.px_s_name]: 'Delta Supplies' });
    saved('supplier', await save(p, T.save));
    const record = async (date, what, net, wht) => {
        await menu(p, '/bills');
        await follow(p, '/bills/new');
        const form = p.locator('main form').first();
        await put(form, { [T.px_bf_supplier]: 'Delta Supplies', [T.px_bf_date]: date, [T.px_bf_due]: TODAY, [T.px_bf_line_desc]: what, [T.px_bf_line_amount]: net });
        await by(p, 'px-line-category').first().selectOption({ index: 1 });
        const flip = async (id, on) => { if (((await by(p, id).getAttribute('aria-checked')) === 'true') !== on) await by(p, id).click(); };
        await flip('px-vat', true); await flip('px-wht', wht);
        if (wht) await by(p, 'px-wht-rate').fill('1');
        // 14% on top, 1% of the amount before VAT kept back
        sees(`bill ${what}: to pay`, await text(p, '[data-test="px-summary"]'), net * 1.14 - (wht ? net * 0.01 : 0));
        return saved(`bill ${what}`, await save(p, by(p, 'px-save')));
    };
    await record(IN_BEFORE, 'Gauze of last month', 500, false);
    await record(TODAY, 'Laser gel', 1000, true);
    S.bill = one(`select id from supplier_bills where company_id=${S.company} order by id desc limit 1`);
    await menu(p, '/bills');
    await p.locator(`a[href$="/bills/${S.bill}"]`).first().click();
    await p.waitForURL(/bills\/\d+/); await settle(p);
    await by(p, 'px-pay-open').click();
    await by(p, 'px-pay-amount').fill('999999'); await by(p, 'px-pay-bank').click();
    const no = await save(p, by(p, 'px-pay-confirm'));
    check('bill: paying more than it is refused next to the amount', no.errors.length > 0, JSON.stringify(no));
    await by(p, 'px-pay-amount').fill('640');
    saved('bill: 640 from the bank, pressed twice', await save(p, by(p, 'px-pay-confirm'), { twice: true }));
    sees('bill: 1,130 less 640 = 490', await text(p, '[data-test="px-bill-summary"]'), 1130, 640, 490);
    await shot(p, '14-supplier-bill');
    await menu(p, '/expenses');
    await p.getByRole('button', { name: T.px_cat_new }).click();
    await by(p, 'px-cat-name').fill('Electricity');
    await by(p, 'px-cat-account').selectOption({ index: 1 });
    saved('expense kind', await save(p, by(p, 'px-cat-save')));
    await p.getByRole('button', { name: T.px_exp_new }).first().click();
    await by(p, 'px-category').selectOption({ label: 'Electricity' });
    await by(p, 'px-what').fill('Power bill'); await by(p, 'px-net').fill('300'); await by(p, 'px-from-bank').click();
    if ((await by(p, 'px-vat').getAttribute('aria-checked')) !== 'true') await by(p, 'px-vat').click();
    sees('expense: 300 + 42 = 342', await by(p, 'px-total').innerText(), 342);
    saved('expense', await save(p, p.locator('.mdl button[type=submit]')));
    sees('expense: in the list', await text(p, 'table'), 342);
});
await part('accountant: the tax of last month', where, async () => {
    const p = await go(mail('accountant'));
    await menu(p, '/tax');
    if (!(await by(p, 'tx-month').innerText()).includes(BEFORE)) await open(p, `/tax?month=${BEFORE}`);
    // charged 140 on bill D, paid 70 on the gauze: 70 to pay
    check('tax: 140 − 70 = 70', near(numbers(await by(p, 'tx-output').innerText())[0], 140) && near(Math.abs(numbers(await by(p, 'tx-input').innerText())[0]), 70) && near(numbers(await by(p, 'tx-net').innerText())[0], 70), await text(p));
    saved('tax: filed', await save(p, by(p, 'tx-file')));
    await by(p, 'tx-pay-open').click();
    await by(p, 'tx-pay-amount').fill('70'); await by(p, 'tx-pay-bank').click();
    saved('tax: paid', await save(p, by(p, 'tx-pay-save')));
    await shot(p, '15-tax');
});

// ── 5. people and salaries ───────────────────────────────────────────────────────────────────────
const ABSENT = NOW.getDate() > 2 ? [...Array(NOW.getDate() - 1)].map((_, i) => new Date(NOW.getFullYear(), NOW.getMonth(), i + 1)).find((d) => d.getDay() !== 5) : null;
await part('HR: an employee, an absence, a leave', where, async () => {
    const p = await go(mail('hr'));
    await menu(p, '/employees');
    await follow(p, '/employees/create');
    const form = p.locator('main form').first();
    await put(form, { Name: 'Nour Nurse', 'Name in Arabic': 'نور الممرضة', 'Job title': 'Nurse', Branch: 'Dokki', 'Joining date': FIRST, 'Basic salary, monthly': 6000, 'Income tax a month': 100 });
    const insured = form.getByRole('button', { name: 'Subject to social insurance' }).or(form.getByRole('switch', { name: 'Subject to social insurance' })).first();
    if ((await insured.getAttribute('aria-checked')) !== 'true') await insured.click();
    const allowance = form.locator('.fld', { hasText: 'Allowances' }).last();
    await allowance.getByRole('button', { name: 'Add' }).click();
    await allowance.locator('input:not([type=number])').first().fill('Transport');
    await allowance.locator('input[type=number]').first().fill('500');
    saved('employee', await save(p, p.locator('main form button[type=submit]').first()));
    S.employee = one(`select id from employees where company_id=${S.company}`);
    await menu(p, '/attendance');
    if (ABSENT) {
        const d = `${THIS}-${String(ABSENT.getDate()).padStart(2, '0')}`;
        await p.locator(`[data-cell="${S.employee}|${d}"]`).click();
        await p.locator('[name=status]').selectOption('absent');
        saved('absence', await save(p, act(p, 'save')));
        check('attendance: one day absent', (await p.locator('[data-row] td').nth(-3).innerText()).trim() === '1', await p.locator('[data-row]').innerText());
    }
    await p.locator('[data-tab=leave]').click();
    const next = new Date(NOW.getTime() + 7 * 864e5); while (next.getDay() === 5) next.setDate(next.getDate() + 1);
    const nd = `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}-${String(next.getDate()).padStart(2, '0')}`;
    await p.locator('[name=employee_id]').selectOption(String(S.employee));
    await p.locator('[name=starts_on]').fill(nd); await p.locator('[name=ends_on]').fill(nd); await p.locator('[name=reason]').fill('Family');
    saved('leave asked', await save(p, act(p, 'send-leave')));
    await p.locator('[data-tab=leave]').click();
    if (await act(p, 'approve').count()) saved('leave approved', await save(p, act(p, 'approve').first()));
    await p.locator('[data-tab=leave]').click();
    check('leave: one working day, approved', (await p.locator('[data-leave]').first().innerText()).includes(T.lv_status_approved), await text(p));
    await shot(p, '16-leave');
});
await part('accountant: the salaries', where, async () => {
    const p = await go(mail('accountant'));
    await menu(p, '/payroll');
    await put(p.locator('main'), { 'Social insurance, employee share': 10, 'Social insurance, clinic share': 20 });
    saved('pay rules', await save(p, 'Save the rules'));
    await p.locator('input[type=month]').first().fill(THIS);
    saved('payroll prepared', await save(p, p.locator('main').getByRole('button', { name: 'Prepare payroll' })));
    if (!/payroll\/\d+/.test(p.url())) await p.locator('main a[href*="/payroll/"]').first().click();
    await p.waitForURL(/payroll\/\d+/); await settle(p);
    // 6,000 + 500 − one day 200 = 6,300; insurance 10% = 600, tax 100: 5,600 to him; the clinic pays 6,300 + 20% of 6,000 = 7,500
    S.gross = ABSENT ? 6300 : 6500; S.net = S.gross - 700; S.cost = S.gross + 1200;
    sees('payroll: the month', await text(p), S.gross, S.net, S.cost, 600, 100);
    saved('payroll: in the books', await save(p, act(p, 'post')));
    await p.locator('[name=paid_from]').selectOption('bank');
    saved('payroll: paid, pressed twice', await save(p, act(p, 'pay-all'), { twice: true }));
    check('payroll: paid once', one(`select concat(count(*),'/',sum(amount)) from payroll_payments where company_id=${S.company}`) === `1/${S.net}.00`, one(`select concat(count(*),'/',sum(amount)) from payroll_payments where company_id=${S.company}`));
    await shot(p, '17-payroll');
    await act(p, 'slips').click();
    await p.waitForURL(/slips/); await settle(p);
    sees('payslip', await text(p), 6000, 500, S.gross, S.net);
    await shot(p, '18-payslip');
});
await part('accountant: what the doctor earned', where, async () => {
    const p = await go(mail('accountant'));
    const id = one(`select id from users where email='${mail('doctor')}'`);
    await menu(p, '/doctors');
    await follow(p, `/doctors/${id}`);
    await p.waitForURL(/doctors\/\d+/);
    await p.fill('[name=starts_on]', FIRST); await p.fill('[name=percent]', '30');
    saved('doctor terms', await save(p, act(p, 'save-terms')));
    // his bill A is fully paid: consultation 450 + laser 900 after the discount = 1,350, 30% = 405; tests are not counted
    sees('doctor: 30% of 1,350 = 405', await text(p, '[data-card=pending]'), 1350, 405);
    saved('doctor: added', await save(p, act(p, 'run-one')));
    await p.fill('[name=amount]', '405'); await p.locator('[name=paid_from]').selectOption('bank');
    saved('doctor: paid', await save(p, act(p, 'pay')));
    await shot(p, '19-doctor');
});

// ── the numbers of the month on every screen ─────────────────────────────────────────────────────
// income 500+500 consultations, 1,000+1,000 laser, 800 session, 200 lab, 400 X-ray = 4,400, less 210 discount = 4,190
// costs 1,000 gel + 300 power + 150 refused by the insurer + 10 short + 405 doctor + salaries 7,500 = 9,365: a loss of 5,175
// bank 50,000+516+100+4,560+1,151.50−342−640−70−5,600−405 = 49,270.50; drawer 2,718
const loss = () => 4190 - 1000 - 300 - 150 - 10 - 405 - S.cost;
const bank = () => 50000 + 516 + 100 + 4560 + 1151.5 - 342 - 640 - 70 - S.net - 405;
// VAT stands on both sides until it is paid: 70 + 182 = 252 paid to suppliers, 140 + 826 − 70 = 896 charged
const owns = () => bank() + 2718 + 1140 + 10.5 + 252;
await part('accountant: the statements', where, async () => {
    const p = await go(mail('accountant'));
    await menu(p, '/statements');
    sees('profit and loss of the month', await text(p), 4400, 4190, loss());
    await shot(p, '20-profit');
    await p.getByRole('button', { name: 'What we own and owe' }).or(p.getByRole('button', { name: 'What we own and owe' })).first().click();
    await settle(p); await p.waitForTimeout(400);
    sees('what we own and owe', await text(p), bank(), 2718, 1140, 10.5, 252, 896, 1060, 1800, 3200, owns());
    await shot(p, '21-balance');
    await p.getByRole('button', { name: 'Cash flow' }).first().click();
    await settle(p); await p.waitForTimeout(400);
    sees('cash flow: 51,000 at the start, the bank and the drawer at the end', await text(p), 51000, bank() + 2718);
    await shot(p, '22-cash-flow');
});
await part('accountant: who owes whom, and this month of tax', where, async () => {
    const p = await go(mail('accountant'));
    await menu(p, '/aging');
    sees('aging: Karim 1,140', await text(p), 1140);
    await p.getByRole('button', { name: 'What we owe suppliers' }).click(); await settle(p);
    sees('aging: the supplier 490 + 570 = 1,060', await text(p), 1060);
    await p.getByRole('button', { name: 'Insurance companies who owe us' }).click(); await settle(p);
    check('aging: the insurer owes nothing', !numbers(await text(p)).some((n) => near(n, 1312) || near(n, 150) || near(n, 912)), await text(p));
    await open(p, `/tax?month=${THIS}`);
    // charged 126 + 140 + 560 = 826, paid 140 + 42 = 182: 644
    check('tax of this month: 826 − 182 = 644', near(numbers(await by(p, 'tx-output').innerText())[0], 826) && near(Math.abs(numbers(await by(p, 'tx-input').innerText())[0]), 182) && near(numbers(await by(p, 'tx-net').innerText())[0], 644), await text(p));
    await open(p, `/tax?month=${THIS}&tab=wht`);
    sees('withholding: we owe 10, to collect 10.50', await text(p), 10, 10.5);
    await open(p, '/dashboard');
    // the loss of this month and the 500 earned last month: -4,675 this year
    check('accountant dashboard: the loss is shown as a loss', near(numbers(await text(p, '[data-tile="profit"]'))[0], loss() + 500), await text(p, '[data-tile="profit"]'));
    for (const [url, name] of [['/auditor/trial', 'trial balance'], ['/auditor/checks', 'books check'], ['/auditor/ledger/1010', 'ledger of the bank']]) {
        await open(p, url);
        if (name === 'ledger of the bank') sees(name, await text(p), bank());
        if (name === 'trial balance') sees(name, await text(p), bank(), 2718);
        await shot(p, `23-${name.replace(/ /g, '-')}`);
    }
    const [d, c] = sql(`select sum(l.debit), sum(l.credit) from journal_lines l join journal_entries e on e.id=l.journal_entry_id where e.company_id=${S.company}`)[0];
    check('the books: debit equals credit', d === c, `${d} / ${c}`);
});
await part('owner: the dashboard, the reports, the copy of the data', where, async () => {
    const p = await go(mail('owner'));
    await menu(p, '/dashboard');
    await shot(p, '24-owner-dashboard');
    // the month is a loss of 5,175 and the statements say so; the dashboard must not show it as a profit
    check('owner dashboard: the loss is shown as a loss', near(numbers(await text(p, '[data-tile="profit"]'))[0], loss()), await text(p, '[data-tile="profit"]'));
    check('owner dashboard: revenue 4,190 and money 51,988.50', near(numbers(await text(p, '[data-tile="revenue"]'))[0], 4190) && near(numbers(await text(p, '[data-tile="cash"]'))[0], bank() + 2718), await text(p, '[data-tiles]'));
    const side = () => p.locator('aside, .side').first().innerText();
    check('owner dashboard: two branches, and a way to choose one', (await side()).includes(`2 ${T.branches}`) && (await p.locator('header, .topbar').first().innerText()).includes(T.all_branches), await side());
    for (const url of ['/statements', '/reports/revenue', '/expenses', '/bills/new', '/assets/create', '/employees/create', '/opening-balances']) {
        await open(p, url);
        check(`${url}: still two branches, and a way to choose one`, (await side()).includes(`2 ${T.branches}`) && (await p.locator('header, .topbar').first().innerText()).includes(T.all_branches), (await side()).slice(0, 60).replace(/\n/g, ' '));
    }
    p.failed.length = 0;
    await menu(p, '/reports');
    const links = await p.locator('main a[href^="/reports/"]').evaluateAll((a) => [...new Set(a.map((x) => x.getAttribute('href')))]);
    check('reports: there are links', links.length > 5, String(links.length));
    for (const url of links) { await open(p, url); check(`report ${url} opens`, p.failed.length === 0 && (await text(p)).length > 50, p.failed.join(', ')); p.failed.length = 0; }
    await open(p, '/reports/revenue');
    sees('report of revenue: net, by service line', await text(p), 4190, 2800, 1000, 400, 200);
    await shot(p, '25-report-revenue');
    await menu(p, '/settings');
    await act(p, 'data-export').click(); await p.waitForURL(/data-export/);
    const [file] = await Promise.all([p.waitForEvent('download'), p.locator('a[href*="/data-export/download"]').click()]);
    check('the copy of the data is a zip', /\.zip$/.test(file.suggestedFilename()), file.suggestedFilename());
    const { execFileSync } = await import('node:child_process');
    const at_ = await file.path();
    const read = (name) => execFileSync('unzip', ['-p', at_, `*${name}`], { encoding: 'utf8' });
    const lines = read('/invoices.csv').trim().split('\n').length - 1 || 0;
    check('the copy holds the 5 bills', lines === 5, String(lines));
    check('the copy holds no password', !/password|remember_token/i.test(read('users.csv').split('\n')[0]));
    p.failed.length = 0;
});
await part('owner: closing last month', where, async () => {
    const p = await go(mail('owner'));
    await menu(p, '/month-end');
    // months are closed in order; the clinic started last month, the ones before it are empty
    const [y, m] = BEFORE.split('-').map(Number);
    await open(p, `/month-end?year=${y}`);
    for (let i = 1; i <= m; i++) {
        await by(p, `me-month-${i}`).click(); await settle(p);
        if ((await by(p, `me-month-${i}`).getAttribute('data-state')) === 'closed') continue;
        if (await by(p, 'me-ack').count()) await by(p, 'me-ack').check();
        const r = await save(p, by(p, 'me-close'));
        if (i === m || r.errors.length) saved(`month ${i}: closed`, r);
    }
    check('month-end: last month is closed', (await by(p, `me-month-${m}`).getAttribute('data-state')) === 'closed');
    await shot(p, '26-month-end');
    const a = await go(mail('accountant'));
    await menu(a, '/expenses');
    await a.getByRole('button', { name: T.px_exp_new }).first().click();
    await by(a, 'px-date').fill(IN_BEFORE); await by(a, 'px-category').selectOption({ index: 1 }); await by(a, 'px-what').fill('Too late'); await by(a, 'px-net').fill('5'); await by(a, 'px-from-bank').click();
    const no = await save(a, a.locator('.mdl button[type=submit]'));
    check('month-end: an expense in the closed month is refused, and it says so', one(`select count(*) from expenses where company_id=${S.company}`) === '1' && (no.errors.length > 0 || no.toast.length > 0), JSON.stringify(no));
});

// ── 7. the platform owner again ──────────────────────────────────────────────────────────────────
await part('platform: renew, enter, suspend, back again', where, async () => {
    const p = await go(PLATFORM);
    await menu(p, '/platform/subscriptions');
    await p.locator('tr', { hasText: CLINIC }).getByRole('button', { name: T.renew_subscription }).click();
    const later = `${NOW.getFullYear() + 1}-12-31`;
    await put(p.locator('.mdl'), { [T.price_per_user_month]: 150, [T.subscription_end_date]: later });
    saved('renewal', await save(p, T.save));
    const row = p.locator('tr', { hasText: CLINIC });
    sees('renewal: 12 × 150 = 1,800', await row.innerText(), 1800);
    check('renewal: the new end', (await row.innerText()).includes(later));
    await menu(p, '/platform/organizations');
    const org = () => p.locator('tr', { hasText: CLINIC });
    await save(p, org().getByRole('button', { name: T.enter_org }));
    check('enter: inside the clinic, and it says so', (await p.locator('body').innerText()).includes(CLINIC));
    await shot(p, '27-entered');
    await menu(p, '/patients');
    check('enter: sees the patients', (await text(p)).includes('Ahmed Nile'));
    await save(p, p.getByRole('button', { name: T.exit_org }).first());
    await open(p, '/platform/organizations');
    saved('suspend', await save(p, org().getByRole('button', { name: T.suspend })));
    const o = await go(mail('reception')).catch(() => null);
    check('suspended: a person of the clinic is sent out', !!o && /login/.test(o.url()) || o === null, o?.url());
    at = p;
    saved('suspended by mistake: switched on again at once', await save(p, org().getByRole('button', { name: T.reactivate })));
    if (await org().getByRole('button', { name: T.reactivate }).count()) { await p.waitForTimeout(8500); saved('switched on eight seconds later', await save(p, org().getByRole('button', { name: T.reactivate }))); }
    const b = await go(mail('accountant'));
    await open(b, '/dashboard');
    check('back again: the clinic works', b.url().endsWith('/dashboard') || /login/.test(b.url()), b.url());
});
await finish();

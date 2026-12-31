// The saves people do most, pressed on the screen: what a refusal looks like, a double click, a reload and the back button after saving,
// and two people (or two quick presses) at the same record. Start from a fresh  bash e2e/reset.sh .
import { finish } from './kit.mjs';
import { AR, BEFORE, DEMO, NOW, T, TODAY, check, day, near, numbers, one, open, part, person, pick, put, save, saved, settle, shot, sql, text } from './steps.mjs';

let at; const where = () => at;
const go = async (who, opt) => (at = await person(DEMO[who], opt));
const act = (p, id) => p.locator(`[data-act="${id}"]`), by = (p, id) => p.locator(`[data-test="${id}"]`);
const TAG = String(Date.now()).slice(-6), ago = (n) => day(new Date(NOW.getTime() - n * 864e5));
const flat = (s) => String(s).replace(/\s+/g, ' ').trim();

/** Press, and compare what the server refused with what the person can read. `quiet` : the browser itself or the button may stop it first. */
async function refused(name, p, press, { quiet = false } = {}) {
    const answers = [];
    const hear = async (r) => { if (r.request().method() === 'GET' && r.request().redirectedFrom() === null) return; if (r.status() >= 300 && r.status() < 400) return; const b = await r.json().catch(() => null); if (b) answers.push(b.props ? { errors: b.props.errors, flash: b.props.flash } : { errors: b.errors ?? {} }); else if (r.status() >= 400) answers.push({ errors: {}, status: r.status() }); };
    p.on('response', hear);
    const r = await (typeof press === 'function' ? press() : save(p, press));
    await p.waitForTimeout(200); p.off('response', hear);
    const words = answers.flatMap((a) => Object.values(a.errors ?? {}).flat());
    if (!words.length && !answers.some((a) => a.status)) { check(`${name}: refused`, quiet && !r?.sent?.length, `nothing was refused: ${JSON.stringify(r)} ${JSON.stringify(answers).slice(0, 200)}`); return []; }
    const body = flat(await p.locator('body').innerText());
    check(`${name}: the person is told why`, words.length > 0 && words.some((w) => body.includes(flat(w))), `the server said "${words.join(' | ') || answers.map((a) => a.status)}" and nothing of it is on the screen`);
    return words;
}
const picture = (p, name) => shot(p, `saves-${name}`, { full: false });

// ── refusals ─────────────────────────────────────────────────────────────────────────────────────
await part('refused: the front desk', where, async () => {
    let p = await go('reception');
    await open(p, '/patients/create');
    await refused('a patient without a name and phone', p, T.pt_save); await picture(p, 'refused-patient');
    await open(p, '/queue'); await p.getByRole('button', { name: T.qu_walkin }).click();
    check('a walk-in without a patient: the button waits for one', await p.getByRole('button', { name: T.qu_checkin_btn, exact: true }).last().isDisabled());
    p = await go('nurse');
    await open(p, `/visits/${one("select id from visits where branch_id=1 and status='open' limit 1")}`);
    await p.getByRole('button', { name: T.vs_vitals_edit }).click();
    await put(p.locator('.sticky form'), { [T.vs_pulse]: 720 });      // meant 72
    await refused('a pulse of 720', p, T.vs_vitals_save); await picture(p, 'refused-vitals');
    p = await go('doctor');
    await open(p, `/visits/${one("select id from visits where branch_id=1 and status='open' limit 1")}`);
    const file = p.locator('input[type=file]').first();
    await open(p, '/patients/1?tab=docs');
    const up = p.locator('main input[type=file]').first();
    if (await up.count()) await refused('a document of a kind that is not taken', p, async () => { await up.setInputFiles({ name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('hello') }); await settle(p, 500); return { sent: ['upload'] }; });
    await picture(p, 'refused-document');
    p = await go('lab');
    await open(p, '/lab/tests');
    const card = p.locator('main .card').filter({ has: act(p, 'toggle') }).first(); await act(card, 'toggle').click();
    if (!(await card.locator('[name=name]').count())) await act(card, 'add').click();
    await card.locator('[name=name]').first().fill('Sugar'); await card.locator('[name=ref_low]').first().fill('10'); await card.locator('[name=ref_high]').first().fill('5');
    await refused('a normal range from 10 to 5', p, act(card, 'save')); await picture(p, 'refused-range');
});
await part('refused: money', where, async () => {
    let p = await go('cashier');
    await open(p, '/cashier');
    check('a shift without a float: the button waits for it', await p.locator('main form button[type=submit]').first().isDisabled());
    p = await go('accountant');
    await open(p, '/expenses'); await p.getByRole('button', { name: T.px_exp_new }).first().click();
    await by(p, 'px-category').selectOption({ index: 1 }); await by(p, 'px-what').fill('Much more than the bank has'); await by(p, 'px-net').fill('99000000'); await by(p, 'px-from-bank').click();
    await refused('an expense bigger than the bank', p, p.locator('.mdl button[type=submit]')); await picture(p, 'refused-expense');
    await open(p, '/bills/new');
    check('a bill with nothing in it: the button waits', await by(p, 'px-save').isDisabled());
});
await part('refused: doctor and payroll', where, async () => {
    let p = await go('accountant');
    // the doctor is owed nothing yet
    await open(p, '/doctors/4');
    check('a doctor who is owed nothing: the screen says so and offers no payment', (await text(p)).includes(T.dc_pay_none) && !await p.locator('[name=amount]').count());
    await p.locator('[name=percent]').fill('140'); await refused('a doctor share of 140%', p, act(p, 'save-terms'));
    await open(p, '/payroll'); await put(p.locator('main'), { 'Social insurance, employee share': 80 });
    await refused('social insurance of 80%', p, 'Save the rules'); await picture(p, 'refused-payroll');
    await open(p, '/assets'); const month = p.locator('main input[type=month]').first(); if (await month.count()) { await month.fill(`${NOW.getFullYear() + 1}-06`); await settle(p); }
    if (await act(p, 'run').count() && await act(p, 'run').first().isEnabled()) await refused('depreciation of a month to come', p, act(p, 'run').first(), { quiet: true });
});
await part('refused: an asset', where, async () => {
    const p = await go('owner');
    await open(p, `/assets/${one("select min(id) from fixed_assets where company_id=1 and status='active'")}`);
    if (await p.locator('main [name=date]').count()) { await p.locator('main [name=date]').fill('2020-01-01'); await refused('an asset sold before it was bought', p, p.locator('main [data-act=dispose], main [data-act=save-dispose]').first()); await picture(p, 'refused-asset'); }
});
await part('refused: settings', where, async () => {
    const p = await go('owner');
    await open(p, '/settings?tab=accounting'); await p.getByRole('tab', { name: T.tab_accounting }).click();
    await put(p.locator('main'), { [T.wht_sales]: 140 });
    await refused('a withholding tax of 140%', p, async () => save(p, p.locator('main form button[type=submit]:visible').last()), { quiet: true }); await picture(p, 'refused-settings');
});
await part('refused: set-up, user, insurer, service', where, async () => {
    const p = await go('owner');
    await open(p, '/setup?step=3'); await put(p.locator('main form'), { [T.wht_sales]: 140 });
    await refused('set-up: a withholding tax of 140%', p, T.finish_setup, { quiet: true });
    await open(p, '/users/create'); await refused('a user with nothing filled in', p, T.save_user);
    await open(p, '/insurers/create'); await put(p.locator('main form').first(), { [T.ins_l_name]: 'X', [T.ins_l_limit]: -5 });
    await refused('an insurer with a limit below zero', p, p.locator('main form button[type=submit]').first(), { quiet: true });
    await open(p, '/services/create'); await put(p.locator('main form').first(), { [T.sv_l_name_en]: 'X', [T.sv_l_price]: 5, [T.sv_l_cost]: -5 });
    await refused('a service with a cost below zero', p, T.save, { quiet: true });
});
await part('refused: people', where, async () => {
    const p = await go('hr');
    await open(p, '/employees/create'); await refused('an employee with nothing filled in', p, p.locator('main form button[type=submit]').first(), { quiet: true }); await picture(p, 'refused-employee');
    await open(p, '/employees/1');
    const doc = p.locator('main input[type=file]').first();
    if (await doc.count()) { await doc.setInputFiles({ name: 'cv.txt', mimeType: 'text/plain', buffer: Buffer.from('hello') }); await refused('an employee paper of a kind that is not taken', p, p.locator('main [data-act=upload], main [data-act=add-doc], main [data-act=save-doc]').first()); }
    await open(p, '/attendance'); await p.locator('[data-tab=leave]').click();
    // 21 days a year; asking for three months
    await p.locator('[name=employee_id]').selectOption('1'); await p.locator('[name=starts_on]').fill(`${NOW.getFullYear() + 1}-02-01`); await p.locator('[name=ends_on]').fill(`${NOW.getFullYear() + 1}-04-30`);
    await save(p, act(p, 'send-leave'));          // asking is free, saying yes is not (docs/EMPLOYEES_AND_ATTENDANCE.md)
    await refused('approving three months out of 21 days', p, act(p, 'approve').first()); await picture(p, 'refused-leave');
    await p.locator('[name=starts_on]').fill('2027-03-10'); await p.locator('[name=ends_on]').fill('2027-03-01');
    await refused('a leave that ends before it starts', p, act(p, 'send-leave'), { quiet: true });
    await p.locator('[data-tab=grid]').click(); await p.locator('[data-cell]:not([disabled])').first().click(); await p.locator('[name=late_minutes]').fill('9999');
    await refused('9,999 minutes late', p, act(p, 'save'), { quiet: true }); await picture(p, 'refused-late');
});

// ── somebody else was faster ─────────────────────────────────────────────────────────────────────
await part('an old page: the record moved on meanwhile', where, async () => {
    const p = await go('reception'), other = await person(DEMO.branch);
    sql(`insert into queue_entries (company_id,branch_id,patient_id,doctor_id,queue_date,status,arrived_at,created_at) values (1,1,1,4,'${TODAY}','billing',now(),now())`);
    const q = one('select max(id) from queue_entries');
    await open(p, '/queue');
    const card = p.locator('.qcard', { hasText: 'Patient of Maadi' }).last();
    sql(`update queue_entries set status='done' where id=${q}`);           // the colleague completed him a moment ago
    await save(p, card.getByRole('button', { name: T.qu_act_billing }));
    await p.waitForTimeout(500);
    const frame = await p.locator('iframe').count();
    const seen = frame ? await p.frameLocator('iframe').first().locator('body').innerText() : await p.locator('body').innerText();
    await picture(p, 'stale-queue');
    check('queue: completing a patient a colleague has completed says so in the page', frame === 0 && flat(seen).includes(flat(T.qu_cannot_move)), `${frame ? 'a bare error page over the screen' : 'no message'}: ${flat(seen).slice(0, 160)}`);
    await other.close();
});

// ── quick hands: the invoice is saved as you type and issued before the first save is back ───────
await part('an invoice issued while it is still being saved', where, async () => {
    const p = await go('owner');
    let doubled = 0, seen = [];
    for (let i = 0; i < 8; i++) {
        sql(`insert into invoices (company_id,branch_id,patient_id,series_ym,seq,status,invoice_date,currency,exchange_rate,subtotal,total,patient_share,insurer_share,discount_type,discount_value,vat_rate,created_at) values (1,1,1,null,null,'draft','${TODAY}','EGP',1,0,0,0,0,'percent',0,14,now())`);
        const id = one('select max(id) from invoices');
        await open(p, `/invoices/${id}`);
        const sel = p.locator('main select', { has: p.locator('option[value="s:1"]') }).last();
        for (const s of ['s:1', 's:5']) { await sel.selectOption(s); await p.getByRole('button', { name: T.vs_add, exact: true }).click(); }
        await p.waitForRequest((r) => r.method() === 'PUT');                 // the page saves by itself 0.8 s after the last change
        await p.getByRole('button', { name: T.inv_issue }).last().click();   // and the person presses "issue" at that moment
        await settle(p, 600);
        const lines = one(`select concat(count(*),' lines, ',i.total,', ',i.status) from invoices i left join invoice_lines l on l.invoice_id=i.id where i.id=${id} group by i.id`);
        seen.push(lines); if (!/^2 lines, 750\.00/.test(lines)) doubled++;
    }
    check('eight invoices of 450 + 300: each has two lines and 750', doubled === 0, seen.join(' ; '));
    p.failed.length = 0;
});

// ── after saving: reload, back, and the same press again ─────────────────────────────────────────
await part('after a save: reload and back', where, async () => {
    const p = await go('accountant'), n = () => Number(one('select count(*) from supplier_bills'));
    const name = `Back supplier ${TAG}`;
    await open(p, '/bills'); await p.getByRole('button', { name: T.px_supplier_new }).first().click(); await put(p.locator('.mdl'), { [T.px_s_name]: name });
    saved('supplier, pressed twice', await save(p, T.save, { twice: true }), { once: false });
    check('supplier: one', one(`select count(*) from suppliers where name='${name}'`) === '1');
    await open(p, '/bills/new');
    const form = p.locator('main form').first(), before = n();
    await put(form, { [T.px_bf_supplier]: name, [T.px_bf_date]: TODAY, [T.px_bf_due]: TODAY, [T.px_bf_line_desc]: 'Gloves', [T.px_bf_line_amount]: 100 }); await by(p, 'px-line-category').first().selectOption({ index: 1 });
    saved('bill, pressed twice', await save(p, by(p, 'px-save'), { twice: true }), { once: false });
    check('bill: one', n() === before + 1, `${before} → ${n()}`);
    const url = p.url(); await p.reload(); await settle(p);
    check('bill: a reload saves nothing again', n() === before + 1 && p.url() === url);
    await p.goBack(); await settle(p); await p.waitForTimeout(300);
    const here = new URL(p.url()).pathname, again = by(p, 'px-save');
    if (here === '/bills/new' && await again.count() && await again.isEnabled()) {
        const r = await save(p, again);
        check('bill: back and "save" again does not record the same bill a second time without a word', n() === before + 1, `${n() - before} bills now: ${JSON.stringify(r)}`);
    } else check('bill: back leaves the saved form', true);
    const c = await go('reception'); await open(c, '/patients/create');
    await put(c.locator('main form').first(), { [T.pt_l_name_en]: `Twice ${TAG}`, [T.pt_l_gender]: T.pt_male, [T.pt_l_mobile]: `0114${TAG}0` });
    saved('patient, pressed twice', await save(c, T.pt_save, { twice: true }), { once: false });
    check('patient: one', one(`select count(*) from patients where name='Twice ${TAG}'`) === '1');
    await c.reload(); await settle(c); check('patient: still one after a reload', one(`select count(*) from patients where name='Twice ${TAG}'`) === '1');
});
await part('the same refusals on a phone in Arabic', where, async () => {
    const p = await go('accountant', { lang: 'ar', size: 'm' });
    await open(p, '/expenses'); await p.getByRole('button', { name: AR.px_exp_new }).first().click();
    await by(p, 'px-category').selectOption({ index: 1 }); await by(p, 'px-what').fill('أكثر من البنك'); await by(p, 'px-net').fill('99000000'); await by(p, 'px-from-bank').click();
    const w = await refused('Arabic, phone: an expense bigger than the bank', p, p.locator('.mdl button[type=submit]')); await picture(p, 'refused-expense-ar');
    check('Arabic, phone: the reason is in Arabic', w.every((x) => /[\u0600-\u06ff]/.test(x)), w.join(' | '));
    await open(p, '/doctors/4'); await p.locator('[name=percent]').fill('140');
    const x = await refused('Arabic, phone: a doctor share of 140%', p, act(p, 'save-terms')); await picture(p, 'refused-doctor-ar');
    check('Arabic, phone: no field name in English inside the reason', !x.some((m) => /[a-z_.]{4,}/i.test(m)), x.join(' | '));
});
void BEFORE; void near; void numbers; void pick; void ago;
await finish();

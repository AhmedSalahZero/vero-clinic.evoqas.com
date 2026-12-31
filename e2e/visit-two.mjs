// The visit when the net is slow, when a save is refused, and when two people work on it. Also the patient file: the allergy in its three states.
// Start from a fresh  bash e2e/reset.sh .
import { finish } from './kit.mjs';
import { AR, DEMO, T, check, menu, one, open, part, person, put, save, saved, say, settle, shot, sql, text } from './steps.mjs';

let at; const where = () => at;
const go = async (who, opt) => (at = await person(DEMO[who], opt));
const branch = one("select id from branches where code='MAADI'"), company = one("select id from companies where name='Vero Clinic Group'");
const doctor = one("select id from users where email='doctor@veroclinics.test'");
const consult = one(`select id from services where company_id=${company} and category='cons' and is_active=1 limit 1`);
const others = sql(`select id, name from services where company_id=${company} and category not in ('lab','rad','cons') and is_active=1 order by id limit 4`);
const labs = sql(`select id, name from services where company_id=${company} and category='lab' and is_active=1 order by id limit 3`);

let n = 0;
/** A patient with an open visit of Dr. Layla, with the consultation on it. */
function visit(name, file = {}) {
    n += 1;
    const more = { seq: 90000 + n, name, name_ar: `مريض ${n}`, gender: 'F', code: `J-${Date.now()}${n}`, phone: `0109000000${n}`, payer_type: 'cash', branch_id: branch, company_id: company, ...file };
    sql(`insert into patients (${Object.keys(more).join(',')}, created_at, updated_at) values (${Object.values(more).map((v) => `'${v}'`).join(',')}, now(), now())`);
    const patient = one(`select max(id) from patients where name='${name}'`);
    sql(`insert into visits (company_id, branch_id, patient_id, doctor_id, visit_date, status, chief_complaint, created_at, updated_at) values (${company}, ${branch}, ${patient}, ${doctor}, curdate(), 'open', 'Headache', now(), now())`);
    const id = one(`select max(id) from visits where patient_id=${patient}`);
    sql(`insert into visit_services (company_id, visit_id, service_id, name, unit_price, quantity, created_at, updated_at) select company_id, ${id}, id, name, price, 1, now(), now() from services where id=${consult}`);
    return { id, patient };
}
const services = (v) => sql(`select s.name from visit_services v join services s on s.id=v.service_id where v.visit_id=${v.id} order by v.id`).flat();
const orders = (v) => sql(`select s.name from visit_orders v join services s on s.id=v.service_id where v.visit_id=${v.id} order by v.id`).flat();
const status = (v) => one(`select status from visits where id=${v.id}`);
const note = (v, box = 'chief_complaint') => one(`select ${box} from visits where id=${v.id}`);

const tab = async (p, k) => { await p.locator('.tabs button', { hasText: (await p.getAttribute('html', 'lang')) === 'ar' ? AR[k] : T[k] }).first().click(); };
const add = async (p, id) => { const s = p.locator('select.inp.sm'); await s.selectOption(String(id)); await p.locator('button', { has: p.locator('svg'), hasText: /./ }).filter({ hasText: (await p.getAttribute('html', 'lang')) === 'ar' ? AR.vs_add : T.vs_add }).last().click(); };
const box = (p, i) => p.locator('main textarea').nth(i);
const quiet = async (p) => { await p.waitForTimeout(1100); await settle(p); };
/** The autosave requests wait this long before they reach the server. */
const slow = (p, ms) => p.route(/\/visits\/\d+(\/(services|orders|prescriptions))?$/, async (r) => { if (r.request().method() !== 'GET') await new Promise((ok) => setTimeout(ok, ms)); await r.continue().catch(() => {}); });
const stop = async (p, how) => { const f = (r) => (r.request().method() === 'GET' ? r.continue() : how(r)); await p.route(/\/visits\/\d+\/services$/, f); return () => p.unroute(/\/visits\/\d+\/services$/, f); };
const see = async (p, name) => { p.failed.length = 0; await shot(p, `visit-${name}`, { full: false }); };
const finishButton = (p, words = T) => p.getByRole('button', { name: words.vs_finish }).last();

await part('a slow net: two services, then Finish at once', where, async () => {
    const v = visit('Slow Net');
    const p = await go('doctor', { lang: 'en' });
    await open(p, `/visits/${v.id}?tab=b`); await slow(p, 2000); await tab(p, 'vs_tab_b');
    await add(p, others[0][0]); await p.waitForTimeout(1200);
    await add(p, others[1][0]); await p.waitForTimeout(1500);
    check('the second service stays on the screen while the first is answered', (await p.locator('tbody tr').count()) === 3, await p.locator('tbody').first().innerText());
    await see(p, 'slow-1366');
    await finishButton(p).click();
    await p.waitForTimeout(6000); await settle(p);
    check('both are saved', services(v).length === 3, services(v).join());
    check('and the visit is finished after them', status(v) === 'finished', status(v));
    check('the bill has the three', one(`select count(*) from invoice_lines l join invoices i on i.id=l.invoice_id where i.visit_id=${v.id}`) === '3', one(`select count(*) from invoice_lines l join invoices i on i.id=l.invoice_id where i.visit_id=${v.id}`));
});

for (const [size, lang, W] of [['d', 'en', T], ['m', 'ar', AR]]) await part(`Finish after a save that did not go through (${size}, ${lang})`, where, async () => {
    const v = visit(`Not Saved ${size}`);
    const p = await go('doctor', { lang, size });
    await open(p, `/visits/${v.id}`); await tab(p, 'vs_tab_b');
    const back = await stop(p, (r) => r.abort());
    await add(p, others[0][0]); await quiet(p);
    check('the top says it was not saved', (await text(p)).includes(W.vs_no_answer));
    await tab(p, 'vs_tab_c'); await box(p, 1).fill('Chest clear'); await quiet(p);
    check('another part that was saved does not hide it', (await text(p)).includes(W.vs_no_answer));
    await finishButton(p, W).click(); await quiet(p);
    check('the visit stays open', status(v) === 'open', status(v));
    check('and says why', (await p.locator('[data-finish-note]').innerText()).includes(W.vs_finish_no_answer), await text(p));
    const seen = await p.locator('[data-finish-note]').evaluate((e) => { const r = e.getBoundingClientRect(); return e.contains(document.elementFromPoint(r.left + r.width / 2, r.top + 4)) && e.contains(document.elementFromPoint(r.left + r.width / 2, r.bottom - 4)); });
    check('and the reason is in sight, not under a bar', seen);
    await see(p, `finish-no-answer-${size}-${lang}`);
    await back();

    sql(`update services set is_active=0 where id=${others[0][0]}`);
    await finishButton(p, W).click(); await quiet(p);
    check('a service switched off meanwhile is refused by name', status(v) === 'open' && (await p.locator('[data-finish-note]').innerText()).includes(say(W.vs_finish_not_saved, { tab: W.vs_tab_b })), await text(p));
    check('its tab is open', await p.locator('select.inp.sm').isVisible());
    await p.evaluate(() => window.scrollTo(0, 0)); await see(p, `finish-refused-${size}-${lang}`);
    sql(`update services set is_active=1 where id=${others[0][0]}`);
    await finishButton(p, W).click(); await quiet(p);
    check('then it finishes with everything', status(v) === 'finished' && services(v).length === 2 && note(v, 'examination') === 'Chest clear', `${status(v)} ${services(v)}`);
    p.failed.length = 0;
});

await part('nurse and doctor on one visit', where, async () => {
    const v = visit('Two People');
    const d = await go('doctor', { lang: 'en' }); await open(d, `/visits/${v.id}`);
    const u = await go('nurse', { lang: 'en' }); await open(u, `/visits/${v.id}`);
    await tab(u, 'vs_tab_b'); await add(u, others[1][0]); await quiet(u);
    await tab(d, 'vs_tab_b'); await add(d, others[2][0]); await quiet(d);
    check('a service from each', services(v).length === 3, services(v).join());
    check('the doctor sees the one of the nurse', (await d.locator('tbody').first().innerText()).includes(others[1][1]));
    await tab(u, 'vs_tab_r'); await u.locator('.dxbox input').last().fill('Panadol 500 mg'); await u.locator('.dxbox button.btn').last().click(); await quiet(u);
    await tab(d, 'vs_tab_r'); await d.locator('.dxbox input').last().fill('Omeprazole 20 mg'); await d.locator('.dxbox button.btn').last().click(); await quiet(d);
    check('a drug from each', one(`select count(*) from visit_prescriptions where visit_id=${v.id}`) === '2', one(`select count(*) from visit_prescriptions where visit_id=${v.id}`));
    await u.getByRole('button', { name: T.vs_vitals_edit }).click();
    await put(u.locator('.sticky form'), { [T.vs_pulse]: 76 }); await save(u, T.vs_vitals_save);
    await d.getByRole('button', { name: T.vs_vitals_edit }).click();
    await put(d.locator('.sticky form'), { [T.vs_spo2]: 98 }); await save(d, T.vs_vitals_save);
    check('a measurement from each', (sql(`select pulse, spo2 from visit_vitals where visit_id=${v.id}`)[0] ?? []).join() === '76,98', JSON.stringify(sql(`select pulse, spo2 from visit_vitals where visit_id=${v.id}`)));
    at = d; await see(d, 'nurse-and-doctor-1366');
});

for (const [size, lang, W] of [['d', 'en', T], ['m', 'ar', AR]]) await part(`two people in one box (${size}, ${lang})`, where, async () => {
    const v = visit(`One Box ${size}`);
    const u = await go('nurse', { lang: 'en' }); await open(u, `/visits/${v.id}`);
    const d = await go('doctor', { lang, size }); await open(d, `/visits/${v.id}`);
    await box(u, 0).fill('Headache for 3 days, took Panadol'); await quiet(u);
    await box(d, 0).fill('Migraine on the left side'); await quiet(d);
    check('the text of the nurse is still in the file', note(v) === 'Headache for 3 days, took Panadol', note(v));
    check('the doctor reads it under the box', (await d.locator('[data-theirs]').innerText()).includes('took Panadol'));
    check('his own text is still in the box', (await box(d, 0).inputValue()) === 'Migraine on the left side');
    await see(d, `one-box-${size}-${lang}`);
    await box(d, 0).fill('Migraine on the left side. Headache for 3 days, took Panadol'); await quiet(d);
    check('the next save goes through', note(v) === 'Migraine on the left side. Headache for 3 days, took Panadol', note(v));
    await d.locator('[data-theirs] button').click();
    check('the note is closed by its cross', (await d.locator('[data-theirs]').count()) === 0);
    check('nothing is said to be unsaved', !(await text(d)).includes(W.vs_not_saved));
});

await part('a started test unticked together with a new test ticked', where, async () => {
    const v = visit('Lab Started');
    const d = await go('doctor', { lang: 'en' }); await open(d, `/visits/${v.id}`); await tab(d, 'vs_tab_o');
    const row = (i) => d.locator('button.ordrow', { hasText: labs[i][1] }).first();
    await row(0).click(); await quiet(d);
    const l = await go('lab', { lang: 'en' }); await open(l, `/investigations/${one(`select id from investigations where visit_id=${v.id}`)}`);
    saved('the lab takes the sample', await save(l, l.locator('[data-act=start]')));
    await row(0).click(); await row(1).click(); await quiet(d);
    check('the started one stays and the new one is saved', orders(v).sort().join() === [labs[0][1], labs[1][1]].sort().join(), orders(v).join());
    const number = one(`select number from investigations where visit_id=${v.id} order by id limit 1`);
    check('the reason is on the screen', (await text(d)).includes(number), await text(d));
    at = d; await see(d, 'started-test-1366');
    await finishButton(d).click(); await quiet(d);
    check('Finish works', status(v) === 'finished', status(v));
});

await part('leaving with unsaved edits, Back, and writing on', where, async () => {
    const v = visit('Leaving');
    const p = await go('doctor', { lang: 'en' }); await open(p, `/visits/${v.id}`);
    const asked = []; let yes = false; p.removeAllListeners('dialog'); p.on('dialog', (d) => { asked.push(d.message()); return yes || d.type() === 'beforeunload' ? d.accept() : d.dismiss(); });
    await box(p, 0).fill('Typed and left at once'); await menu(p, '/patients'); await settle(p);
    check('what was typed a moment before is saved, without a question', note(v) === 'Typed and left at once' && !asked.length, `${note(v)} ${asked}`);

    await p.goBack(); await p.waitForURL(/visits/); await quiet(p);
    check('Back shows the saved text', (await box(p, 0).inputValue()) === 'Typed and left at once', await box(p, 0).inputValue());
    await box(p, 0).fill('Typed and left at once, then more'); await quiet(p);
    check('and writing goes on, with no word of another person', note(v) === 'Typed and left at once, then more' && !(await p.locator('[data-theirs]').count()), note(v));

    await tab(p, 'vs_tab_b'); const back = await stop(p, (r) => r.abort());
    await add(p, others[0][0]); await quiet(p);
    await p.locator('aside a[href$="/patients"], .side a[href$="/patients"], nav a[href$="/patients"]').first().click(); await p.waitForTimeout(500);
    check('a part that was not saved is asked about', asked.at(-1) === T.vs_leave_unsaved && p.url().includes('/visits/'), `${asked} ${p.url()}`);
    await back(); yes = true;
    await menu(p, '/patients'); await settle(p);
    check('and it is tried once more on the way out', services(v).length === 2, services(v).join());
    p.failed.length = 0;
});

for (const [size, lang, W] of [['d', 'en', T], ['d', 'ar', AR], ['m', 'en', T], ['m', 'ar', AR]]) await part(`the allergy in its three states (${size}, ${lang})`, where, async () => {
    const p = await go('doctor', { lang, size });
    for (const [state, file, words] of [['written', { allergies: 'Penicillin' }, 'Penicillin'], ['none', { no_known_allergies: 1 }, W.pt_no_allergy], ['not-asked', { date_of_birth: one('select date_sub(curdate(), interval 100 day)') }, W.pt_allergy_not_asked]]) {
        const v = visit(`Allergy ${state} ${size}${lang}`, file);
        await open(p, `/visits/${v.id}`);
        check(`visit: ${state}`, (await text(p)).includes(words), (await text(p)).slice(0, 200));
        await see(p, `allergy-${state}-${size}-${lang}`);
        await open(p, `/patients/${v.patient}?tab=mh`);
        check(`patient file: ${state}`, (await text(p, '.pbanner')).includes(words), await text(p, '.pbanner'));
        await see(p, `file-${state}-${size}-${lang}`);
        if (state === 'not-asked') {
            check('a baby has months', (await text(p, '.pbanner')).includes(say(W.pt_age_months_few, { n: 3 })), await text(p, '.pbanner'));
            await open(p, `/patients/${v.patient}/edit`);
            await p.locator('[data-no-allergy] .cb').click(); await p.locator('[data-no-allergy]').scrollIntoViewIfNeeded();
            await see(p, `form-allergy-${size}-${lang}`);
            saved('the tick', await save(p, p.locator('main form button[type=submit]')));
            check('asked, none known', one(`select no_known_allergies from patients where id=${v.patient}`) === '1' && (await text(p, '.pbanner')).includes(W.pt_no_allergy));
        }
    }
});

await part('two people on one patient file and on one lab result', where, async () => {
    const v = visit('File Of Two');
    const r = await go('reception', { lang: 'en' }); await open(r, `/patients/${v.patient}/edit`);
    const d = await go('doctor', { lang: 'en' }); await open(d, `/patients/${v.patient}/edit`);
    await put(d.locator('main form'), { [T.pt_l_allergies]: 'Penicillin', [T.pt_l_address]: 'Dokki' }); saved('the doctor', await save(d, d.locator('main form button[type=submit]')));
    await put(r.locator('main form'), { [T.pt_l_mobile]: '01223334444', [T.pt_l_address]: 'Maadi' }); await save(r, r.locator('main form button[type=submit]'));
    at = r;
    check('the same box is refused once, with what it holds now', (await text(r)).includes(say(T.pt_changed_meanwhile, { now: 'Dokki' })), await text(r));
    await see(r, 'file-clash-1366');
    await save(r, r.locator('main form button[type=submit]'));
    check('the second save goes through and the allergy is still there', sql(`select allergies, address, phone from patients where id=${v.patient}`)[0].join() === 'Penicillin,Maadi,01223334444', sql(`select allergies, address, phone from patients where id=${v.patient}`)[0].join());

    await open(d, `/visits/${v.id}`); await tab(d, 'vs_tab_o'); await d.locator('button.ordrow', { hasText: labs[0][1] }).first().click(); await quiet(d);
    const inv = one(`select id from investigations where visit_id=${v.id}`);
    const l = await go('lab', { lang: 'en' }); await open(l, `/investigations/${inv}`);
    await open(d, `/investigations/${inv}`);
    const value = (p) => p.locator('main input[name^=value-]').first();
    await value(l).fill('13'); saved('the lab', await save(l, l.locator('[data-act=save]')));
    await value(d).fill('12'); await save(d, d.locator('[data-act=save]'));
    check('the same result is refused once', (await text(d)).includes(say(T.pt_changed_meanwhile, { now: '13' })), await text(d));
    at = d; await see(d, 'lab-clash-1366');
    await save(d, d.locator('[data-act=save]'));
    check('then saved', one(`select value from investigation_results where investigation_id=${inv} order by id limit 1`) === '12');
});

await finish();

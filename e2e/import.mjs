// Moving in from Excel: patients, services and the opening balances of a new clinic. The totals after the import equal the totals of the files.
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { finish } from './kit.mjs';
import { BEFORE, NOW, PLATFORM, T, check, menu, near, newClinic, follow, numbers, one, open, part, person, put, save, saved, sees, settle, shot, sql, text } from './steps.mjs';

const TAG = String(Date.now()).slice(-6), CLINIC = `Moving Clinic ${TAG}`, OWNER = `mover.${TAG}@nile.test`;
const DIR = `${process.env.JOURNEY_SHOTS || 'storage/e2e-run'}/files`; mkdirSync(DIR, { recursive: true });
/** A real workbook, written the way Excel does (numbers as numbers). */
const workbook = (name, rows) => {
    const path = `${DIR}/${name}`;
    writeFileSync(path, execFileSync('php', ['-r', "require 'vendor/autoload.php'; echo App\\Support\\XlsxWriter::build([['name' => 'Data', 'rows' => json_decode(stream_get_contents(STDIN), true)]]);"], { input: JSON.stringify(rows), maxBuffer: 1e8 }));
    return path;
};
const act = (p, id) => p.locator(`[data-act="${id}"]`);
const tile = async (p, id) => numbers(await p.locator(`[data-tile="${id}"]`).innerText()).pop();
const upload = async (p, file) => { await p.locator('[data-file]').setInputFiles(file); return save(p, act(p, 'upload')); };
let page; const where = () => page;
let company;

await part('a new clinic to move into', where, async () => {
    const boss = page = await person(PLATFORM);
    const form = await newClinic(boss, { name: CLINIC, nameAr: 'عيادة منتقلة', email: OWNER, users: 3, price: 100, ends: `${NOW.getFullYear() + 1}-06-30` });
    saved('clinic', await save(boss, form.getByRole('button', { name: T.create_organization_btn })));
    company = one(`select id from companies where name='${CLINIC}'`);
    page = await person(OWNER);
    await menu(page, '/insurers'); await follow(page, '/insurers/create');
    await put(page.locator('main form').first(), { [T.ins_l_name]: 'Move Insurance' });
    saved('insurer', await save(page, page.locator('main form button[type=submit]').first()));
    await menu(page, '/bills');
    await page.getByRole('button', { name: T.px_supplier_new }).first().click();
    await put(page.locator('.mdl'), { [T.px_s_name]: 'Move Medical' });
    saved('supplier', await save(page, T.save));
});

// 8 rows: 5 good, one written twice (the same phone with +20), one with an unknown gender, one born next year
const PATIENTS = [
    ['الاسم', 'الاسم بالعربية', 'الجنس', 'الموبايل', 'تاريخ الميلاد', 'الرقم القومي', 'البريد الإلكتروني', 'شركة التأمين', 'رقم العضوية', 'ملاحظات قديمة'],
    ['Sara Adel', 'سارة عادل', 'أنثى', '01001234567', '21/05/1990', '29005211234567', 'sara@nile.test', '', '', 'x'],
    ['Omar Said', 'عمر سعيد', 'ذكر', '01112345678', '1984-11-02', '', '', 'Move Insurance', 'MV-9', ''],
    ['', 'هدى بلا اسم إنجليزي', 'F', '٠١٢٢٢٢٢٢٢٢٢', '', '', '', '', '', ''],
    ['Mina George', 'مينا', 'M', '01555555555', '', '', '', '', '', ''],
    ['Laila Zaki', 'ليلى', 'F', '01000000099', '', '', '', '', '', ''],
    ['Sara again', 'سارة', 'F', '+201001234567', '', '', '', '', '', ''],
    ['Bad Gender', 'خطأ', 'X', '01000000098', '', '', '', '', '', ''],
    ['Not born', 'خطأ', 'M', '01000000097', `01/01/${NOW.getFullYear() + 1}`, '', '', '', '', ''],
];
await part('patients from Excel, with Arabic headings', where, async () => {
    const p = page;
    await menu(p, '/patients'); await follow(p, '/imports/patients');
    const [template] = await Promise.all([p.waitForEvent('download'), act(p, 'template').click()]);
    check('patients: the template is an Excel file', /\.xlsx$/.test(template.suggestedFilename()), template.suggestedFilename());
    p.failed.length = 0;
    await upload(p, workbook('patients.xlsx', PATIENTS));
    const got = [await tile(p, 'new'), await tile(p, 'duplicate'), await tile(p, 'error'), await tile(p, 'total')].join('/');
    check('patients: 5 new, 1 already here, 2 problems, 8 rows', got === '5/1/2/8', got);
    check('patients: nothing is saved yet', one(`select count(*) from patients where company_id=${company}`) === '0');
    const why = (await p.locator('[data-row][data-status=error]').allInnerTexts()).join(' ');
    check('patients: each problem says why', /Gender/i.test(why) && /birth/i.test(why), why);
    check('patients: the column nobody knows is named', (await p.locator('[data-ignored]').innerText()).includes('ملاحظات قديمة'));
    await shot(p, 'import-1-patients');
    saved('patients: added, pressed twice', await save(p, act(p, 'commit'), { twice: true }));
    check('patients: 5 in the database', one(`select count(*) from patients where company_id=${company}`) === '5', one(`select count(*) from patients where company_id=${company}`));
    const omar = sql(`select p.code, y.payer_type from patients p left join patient_payers y on y.patient_id=p.id where p.company_id=${company} and p.name='Omar Said'`)[0];
    check('patients: Omar is paid for by his insurer', omar?.[1] === 'insurance', String(omar));
    await menu(p, '/patients');
    const list = await text(p);
    check('patients: all five in the list', ['Sara Adel', 'Omar Said', 'هدى بلا اسم إنجليزي', 'Mina George', 'Laila Zaki'].every((n) => list.includes(n)) && !list.includes('Bad Gender'), list);
    await follow(p, '/imports/patients');
    await upload(p, `${DIR}/patients.xlsx`);
    check('patients: the same file again adds nothing', (await tile(p, 'new')) === 0 && (await tile(p, 'duplicate')) === 6, await text(p, '[data-tiles]'));
    check('patients: no button to add nothing', (await act(p, 'commit').count()) === 0);
});

// 4 good: 300 + 1,250.50 + 900 + 0 = 2,450.50; a price in words and a kind nobody knows are refused
const SERVICES = 'Name;Arabic name;Category;Price;Cost;Minutes;Taxable;In use\nMoved consultation;كشف;Consultation;300;80;20;No;Yes\nMoved laser;ليزر;Skin;"1,250.50";;30;Yes;Yes\nMoved scan;أشعة;Imaging;٩٠٠;;;;\nMoved follow-up;متابعة;Consultation;0;;10;No;No\nBad price;خطأ;Dental;cheap;;;;\nBad kind;خطأ;Cooking;100;;;;\nmoved LASER;مكرر;Skin;5;;;;\n';
await part('services from a CSV file', where, async () => {
    const p = page;
    writeFileSync(`${DIR}/services.csv`, SERVICES);
    await menu(p, '/services'); await follow(p, '/imports/services');
    await upload(p, `${DIR}/services.csv`);
    const got = [await tile(p, 'new'), await tile(p, 'duplicate'), await tile(p, 'error'), await tile(p, 'total')].join('/');
    check('services: 4 new, 1 repeated, 2 problems, 7 rows', got === '4/1/2/7', got);
    saved('services: added', await save(p, act(p, 'commit')));
    check('services: 4, worth 2,450.50 together as in the file', one(`select concat(count(*),'/',sum(price)) from services where company_id=${company}`) === '4/2450.50', one(`select concat(count(*),'/',sum(price)) from services where company_id=${company}`));
    await menu(p, '/services');
    sees('services: the list', await text(p, 'table'), 300, 1250.5, 900);
    await shot(p, 'import-2-services');
});

// owing 450 + 550.75 = 1,000.75; advance 200; insurer 18,000; supplier 7,300; machine 120,000 of which 40,000 written off
const code = (name) => one(`select code from patients where company_id=${company} and name='${name}'`);
await part('opening balances from Excel', where, async () => {
    const p = page;
    const rows = [['Kind', 'Name', 'Patient number', 'Amount', 'Group', 'Cost', 'Accumulated'],
        ['Owing', '', code('Sara Adel'), 450], ['Owing', 'Mina George', '', '550.75'], ['Advance', 'Laila Zaki', '', 200], ['Insurer', 'Move Insurance', '', 18000], ['Supplier', 'Move Medical', '', 7300],
        ['Equipment', 'Ultrasound', '', '', 'Medical', 120000, 40000], ['Owing', 'Nobody Known', '', 100]];
    await menu(p, '/opening-balances'); await follow(p, '/imports/opening');
    await upload(p, workbook('opening.xlsx', rows));
    const got = [await tile(p, 'new'), await tile(p, 'error'), await tile(p, 'total')].join('/');
    check('opening: 6 good, 1 patient not found', got === '6/1/7', got);
    await act(p, 'use').click(); await p.waitForURL(/opening-balances\?import=/); await settle(p);
    check('opening: nothing is saved by the import', one(`select count(*) from journal_entries where company_id=${company}`) === '0');
    await p.locator('[data-test="ob-date"]').fill(`${BEFORE}-01`);
    await p.locator('[data-test="ob-cash"]').first().fill('2500');
    await p.locator('[data-test="ob-bank"]').fill('10000');
    // have: 2,500 + 10,000 + 1,000.75 + 18,000 + 80,000 = 111,500.75; owe: 200 + 7,300; the owners: 104,000.75
    sees('opening: the summary equals the file', await text(p, '[data-test="ob-summary"]'), 1000.75, 18000, 80000, 111500.75, 7500, 104000.75);
    await shot(p, 'import-3-opening');
    saved('opening: saved, pressed twice', await save(p, p.locator('[data-test="ob-save"]'), { twice: true }));
    const books = Object.fromEntries(sql(`select a.code, sum(l.debit-l.credit) from journal_lines l join journal_entries e on e.id=l.journal_entry_id join accounts a on a.id=l.account_id where e.company_id=${company} group by a.code`));
    check('opening: once in the books, and they balance', near(Object.values(books).reduce((a, b) => a + Number(b), 0), 0) && Object.values(books).some((v) => near(v, 18000)) && Object.values(books).some((v) => near(v, -104000.75)), JSON.stringify(books));
    await open(p, '/aging');
    sees('opening: who owes us', await text(p), 1000.75);
    await open(p, '/statements');
    await p.getByRole('button', { name: 'What we own and owe' }).first().click(); await settle(p);
    sees('opening: what we own and owe', await text(p), 111500.75, 104000.75);
});
await part('files that cannot be read', where, async () => {
    const p = page;
    await open(p, '/imports/patients');
    const tries = [['words.xlsx', 'this is not a workbook'], ['headings.csv', 'Name,Phone\nX,010\n'], ['empty.csv', 'Name,Gender,Phone\n'], ['photo.pdf', '%PDF-1.4']];
    for (const [name, body] of tries) {
        writeFileSync(`${DIR}/${name}`, body);
        await open(p, '/imports/patients');
        const r = await upload(p, `${DIR}/${name}`);
        const told = [...r.errors, r.toast, ...(await p.locator('[data-fatal]').allInnerTexts())].filter(Boolean);
        check(`${name}: refused, and it says why`, told.length > 0 && r.failed.length === 0 && (await act(p, 'commit').count()) === 0, JSON.stringify(r));
    }
    // "a cell is never guessed": a written-off amount in words must be a problem, not zero
    await open(p, '/imports/opening');
    await upload(p, workbook('machine.xlsx', [['Kind', 'Name', 'Group', 'Cost', 'Accumulated'], ['Equipment', 'Old chair', 'Medical', 5000, 'about half'], ['Equipment', 'New chair', 'Medical', 5000, 2500]]));
    const got = [await tile(p, 'new'), await tile(p, 'error')].join('/');
    check('opening: a written-off amount in words is a problem, not zero', got === '1/1', got);
});
await part('a wrong opening balance is cleared', where, async () => {
    const p = page;
    await menu(p, '/opening-balances');
    await p.getByRole('button', { name: T.ob_clear, exact: true }).click(); await p.locator('[data-test="ob-reason"]').fill('Wrong bank');
    saved('opening: cleared, pressed twice', await save(p, p.locator('[data-test="ob-clear-confirm"]'), { twice: true }));
    const left = Number(one(`select sum(abs(b)) from (select sum(l.debit-l.credit) b from journal_lines l join journal_entries e on e.id=l.journal_entry_id where e.company_id=${company} group by l.account_id) x`));
    check('opening: every account is back to zero', near(left, 0), left);
    check('opening: marked as cleared', one(`select status from opening_balances where company_id=${company} order by id desc limit 1`) === 'cleared');
});
await finish();

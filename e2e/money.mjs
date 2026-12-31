// Cash and bank: the day's cash to the bank, the owner's money, paying the insurance authority, voiding, on a desk and on a phone. Start from reset.sh.
import { execFileSync } from 'node:child_process';
import { check, finish, shot, text } from './kit.mjs';
import { AR, DEMO, T, menu, one, open, part, person, rows, save, saved, sees } from './steps.mjs';

const by = (p, name) => p.locator(`[data-test="${name}"]`);
const on = (code, branch = '') => Number(one(`select coalesce(sum(l.debit-l.credit),0) from journal_lines l join journal_entries e on e.id=l.journal_entry_id join accounts a on a.id=l.account_id where e.company_id=1 and a.code='${code}' ${branch && `and e.branch_id=${branch}`}`));
const books = () => [on('1000', 1), on('1010'), on('3100'), on('3200'), on('2210')];
const moved = (name, before, ...by_) => { const now = books(), want = before.map((v, i) => v + by_[i]); check(`books: ${name}`, now.every((v, i) => Math.abs(v - want[i]) < 0.005), `${now} instead of ${want}`); };
const post = (memo, debit, credit, amount) => execFileSync('php', ['artisan', 'tinker', `--execute=App\\Services\\JournalService::post(1, today()->toDateString(), "${memo}", [["account"=>"${debit}","debit"=>${amount},"credit"=>0],["account"=>"${credit}","debit"=>0,"credit"=>${amount}]], null, 1);`]);
const fill = async (p, kind, amount, place) => {
    await by(p, 'mv-new').click(); await by(p, `mv-kind-${kind}`).click();
    if (place) await by(p, `mv-place-${place}`).click();
    await by(p, 'mv-amount').fill(String(amount));
    if (await by(p, 'mv-branch').count()) await by(p, 'mv-branch').selectOption('1');
};
post('Cash', '1000', '3000', 12000); post('Payroll', '5210', '2210', 300);

const a = await person(DEMO.owner), m = await person(DEMO.accountant, { lang: 'ar', size: 'm' }), b = await person(DEMO.branch, { lang: 'ar' }), c = await person(DEMO.cashier, { lang: 'ar' });
let where = a, shift, id, was;

await part('the screen opens from the menu', () => where, async () => {
    await menu(a, '/money');
    check('the title', (await text(a)).includes(T.mv_title)); sees('the bank', await text(a), on('1010')); sees('owed to the authority', await text(a), 300);
    await shot(a, 'money-1-empty');
});
await part('the cash of the day to the bank, pressed twice', () => where, async () => {
    was = books(); const before = rows('money_movements'); await fill(a, 'to_bank', 9000);
    if (await by(a, 'mv-drawer').count()) await by(a, 'mv-drawer').selectOption('safe');
    await by(a, 'mv-ref').fill('DEP-77'); await shot(a, 'money-2-form', { full: false });
    saved('to the bank', await save(a, by(a, 'mv-save'), { twice: true }));
    check('one movement', rows('money_movements') === before + 1); moved('9,000 left the cash for the bank', was, -9000, 9000, 0, 0, 0);
    check('the list shows it', (await by(a, 'mv-row').first().innerText()).includes('DEP-77')); await shot(a, 'money-3-list');
});
await part('more than there is', () => where, async () => {
    was = books(); await fill(a, 'owner_out', 99999999, 'bank');
    const r = await save(a, by(a, 'mv-save')); check('refused under the amount', r.errors.length > 0, JSON.stringify(r)); moved('nothing', was, 0, 0, 0, 0, 0); await shot(a, 'money-4-refused', { full: false });
    await a.reload();
});
await part('the owner puts money in and takes some out', () => where, async () => {
    was = books(); await open(a, '/money'); await fill(a, 'owner_in', 2000, 'bank'); saved('put in', await save(a, by(a, 'mv-save')));
    await fill(a, 'owner_out', 500, 'bank'); saved('taken', await save(a, by(a, 'mv-save'))); moved('2,000 in and 500 out', was, 0, 1500, -2000, 500, 0);
});
await part('from the drawer of a cashier, on a phone in Arabic', () => where, async () => {
    where = c; await open(c, '/cashier'); await c.locator('main form input[type=number]').first().fill('500'); saved('shift', await save(c, c.locator('main form button[type=submit]').first()));
    [shift, id] = [one("select number from cashier_shifts where status='open' order by id desc limit 1"), one("select id from cashier_shifts where status='open' order by id desc limit 1")];
    where = m; was = books(); await open(m, '/money'); await fill(m, 'to_bank', 200);
    check('nothing is chosen and Save waits', await by(m, 'mv-drawer').inputValue() === '' && await by(m, 'mv-save').isDisabled());
    await by(m, 'mv-drawer').selectOption(id); await by(m, 'mv-drawer').scrollIntoViewIfNeeded(); await shot(m, 'money-5-phone', { full: false });
    saved('from the drawer', await save(m, by(m, 'mv-save'))); check('on the shift', one('select shift_id from money_movements order by id desc limit 1') === id); moved('200 to the bank', was, -200, 200, 0, 0, 0);
    await shot(m, 'money-6-phone-list');
    where = c; await open(c, '/cashier'); sees('the drawer holds 300', await text(c), 300); await shot(c, 'money-7-cashier');
});
await part('paying the insurance authority: what is owed is offered', () => where, async () => {
    where = a; was = books(); await open(a, '/money'); await by(a, 'mv-new').click(); await by(a, 'mv-kind-insurance').click(); await by(a, 'mv-place-bank').click();
    check('300 is offered', Number(await by(a, 'mv-amount').inputValue()) === 300); await by(a, 'mv-amount').fill('301');
    const r = await save(a, by(a, 'mv-save')); check('more than is owed is refused', r.errors.length > 0, JSON.stringify(r));
    await by(a, 'mv-amount').fill('300'); saved('paid', await save(a, by(a, 'mv-save'))); moved('300 less in the bank, nothing owed', was, 0, -300, 0, 0, 300);
});
await part('voiding', () => where, async () => {
    was = books(); await open(a, '/money'); await a.locator('tr', { hasText: 'DEP-77' }).locator('[data-test="mv-void"]').click();
    check('a reason is needed', await by(a, 'mv-void-confirm').isDisabled()); await by(a, 'mv-reason').fill('Deposited tomorrow'); await shot(a, 'money-8-void', { full: false });
    saved('voided', await save(a, by(a, 'mv-void-confirm'))); moved('the 9,000 is cash again', was, 9000, -9000, 0, 0, 0);
    check('no Void on it any more', await a.locator('tr', { hasText: 'DEP-77' }).locator('[data-test="mv-void"]').count() === 0);
});
await part('search, kind and status, from the middle of the page', () => where, async () => {
    await by(a, 'mv-f-kind').selectOption('owner_in'); await a.waitForTimeout(600); check('one row of this kind', await by(a, 'mv-row').count() === 1); check('it is in the address', a.url().includes('kind=owner_in'));
    await a.reload(); check('and stays after loading again', await by(a, 'mv-row').count() === 1 && await by(a, 'mv-f-kind').inputValue() === 'owner_in');
    await open(a, '/money'); await a.evaluate(() => window.scrollTo(0, 200)); const y = await a.evaluate(() => window.scrollY);
    await by(a, 'mv-q').fill('DEP-77'); await a.waitForTimeout(900); check('found by its reference', await by(a, 'mv-row').count() === 1);
    check('the page stays where it was', (await a.evaluate(() => window.scrollY)) <= y);
});
await part('a branch manager: cash and bank only, his branch only', () => where, async () => {
    where = b; await open(b, '/money'); await by(b, 'mv-new').click();
    check('two kinds', await b.locator('[data-test^="mv-kind-"]').count() === 2); check('no branch to choose', await by(b, 'mv-branch').count() === 0);
    check('the money of the owner is not listed', !(await text(b)).includes(AR.mv_k_owner_in)); await shot(b, 'money-9-manager', { full: false });
});
await part('a cashier may not open it', () => where, async () => {
    where = c; const r = await c.goto('/money'); check('refused', r.status() === 403, String(r.status())); c.failed.length = 0;
});
await finish();

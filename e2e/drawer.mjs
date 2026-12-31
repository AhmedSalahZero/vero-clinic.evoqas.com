// An expense paid from the drawer of a cashier: recorded during the shift and after it, voided, on a desk and on a phone. Start from reset.sh.
import { execFileSync } from 'node:child_process';
import { as, check, finish, shot, text } from './kit.mjs';
import { AR, DEMO, one, open, part, save, saved, say, sees, settle } from './steps.mjs';

const by = (p, name) => p.locator(`[data-test="${name}"]`);
const cash = () => Number(one("select sum(l.debit-l.credit) from journal_lines l join journal_entries e on e.id=l.journal_entry_id join accounts a on a.id=l.account_id where a.code='1000' and e.branch_id=1"));
const short = () => Number(one("select coalesce(sum(l.debit-l.credit),0) from journal_lines l join accounts a on a.id=l.account_id where a.code='5910'"));
const count = () => Number(one('select count(*) from expenses'));
const offers = (p) => by(p, 'px-drawer').locator('option').allInnerTexts();
const confirm = (p) => p.locator('.mdl button[type=submit]');
const fill = async (p, what, net) => {
    await p.locator('[data-test="px-new"]').click();
    if (await by(p, 'px-category').locator('option').count() > 1) await by(p, 'px-category').selectOption({ index: 1 });
    await by(p, 'px-what').fill(what); await by(p, 'px-net').fill(String(net));
};
/** The whole control and its focus ring are inside the window. */
const whole = async (p, name) => {
    await by(p, name).focus();
    const r = await by(p, name).evaluate((e) => { const a = e.getBoundingClientRect(), b = e.closest('.mc').getBoundingClientRect(); return [a.left - b.left, b.right - a.right]; });
    check(`${name}: not cut at the edge`, r.every((x) => x >= 3), r.join(' / '));
};
execFileSync('php', ['artisan', 'tinker', '--execute=App\\Services\\JournalService::post(1, today()->toDateString(), "Cash", [["account"=>"1000","debit"=>5000,"credit"=>0],["account"=>"3000","debit"=>0,"credit"=>5000]], null, 1);']);

const before = cash();
const c = await as(DEMO.cashier), a = await as(DEMO.owner, { lang: 'en' }), m = await as(DEMO.accountant, { size: 'm' });
let where = c, shift, id;

await part('the cashier opens a shift with 500', () => where, async () => {
    await open(c, '/cashier');
    await c.locator('main form input[type=number]').first().fill('500'); saved('shift', await save(c, c.locator('main form button[type=submit]').first()));
    [shift, id] = [one("select number from cashier_shifts where cashier_id=9 and status='open'"), one("select id from cashier_shifts where cashier_id=9 and status='open'")];
});
await part('electricity from the drawer, on a desk in English', () => where, async () => {
    where = a; await open(a, '/expenses'); await a.evaluate(() => window.scrollTo(0, 300)); const y = await a.evaluate(() => window.scrollY);
    await fill(a, 'Electricity', 400);
    check('nothing is chosen and Save waits', (await by(a, 'px-drawer').inputValue()) === '' && await by(a, 'px-save').isDisabled());
    const all = await offers(a); check('the drawer is offered with what it holds', all.some((o) => o.includes(shift) && o.includes('500')), all.join(' | '));
    await whole(a, 'px-drawer'); await shot(a, 'drawer-1-choose', { full: false });
    await by(a, 'px-drawer').selectOption(id);
    await a.locator('.mdl select').last().waitFor();
    const branch = by(a, 'px-branch');
    if (await branch.count()) { await branch.selectOption('2'); check('another branch drops the choice', (await by(a, 'px-drawer').inputValue()) === ''); await branch.selectOption('1'); await by(a, 'px-drawer').selectOption(id); }
    saved('expense', await save(a, by(a, 'px-save'), { twice: true }));
    check('one expense, on the shift', one(`select count(*) from expenses where shift_id=${id} and total=400`) === '1');
    check('the list says which shift', (await by(a, 'px-expense').first().innerText()).includes(shift));
    check('the page stays where it was', Math.abs((await a.evaluate(() => window.scrollY)) - y) <= 5);
    await shot(a, 'drawer-2-list');
    await a.reload(); await settle(a); await fill(a, 'Too much', 100.5); await by(a, 'px-drawer').selectOption(id);
    const no = await save(a, by(a, 'px-save')); check('more than the drawer holds is refused, with the amount', no.errors.some((e) => e.includes('100.00')), JSON.stringify(no)); await shot(a, 'drawer-3-refused', { full: false });
});
await part('the cashier sees it and closes 60 short', () => where, async () => {
    where = c; await open(c, '/cashier'); sees('current shift', await text(c), 400, 100); check('the line is there', (await text(c)).includes(AR.cs_expenses)); await shot(c, 'drawer-4-cashier');
    await c.locator('main .ph .btn.red, .ph .btn.red').first().click(); await c.locator('.mdl .fld input[type=number]').first().fill('40');
    sees('closing window', await text(c, '.mdl'), 400, 100, 40, -60); await shot(c, 'drawer-5-close', { full: false });
    saved('closed', await save(c, confirm(c)));
    check('books: cash 5,000 less 400 less the 60 missing', cash() === before - 460 && short() === 60, `${cash()} ${short()}`);
});
await part('a forgotten bill the next time, on a phone in Arabic', () => where, async () => {
    where = m; await open(m, '/expenses'); await fill(m, 'مياه', 200);
    check('60 missing cannot have paid 200', !(await offers(m)).some((o) => o.includes(shift)), (await offers(m)).join(' | '));
    await by(m, 'px-net').fill('65'); await by(m, 'px-branch').selectOption('1'); await by(m, 'px-drawer').selectOption(id);
    check('5 over is said', (await by(m, 'px-drawer-over').innerText()).includes(say(AR.px_drawer_over, { short: '60', over: '5' })), await by(m, 'px-drawer-over').innerText());
    await by(m, 'px-drawer').scrollIntoViewIfNeeded(); await whole(m, 'px-drawer'); await shot(m, 'drawer-6-phone', { full: false });
    await by(m, 'px-net').fill('60'); saved('forgotten', await save(m, by(m, 'px-save')));
    check('books: no cash moved, no shortage left', cash() === before - 460 && short() === 0, `${cash()} ${short()}`); await shot(m, 'drawer-7-phone-list');
    await open(c, '/cashier'); check('the old shortage is explained', (await text(c)).includes(say(AR.cs_explained, { n: '60' }))); await shot(c, 'drawer-8-explained');
});
await part('voiding after the shift was closed', () => where, async () => {
    where = m; await m.reload(); await settle(m);
    await m.locator('tr', { hasText: '400' }).locator('[data-test="px-void"]').first().click(); await by(m, 'px-reason').fill('المبلغ غلط');
    const [keep, go] = await m.locator('.mdl .mf button').allInnerTexts(); check('the two buttons say what each one does', keep.trim() === AR.back && go.trim() === 'إلغاء المصروف', `${keep} / ${go}`);
    check('Void waits for what happened to the money', await by(m, 'px-void-confirm').isDisabled());
    await by(m, 'px-money-returned').click(); await m.waitForTimeout(400); await shot(m, 'drawer-9-void', { full: false }); await by(m, 'px-money-mistake').click();
    saved('voided', await save(m, by(m, 'px-void-confirm'))); check('books: the count stands, 400 is missing again', cash() === before - 460 && short() === 400, `${cash()} ${short()}`);
    await fill(m, 'كهرباء', 400); await by(m, 'px-branch').selectOption('1'); await by(m, 'px-drawer').selectOption(id); saved('recorded again', await save(m, by(m, 'px-save')));
    check('books: right again', cash() === before - 460 && short() === 0, `${cash()} ${short()}`);
    where = a; await open(a, '/expenses'); await a.locator('tr', { hasText: '400' }).locator('[data-test="px-void"]').first().click(); await by(a, 'px-money-returned').click(); await by(a, 'px-reason').fill('Paid back'); await a.waitForTimeout(400);
    await shot(a, 'drawer-10-void-desk', { full: false }); saved('money came back', await save(a, by(a, 'px-void-confirm'))); check('books: 400 is back', cash() === before - 60 && short() === 0, `${cash()} ${short()}`);
});
await part('a cashier who was given the screen', () => where, async () => {
    execFileSync('php', ['artisan', 'tinker', '--execute=App\\Models\\User::where("email","cashier@veroclinics.test")->update(["permissions"=>json_encode(["cashier","expenses"])]);']);
    where = c; await open(c, '/expenses'); await fill(c, 'شاي', 20);
    check('the drawer of a colleague is not shown', await by(c, 'px-drawer').count() === 0);
    const n = count(), r = await save(c, by(c, 'px-save')); check('asked where from', r.errors.includes(AR.px_drawer_needed) && count() === n, JSON.stringify(r));
    check('only the safe', (await offers(c)).length === 2, (await offers(c)).join(' | ')); await shot(c, 'drawer-11-cashier', { full: false });
    await by(c, 'px-drawer').selectOption('safe'); saved('from the safe', await save(c, by(c, 'px-save'))); check('saved once', count() === n + 1);
    await c.locator('tr', { hasText: shift }).locator('[data-test="px-void"]').first().click(); await by(c, 'px-money-returned').click(); await by(c, 'px-reason').fill('غلط');
    const before2 = cash(), v = await save(c, by(c, 'px-void-confirm')); check('he may not void on a closed shift, and is told whom to ask', v.errors.includes(AR.px_void_manager) && cash() === before2, JSON.stringify(v)); await shot(c, 'drawer-12-void-refused', { full: false });
});
await part('two people void the same expense', () => where, async () => {
    where = m; await open(m, '/expenses?status=posted'); await open(a, '/expenses?status=posted');
    for (const p of [m, a]) { await p.locator('tr', { hasText: 'شاي' }).locator('[data-test="px-void"]').first().click(); await by(p, 'px-reason').fill('Twice'); }
    saved('the first', await save(a, by(a, 'px-void-confirm')));
    const v = await save(m, by(m, 'px-void-confirm')); check('the second is told, and his window stays', v.errors.includes(AR.px_already_voided) && await by(m, 'px-reason').inputValue() === 'Twice', JSON.stringify(v));
    await shot(m, 'drawer-13-twice', { full: false });
});
await finish();

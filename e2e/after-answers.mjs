// The cash of a shared purchase, its loan and its sale, of a salary and a commission without a branch, a wrong first day back, and a doctor who stops being one. Start from reset.sh.
import { execFileSync } from 'node:child_process';
import { check, finish, shot, text } from './kit.mjs';
import { AR, BEFORE, DEMO, T, TODAY, day, menu, one, open, part, person, save, saved, say } from './steps.mjs';

const cash = (branch) => Number(one(`select coalesce(sum(l.debit-l.credit),0) from journal_lines l join journal_entries e on e.id=l.journal_entry_id join accounts a on a.id=l.account_id where e.company_id=1 and a.code='1000' and e.branch_id=${branch}`));
const both = () => [cash(1), cash(2)];
const post = (branch, amount) => execFileSync('php', ['artisan', 'tinker', `--execute=App\\Services\\JournalService::post(1, "${BEFORE}-01", "Cash", [["account"=>"1000","debit"=>${amount},"credit"=>0],["account"=>"3000","debit"=>0,"credit"=>${amount}]], null, ${branch});`]);
const by = (p, name) => p.locator(`main [name="${name}"]`), act = (p, name) => p.locator(`main [data-act="${name}"]`);
const inside = async (p, name) => check(`${name}: nothing is wider than the page`, await p.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
const helio = one("select id from branches where company_id=1 and id<>1 limit 1");
const ago = (n) => { const d = new Date(); d.setDate(d.getDate() - n); return day(d); };
post(1, 30000); post(helio, 30000);

// a language belongs to the person, so the Arabic pages are of somebody else
const a = await person(DEMO.owner), pair = async (who) => [[await person(who, { lang: 'ar', size: 'm' }), 'phone'], [await person(who, { lang: 'ar' }), 'arabic']];
const books = await pair(DEMO.accountant), staff = await pair(DEMO.hr);
let was;

await part('a shared asset is paid from the branch that was chosen, pressed twice', () => a, async () => {
    was = both(); await menu(a, '/assets'); await open(a, '/assets/create');
    await by(a, 'name').fill('Shared server'); await by(a, 'cost').fill('900'); await by(a, 'life_years').fill('5');
    check('the question is there', await by(a, 'cash_branch_id').count() === 1);
    await by(a, 'branch_id').selectOption('1'); check('not for an asset of a branch', await by(a, 'cash_branch_id').count() === 0);
    await by(a, 'branch_id').selectOption(''); await by(a, 'paid_from').selectOption('bank'); check('not from the bank', await by(a, 'cash_branch_id').count() === 0);
    await by(a, 'paid_from').selectOption('cash'); await by(a, 'cash_branch_id').selectOption(helio);
    await by(a, 'cash_branch_id').focus(); await shot(a, 'answers-1-asset');
    saved('the asset', await save(a, a.locator('main form [type=submit]').last(), { twice: true }));
    check('900 left Heliopolis only', both().join() === `${was[0]},${was[1] - 900}`, both().join());
    for (const [p, n] of books) { await open(p, '/assets/create'); await by(p, 'cash_branch_id').scrollIntoViewIfNeeded(); check('the Arabic words', (await text(p)).includes(AR.px_f_cash_branch)); await inside(p, n); await shot(p, `answers-1-asset-${n}`); }
});

await part('a salary without a branch, in cash', () => a, async () => {
    await open(a, '/employees/create');
    for (const [k, v] of Object.entries({ name: 'Dr. Tamer Fouad', job_title: 'Consultant', basic_salary: '7000', join_date: '2026-01-01' })) await by(a, k).fill(v);
    if (await by(a, 'branch_id').count()) await by(a, 'branch_id').selectOption('');
    saved('the employee', await save(a, a.locator('main form [type=submit]').last()));
    await open(a, '/payroll'); await by(a, 'month').fill(BEFORE); saved('prepared', await save(a, act(a, 'prepare')));
    const run = one('select id from payroll_runs order by id desc limit 1');
    await open(a, `/payroll/${run}`); saved('in the books', await save(a, act(a, 'post')));
    check('the question is there', await by(a, 'cash_branch_id').count() === 1);
    await by(a, 'paid_from').selectOption('bank'); check('not from the bank', await by(a, 'cash_branch_id').count() === 0);
    await by(a, 'paid_from').selectOption('cash'); await by(a, 'cash_branch_id').selectOption(helio); await shot(a, 'answers-2-payroll');
    for (const [p, n] of books) { await open(p, `/payroll/${run}`); await by(p, 'cash_branch_id').scrollIntoViewIfNeeded(); await inside(p, n); await shot(p, `answers-2-payroll-${n}`); }
    was = both(); const own = (b) => Number(one(`select coalesce(sum(net),0) from payroll_lines where run_id=${run} and branch_id=${b}`)), free = Number(one(`select sum(net) from payroll_lines where run_id=${run} and branch_id is null`));
    saved('paid', await save(a, act(a, 'pay-all'), { twice: true }));
    check('each branch paid its own, and Heliopolis paid him', Math.abs(both()[0] - (was[0] - own(1))) < 0.01 && Math.abs(both()[1] - (was[1] - own(helio) - free)) < 0.01, `${was} to ${both()}, ${own(1)} ${own(helio)} ${free}`);
    await a.reload(); check('nobody is waiting: no question', await by(a, 'cash_branch_id').count() === 0);
});

await part('a wrong first day back', () => a, async () => {
    const id = one("select id from employees where name='Dr. Tamer Fouad'"), end = async (p, on) => { await act(p, 'end').click(); await by(p, 'end_date').fill(on); return save(p, act(p, 'end-confirm')); };
    const back = async (on) => { await act(a, 'rejoin').click(); await by(a, 'back_on').fill(on); return save(a, act(a, 'rejoin-confirm')); };
    await open(a, `/employees/${id}`); saved('left', await end(a, ago(20))); saved('back on the wrong day', await back(ago(5)));
    await act(a, 'end').click(); check('it says how to put it right', (await a.locator('[data-wrong-back]').innerText()).includes(ago(20))); await shot(a, 'answers-3-back'); await act(a, 'end').click();
    for (const [p, n] of staff) { await open(p, `/employees/${id}`); await act(p, 'end').click(); await inside(p, n); await shot(p, `answers-3-back-${n}`); }
    const r = await end(a, ago(12)); check('a day while he was away is refused', r.errors.length > 0, JSON.stringify(r)); await a.reload();
    await a.waitForTimeout(8500);                                    // the same form again within 8 seconds counts as a double press
    saved('the return is taken back', await end(a, ago(20))); saved('back on the right day', await back(ago(10)));
    check('one time away, the right one', one(`select away from employees where id=${id}`).replaceAll(' ', '') === `[{"from":"${ago(19)}","to":"${ago(11)}"}]`, one(`select away from employees where id=${id}`));
});

await part('a doctor with a monthly amount in his salary loses his login, then his role', () => a, async () => {
    const id = one("select id from employees where name='Dr. Tamer Fouad'"), dr = one(`select id from users where email='${DEMO.cardio}'`), name = one(`select name from users where id=${dr}`);
    const login = async (v) => { await open(a, `/employees/${id}/edit`); await by(a, 'user_id').selectOption(v); return save(a, a.locator('main form [type=submit]').last()); };
    saved('linked', await login(dr));
    await open(a, `/doctors/${dr}`); await by(a, 'starts_on').fill(TODAY); await by(a, 'percent').fill('40'); await by(a, 'fixed_monthly').fill('4000'); await by(a, 'in_payroll').check(); saved('his terms', await save(a, act(a, 'save-terms')));
    const off = await login(''); check('it says that the amount stops', off.toast === say(T.em_monthly_stops, { name }), off.toast); await shot(a, 'answers-4-login', { full: false });
    await a.waitForTimeout(8500); saved('linked again', await login(dr));
    await open(a, `/users/${dr}/edit`); await a.locator('main [role=radio]', { hasText: T.role_nurse ?? 'Nurse' }).first().click();
    const r = await save(a, a.locator('main form [type=submit]').last()); check('it says that the salary still has it', r.toast.includes(T.user_still_in_salary), r.toast); await shot(a, 'answers-5-role', { full: false });
    await open(a, '/doctors'); check('he is still in the list', (await text(a)).includes(name)); await open(a, `/doctors/${dr}`); check('and his terms can be ended', await act(a, 'save-terms').count() === 1); await shot(a, 'answers-6-doctor');
});

await part('a loan of a shared asset and its sale, in the cash of the branch that was chosen', () => a, async () => {
    await open(a, '/assets/create'); await by(a, 'name').fill('Shared scanner'); await by(a, 'cost').fill('1200'); await by(a, 'life_years').fill('5'); await by(a, 'branch_id').selectOption('');
    await a.locator('main [data-funding="loan"]').click(); await by(a, 'down_payment').fill('200'); await by(a, 'cash_branch_id').selectOption('1');
    await by(a, 'lender').fill('National Bank'); if (!await a.locator('main [data-loan-row]').count()) await act(a, 'add-loan').click();
    const row = a.locator('main [data-loan-row]').first(); await row.locator('input').nth(0).fill(TODAY); await row.locator('input').nth(1).fill('1000'); await row.locator('input').nth(2).fill('50');
    saved('the asset with a loan', await save(a, a.locator('main form [type=submit]').last()));
    const id = one("select id from fixed_assets where name='Shared scanner'"), loan = '[name="loan_cash_branch_id"]'; await open(a, `/assets/${id}`);
    check('not from the bank', await a.locator(loan).count() === 0); await a.locator('[data-loan] [name="paid_from"]').selectOption('cash');
    check('the branch of the loan is chosen already', await a.locator(loan).inputValue() === '1'); await a.locator(loan).selectOption(helio);
    await a.locator(loan).focus(); await shot(a, 'answers-7-loan');
    for (const [p, n] of books) { await open(p, `/assets/${id}`); await p.locator('[data-loan] [name="paid_from"]').selectOption('cash'); await p.locator(loan).scrollIntoViewIfNeeded(); check('the Arabic words', (await text(p)).includes(AR.px_f_cash_branch)); await inside(p, n); await shot(p, `answers-7-loan-${n}`); }
    was = both(); saved('the repayment', await save(a, act(a, 'pay-installment'), { twice: true })); check('1,050 left Heliopolis only', both().join() === `${was[0]},${was[1] - 1050}`, both().join());
    check('the loan is paid: nothing more is asked', await a.locator('[data-loan] [name="paid_from"]').count() === 0);
    await by(a, 'proceeds').fill('700'); check('the question is there', await by(a, 'cash_branch_id').count() === 1); await by(a, 'cash_branch_id').selectOption(helio); await by(a, 'cash_branch_id').focus(); await shot(a, 'answers-8-sale');
    for (const [p, n] of books) { await open(p, `/assets/${id}`); await by(p, 'proceeds').fill('700'); await by(p, 'cash_branch_id').scrollIntoViewIfNeeded(); check('the Arabic words', (await text(p)).includes(AR.fa_d_cash_branch)); await inside(p, n); await shot(p, `answers-8-sale-${n}`); }
    was = both(); saved('the sale', await save(a, act(a, 'dispose'), { twice: true })); check('700 came into Heliopolis only', both().join() === `${was[0]},${was[1] + 700}`, both().join());
});

await part('a commission without a branch, in cash, and somebody who owes the clinic', () => a, async () => {
    const dr = one(`select id from users where email='${DEMO.cardio}'`); execFileSync('php', ['artisan', 'tinker', `--execute=App\\Models\\User::query()->whereKey(${dr})->update(["branch_id"=>null]); $u=App\\Models\\User::find(${dr}); App\\Models\\CommissionStatement::withoutGlobalScopes()->create(["company_id"=>1,"branch_id"=>null,"user_id"=>$u->id,"period_end"=>today(),"base_total"=>1000,"total"=>400,"status"=>"accrued","created_by"=>$u->id,"number"=>"CM-TEST-1","series_ym"=>"000001","seq"=>1]);`]);
    await open(a, `/doctors/${dr}`); check('the question is there', await by(a, 'cash_branch_id').count() === 1);
    await by(a, 'paid_from').selectOption('bank'); check('not from the bank', await by(a, 'cash_branch_id').count() === 0);
    await by(a, 'paid_from').selectOption('cash'); await by(a, 'cash_branch_id').selectOption(helio); await by(a, 'cash_branch_id').focus(); await shot(a, 'answers-9-commission');
    for (const [p, n] of books) { await open(p, `/doctors/${dr}`); await by(p, 'cash_branch_id').scrollIntoViewIfNeeded(); await inside(p, n); await shot(p, `answers-9-commission-${n}`); }
    const owed = Number(one(`select sum(total) from commission_statements where user_id=${dr} and status='accrued'`)) - Number(one(`select coalesce(sum(amount),0) from doctor_payments where user_id=${dr} and status='posted'`));
    was = both(); saved('paid', await save(a, act(a, 'pay'), { twice: true })); check('the commission left Heliopolis only', both()[0] === was[0] && Math.abs(both()[1] - (was[1] - owed)) < 0.01, `${was} to ${both()}, ${owed}`);
    execFileSync('php', ['artisan', 'tinker', `--execute=App\\Models\\CommissionStatement::withoutGlobalScopes()->where("number","CM-TEST-1")->update(["total"=>250]);`]);
    await open(a, '/doctors'); check('150 to get back from him, in red', (await a.locator('main [data-doctor] .neg').allInnerTexts()).some((x) => x.includes('150'))); await shot(a, 'answers-10-owes');
    for (const [p, n] of books) { await open(p, '/doctors'); await inside(p, n); await shot(p, `answers-10-owes-${n}`); }
});
await finish();

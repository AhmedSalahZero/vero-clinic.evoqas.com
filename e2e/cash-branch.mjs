// Whose cash pays the tax and the supplier of a shared asset, and a doctor who gives money back. Start from reset.sh.
import { execFileSync } from 'node:child_process';
import { check, finish, shot, text } from './kit.mjs';
import { AR, BEFORE, DEMO, TODAY, menu, one, open, part, person, save, saved, sql } from './steps.mjs';

const cash = (branch) => Number(one(`select coalesce(sum(l.debit-l.credit),0) from journal_lines l join journal_entries e on e.id=l.journal_entry_id join accounts a on a.id=l.account_id where e.company_id=1 and a.code='1000' and e.branch_id=${branch}`));
const both = () => [cash(1), cash(2)];
const run = (code) => execFileSync('php', ['artisan', 'tinker', `--execute=${code}`]);
const entry = (branch, up, down, n) => run(`App\\Services\\JournalService::post(1, "${BEFORE}-01", "Start", [["account"=>"${up}","debit"=>${n},"credit"=>0],["account"=>"${down}","debit"=>0,"credit"=>${n}]], null, ${branch});`);
const by = (p, name) => p.locator(`main [name="${name}"]`), act = (p, name) => p.locator(`main [data-act="${name}"]`), at = (p, name) => p.locator(`[data-test="${name}"]`);
const inside = async (p, name) => check(`${name}: nothing is wider than the page`, await p.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
entry(1, '1000', '3000', 30000); entry(2, '1000', '3000', 30000); entry(1, '1100', '2100', 900);

const a = await person(DEMO.owner);
const books = [[await person(DEMO.accountant, { lang: 'ar', size: 'm' }), 'phone'], [await person(DEMO.accountant, { lang: 'ar' }), 'arabic']];
let was;

await part('tax in cash leaves the branch that was chosen, pressed twice', () => a, async () => {
    await menu(a, '/tax'); await open(a, `/tax?month=${TODAY.slice(0, 7)}`); await at(a, 'tx-pay-open').click();
    check('not from the bank', await at(a, 'tx-pay-branch').count() === 0);
    await at(a, 'tx-pay-cash').click(); await at(a, 'tx-pay-branch').selectOption('2'); await at(a, 'tx-pay-amount').fill('300');
    await at(a, 'tx-pay-branch').focus(); await shot(a, 'cash-1-tax');
    was = both(); saved('the tax', await save(a, at(a, 'tx-pay-save'), { twice: true })); check('300 left Heliopolis only', both().join() === `${was[0]},${was[1] - 300}`, both().join());
    for (const [p, n] of books) { await open(p, `/tax?month=${TODAY.slice(0, 7)}`); await at(p, 'tx-pay-open').click(); await at(p, 'tx-pay-cash').click(); await at(p, 'tx-pay-branch').scrollIntoViewIfNeeded(); check('the Arabic words', (await text(p)).includes(AR.px_f_cash_branch)); await inside(p, n); await shot(p, `cash-1-tax-${n}`); }
});

await part('the supplier of a shared asset', () => a, async () => {
    const s = one('select id from suppliers where company_id=1 limit 1');
    run(`$u=App\\Models\\User::where("email","${DEMO.owner}")->first(); auth()->login($u); App\\Services\\AssetService::register($u, ["name"=>"Shared laser","category"=>"medical","branch_id"=>null,"purchase_date"=>"${TODAY}","start_month"=>"${TODAY.slice(0, 7)}","cost"=>900,"salvage_value"=>0,"life_months"=>60,"source"=>"purchase","funding"=>"credit","down_payment"=>0,"supplier_id"=>${s},"plan"=>[["mode"=>"amount","value"=>900,"due_date"=>"${TODAY}"]]]);`);
    const bill = one("select b.id from supplier_bills b join fixed_assets f on f.id=b.fixed_asset_id where f.name='Shared laser'"); check('the bill is there', !!bill);
    await open(a, `/bills/${bill}`); await at(a, 'px-pay-open').click(); await at(a, 'px-pay-branch').selectOption('2'); await at(a, 'px-pay-amount').fill('400'); await shot(a, 'cash-2-bill');
    was = both(); saved('the instalment', await save(a, at(a, 'px-pay-confirm'), { twice: true })); check('400 left Heliopolis only', both().join() === `${was[0]},${was[1] - 400}`, both().join());
    for (const [p, n] of books) { await open(p, `/bills/${bill}`); await at(p, 'px-pay-open').click(); await inside(p, n); await shot(p, `cash-2-bill-${n}`); }
});

await part('a doctor gives money back', () => a, async () => {
    const dr = one(`select id from users where email='${DEMO.cardio}'`);
    await open(a, `/doctors/${dr}`); if (await act(a, 'run-one').count()) await save(a, act(a, 'run-one'));
    check('he owes nothing: no card', await a.locator('[data-card="receive"]').count() === 0);
    const has = Number(one(`select coalesce((select sum(total) from commission_statements where user_id=${dr} and status='accrued'),0)-coalesce((select sum(amount) from doctor_payments where user_id=${dr} and status='posted'),0)`));
    run(`$s=App\\Models\\CommissionStatement::withoutGlobalScopes()->create(["company_id"=>1,"branch_id"=>1,"user_id"=>${dr},"period_end"=>today(),"base_total"=>-400,"total"=>${-160 - has},"status"=>"accrued","number"=>"CM-TEST-2","series_ym"=>"000001","seq"=>2]);`);
    await a.reload(); check('the amount he owes is filled in', await by(a, 'back_amount').inputValue() === '160');
    await by(a, 'back_amount').fill('161'); const no = await save(a, act(a, 'receive')); await a.locator('[data-card="receive"] .err').waitFor({ timeout: 8000 }).catch(() => {}); check('more than he owes is refused under the box', (await a.locator('[data-card="receive"] .err').count()) === 1, JSON.stringify(no)); await shot(a, 'cash-3-doctor-refused');
    await by(a, 'back_amount').fill('160'); await by(a, 'back_branch_id').selectOption('2'); await by(a, 'back_branch_id').focus(); await shot(a, 'cash-3-doctor');
    for (const [p, n] of books) { await open(p, `/doctors/${dr}`); await p.locator('[data-card="receive"]').scrollIntoViewIfNeeded(); check('the Arabic words', (await text(p)).includes(AR.dc_receive_title)); await inside(p, n); await shot(p, `cash-3-doctor-${n}`); }
    was = both(); saved('received', await save(a, act(a, 'receive'), { twice: true })); check('160 came into Heliopolis only', both().join() === `${was[0]},${was[1] + 160}`, both().join());
    await a.reload(); check('the card is gone', await a.locator('[data-card="receive"]').count() === 0); await shot(a, 'cash-4-after');
    for (const [p, n] of books) { await open(p, `/doctors/${dr}`); check('it is named', (await text(p)).includes(AR.dc_received_label)); await inside(p, n); await shot(p, `cash-4-after-${n}`); }
});
await finish();

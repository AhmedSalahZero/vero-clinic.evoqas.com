// The window that voids a payment of a supplier: its two buttons say what each one does. Start from reset.sh.
import { execFileSync } from 'node:child_process';
import { as, check, finish, shot } from './kit.mjs';
import { AR, DEMO, one, open, part, save, saved } from './steps.mjs';

const by = (p, name) => p.locator(`[data-test="${name}"]`);
const status = () => one('select status from supplier_payments order by id desc limit 1');
const labels = (p) => p.locator('.mdl .mf button').allInnerTexts();
execFileSync('php', ['artisan', 'tinker', '--execute=App\\Services\\JournalService::post(1, today()->toDateString(), "Cash", [["account"=>"1000","debit"=>5000,"credit"=>0],["account"=>"3000","debit"=>0,"credit"=>5000]], null, 1); $u=App\\Models\\User::withoutGlobalScopes()->where("email","'+DEMO.accountant+'")->first(); auth()->setUser($u); App\\Services\\PayablesService::ensureCategories(1); $s=App\\Models\\Supplier::firstOrCreate(["company_id"=>1,"name"=>"Gloves supplier"]); App\\Services\\PayablesService::recordBill($u, ["supplier_id"=>$s->id,"bill_date"=>today()->toDateString(),"due_date"=>today()->toDateString(),"branch_id"=>1,"vat"=>false,"wht"=>false,"lines"=>[["category_id"=>DB::table("expense_categories")->where("company_id",1)->value("id"),"description"=>"Gloves","amount"=>200]]]);'], { stdio: 'inherit' });
const id = one('select max(id) from supplier_bills');
const a = await as(DEMO.accountant, { size: 'm' }), e = await as(DEMO.owner, { lang: 'en' });
let where = a;

await part('Arabic on a phone', () => where, async () => {
    await open(a, `/bills/${id}`); await by(a, 'px-cancel-open').click();
    check('cancelling the bill', (await labels(a)).map((x) => x.trim()).join('/') === `${AR.back}/${AR.px_cancel_confirm}`, String(await labels(a))); await shot(a, 'bill-1-cancel', { full: false });
    await a.locator('.mdl .mf button').first().click(); check('Back changes nothing', await a.locator('.mdl').count() === 0 && one(`select status from supplier_bills where id=${id}`) === 'posted');
    await by(a, 'px-pay-open').click(); await a.locator('.mdl input[type=number]').first().fill('10'); saved('paid 10', await save(a, by(a, 'px-pay-confirm')));
    await by(a, 'px-void-payment').click(); check('voiding the payment', (await labels(a)).map((x) => x.trim()).join('/') === 'رجوع/إلغاء الدفعة', String(await labels(a))); await a.waitForTimeout(500); await shot(a, 'bill-2-void', { full: false });
    await a.locator('.mdl .mf button').first().click(); check('Back leaves the payment', await a.locator('.mdl').count() === 0 && status() === 'posted', status());
});
await part('English on a desk', () => where, async () => {
    where = e; await open(e, `/bills/${id}`); await by(e, 'px-void-payment').click(); await by(e, 'px-reason').fill('Wrong bill'); await shot(e, 'bill-3-void-en', { full: false });
    saved('voided', await save(e, by(e, 'px-reason-confirm'))); check('the payment is voided', status() === 'voided', status());
});
await finish();

// The windows as a person uses them: every reason is inside the window, the keyboard stays in it, and on a phone its top can be reached.
//   node e2e/windows.mjs      (how to start the server and the data: e2e/README.md)
import { as, check, finish, OUT } from './kit.mjs';
import { DEMO, T, AR, settle, sql, one } from './steps.mjs';

const open = async (page, label) => { await page.locator('main button', { hasText: label }).first().click(); await settle(page); await page.locator('.mdl').waitFor({ timeout: 6000 }); };
const reachable = async (page, target, name) => {
    await page.mouse.move(195, 500); await page.mouse.wheel(0, -4000); await page.waitForTimeout(300);
    const r = await page.locator(target).first().evaluate((e) => { const b = e.getBoundingClientRect(); const at = document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2); return { top: Math.round(b.top), hit: !!at && (e === at || e.contains(at)) }; });
    check(`${name}: can be touched`, r.hit, JSON.stringify(r));
    await page.screenshot({ path: `${OUT}/window-${name.replace(/\W+/g, '-')}.png` });
};
const inside = (page) => page.evaluate(() => !!document.activeElement?.closest('.mdl'));

for (const [size, lang] of [['m', 'ar'], ['m', 'en'], ['d', 'ar']]) {
    const t = lang === 'ar' ? AR : T;
    const desk = await as(DEMO.reception, { lang, size });
    await desk.goto('/appointments'); await settle(desk);
    await open(desk, t.ap_book);
    await reachable(desk, '.mdl .ptsearch input', `booking patient ${lang} ${size}`);
    await reachable(desk, '.mdl .mh .ib', `booking close ${lang} ${size}`);
    await desk.context().close();
}
const phone = await as(DEMO.owner, { lang: 'ar', size: 'm' });
await phone.goto('/expenses'); await settle(phone);
await open(phone, AR.px_exp_new);
await reachable(phone, '.mdl .mh .ib', 'expense close');
await phone.context().close();

const page = await as(DEMO.owner, { lang: 'en' });

// Esc closes the list of patients, then the window
await page.goto('/appointments'); await settle(page);
await open(page, T.ap_book);
await page.locator('.mdl textarea').fill('Typed by the desk');
await page.locator('.mdl .ptsearch input').fill('Patient');
await page.locator('.ptresults li').first().waitFor();
await page.keyboard.press('Escape'); await page.waitForTimeout(200);
check('Esc closes the list of patients and keeps the window', await page.locator('.ptresults').count() === 0 && await page.locator('.mdl textarea').inputValue().catch(() => '') === 'Typed by the desk');
await page.keyboard.press('Escape'); await page.waitForTimeout(200);
check('a second Esc closes the window', await page.locator('.mdl').count() === 0);

// the keyboard stays inside after a click on the title
await page.goto('/expenses'); await settle(page);
await open(page, T.px_exp_new);
await page.locator('.mdl .mh h3').click();
await page.keyboard.press('Shift+Tab');
check('Shift+Tab after a click on the title stays in the window', await inside(page));

// a refusal is written inside the window
const refused = async (name, fill) => {
    await fill();
    await page.locator('.mdl button[type=submit]').click(); await settle(page);
    await page.locator('.mdl .err').first().waitFor({ timeout: 5000 }).catch(() => {});
    const why = await page.locator('.mdl .err').allInnerTexts();
    check(`${name}: the reason is in the window`, why.length === 1 && why[0].trim() !== '', JSON.stringify(why));
    await page.screenshot({ path: `${OUT}/refused-${name.replace(/\W+/g, '-')}.png` });
    await page.keyboard.press('Escape'); await page.waitForTimeout(200);
};
const long = 'x'.repeat(600);
await page.goto('/claims/1'); await settle(page);
await open(page, T.cl_writeoff);
await refused('claim write-off too large', async () => { await page.locator('.mdl input[type=number]').fill('999999'); await page.locator('.mdl input:not([type=number])').first().fill('why'); });
await open(page, T.cl_void);
await refused('claim payment void', () => page.locator('.mdl input').first().fill(long));
const waiting = one("select status from claims where id=2");
sql("update claims set status='approved' where id=2");
await page.goto('/claims/2'); await settle(page);
await open(page, T.cl_pay);
await refused('claim payment too large', () => page.locator('.mdl input[type=number]').first().fill('999999'));
sql(`update claims set status='${waiting}' where id=2`);
await page.goto('/packages/1'); await settle(page);
await open(page, T.pk_cancel);
await refused('package cancel', () => page.locator('.mdl input').first().fill(long));
await page.goto('/invoices/1'); await settle(page);
await open(page, T.py_void);
await refused('payment void', () => page.locator('.mdl input').first().fill(long));
await page.goto('/bills?tab=suppliers'); await settle(page);
await open(page, T.px_supplier_new);
await refused('supplier phone', async () => { await page.locator('.mdl [data-test=px-s-name]').fill('Long Phone'); await page.locator('.mdl input').nth(2).fill('1'.repeat(60)); });

// another month: the day that was open is closed
await page.goto('/attendance'); await settle(page);
await page.locator('.cellbtn:not([disabled])').nth(3).click();
check('attendance: a day opens', await page.locator('[data-editor]').count() === 1);
await page.locator('[data-act=prev]').click(); await settle(page); await page.waitForTimeout(400);
check('attendance: another month closes the open day', await page.locator('[data-editor]').count() === 0);

const hr = await as(DEMO.owner, { lang: 'en', size: 'm' });
await hr.goto('/appointments'); await settle(hr);
const href = await hr.locator('.bnav button.on').count();
await hr.goto('/appointments?tab=x'); await settle(hr);
check('phone: the bottom bar keeps its mark when the address has a tab', href === 1 && await hr.locator('.bnav button.on').count() === 1);
await finish();

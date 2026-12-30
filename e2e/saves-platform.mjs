// The platform owner, signing in and out, passwords.
import { NOW, PASS, R, TAG, check, done, guest, last, one, send, sql, pageOf } from './saves-core.mjs';
import { settle } from './steps.mjs';

const until = `${NOW.getFullYear() + 1}-12-31`;
export default async function () {
    const by = 'platform', no = ['owner', 'pharmacy'], co = () => last('companies', `name='Saved clinic ${TAG}'`), at = (x = '') => `/platform/organizations/${co()}${x}`;
    const body = { name: `Saved clinic ${TAG}`, name_ar: 'عيادة محفوظة', currency: 'EGP', clinic_type: 'general', branch_name: 'Main', features: { vat: true }, max_users: 3, price_per_user: 100, subscription_ends_at: until, owner_name: 'Saved Owner', owner_email: `so.${TAG}@nile.test`, owner_password: PASS, owner_password_confirmation: PASS, language: 'en' };
    await R('POST platform/organizations', { by, deny: no, body: () => body, count: ['companies'], bad: [[{ name: '', max_users: 0, price_per_user: '', subscription_ends_at: '2020-01-01' }, ['name', 'max_users', 'price_per_user', 'subscription_ends_at']], [{ owner_name: '', owner_email: 'owner@veroclinics.test' }, ['owner_name', 'owner_email']]], vue: 'Pages/Platform/OrganizationCreate' });
    await R('PATCH platform/organizations/{company}', { by, deny: no, path: () => at(), body: () => ({ ...body, owner_password: '', owner_password_confirmation: '', max_users: 5 }), after: ['select max_users from companies order by id desc limit 1', 5], bad: [[{ name: '', clinic_type: '' }, ['name', 'clinic_type']], [{ subscription_ends_at: '2020-01-01' }, ['subscription_ends_at']]], vue: 'Pages/Platform/OrganizationCreate' });
    await R('PATCH platform/subscriptions/{company}', { by, deny: no, path: () => `/platform/subscriptions/${co()}`, body: () => ({ max_users: 6, price_per_user: 90, subscription_ends_at: until }), after: ['select max_users from companies order by id desc limit 1', 6], bad: [[{ max_users: 0, subscription_ends_at: '2020-01-01' }, ['max_users', 'subscription_ends_at']]], vue: 'Pages/Platform/Subscriptions' });
    await R('POST platform/organizations/{company}/enter', { by, deny: no, path: () => at('/enter') });
    await R('POST exit-organization', { by, deny: false });
    await R('PATCH platform/organizations/{company}/toggle-active', { by, deny: no, path: () => at('/toggle-active'), after: ['select is_active from companies order by id desc limit 1', 0] });
    await R('DELETE platform/organizations/{company}', { by, deny: no, path: () => at(), body: () => ({ confirm_name: `Saved clinic ${TAG}` }), count: ['companies'], rows: -1, bad: [[{ confirm_name: 'something else' }, ['confirm_name']]], vue: 'Pages/Platform/Organizations' });

    // ── signing in: on the screen ──
    const g = await guest();
    const say = async () => { await g.waitForTimeout(1500); await settle(g, 500); return g.locator('body').innerText(); };
    done.add('POST login'); await g.goto('/login'); await g.fill('#email', 'nurse@veroclinics.test'); await g.fill('#password', 'not-the-password'); await g.click('button[type=submit]');
    const refused = await say();
    check('POST login: a wrong password is refused with a visible message', g.url().includes('login') && (await g.locator('.err, [role=alert], .aerr, .note.bad').allInnerTexts()).join('').trim() !== '', refused);
    done.add('POST forgot-password'); await g.goto('/forgot-password'); await g.locator('input[type=email]').fill('not-an-address'); await g.locator('form').evaluate((f) => (f.noValidate = true)); await g.click('button[type=submit]');
    check('POST forgot-password: a wrong address gets a visible message', /valid|صحيح|صالح/i.test(await say()), await say());
    await g.locator('input[type=email]').fill('nurse@veroclinics.test'); await g.click('button[type=submit]'); const sent = await say();
    await g.goto('/forgot-password'); await g.locator('input[type=email]').fill('nobody@nile.test'); await g.click('button[type=submit]'); const unknown = await say();
    check('POST forgot-password: says the same for a known and an unknown address', sent.replace(/\S+@\S+/g, '') === unknown.replace(/\S+@\S+/g, ''), `${sent.slice(0, 300)} | ${unknown.slice(0, 300)}`);
    done.add('POST reset-password'); await g.goto('/reset-password/wrong-token?email=nurse@veroclinics.test');
    const pw = g.locator('input[type=password]'); await pw.nth(0).fill(PASS); await pw.nth(1).fill(PASS); await g.click('button[type=submit]');
    const wrong = await say(); check('POST reset-password: a used or false link is refused with a visible message', g.url().includes('reset-password') && /token is invalid|link/i.test(wrong), `${g.url()} ${wrong.slice(-200)}`);
    done.add('POST locale'); await g.goto('/login'); const lang = await g.getAttribute('html', 'lang');
    await g.evaluate((l) => window.axios.post('/locale', { locale: l }), lang === 'ar' ? 'en' : 'ar').catch(() => {}); await g.goto('/login');
    check('POST locale: the sign-in page changes its language', (await g.getAttribute('html', 'lang')) !== lang, lang);
    done.add('POST verify-email'); done.add('POST verify-email/resend');
    for (const [url, b] of [['/verify-email', { email: 'nurse@veroclinics.test', code: '000000' }], ['/verify-email/resend', { email: 'nurse@veroclinics.test' }]]) {
        const s = await g.evaluate(([u, x]) => window.axios.post(u, x).then((r) => r.status, (e) => e.response?.status ?? 0), [url, b]);
        check(`POST ${url.slice(1)}: a wrong code does not sign anybody in, no server error`, s < 500, String(s)); await g.goto('/dashboard'); check(`POST ${url.slice(1)}: still outside`, g.url().includes('login'), g.url());
    }
    await R('PUT password', { by: 'nurse', deny: false, twice: false, body: () => ({ current_password: PASS, password: `${PASS}-New1`, password_confirmation: `${PASS}-New1` }), bad: [[{ current_password: 'wrong' }, []]] });
    const n = await pageOf('hr'); done.add('POST logout');
    await n.evaluate(() => window.axios.post('/logout')).catch(() => {}); await n.goto('/dashboard');
    check('POST logout: outside afterwards', n.url().includes('login'), n.url());
    await n.goBack().catch(() => {}); await n.goto('/employees'); check('POST logout: the back button does not bring the screens back', n.url().includes('login'), n.url());
    const put = await g.evaluate(() => fetch('/storage/x.txt', { method: 'PUT', body: 'x' }).then((r) => r.status));
    check('PUT storage/{path}: refused without a signature', [403, 404, 419].includes(put), String(put));
}

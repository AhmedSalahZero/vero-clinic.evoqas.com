// @vitest-environment jsdom
// Vero Clinics — sign-in pages and top bar behaviour tests (run: npm test)
// Location: tests/js/authAndShell.spec.js
// Typing in the sign-in forms and pressing the buttons sends the right thing to the server; the top bar switches
// language, theme, branch and signs out.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Login } = await import('@/Pages/Auth/Login.vue');
const { default: Forgot } = await import('@/Pages/Auth/ForgotPassword.vue');
const { default: Reset } = await import('@/Pages/Auth/ResetPassword.vue');
const { default: Verify } = await import('@/Pages/Auth/VerifyEmail.vue');
const { default: Topbar } = await import('@/Components/Topbar.vue');
const { default: Toasts } = await import('@/Components/Toasts.vue');

beforeEach(() => { reset(); try { localStorage.removeItem('vero_theme'); } catch (e) { /* some Node versions give no usable localStorage */ } document.documentElement.removeAttribute('data-theme'); });

describe('the direction of the sign-in pages', () => {
    it.each([['en', 'ltr'], ['ar', 'rtl']])('a page in %s runs %s, also after switching without a reload', async (lang, dir) => {
        document.documentElement.setAttribute('dir', dir === 'rtl' ? 'ltr' : 'rtl');      // what the page before it left
        ctx.locale = lang;
        await mount(Login, {});
        expect(document.documentElement.getAttribute('dir')).toBe(dir);
        expect(document.documentElement.getAttribute('lang')).toBe(lang);
    });
});

describe('the logo of the sign-in pages', () => {
    it.each([['Login', Login], ['Forgot', Forgot], ['Reset', Reset], ['Verify', Verify]])('%s has one logo, and the moon changes it to the light one', async (name, Page) => {
        const el = await mount(Page, { email: 'a@b.com', token: 't' });
        const logos = () => [...el.querySelectorAll('img.logo')].map((i) => i.getAttribute('src'));
        expect(logos()).toEqual(['/images/logo.png']);
        await click(el.querySelector('.lg-tools .ib'));
        expect(logos()).toEqual(['/images/logo-light.png']);
        await click(el.querySelector('.lg-tools .ib'));
        expect(logos()).toEqual(['/images/logo.png']);
    });
});

describe('sign in', () => {
    it('sends the email, the password, the "remember me" tick and the language', async () => {
        const el = await mount(Login, { canResetPassword: true });
        await type(el.querySelector('#email'), 'owner@clinic.com');
        await type(el.querySelector('#password'), 'secret-123');
        const box = el.querySelector('input[type=checkbox]'); box.checked = true; box.dispatchEvent(new Event('change', { bubbles: true })); await tick();
        await submit(el.querySelector('form'));
        const call = lastCall('/login');
        expect(call.data).toMatchObject({ email: 'owner@clinic.com', password: 'secret-123', remember: true, locale: 'en' });
    });

    it('sends the Arabic language when the page is in Arabic', async () => {
        ctx.locale = 'ar';
        const el = await mount(Login, {});
        await submit(el.querySelector('form'));
        expect(lastCall('/login').data.locale).toBe('ar');
    });

    it('clears the password (never the email) after the server answers', async () => {
        const el = await mount(Login, {});
        await type(el.querySelector('#email'), 'a@b.com'); await type(el.querySelector('#password'), 'wrong');
        await submit(el.querySelector('form'));
        lastCall('/login').options.onFinish();
        await tick();
        expect(el.querySelector('#password').value).toBe('');
        expect(el.querySelector('#email').value).toBe('a@b.com');
    });

    it('shows the "forgot password" link only when resetting is allowed', async () => {
        expect((await mount(Login, { canResetPassword: true })).querySelector('a[href="/forgot-password"]')).not.toBeNull();
        reset();
        expect((await mount(Login, { canResetPassword: false })).querySelector('a[href="/forgot-password"]')).toBeNull();
    });

    it('shows the server message about a wrong login', async () => {
        ctx.errors = { email: 'These credentials do not match.' };
        const el = await mount(Login, {});
        expect(el.querySelector('.err').textContent).toContain('do not match');
    });

    it('says why somebody was signed out in the middle of work, once, and the answer to their own try comes first', async () => {
        ctx.page = { errors: { email: 'This account has been deactivated.' } };
        const el = await mount(Login, {});
        expect([...el.querySelectorAll('.err')].map((e) => e.textContent)).toEqual(['This account has been deactivated.']);
        reset();
        ctx.errors = { email: 'These credentials do not match.' }; ctx.page = { errors: { email: 'older' } };
        const tried = await mount(Login, {});
        expect([...tried.querySelectorAll('.err')].map((e) => e.textContent)).toEqual(['These credentials do not match.']);
        reset();
        ctx.page = { errors: { email: 'verify', needs_verification: '1' } };
        expect((await mount(Login, {})).querySelector('.err')).toBeNull();
    });

    it('sends an unverified person to the e-mail code page instead of showing an error', async () => {
        ctx.errors = { email: 'verify', needs_verification: true };
        const el = await mount(Login, {});
        expect(el.querySelector('.err')).toBeNull();
        await submit(el.querySelector('form'));
        lastCall('/login').options.onError({ needs_verification: true });
        expect(lastCall().method).toBe('visit');
        expect(lastCall().url).toBe('/verify-email');
    });

    it('shows a status message such as "password changed"', async () => {
        const el = await mount(Login, { status: 'Your password was changed.' });
        expect(el.querySelector('.okmsg').textContent).toContain('changed');
    });
});

describe('forgot / reset password / verify e-mail', () => {
    it('forgot password sends only the e-mail', async () => {
        const el = await mount(Forgot, {});
        await type(el.querySelector('input[type=email]'), 'x@y.com');
        await submit(el.querySelector('form'));
        expect(lastCall('/forgot-password').data).toEqual({ email: 'x@y.com' });
    });

    it('reset password carries the token and e-mail from the link, and clears both passwords afterwards', async () => {
        const el = await mount(Reset, { email: 'x@y.com', token: 'tok123' });
        const pw = el.querySelectorAll('input[type=password]');
        await type(pw[0], 'New-pass-1'); await type(pw[1], 'New-pass-1');
        await submit(el.querySelector('form'));
        const call = lastCall('/reset-password');
        expect(call.data).toEqual({ token: 'tok123', email: 'x@y.com', password: 'New-pass-1', password_confirmation: 'New-pass-1' });
        call.options.onFinish(); await tick();
        expect(pw[0].value).toBe(''); expect(pw[1].value).toBe('');
    });

    it('verify e-mail sends the typed code; "resend" asks for a new one without losing the scroll', async () => {
        const el = await mount(Verify, { email: 'x@y.com' });
        await type(el.querySelector('input'), '482913');
        await submit(el.querySelector('form'));
        expect(lastCall('/verify-email').data).toEqual({ email: 'x@y.com', code: '482913' });
        const resend = [...el.querySelectorAll('button')].find((b) => b.textContent.includes(ui.en.resend_code));
        await click(resend);
        expect(lastCall('/verify-email/resend')).toMatchObject({ data: { email: 'x@y.com' }, options: { preserveScroll: true } });
    });
});

describe('top bar', () => {
    const lang = (el, text) => [...el.querySelectorAll('.lang button')].find((b) => b.textContent === text);

    it('switching to Arabic tells the server; pressing the language already on does nothing', async () => {
        const el = await mount(Topbar);
        await click(lang(el, 'EN'));
        expect(ctx.calls.length).toBe(0);
        await click(lang(el, 'عربي'));
        expect(lastCall('/preferences').data).toEqual({ language: 'ar' });
    });

    it('in Arabic, pressing EN switches back; the active language is marked', async () => {
        ctx.locale = 'ar';
        const el = await mount(Topbar);
        expect(lang(el, 'عربي').classList.contains('on')).toBe(true);
        await click(lang(el, 'EN'));
        expect(lastCall('/preferences').data).toEqual({ language: 'en' });
    });

    it('the theme button flips light to dark at once on the page and saves it', async () => {
        ctx.page = { auth: { user: { name: 'Dr. Karim Nassar', role_en: 'Owner', role_ar: 'مالك', theme: 'light' } } };
        const el = await mount(Topbar);
        await click(el.querySelector(`button[aria-label="${ui.en.theme}"]`));
        expect(document.documentElement.getAttribute('data-theme')).toBe('dark');
        expect(lastCall('/preferences').data).toEqual({ theme: 'dark' });
    });

    it('and dark back to light', async () => {
        ctx.page = { auth: { user: { name: 'Dr. Karim Nassar', role_en: 'Owner', role_ar: 'مالك', theme: 'dark' } } };
        const el = await mount(Topbar);
        await click(el.querySelector(`button[aria-label="${ui.en.theme}"]`));
        expect(lastCall('/preferences').data).toEqual({ theme: 'light' });
    });

    it('shows initials from the first two words of the name only', async () => {
        ctx.page = { auth: { user: { name: 'mona abdel rahman', role_en: 'Nurse', role_ar: 'ممرضة', theme: 'light' } } };
        const el = await mount(Topbar);
        expect(el.querySelector('.av').textContent).toBe('MA');
    });

    it('the branch menu appears only when the person may switch, and picking sends the branch', async () => {
        const el0 = await mount(Topbar);
        expect(el0.textContent).not.toContain(ui.en.branch);
        reset();
        ctx.page = { branches: { switchable: true, current: 0, list: [{ id: 1, name: 'Maadi' }, { id: 2, name: 'Zayed' }] } };
        const el = await mount(Topbar);
        expect(el.textContent).toContain(ui.en.all_branches);
        await click(el.querySelector('.btn.line.sm'));
        const item = [...document.body.querySelectorAll('button.it')].find((b) => b.textContent.includes('Zayed'));
        await click(item);
        expect(lastCall('/branch')).toMatchObject({ data: { branch_id: 2 }, options: { preserveScroll: true } });
    });

    it('"all branches" sends branch 0, and the button names the chosen branch', async () => {
        ctx.page = { branches: { switchable: true, current: 2, list: [{ id: 1, name: 'Maadi' }, { id: 2, name: 'Zayed' }] } };
        const el = await mount(Topbar);
        expect(el.querySelector('.btn.line.sm').textContent).toContain('Zayed');
        await click(el.querySelector('.btn.line.sm'));
        const all = [...document.body.querySelectorAll('button.it')].find((b) => b.textContent.includes(ui.en.all_branches_consolidated));
        await click(all);
        expect(lastCall('/branch').data).toEqual({ branch_id: 0 });
    });

    it('sign out posts to /logout', async () => {
        const el = await mount(Topbar);
        await click(el.querySelector('button.user'));
        const out = [...document.body.querySelectorAll('button.it')].find((b) => b.textContent.includes(ui.en.sign_out));
        await click(out);
        expect(lastCall('/logout')).toBeTruthy();
    });

    const nav = [{ en: 'Money', ar: 'المال', items: [{ id: 'dashboard', href: '/dashboard', en: 'Dashboard', ar: 'لوحة التحكم' }, { id: 'invoices', href: '/invoices', en: 'Invoices', ar: 'الفواتير' }, { id: 'reports', href: '/reports/revenue', en: 'Reports', ar: 'التقارير' },
        { id: 'is', href: '/statements', en: 'Profit & loss', ar: 'الأرباح' }, { id: 'bs', href: '/statements?tab=bs', en: 'What we own', ar: 'ما نملكه' }, { id: 'cf', href: '/statements?tab=cf', en: 'Cash flow', ar: 'التدفقات' }, { id: 'auditor', href: '/auditor/journal', en: 'For the auditor', ar: 'للمراجع' }] }];
    it.each([['/invoices', 'Invoices'], ['/invoices?status=draft', 'Invoices'], ['/invoices/12', 'Invoices'], ['/dashboard', 'Dashboard'], ['/profile', null], ['/statements', 'Profit & loss'], ['/statements?from=2026-01-01&tab=pl', 'Profit & loss'], ['/statements?from=2026-01-01&tab=cf', 'Cash flow'], ['/statements?tab=bs', 'What we own'], ['/statements/issue', null], ['/auditor/trial', 'For the auditor']])('the bar at %s names %s, never another page', async (url, name) => {
        ctx.url = url; ctx.page = { nav };
        const el = await mount(Topbar);
        ctx.url = '/';
        expect(el.querySelector('.crumb b')?.textContent ?? null).toBe(name);
    });
});

describe('a refused form', () => {
    const toast = async (props) => { ctx.page = props; const el = await mount(Toasts); return el.querySelector('#toast'); };

    it('says why at the bottom of the page: not every page has a place for the reason', async () => {
        const el = await toast({ errors: { pulse: 'The pulse must be between 20 and 250.', other: 'Second' } });
        expect(el.classList.contains('on')).toBe(true);
        expect(el.textContent).toContain('The pulse must be between 20 and 250.');
    });

    it('a notice of the server comes first, and with nothing to say it stays hidden', async () => {
        expect((await toast({ errors: { a: 'Reason' }, flash: { error: 'Already moved' } })).textContent).toContain('Already moved');
        reset();
        expect((await toast({})).classList.contains('on')).toBe(false);
    });
});

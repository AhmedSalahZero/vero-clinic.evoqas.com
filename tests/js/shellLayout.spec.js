// @vitest-environment jsdom
// Vero Clinics — the frame around every page: behaviour tests (run: npm test)
// Location: tests/js/shellLayout.spec.js
// The frame holds the "acting inside a clinic" bar, the subscription warning, the phone bottom bar with its menu drawer,
// and keeps the page's language, direction and theme in step with what the server says. The side menu's hover tips too.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import { button, click, ctx, lastCall, reset, tick, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Shell } = await import('@/Layouts/ShellLayout.vue');
const { default: Sidebar } = await import('@/Components/Sidebar.vue');

const nav = [{ en: 'Front desk', ar: 'الاستقبال', items: [
    { id: 'dashboard', href: '/dashboard', icon: 'home', en: 'Dashboard', ar: 'لوحة التحكم' }, { id: 'patients', href: '/patients', icon: 'users', en: 'Patients', ar: 'المرضى' },
    { id: 'appointments', href: '/appointments', icon: 'calendar', en: 'Appointments', ar: 'المواعيد' }, { id: 'queue', href: '/queue', icon: 'clock', en: 'Queue', ar: 'الطابور' },
    { id: 'invoices', href: '/invoices', icon: 'file', en: 'Invoices', ar: 'الفواتير' } ] }];
const user = (over = {}) => ({ name: 'Dr. Karim Nassar', role: 'company_admin', role_en: 'Organization Owner', role_ar: 'مالك المنشأة', theme: 'dark',
    company: { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو', currency: 'EGP', features: {}, sub_expiring: false, sub_days_left: null, sub_ends_at: null, ...(over.company ?? {}) } });
const open = async (page = {}) => {
    Object.assign(ctx.page, { nav, auth: { user: user(page.user ?? {}) }, support: { email: 'help@vero.test' }, impersonating: null, ...page.props });
    const el = document.createElement('div');
    document.body.appendChild(el);
    createApp({ render: () => h(Shell, null, { default: () => h('p', { id: 'body' }, 'the page body') }) }).mount(el);
    await nextTick();
    return el;
};

beforeEach(() => { reset(); document.documentElement.removeAttribute('data-acting'); document.documentElement.removeAttribute('data-theme'); document.body.className = ''; });

describe('the page follows the language and theme the server says', () => {
    it('English is left to right with the saved theme, Arabic is right to left', async () => {
        await open();
        expect(document.documentElement.getAttribute('lang')).toBe('en');
        expect(document.documentElement.getAttribute('dir')).toBe('ltr');
        expect(document.documentElement.getAttribute('data-theme')).toBe('dark');
        reset(); ctx.locale = 'ar';
        await open();
        expect(document.documentElement.getAttribute('lang')).toBe('ar');
        expect(document.documentElement.getAttribute('dir')).toBe('rtl');
    });

    it('the page body is drawn inside the frame', async () => {
        const el = await open();
        expect(el.querySelector('main.page #body').textContent).toBe('the page body');
    });
});

describe('acting inside a clinic', () => {
    const acting = (over = {}) => ({ company: 'Vero Clinic Group', company_ar: 'مجموعة فيرو', suspended: false, expired: false, ...over });

    it('shows the bar with the clinic name and an exit button that leaves the clinic', async () => {
        const el = await open({ props: { impersonating: acting() } });
        expect(el.querySelector('.actbar').textContent).toContain('Vero Clinic Group');
        expect(document.documentElement.hasAttribute('data-acting')).toBe(true);     // the menu and top bar make room for the bar
        await click(button(el, ui.en.exit_org));
        expect(lastCall('/exit-organization')).toMatchObject({ method: 'post' });
    });

    it('warns when the clinic being entered is suspended or its subscription has ended', async () => {
        const suspended = await open({ props: { impersonating: acting({ suspended: true }) } });
        expect(suspended.querySelector('.actbar').textContent).toContain(ui.en.acting_suspended);
        reset();
        const expired = await open({ props: { impersonating: acting({ expired: true }) } });
        expect(expired.querySelector('.actbar').textContent).toContain(ui.en.acting_expired);
    });

    it('no bar and no marker when the platform owner is not inside a clinic', async () => {
        const el = await open();
        expect(el.querySelector('.actbar')).toBeNull();
        expect(document.documentElement.hasAttribute('data-acting')).toBe(false);
    });
});

describe('the subscription warning', () => {
    it('counts the days left and offers the support email', async () => {
        const el = await open({ user: { company: { sub_expiring: true, sub_days_left: 5, sub_ends_at: '2026-12-01' } } });
        const note = el.querySelector('.main > .note');
        expect(note.textContent).toContain('5');
        expect(note.textContent).toContain('2026-12-01');
        expect(note.querySelector('a').getAttribute('href')).toBe('mailto:help@vero.test');
    });

    it.each([
        ['en', null, null, []], ['ar', null, null, []],
        ['en', 'help@vero.test', null, ['mailto:help@vero.test']], ['ar', null, '+20 100 555', ['tel:+20 100 555']],
        ['en', 'help@vero.test', '+20 100 555', ['mailto:help@vero.test', 'tel:+20 100 555']],
    ])('%s: is a whole sentence, and names who to contact only when there is somebody (%s, %s)', async (lang, email, phone, links) => {
        ctx.locale = lang;
        const el = await open({ user: { company: { sub_expiring: true, sub_days_left: 3, sub_ends_at: '2026-10-08' } }, props: { support: { email, phone } } });
        const note = el.querySelector('.main > .note');
        expect([...note.querySelectorAll('a')].map((a) => a.getAttribute('href'))).toEqual(links);
        expect(note.textContent.includes(ui[lang].sub_renew_contact)).toBe(links.length > 0);
        if (!links.length) expect(note.textContent.trim()).toBe(ui[lang].sub_ending.replace(':days', '3').replace(':date', '2026-10-08'));
        expect(ui[lang].sub_ending).toMatch(/\.$/);
        expect(ui[lang].sub_ends_today).toMatch(/\.$/);
    });

    it('on the last day it says it ends today, and without a support email there is no link', async () => {
        const el = await open({ user: { company: { sub_expiring: true, sub_days_left: 0, sub_ends_at: '2026-12-01' } }, props: { support: { email: null } } });
        const note = el.querySelector('.main > .note');
        expect(note.textContent).toContain(ui.en.sub_ends_today);
        expect(note.querySelector('a')).toBeNull();
    });

    it('far from the end nothing is shown', async () => {
        const el = await open();
        expect(el.querySelector('.main > .note')).toBeNull();
    });
});

describe('the phone bottom bar', () => {
    it('shows the first four menu items and More, and marks the page that is open', async () => {
        const el = await open();
        const items = [...el.querySelectorAll('nav.bnav a, nav.bnav button')];
        expect(items.length).toBe(5);                                   // four items + More
        expect(items.map((b) => b.textContent.trim()).slice(0, 4)).toEqual(['Dashboard', 'Patients', 'Appointments', 'Queue']);
        expect(el.querySelector('nav.bnav .on')).toBeNull();            // the open page is "/", which is none of them
        reset();
        const on = await open({ props: {} });
        expect(on.querySelector('nav.bnav')).not.toBeNull();
    });

    it('More opens the menu drawer, and a click on the dark area behind closes it', async () => {
        const el = await open();
        expect(el.querySelector('.scrim')).toBeNull();
        await click(button(el.querySelector('nav.bnav'), ui.en.more));
        expect(el.querySelector('.scrim')).not.toBeNull();
        expect(document.body.classList.contains('nav-open')).toBe(true);
        await click(el.querySelector('.scrim'));
        expect(el.querySelector('.scrim')).toBeNull();
        await click(button(el.querySelector('nav.bnav'), ui.en.more));
        await click(button(el.querySelector('nav.bnav'), ui.en.more));   // More again closes it
        expect(el.querySelector('.scrim')).toBeNull();
    });
});

describe('the side menu hover tips', () => {
    const side = async (dir = 'ltr') => {
        Object.assign(ctx.page, { nav, auth: { user: user() }, dir });
        const el = document.createElement('div'); document.body.appendChild(el);
        createApp({ render: () => h(Sidebar) }).mount(el); await nextTick();
        return el;
    };

    it('choosing a menu item closes the phone drawer', async () => {
        const { useShell } = await import('@/composables/useShell');
        const el = await side();
        const { drawer } = useShell();
        drawer.value = true; await nextTick();
        expect(document.body.classList.contains('nav-open')).toBe(true);
        el.querySelector('nav a.ni').click(); await nextTick();
        expect(drawer.value).toBe(false);
        expect(document.body.classList.contains('nav-open')).toBe(false);
    });

    it('while the menu is open there is no tip; once collapsed a hover shows the name and leaving hides it', async () => {
        const el = await side();
        const item = el.querySelector('.ni');
        item.dispatchEvent(new MouseEvent('mouseenter'));
        await tick();
        expect(el.querySelector('.nav-tip')).toBeNull();                 // the names are already visible
        await click(el.querySelector('.side-toggle'));                   // collapse to the icon rail
        item.getBoundingClientRect = () => ({ top: 100, height: 40, right: 60, left: 10 });
        item.dispatchEvent(new MouseEvent('mouseenter'));
        await tick();
        expect(el.querySelector('.nav-tip').textContent).toBe('Dashboard');
        item.dispatchEvent(new MouseEvent('mouseleave'));
        await tick();
        expect(el.querySelector('.nav-tip')).toBeNull();
        item.dispatchEvent(new FocusEvent('focus'));                     // the keyboard gets the same tip
        await tick();
        expect(el.querySelector('.nav-tip')).not.toBeNull();
        item.dispatchEvent(new FocusEvent('blur'));
        await tick();
        expect(el.querySelector('.nav-tip')).toBeNull();
        await click(el.querySelector('.side-toggle'));                   // leave the shared state open for other tests
    });

    it('in Arabic the tip sits on the other side of the icon', async () => {
        ctx.locale = 'ar';
        const el = await side('rtl');
        await click(el.querySelector('.side-toggle'));
        const item = el.querySelector('.ni');
        item.getBoundingClientRect = () => ({ top: 100, height: 40, right: 60, left: 900 });
        item.dispatchEvent(new MouseEvent('mouseenter'));
        await tick();
        expect(el.querySelector('.nav-tip').style.right).not.toBe('auto');
        await click(el.querySelector('.side-toggle'));
    });
});

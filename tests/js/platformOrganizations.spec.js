// @vitest-environment jsdom
// Vero Clinics — platform organizations buttons behaviour tests (run: npm test)
// Location: tests/js/platformOrganizations.spec.js
// What the platform owner can press on the clinics list: enter a clinic, suspend or reactivate it, and delete it for good.
// Deleting is permanent, so the button stays off until the clinic's name is typed exactly.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, lastCall, mount, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Orgs } = await import('@/Pages/Platform/Organizations.vue');

const org = (id, name, over = {}) => ({ id, name, name_ar: name, currency: 'EGP', clinic_type: 'general', is_active: true, users_count: 7, max_users: 10, price_per_user: 150, monthly_total: 1500, ends_at: '2026-12-01',
    days_left: 20, lapsed: false, branches_count: 2, features_on: 9, setup_done: true, delete_info: { users: 4, branches: 2, entries: 31 }, ...over });
const props = (rows) => ({ companies: { data: rows, links: [], from: 1, to: rows.length, total: rows.length, current_page: 1, last_page: 1, per_page: 25, prev_page_url: null, next_page_url: null }, warn_days: 7 });
const box = () => document.querySelector('.mdl');

beforeEach(reset);

describe('the buttons of a clinic on the list', () => {
    it('Enter signs the platform owner into that clinic', async () => {
        const el = await mount(Orgs, props([org(1, 'Vero'), org(2, 'Nile Clinic')]));
        await click([...el.querySelectorAll('button')].filter((b) => b.textContent.includes(ui.en.enter_org))[1]);
        expect(lastCall('/platform/organizations/2/enter')).toMatchObject({ method: 'post' });
    });

    it('an active clinic offers Suspend and a suspended one offers Reactivate, each sending the switch', async () => {
        const el = await mount(Orgs, props([org(1, 'Vero'), org(2, 'Nile Clinic', { is_active: false })]));
        await click(button(el, ui.en.suspend));
        expect(lastCall('/platform/organizations/1/toggle-active')).toMatchObject({ method: 'patch' });
        await click(button(el, ui.en.reactivate));
        expect(lastCall('/platform/organizations/2/toggle-active')).toMatchObject({ method: 'patch' });
    });

    it('offers the next page when there is one, and no link when everything fits', async () => {
        const one = props([org(1, 'Vero')]);
        const el = await mount(Orgs, { ...one, companies: { ...one.companies, total: 31, next_page_url: '/platform/organizations?page=2' } });
        expect(el.querySelector('.pager a').getAttribute('href')).toBe('/platform/organizations?page=2');
        reset();
        expect((await mount(Orgs, one)).querySelector('.pager a')).toBeNull();
    });

    it('says so when there are no clinics', async () => {
        const el = await mount(Orgs, props([]));
        expect(el.textContent).toContain(ui.en.no_organizations);
    });
});

describe('deleting a clinic for good', () => {
    it('shows what would be removed and keeps the final button off until the exact name is typed', async () => {
        const el = await mount(Orgs, props([org(1, 'Vero Clinic Group')]));
        await click(button(el, ui.en.delete_org));
        expect(box().textContent).toContain('31');                          // the entries that would go
        const forever = button(box(), ui.en.delete_forever);
        expect(forever.disabled).toBe(true);
        await type(box().querySelector('input.inp'), 'Vero Clinic');
        expect(forever.disabled).toBe(true);                                // half of the name is not enough
        await type(box().querySelector('input.inp'), '  Vero Clinic Group ');
        expect(forever.disabled).toBe(false);                               // spaces around the name do not matter
        await submit(box());
        const sent = lastCall('/platform/organizations/1');
        expect(sent.method).toBe('delete');
        expect(sent.data.confirm_name).toBe('  Vero Clinic Group ');
        sent.options.onSuccess();
        await tick();
        expect(box()).toBeNull();
    });

    it('the pop-up closes by Cancel, the cross and a click outside, and opens empty the next time', async () => {
        const el = await mount(Orgs, props([org(1, 'Vero Clinic Group')]));
        await click(button(el, ui.en.delete_org));
        await type(box().querySelector('input.inp'), 'Vero');
        await click(button(box(), ui.en.cancel));
        expect(box()).toBeNull();
        await click(button(el, ui.en.delete_org));
        expect(box().querySelector('input.inp').value).toBe('');
        await click(box().querySelector('.ib'));
        expect(box()).toBeNull();
        await click(button(el, ui.en.delete_org));
        await click(document.querySelector('.mb-back'));
        expect(box()).toBeNull();
    });
});

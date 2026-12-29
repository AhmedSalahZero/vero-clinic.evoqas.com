// @vitest-environment jsdom
// The server refuses a box: does the person see why? Every page is used (see explore.js): each window is opened, filled and sent, the
// server answers with a message for every box it refuses, and the message of every box that a person types in has to be on the screen.
// Without it the button looks dead: nothing is saved and nothing is said. Boxes that are picked from a list are left out.
import { afterEach, describe, expect, it } from 'vitest';
import { PAGES, closePage, openPage, pageData, requests, settle } from './app.js';
import { FORMS, explore } from './explore.js';

const sources = import.meta.glob('../../../resources/js/Pages/**/*.vue', { query: '?raw', import: 'default', eager: true });
const sends = (component) => /\.(post|put|patch|delete|submit)\(|AppointmentModal|axios\[/.test(sources[`../../../resources/js/Pages/${component}.vue`]);

/** component => its saved pages */
const pages = {};
for (const name of PAGES) {
    const { component } = pageData(name);
    if (sends(component)) (pages[component] ??= []).push(name);
}
const reached = new Set();

/** Forms that this guard does not reach, and why. */
const NOT_REACHED = {
    'PATCH /appointments/{appointment}': 'opened from a record that is picked on the calendar first',
    'POST /appointments/{appointment}/cancel': 'opened from a record that is picked on the calendar first',
    'PATCH /platform/organizations/{company}': 'its window opens in a tab or a second window that the guard does not open',
    'PATCH /settings/branches/{branch}': 'its window opens in a tab or a second window that the guard does not open',
    'POST /settings/branches': 'its window opens in a tab or a second window that the guard does not open',
    'POST /bills/{bill}/cancel': 'its window opens in a tab or a second window that the guard does not open',
    'POST /tax/payments/{payment}/void': 'its window opens in a tab or a second window that the guard does not open',
    'POST /tax/reopen': 'its window opens in a tab or a second window that the guard does not open',
    'POST /month-end/year/close': 'its window opens in a tab or a second window that the guard does not open',
    'POST /month-end/year/reopen': 'its window opens in a tab or a second window that the guard does not open',
    'POST /claims/{claim}/add': 'its window opens in a tab or a second window that the guard does not open',
    'POST /invoices': 'a patient is searched for and picked first',
    'POST /lab': 'a patient is searched for and picked first',
    'POST /radiology': 'a patient is searched for and picked first',
    'POST /packages/sell': 'a patient is searched for and picked first',
    'PATCH /visits/{visit}': 'saved by itself while the person types, with "saved" or "not saved" next to it',
    'PUT /visits/{visit}/orders': 'saved by itself while the person types, with "saved" or "not saved" next to it',
    'PUT /visits/{visit}/prescriptions': 'saved by itself while the person types, with "saved" or "not saved" next to it',
    'PUT /visits/{visit}/services': 'saved by itself while the person types, with "saved" or "not saved" next to it',
    'PUT /invoices/{invoice}': 'saved by itself while the person types, with "saved" or "not saved" next to it',
    'POST /users/{user}/leaves': 'only for a doctor who is already saved',
    'POST /branch': 'one press in the top bar, nothing is typed',
    'POST /preferences': 'one press in the top bar, nothing is typed',
    'PUT /password': 'no page sends it',
};

afterEach(closePage);

describe('the page shows why the server refused', () => {
    it.each(Object.keys(pages))('%s', async (component) => {
        const found = {}, pressed = new Set();
        for (const name of pages[component]) await explore(name, found, pressed);
        Object.keys(found).forEach((form) => reached.add(form));

        const silent = Object.entries(found).filter(([, f]) => f.hidden.length).map(([form, f]) => `${form} [${f.page}]: ${f.hidden.join(', ')}`);
        expect(silent).toEqual([]);
    }, 300000);

    it('the page of the sign-in code sends the address that the code belongs to', async () => {
        await openPage('verification.notice');
        const code = document.querySelector('#code');
        code.value = '123456';
        code.dispatchEvent(new Event('input', { bubbles: true }));
        document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await settle();
        expect(requests.filter((q) => q.method !== 'GET').at(-1)).toMatchObject({ method: 'POST', url: '/verify-email', data: { code: '123456', email: pageData('verification.notice').props.email } });
    });

    it('every form was sent by a page', () => {
        expect(Object.keys(FORMS).filter((form) => !reached.has(form)).sort()).toEqual(Object.keys(NOT_REACHED).sort());
    });
});

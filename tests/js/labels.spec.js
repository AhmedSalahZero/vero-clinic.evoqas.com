// @vitest-environment jsdom
// Vero Clinics — the name above a field belongs to that field (run: npm test)
// Location: tests/js/labels.spec.js
import { afterAll, beforeEach, expect, it } from 'vitest';
import { tieLabels } from '@/lib/labels';

const wait = () => new Promise((r) => setTimeout(r));
const field = (id) => document.querySelector(id);
const watch = tieLabels();
afterAll(() => watch.disconnect());
beforeEach(() => { document.body.innerHTML = ''; });

it('ties each name to the field under it, also when the field comes later or is replaced', async () => {
    document.body.innerHTML = '<div class="fld" id="a"><label>Name</label><input type="hidden"><input class="inp"></div><div class="fld" id="b"><label>Type</label></div>';
    await wait();
    expect(field('#a .inp').labels[0].textContent).toBe('Name');
    expect(field('#b label').hasAttribute('for')).toBe(false);
    field('#b').insertAdjacentHTML('beforeend', '<div><select></select></div>');
    await wait();
    expect(field('#b select').labels[0].textContent).toBe('Type');
    field('#b div').innerHTML = '<textarea></textarea>';
    await wait();
    expect(field('#b textarea').labels[0].textContent).toBe('Type');
});

it('leaves a name that has its field already, and an id that the page gave', async () => {
    document.body.innerHTML = '<div class="fld" id="a"><label for="email">Email</label><input id="other"><input id="email"></div><div class="fld" id="b"><label>Phone</label><input id="phone"></div>';
    await wait();
    expect(field('#email').labels.length).toBe(1);
    expect(field('#other').labels.length).toBe(0);
    expect(field('#phone').labels[0].textContent).toBe('Phone');
});

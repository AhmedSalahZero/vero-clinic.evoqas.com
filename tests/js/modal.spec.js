// @vitest-environment jsdom
// Vero Clinics — the windows that open over a page, from the keyboard (run: npm test)
// Location: tests/js/modal.spec.js
import { createApp, h, nextTick, reactive, ref } from 'vue';
import { beforeEach, expect, it, vi } from 'vitest';
import { readFileSync, readdirSync } from 'node:fs';

const heard = {}, page = reactive({ props: { errors: {} } });
vi.mock('@inertiajs/vue3', () => ({ usePage: () => page, router: { on: (name, fn) => { heard[name] = fn; } } }));
const { default: Modal } = await import('@/Components/Modal.vue');
const { default: FieldError } = await import('@/Components/FieldError.vue');

const open = ref(null);
const body = (title, more = []) => h('form', { class: 'mdl' }, [h('div', { class: 'mh' }, [h('h3', title), h('button', { type: 'button', class: 'x' })]), h('div', { class: 'mc' }, more), h('div', { class: 'mf' }, [h('button', { type: 'button', class: 'last' })])]);
const press = (key, more = {}) => { const e = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...more }); (document.activeElement ?? document.body).dispatchEvent(e); return e; };
const $ = (s) => document.querySelector(s);

beforeEach(async () => {
    document.body.innerHTML = '<div id="app"></div>';
    open.value = null;
    createApp({ render: () => [
        h('button', { id: 'opener', onClick: () => (open.value = 'one') }),
        open.value === 'one' ? h(Modal, { key: 1, onClose: () => (open.value = null) }, () => body('New expense', [h('input', { id: 'hidden', type: 'hidden' }), h('input', { id: 'off', disabled: true }), h('input', { id: 'first' }), h(FieldError, { of: 'amount' }), h('button', { type: 'button', id: 'next', onClick: () => (open.value = 'two') })])) : null,
        open.value === 'two' ? h(Modal, { key: 2, onClose: () => (open.value = null) }, () => body('Only text')) : null,
    ] }).mount('#app');
    $('#opener').focus(); $('#opener').click(); await nextTick();
});

it('is announced with its title, and the cursor goes to the first field', () => {
    expect([$('.mdl').getAttribute('role'), $('.mdl').getAttribute('aria-modal')]).toEqual(['dialog', 'true']);
    expect(document.getElementById($('.mdl').getAttribute('aria-labelledby')).textContent).toBe('New expense');
    expect(document.activeElement.id).toBe('first');
});

it('Tab goes round inside it, and comes back when the cursor was lost', () => {
    $('.last').focus(); expect(press('Tab').defaultPrevented).toBe(true); expect(document.activeElement.className).toBe('x');
    press('Tab', { shiftKey: true }); expect(document.activeElement.className).toBe('last');
    $('#first').focus(); expect(press('Tab').defaultPrevented).toBe(false);
    document.activeElement.blur(); press('Tab'); expect(document.activeElement.className).toBe('x');
});

it('Esc closes it and the cursor goes back to the button', async () => {
    press('Escape'); await nextTick();
    expect($('.mdl')).toBe(null); expect(document.activeElement.id).toBe('opener');
    press('Escape');                                                  // nothing is listening any more
});

it('Esc waits while something is being saved, and while a word is being composed', async () => {
    press('Escape', { isComposing: true }); await nextTick(); expect($('.mdl')).not.toBe(null);
    heard.start({ detail: { visit: { method: 'post' } } }); press('Escape'); await nextTick(); expect($('.mdl')).not.toBe(null);
    heard.finish({ detail: { visit: { method: 'post' } } });
    heard.start({ detail: { visit: { method: 'get' } } });            // a list that refreshes by itself is not a save
    press('Escape'); await nextTick(); expect($('.mdl')).toBe(null);
});

it('a window opened from another window goes back to the button of the first one', async () => {
    $('#next').focus(); $('#next').click(); await nextTick();
    expect($('h3').textContent).toBe('Only text');
    expect(document.activeElement).toBe($('.mdl'));                   // no field: the window itself, so Enter presses nothing
    press('Escape'); await nextTick(); expect(document.activeElement.id).toBe('opener');
});

it('Shift+Tab does not leave a window that has the cursor on itself', async () => {
    $('#next').focus(); $('#next').click(); await nextTick();
    expect(press('Tab', { shiftKey: true }).defaultPrevented).toBe(true);
    expect(document.activeElement.className).toBe('last');
});

it('a click beside the window still closes it, a click inside does not', async () => {
    $('.mdl').click(); await nextTick(); expect($('.mdl')).not.toBe(null);
    $('.mb-back').click(); await nextTick(); expect($('.mdl')).toBe(null);
});

it('says why a field was refused, and starts clean when it is opened again', async () => {
    page.props = { errors: { amount: ['Too much.'], other: 'No.' } }; await nextTick();
    expect($('.mdl .err').textContent).toBe('Too much.');
    press('Escape'); await nextTick(); $('#opener').click(); await nextTick();
    expect($('.mdl .err')).toBe(null);
    page.props = { errors: { amount: 'Still too much.' } }; await nextTick();
    expect($('.mdl .err').textContent).toBe('Still too much.');
});

it('shows the first reason of several names', async () => {
    const { h: node, createApp: app } = await import('vue');
    const box = document.body.appendChild(document.createElement('div'));
    page.props = { errors: { other: 'No.', 'answers.1.approved': 'Too much.' } };
    app({ render: () => [node(FieldError, { of: 'claim answers' }), node(FieldError, { of: 'claim amount' })] }).mount(box);
    expect([...box.querySelectorAll('.err')].map((e) => e.textContent)).toEqual(['Too much.']);
});

it('every window of the app is made with it', () => {
    const files = readdirSync('resources/js', { recursive: true }).filter((f) => f.endsWith('.vue') && !f.endsWith('/Modal.vue'));
    expect(files.filter((f) => /class="mb-back/.test(readFileSync(`resources/js/${f}`, 'utf8')))).toEqual([]);
});

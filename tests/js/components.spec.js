// @vitest-environment jsdom
// Vero Clinics — shared pieces behaviour tests (run: npm test)
// Location: tests/js/components.spec.js
// The small parts many screens reuse: the patient search box, the previous/next pager, the flash messages
// and the dropdown. If one of these breaks, every screen that uses it breaks, so each is tested on its own.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, ref } from 'vue';
import { button, click, ctx, mount, reset, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: PatientPicker } = await import('@/Components/PatientPicker.vue');
const { default: Pager } = await import('@/Components/Pager.vue');
const { default: Toasts } = await import('@/Components/Toasts.vue');
const { default: Popover } = await import('@/Components/Popover.vue');
const { default: Tile } = await import('@/Components/Tile.vue');
const { default: PageHeader } = await import('@/Components/PageHeader.vue');

const salma = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', phone: '0100 123 4567' };
const omar = { id: 4, code: 'P-10004', name: 'Omar Fathy', name_ar: 'عمر فتحي', phone: '0111 000 2222' };

beforeEach(() => { reset(); vi.useFakeTimers(); });
afterEach(() => vi.useRealTimers());

describe('patient search box', () => {
    // A tiny parent that holds the chosen patient the way a real screen does (v-model).
    const harness = (get, url) => {
        window.axios = { get };
        const chosen = ref(null);
        const el = document.createElement('div'); document.body.appendChild(el);
        createApp({ render: () => h(PatientPicker, { modelValue: chosen.value, 'onUpdate:modelValue': (v) => (chosen.value = v), ...(url ? { searchUrl: url } : {}) }) }).mount(el);
        return { el, chosen };
    };
    const search = async (el, text) => { await type(el.querySelector('input'), text); await vi.advanceTimersByTimeAsync(300); await tick(); };

    it('says that nobody was found, and only after the answer', async () => {
        const { el } = harness(vi.fn(async () => ({ data: { patients: [] } })));
        await type(el.querySelector('input'), 'Zzyzx');
        expect(el.querySelector('[data-none]')).toBeNull();
        await vi.advanceTimersByTimeAsync(300); await tick();
        expect(el.querySelector('[data-none]').textContent).toBe(ui.en.pt_none_found);
        await type(el.querySelector('input'), 'Z');
        expect(el.querySelector('[data-none]')).toBeNull();
    });

    it('drops an answer that comes after the words were changed', async () => {
        let late;
        const { el } = harness(vi.fn(() => new Promise((r) => { late = r; })));
        await type(el.querySelector('input'), 'Sal'); await vi.advanceTimersByTimeAsync(300);
        await type(el.querySelector('input'), 'Salx');
        late({ data: { patients: [salma] } }); await tick(); await tick();
        expect(el.querySelector('.ptresults')).toBeNull();
    });

    it('does not search for fewer than two letters', async () => {
        const get = vi.fn(async () => ({ data: { patients: [salma] } }));
        const { el } = harness(get);
        await search(el, 'S');
        expect(get).not.toHaveBeenCalled();
    });

    it('waits for a pause in typing, asks the server once, and lists what comes back', async () => {
        const get = vi.fn(async () => ({ data: { patients: [salma, omar] } }));
        const { el } = harness(get, '/billing/patients');
        await type(el.querySelector('input'), 'Sa'); await vi.advanceTimersByTimeAsync(100);
        await type(el.querySelector('input'), 'Sal'); await vi.advanceTimersByTimeAsync(100);
        expect(get).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(300); await tick();
        expect(get).toHaveBeenCalledTimes(1);
        expect(get).toHaveBeenCalledWith('/billing/patients', { params: { q: 'Sal' } });
        expect(el.querySelectorAll('[role=option]').length).toBe(2);
        expect(el.textContent).toContain('P-10003');
    });

    it('choosing a patient shows them with a Change button; Change goes back to searching', async () => {
        const { el, chosen } = harness(vi.fn(async () => ({ data: { patients: [salma] } })));
        await search(el, 'Sal');
        await click(el.querySelector('[role=option] button'));
        expect(chosen.value).toEqual(salma);
        await nextTick();
        expect(el.textContent).toContain('Salma Adel');
        expect(el.querySelector('input')).toBeNull();
        await click(button(el, ui.en.ap_patient_change));
        expect(chosen.value).toBeNull();
        await nextTick();
        expect(el.querySelector('input')).not.toBeNull();
    });

    it('an old answer that arrives late never replaces a newer one', async () => {
        let slow;
        const get = vi.fn()
            .mockImplementationOnce(() => new Promise((r) => { slow = () => r({ data: { patients: [salma] } }); }))
            .mockImplementationOnce(async () => ({ data: { patients: [omar] } }));
        const { el } = harness(get);
        await search(el, 'Sal');                                        // first question, still waiting
        await search(el, 'Om');                                         // second question, answered at once
        expect(el.textContent).toContain('Omar Fathy');
        slow(); await tick(); await tick();                              // the first answer finally arrives
        expect(el.textContent).toContain('Omar Fathy');
        expect(el.textContent).not.toContain('Salma Adel');
    });

    it('clearing the text empties the list', async () => {
        const { el } = harness(vi.fn(async () => ({ data: { patients: [salma] } })));
        await search(el, 'Sal');
        expect(el.querySelectorAll('[role=option]').length).toBe(1);
        await search(el, '');
        expect(el.querySelectorAll('[role=option]').length).toBe(0);
    });

    it('shows the Arabic name in Arabic', async () => {
        ctx.locale = 'ar';
        const { el } = harness(vi.fn(async () => ({ data: { patients: [salma] } })));
        await search(el, 'سل');
        expect(el.textContent).toContain('سلمى عادل');
    });
});

describe('pager', () => {
    const page = (over) => ({ from: 26, to: 50, total: 80, prev_page_url: '/x?page=1', next_page_url: '/x?page=3', ...over });

    it('shows the range and both buttons in the middle of a list', async () => {
        const el = await mount(Pager, { data: page() });
        expect(el.textContent).toContain(ui.en.showing_range.replace(':first', '26').replace(':last', '50').replace(':count', '80'));
        expect(button(el, ui.en.previous).getAttribute('href')).toBe('/x?page=1');
        expect(button(el, ui.en.next).getAttribute('href')).toBe('/x?page=3');
    });

    it('has no Previous on the first page and no Next on the last', async () => {
        const first = await mount(Pager, { data: page({ prev_page_url: null }) });
        expect(button(first, ui.en.previous)).toBeUndefined();
        expect(button(first, ui.en.next)).toBeDefined();
        reset();
        const last = await mount(Pager, { data: page({ next_page_url: null }) });
        expect(button(last, ui.en.next)).toBeUndefined();
    });

    it('shows nothing at all for an empty list', async () => {
        const el = await mount(Pager, { data: page({ total: 0, from: null, to: null, prev_page_url: null, next_page_url: null }) });
        expect(el.querySelector('.pager')).toBeNull();
    });
});

describe('flash messages', () => {
    it('shows nothing when the server sent no message', async () => {
        ctx.page = { flash: {} };
        const el = await mount(Toasts);
        expect(el.querySelector('#toast').classList.contains('on')).toBe(false);
    });

    it('shows a message, and hides it after about four seconds', async () => {
        ctx.page = { flash: { success: 'Invoice issued' } };
        const el = await mount(Toasts);
        const toast = el.querySelector('#toast');
        expect(toast.classList.contains('on')).toBe(true);
        expect(toast.textContent).toContain('Invoice issued');
        await vi.advanceTimersByTimeAsync(4000); await nextTick();
        expect(toast.classList.contains('on')).toBe(true);
        await vi.advanceTimersByTimeAsync(400); await nextTick();
        expect(toast.classList.contains('on')).toBe(false);
    });

    it('an error wins over a success when both arrive', async () => {
        ctx.page = { flash: { success: 'Saved', error: 'Could not save' } };
        const el = await mount(Toasts);
        expect(el.querySelector('#toast').textContent).toContain('Could not save');
    });
});

describe('dropdown', () => {
    const mountPopover = async () => {
        const el = document.createElement('div'); document.body.appendChild(el);
        createApp({ render: () => h('div', [h('p', { id: 'outside' }, 'outside'), h(Popover, null, { trigger: ({ toggle }) => h('button', { id: 'trigger', onClick: toggle }, 'Open'), default: () => h('a', { id: 'item' }, 'Item') })]) }).mount(el);
        await nextTick();
        return el;
    };

    it('opens on click and closes when the trigger is clicked again', async () => {
        const el = await mountPopover();
        expect(el.querySelector('.pop')).toBeNull();
        await click(el.querySelector('#trigger'));
        expect(el.querySelector('.pop')).not.toBeNull();
        await click(el.querySelector('#trigger'));
        expect(el.querySelector('.pop')).toBeNull();
    });

    it('closes when something outside is clicked, or Escape is pressed, or an item is chosen', async () => {
        const el = await mountPopover();
        await click(el.querySelector('#trigger'));
        await click(el.querySelector('#outside'));
        expect(el.querySelector('.pop')).toBeNull();
        await click(el.querySelector('#trigger'));
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' })); await nextTick();
        expect(el.querySelector('.pop')).toBeNull();
        await click(el.querySelector('#trigger'));
        await click(el.querySelector('#item'));
        expect(el.querySelector('.pop')).toBeNull();
    });
});

describe('tiles and page headers', () => {
    it('a tile shows its label, its value and its note', async () => {
        const el = await mount(Tile, { label: 'Active packages', value: 12, icon: 'layers', color: 'blue', note: 'unearned' });
        expect(el.textContent).toContain('Active packages');
        expect(el.textContent).toContain('12');
        expect(el.textContent).toContain('unearned');
    });

    it('a page header shows the title and subtitle', async () => {
        const el = await mount(PageHeader, { title: 'Packages', subtitle: 'Prepaid sessions' });
        expect(el.textContent).toContain('Packages');
        expect(el.textContent).toContain('Prepaid sessions');
    });
});

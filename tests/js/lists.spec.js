// @vitest-environment jsdom
// Vero Clinics — what every list has: printing all of it, the next page from its top, the tab in the address (run: npm test)
// Location: tests/js/lists.spec.js
import { h, nextTick } from 'vue';
import { beforeEach, expect, it, vi } from 'vitest';
import { button, click, ctx, mount, reset, ui } from './helpers.js';
import ExportButtons from '@/Components/ExportButtons.vue';
import Pager from '@/Components/Pager.vue';
import { useTab } from '@/composables/useTab';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());
beforeEach(() => { reset(); ctx.url = '/bills?q=a&page=2'; window.print = vi.fn(); });
const list = (total, last_page) => ({ bills: { data: [], total, last_page, from: 1, to: 25, next_page_url: '/bills?page=2' } });
const pdf = (el) => el.querySelector('[data-test=export-pdf]');

it('printing a list of several pages brings all its rows first, and puts the page back afterwards', async () => {
    ctx.page = list(43, 2);
    const el = await mount(ExportButtons, { list: 'bills' });
    await click(pdf(el));
    expect(window.print).not.toHaveBeenCalled();
    const all = ctx.calls.at(-1);
    expect([all.method, all.options.only, all.options.data, all.options.preserveUrl]).toEqual(['reload', ['bills'], { print: 1, page: 1 }, true]);
    expect(pdf(el).disabled).toBe(true);
    await all.options.onSuccess(); await nextTick();
    expect(window.print).toHaveBeenCalledTimes(1);
    all.options.onFinish(); await nextTick();
    expect(pdf(el).disabled).toBe(false);
    window.dispatchEvent(new Event('afterprint'));
    expect(ctx.calls).toHaveLength(2);
    expect(ctx.calls[1].options.only).toEqual(['bills']);
    expect(ctx.calls[1].options.data).toBeUndefined();
    window.dispatchEvent(new Event('afterprint'));                    // the next paper is not this list
    expect(ctx.calls).toHaveLength(2);
});

it('a list of one page, and a page that is not a list, print at once', async () => {
    ctx.page = list(20, 1);
    await click(pdf(await mount(ExportButtons, { list: 'bills' })));
    await click(pdf(await mount(ExportButtons)));
    expect(window.print).toHaveBeenCalledTimes(2);
    expect(ctx.calls).toEqual([]);
});

it('a list too long to print says so and prints nothing', async () => {
    ctx.page = list(5001, 201);
    await click(pdf(await mount(ExportButtons, { list: 'bills' })));
    expect(window.print).not.toHaveBeenCalled();
    const { options } = ctx.calls.at(-1);
    expect(options.props({ a: 1 })).toEqual({ a: 1, flash: { warning: ui.en.print_too_long.replace(':count', '5001').replace(':max', '5000') } });
});

it('next and previous show the top of the list, and leave the page alone when the top is on the screen', async () => {
    const el = await mount({ render: () => h('div', { class: 'tw' }, [h(Pager, { data: list(43, 2).bills })]) });
    const box = el.querySelector('.tw'), next = button(el, ui.en.next);
    box.scrollIntoView = vi.fn();
    box.getBoundingClientRect = () => ({ top: 120 });
    next.dispatchEvent(new Event('success')); await nextTick();
    expect(box.scrollIntoView).not.toHaveBeenCalled();
    box.getBoundingClientRect = () => ({ top: -700 });
    next.dispatchEvent(new Event('success')); await nextTick();
    expect(box.scrollIntoView).toHaveBeenCalledTimes(1);
});

it('the open tab is read from the address and written to it without asking the server', async () => {
    let tab, openTab;
    const page = { setup() { [tab, openTab] = useTab(['bills', 'suppliers'], 'bills'); return () => null; } };
    ctx.url = '/bills?tab=suppliers&q=a'; await mount(page); expect(tab.value).toBe('suppliers');
    ctx.url = '/bills?tab=other&q=a'; await mount(page); expect(tab.value).toBe('bills');
    openTab('suppliers');
    expect(tab.value).toBe('suppliers');
    const { method, options } = ctx.calls.at(-1);
    expect([method, options.url, options.preserveState, options.preserveScroll]).toEqual(['replace', '/bills?tab=suppliers&q=a', true, true]);
    expect(options.props({ q: 'a', flash: { success: 'Saved' } })).toEqual({ q: 'a', flash: {} });
});

it('a search in the price list that finds nothing does not say that there are no services', async () => {
    const { default: Services } = await import('@/Pages/Services/Index.vue');
    const page = (counts) => mount(Services, { services: { data: [], links: [], total: 0, from: 0, to: 0, prev_page_url: null, next_page_url: null }, filters: { q: 'zz', category: '', status: '' }, categories: [], counts, currency: 'EGP', vat_on: false, vat_rate: 14 });
    const found = (await page({ all: 33 })).textContent;
    expect(found).toContain(ui.en.sv_none_found);
    expect(found).not.toContain(ui.en.sv_none_hint);
    reset();
    expect((await page({ all: 0 })).textContent).toContain(ui.en.sv_none_hint);
});

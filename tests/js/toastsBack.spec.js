// @vitest-environment jsdom
// Vero Clinics — the notice at the bottom of the page and the Back button (run: npm test)
// Location: tests/js/toastsBack.spec.js
// Back shows a page as the browser kept it, with the refusal it had then. It was read already and nothing was sent now.
import { createApp, h, nextTick, reactive } from 'vue';
import { expect, it, vi } from 'vitest';

const page = reactive({ props: { flash: {}, errors: {} } });
const heard = {};
vi.mock('@inertiajs/vue3', () => ({ usePage: () => page, router: { on: (name, fn) => { heard[name] = fn; } } }));

it('Back does not repeat an old refusal, and the next refusal is shown again', async () => {
    const { default: Toasts } = await import('@/Components/Toasts.vue');
    const el = document.createElement('div');
    createApp({ render: () => h(Toasts) }).mount(el);
    const on = () => el.querySelector('#toast').classList.contains('on');

    window.dispatchEvent(new PopStateEvent('popstate'));
    page.props = { flash: {}, errors: { name: 'The name is required.' } };
    await nextTick();
    expect(on()).toBe(false);

    heard.start();                                                    // they press Save
    page.props = { flash: {}, errors: { name: 'The name is required.' } };
    await nextTick();
    expect(on()).toBe(true);
});

it('a warning does not carry the check mark of a success', async () => {
    const { default: Toasts } = await import('@/Components/Toasts.vue');
    const icon = async (flash) => {
        heard.start();
        page.props = { flash, errors: {} };
        const el = document.createElement('div');
        createApp({ render: () => h(Toasts) }).mount(el);
        await nextTick();
        return el.querySelector('svg').outerHTML;
    };
    const [ok, warned, refused] = [await icon({ success: 'Saved' }), await icon({ warning: '2 still booked' }), await icon({ error: 'No' })];

    expect(warned).toBe(refused);
    expect(warned).not.toBe(ok);
});

it('a long notice stays long enough to be read, a short one does not', async () => {
    vi.useFakeTimers();
    const { default: Toasts } = await import('@/Components/Toasts.vue');
    const shownAfter = async (flash, ms) => {
        heard.start();
        page.props = { flash, errors: {} };
        const el = document.createElement('div');
        createApp({ render: () => h(Toasts) }).mount(el);
        await nextTick();
        vi.advanceTimersByTime(ms);
        await nextTick();
        return el.querySelector('#toast').classList.contains('on');
    };
    const long = 'The return was taken back. Now press Back at work and enter the right day. The leave stays as it was. The payroll of 2026-10 is already in the books and does not change. Put the difference in the next payroll.';

    expect(await shownAfter({ warning: long }, 10000)).toBe(true);
    expect(await shownAfter({ warning: long }, 15000)).toBe(false);
    expect(await shownAfter({ success: 'Saved' }, 4100)).toBe(true);
    expect(await shownAfter({ success: 'Saved' }, 4300)).toBe(false);
    vi.useRealTimers();
});

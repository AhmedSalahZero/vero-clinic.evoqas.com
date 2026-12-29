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

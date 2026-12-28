// @vitest-environment jsdom
// Vero Clinics — collapsible sidebar state tests (run: npm test)
// Location: tests/js/sidebar.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';

let useShell;
let store;

// Our own small in-memory "browser storage". Newer Node versions ship a half-working built-in one
// that hides the test browser's, so the tests bring their own and behave the same everywhere.
const fakeStorage = () => {
    const data = new Map();
    return {
        getItem: vi.fn((k) => (data.has(k) ? data.get(k) : null)),
        setItem: vi.fn((k, v) => { data.set(k, String(v)); }),
        removeItem: (k) => data.delete(k),
        clear: () => data.clear(),
    };
};

beforeEach(async () => {
    vi.resetModules();                       // a fresh sidebar each test
    store = fakeStorage();
    vi.stubGlobal('localStorage', store);
    document.documentElement.removeAttribute('data-side');
    document.body.className = '';
});

const load = async (saved) => {
    if (saved) store.setItem('vero_side', saved);
    ({ useShell } = await import('@/composables/useShell'));
    const shell = useShell();
    await nextTick();
    return shell;
};

describe('collapsible sidebar', () => {
    it('starts open when nothing was saved', async () => {
        const s = await load();
        expect(s.collapsed.value).toBe(false);
        expect(document.documentElement.hasAttribute('data-side')).toBe(false);
    });

    it('remembers a collapsed sidebar from last time', async () => {
        const s = await load('collapsed');
        expect(s.collapsed.value).toBe(true);
        expect(document.documentElement.getAttribute('data-side')).toBe('collapsed');
    });

    it('toggle collapses, saves the choice, and opens again', async () => {
        const s = await load();
        s.toggle(); await nextTick();
        expect(document.documentElement.getAttribute('data-side')).toBe('collapsed');
        expect(store.getItem('vero_side')).toBe('collapsed');
        s.toggle(); await nextTick();
        expect(document.documentElement.hasAttribute('data-side')).toBe(false);
        expect(store.getItem('vero_side')).toBe('open');
    });

    it('the phone drawer toggles a class on the page', async () => {
        const s = await load();
        s.drawer.value = true; await nextTick();
        expect(document.body.classList.contains('nav-open')).toBe(true);
        s.drawer.value = false; await nextTick();
        expect(document.body.classList.contains('nav-open')).toBe(false);
    });

    it('still works when the browser blocks storage', async () => {
        store.getItem.mockImplementation(() => { throw new Error('blocked'); });
        store.setItem.mockImplementation(() => { throw new Error('blocked'); });
        const s = await load();
        expect(() => s.toggle()).not.toThrow();
        expect(s.collapsed.value).toBe(true);
    });

    it('keeps working after the sidebar disappears and comes back (sign out, then sign in as someone else)', async () => {
        // The first sidebar to appear is the one that starts the watcher (as in real life: sign-in).
        const { useShell: shell } = await import('@/composables/useShell');

        // A stand-in sidebar that is shown, removed (sign-out) and shown again (next sign-in).
        const open = () => {
            const el = document.createElement('div');
            const app = createApp({ setup() { const s = shell(); return () => h('i', { onClick: s.toggle }); } });
            app.mount(el);
            return { app, el };
        };
        const first = open();
        first.app.unmount();
        const second = open();

        second.el.firstChild.click(); await nextTick();
        expect(document.documentElement.getAttribute('data-side')).toBe('collapsed');
        second.el.firstChild.click(); await nextTick();
        expect(document.documentElement.hasAttribute('data-side')).toBe(false);
    });
});

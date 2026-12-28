import { effectScope, ref, watchEffect } from 'vue';

/** Sidebar state shared by the sidebar, top bar and mobile bar. */
const collapsed = ref(false);
const drawer = ref(false);
let started = false;

export function useShell() {
    if (!started && typeof window !== 'undefined') {
        started = true;
        try { collapsed.value = localStorage.getItem('vero_side') === 'collapsed'; } catch (e) { /* private mode */ }
        // A detached scope: the watcher must outlive the sidebar that happened to create it. Otherwise
        // signing out (the sidebar disappears) would stop it, and after the next sign-in the sidebar
        // would no longer react to the collapse button.
        effectScope(true).run(() => {
            watchEffect(() => {
                if (collapsed.value) document.documentElement.setAttribute('data-side', 'collapsed');
                else document.documentElement.removeAttribute('data-side');
                document.body.classList.toggle('nav-open', drawer.value);
            });
        });
    }

    const toggle = () => {
        collapsed.value = !collapsed.value;
        try { localStorage.setItem('vero_side', collapsed.value ? 'collapsed' : 'open'); } catch (e) { /* ignore */ }
    };

    return { collapsed, drawer, toggle };
}

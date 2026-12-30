import { ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';

/** The open tab of a page, kept in the address (?tab=) so that a reload and Back open the same one. Nothing is asked from the server. */
export function useTab(tabs, first) {
    const page = usePage();
    const address = () => new URL(page.url ?? '/', window.location.origin);
    const asked = address().searchParams.get('tab');
    const tab = ref(tabs.includes(asked) ? asked : first);

    const openTab = (k) => {
        tab.value = k;
        const u = address();
        u.searchParams.set('tab', k);
        // without the notice of the last save, or it would be shown again
        router.replace({ url: u.pathname + u.search, preserveState: true, preserveScroll: true, props: (p) => ({ ...p, flash: {} }) });
    };

    return [tab, openTab];
}

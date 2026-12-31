import './lib/cameBack';
import '../css/app.css';

// Fonts are bundled (no internet needed): IBM Plex Sans for English, IBM Plex Sans Arabic for Arabic.
import '@fontsource/ibm-plex-sans/latin-400.css';
import '@fontsource/ibm-plex-sans/latin-500.css';
import '@fontsource/ibm-plex-sans/latin-600.css';
import '@fontsource/ibm-plex-sans/latin-700.css';
import '@fontsource/ibm-plex-sans-arabic/arabic-400.css';
import '@fontsource/ibm-plex-sans-arabic/arabic-500.css';
import '@fontsource/ibm-plex-sans-arabic/arabic-600.css';
import '@fontsource/ibm-plex-sans-arabic/arabic-700.css';

import './bootstrap';

import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import ShellLayout from '@/Layouts/ShellLayout.vue';
import { tieLabels } from '@/lib/labels';

// PWA: register the service worker that vite-plugin-pwa writes to /sw.js
if ('serviceWorker' in navigator && import.meta.env.PROD) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}

const appName = import.meta.env.VITE_APP_NAME || 'Vero Clinics';

createInertiaApp({
    title: (title) => (title ? `${title} — ${appName}` : appName),

    resolve: async (name) => {
        const page = await resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue'));
        // Every page inside the app uses the shell; sign-in pages (Auth/*) draw their own screen.
        if (page.default.layout === undefined && !name.startsWith('Auth/')) {
            page.default.layout = ShellLayout;
        }
        return page;
    },

    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
        tieLabels();
    },

    progress: { color: '#0E9AAE' },
});

import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { VitePWA } from 'vite-plugin-pwa';
import { copyFileSync, existsSync } from 'fs';
import { resolve } from 'path';
import { fileURLToPath } from 'url';

const __dirname = fileURLToPath(new URL('.', import.meta.url));

/** Workbox precaches /manifest.webmanifest — copy it from the build to the public root. */
function copyManifestToPublicRoot() {
    return {
        name: 'copy-manifest-to-public-root',
        closeBundle() {
            const built = resolve(__dirname, 'public/build/manifest.webmanifest');
            const root  = resolve(__dirname, 'public/manifest.webmanifest');
            if (existsSync(built)) copyFileSync(built, root);
        },
    };
}

export default defineConfig({
    // front-end tests (npm test) — also set in vitest.config.js
    test: { environment: 'jsdom', include: ['tests/js/**/*.spec.js'] },
    resolve: { alias: { '@': resolve(__dirname, 'resources/js') } },

    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/app.js'], refresh: true }),
        tailwindcss(),
        vue({ template: { transformAssetUrls: { base: null, includeAbsolute: false } } }),

        VitePWA({
            registerType: 'autoUpdate',
            strategies: 'generateSW',
            injectRegister: false,
            scope: '/',
            base: '/',
            manifestFilename: 'manifest.webmanifest',
            includeAssets: ['favicon.png', 'images/icons/icon-192.png', 'images/icons/icon-512.png', 'images/icons/icon-maskable-512.png'],
            manifest: {
                id: '/',
                name: 'Vero Clinics',
                short_name: 'Vero Clinic',
                description: 'Clinic management, analysis and accounting in one place.',
                theme_color: '#0A2A5E',
                background_color: '#FFFFFF',
                display: 'standalone',
                orientation: 'any',
                start_url: '/?source=pwa',
                scope: '/',
                prefer_related_applications: false,
                icons: [
                    { src: '/images/icons/icon-192.png', sizes: '192x192', type: 'image/png', purpose: 'any' },
                    { src: '/images/icons/icon-512.png', sizes: '512x512', type: 'image/png', purpose: 'any' },
                    { src: '/images/icons/icon-maskable-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
                ],
            },
            workbox: {
                navigateFallback: null,
                globDirectory: resolve(__dirname, 'public/build'),
                globPatterns: ['**/*.{js,css,woff2}'],
                globIgnores: ['**/manifest.webmanifest'],
                swDest: resolve(__dirname, 'public/sw.js'),
                modifyURLPrefix: { '': '/build/' },
                runtimeCaching: [
                    {
                        urlPattern: /\/images\/.+\.(jpg|png|webp|svg)$/,
                        handler: 'CacheFirst',
                        options: { cacheName: 'images-cache', expiration: { maxEntries: 50, maxAgeSeconds: 60 * 60 * 24 * 30 } },
                    },
                    {
                        urlPattern: /\.(woff|woff2|ttf|eot)$/,
                        handler: 'CacheFirst',
                        options: { cacheName: 'fonts-cache', expiration: { maxEntries: 20, maxAgeSeconds: 60 * 60 * 24 * 365 } },
                    },
                ],
            },
        }),

        copyManifestToPublicRoot(),
    ],
});

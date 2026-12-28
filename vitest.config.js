import { defineConfig } from 'vitest/config';
import vue from '@vitejs/plugin-vue';
import { resolve } from 'path';
import { fileURLToPath } from 'url';

const root = fileURLToPath(new URL('.', import.meta.url));

// Front-end tests:  npm test   (files: tests/js/*.spec.js)
export default defineConfig({
    plugins: [vue()],
    resolve: { alias: { '@': resolve(root, 'resources/js') } },
    test: {
        environment: 'jsdom',
        include: ['tests/js/**/*.spec.js'],
        // Coverage meter:  npx vitest run --coverage   (needs: npm install --save-dev @vitest/coverage-v8)
        // The numbers below are the lowest allowed. If a new screen or button is added without a test, the meter drops under
        // them and the command fails — raise the numbers whenever the tests improve, never lower them.
        coverage: {
            provider: 'v8',
            include: ['resources/js/**'],
            exclude: ['resources/js/app.js', 'resources/js/bootstrap.js'],   // the two start-up files: they only start the real browser app
            all: true,
            reporter: ['text-summary', 'html'],
            thresholds: { statements: 99, lines: 99, functions: 100 },
        },
    },
});

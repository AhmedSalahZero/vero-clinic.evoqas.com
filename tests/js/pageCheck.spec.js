// @vitest-environment node
// Vero Clinics — safety net: no screen without a test (run: npm test)
// Location: tests/js/pageCheck.spec.js
// Every screen file in resources/js/Pages must be named in at least one test file (or be a part of another screen, such as the
// dashboard pieces, which are opened through the Dashboard screen). A new screen added without any test fails here.
import { describe, expect, it } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'fs';
import { join } from 'path';

const walk = (d) => readdirSync(d).flatMap((n) => (statSync(join(d, n)).isDirectory() ? walk(join(d, n)) : [join(d, n)]));
const pages = walk('resources/js/Pages').filter((f) => f.endsWith('.vue')).map((f) => f.replace(/\\/g, '/').split('resources/js/Pages/')[1]);
const sources = walk('resources/js').filter((f) => f.endsWith('.vue') || f.endsWith('.js')).map((f) => [f.replace(/\\/g, '/'), readFileSync(f, 'utf8')]);
const tests = walk('tests/js').filter((f) => f.endsWith('.spec.js') && !f.includes('pageCheck')).map((f) => readFileSync(f, 'utf8')).join('\n');

describe('every screen has a test', () => {
    it('has screens to check', () => { expect(pages.length).toBeGreaterThan(40); });
    it.each(pages)('%s is opened by a test', (page) => {
        const name = page.replace('.vue', '');
        const loose = new RegExp(`Pages/${name.replace('/', '\\/')}(\\.vue)?['"\`]`);
        const base = name.split('/').pop();
        const part = sources.some(([f, text]) => !f.endsWith(`Pages/${page}`) && text.includes(`/${base}.vue`));
        expect(part || loose.test(tests) || tests.includes(`'${name}'`) || tests.includes(`"${name}"`), `${page} is not named in any test file`).toBe(true);
    });
});

// The shared steps of the journeys: sign in as a role, take a picture, check, and remember what failed.
// Start with  bash e2e/reset.sh  and  bash e2e/serve.sh ; see README.md.
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)(process.env.JOURNEY_PLAYWRIGHT || 'playwright');
export const BASE = `http://127.0.0.1:${process.env.JOURNEY_PORT || 8123}`;
export const SIZES = { d: { width: 1366, height: 900 }, m: { width: 390, height: 844 } };
export const OUT = process.env.JOURNEY_SHOTS || fileURLToPath(new URL('../storage/e2e-run', import.meta.url));   // the same folder wherever it is started from
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const sessions = {};
export const results = [];

/** A page signed in as this address (one sign-in per address, reused), in a language and a size. */
export async function as(email, { lang = 'ar', size = 'd' } = {}) {
    if (!sessions[email]) {
        const c = await browser.newContext({ baseURL: BASE });
        const p = await c.newPage();
        await p.goto('/login');
        await p.fill('#email', email);
        await p.fill('#password', process.env.JOURNEY_PASSWORD);
        await p.click('button[type=submit]');
        await p.waitForURL((u) => !u.pathname.includes('login'));
        sessions[email] = await c.storageState();
        await c.close();
    }
    const context = await browser.newContext({ baseURL: BASE, storageState: sessions[email], viewport: SIZES[size] });
    const page = await context.newPage();
    page.failed = [];
    page.on('response', (r) => { if (r.status() >= 400 && r.url().startsWith(BASE)) page.failed.push(`${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`); });
    page.on('pageerror', (e) => page.failed.push(`script: ${e.message}`));
    page.console = [];
    page.on('console', (m) => { if (m.type() === 'error') page.console.push(m.text()); });
    const now = async () => { await page.goto('/dashboard'); await page.waitForLoadState('networkidle'); return page.getAttribute('html', 'lang'); };
    if ((await now()) !== lang) {
        const answer = await page.evaluate((l) => window.axios.post('/preferences', { language: l }).then((r) => r.status, (e) => e.message), lang);
        if ((await now()) !== lang) throw new Error(`the language did not change to ${lang}: ${answer}`);
    }
    page.failed.length = 0;
    return page;
}

/** A page of somebody who has not signed in. */
export async function guest({ size = 'd' } = {}) {
    const page = await (await browser.newContext({ baseURL: BASE, viewport: SIZES[size] })).newPage();
    page.failed = []; page.console = [];
    page.on('response', (r) => { if (r.status() >= 400 && r.url().startsWith(BASE)) page.failed.push(`${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`); });
    page.on('pageerror', (e) => page.failed.push(`script: ${e.message}`));
    page.on('console', (m) => { if (m.type() === 'error') page.console.push(m.text()); });
    return page;
}

/** One checked fact. */
export function check(name, ok, seen = '') {
    results.push([ok, name]);
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${ok ? '' : `   → ${seen}`}`);
}

/** A picture of the page, and two things a picture can hide: sideways scroll and a request that failed. */
export async function shot(page, name, { full = true } = {}) {
    await page.waitForLoadState('networkidle');
    const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    check(`${name}: no sideways scroll`, wide <= 1, `${wide}px`);
    check(`${name}: no failed request`, page.failed.length === 0, page.failed.join(', '));
    page.failed.length = 0;
    await page.screenshot({ path: `${OUT}/${name}.png`, fullPage: full });
}

/** The signed-in person opens a shift with an empty till. */
export async function openShift(page) {
    await page.goto('/cashier');
    const form = page.locator('form', { has: page.locator('input[type=number]') }).first();
    await form.locator('input[type=number]').first().fill('0');
    await form.locator('button[type=submit]').click();
    await page.waitForLoadState('networkidle');
}

export const text = (page, sel = 'main') => page.locator(sel).first().innerText();
export async function finish() {
    await browser.close();
    const bad = results.filter(([ok]) => !ok).length;
    console.log(`\n${results.length - bad} passed, ${bad} failed`);
    process.exit(bad ? 1 : 0);
}

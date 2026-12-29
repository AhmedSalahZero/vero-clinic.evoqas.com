// @vitest-environment jsdom
// Every page opens with what the server really sends it, in English and in Arabic (see app.js). A new page is picked up by itself.
// Nothing may break: no error, no Vue warning, and no missing value, raw key or empty :place in what a person reads.
import { afterEach, describe, expect, it } from 'vitest';
import { PAGES, badTexts, closePage, openPage, textsOnScreen } from './app.js';

afterEach(closePage);

describe('every page opens, in both languages', () => {
    it('finds the saved pages', () => expect(PAGES.length).toBeGreaterThan(120));

    it.each(PAGES)('%s', async (name) => {
        for (const locale of ['en', 'ar']) {
            const { problems } = await openPage(name, { locale });
            expect(problems, locale).toEqual([]);
            expect(textsOnScreen().length, `${locale}: the page is empty`).toBeGreaterThan(5);
            expect(badTexts(), locale).toEqual([]);
            if (!name.startsWith('login') && !name.startsWith('password.') && !name.startsWith('verification.')) expect(document.documentElement.dir).toBe(locale === 'ar' ? 'rtl' : 'ltr');
        }
    });
});

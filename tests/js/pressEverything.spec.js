// @vitest-environment jsdom
// Vero Clinics — "press everything" tests (run: npm test)
// Location: tests/js/pressEverything.spec.js
// Opens every screen that render.spec.js opens (same realistic data, both languages) and then uses it hard: types into every
// field, chooses every option, ticks every box, presses every button including those inside pop-ups, and lets the server
// "answer" every save so the steps after saving run too. The test fails if any screen breaks while being used.
import { afterAll, expect, it, vi } from 'vitest';
import * as press from './press.js';

vi.setConfig({ testTimeout: 1200000 });
globalThis.__PRESS = press;
globalThis.__WATCH = true;

await import('./render.spec.js');

afterAll(() => {
    // one summary check at the end of the file: nothing may have crashed while the screens were being used
    expect(press.crashes, press.crashes.join('\n')).toEqual([]);
});

it('the press-everything run is switched on', () => {
    expect(globalThis.__PRESS).toBe(press);
});

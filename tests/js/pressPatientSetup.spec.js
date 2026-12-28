// @vitest-environment jsdom
// Vero Clinics — "press everything" tests, patients and settings (run: npm test)
// Location: tests/js/pressPatientSetup.spec.js
// Uses the patient form, the setup screens and the settings hard, as set in patientAndSetup.spec.js.
// This file runs only that one test file, because it sets its own clock and server answers (see pressMore.spec.js).
import { afterAll, expect, it, vi } from 'vitest';
import * as press from './press.js';
import { ctx, mount, reset } from './helpers.js';

vi.setConfig({ testTimeout: 1200000 });
globalThis.__mounted = [];

import.meta.glob('./patientAndSetup.spec.js', { eager: true });

it('every screen opened by the patientAndSetup tests survives being used hard', async () => {
    const screens = await press.pressRecorded({ mount, ctx, reset });
    if (!process.env.PRESS_ONLY) expect(screens).toBeGreaterThan(0);
});

afterAll(() => { expect(press.crashes, press.crashes.join('\n')).toEqual([]); });

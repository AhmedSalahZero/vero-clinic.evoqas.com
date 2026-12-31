// @vitest-environment jsdom
// Vero Clinics — "press everything" tests for the screens the other test files open (run: npm test)
// Location: tests/js/pressMore.spec.js
// Runs every other screen test file again. Each test makes its own careful checks as before. Afterwards, each screen that
// test opened (with the same data) is opened again fresh and used hard: every field typed into, every option chosen, every
// box ticked, every button pressed (pop-ups included), and the server "answers" what was sent so the steps after saving run too.
// A screen that crashes while being used fails here.
import { afterAll, expect, it, vi } from 'vitest';
import * as press from './press.js';
import { ctx, mount, reset } from './helpers.js';

vi.setConfig({ testTimeout: 1200000 });
globalThis.__mounted = [];                                        // helpers.mount() notes every screen the other tests open

// The very last test of this file: all screens the other tests opened are used hard, one after the other (not in between those
// tests, so their careful checks are never disturbed).
const PARTS = 6;                                                  // the work is split so that no single test runs for very long, even on a slow computer
for (let part = 0; part < PARTS; part++) {
    it(`every screen opened by the other tests survives being used hard (part ${part + 1} of ${PARTS})`, async () => {
        const screens = await press.pressRecorded({ mount, ctx, reset, part, parts: PARTS });
        if (!process.env.PRESS_ONLY) expect(screens).toBeGreaterThan(2);
    });
}

afterAll(() => { expect(press.crashes, press.crashes.join('\n')).toEqual([]); });

import.meta.glob(['./*.spec.js', '!./render.spec.js', '!./pressEverything.spec.js', '!./pressMore.spec.js', '!./sidebar.spec.js', '!./appointmentActions.spec.js', '!./invoiceEditor.spec.js', '!./patientAndSetup.spec.js', '!./useT.spec.js', '!./toastsBack.spec.js', '!./cameBack.spec.js', '!./formStandIn.spec.js', '!./modal.spec.js', '!./labels.spec.js', '!./lists.spec.js', '!./pressAppointments.spec.js', '!./pressInvoiceEditor.spec.js', '!./pressPatientSetup.spec.js'], { eager: true });

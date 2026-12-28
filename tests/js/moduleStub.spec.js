// @vitest-environment jsdom
// Vero Clinics — "coming later" page behaviour tests (run: npm test)
// Location: tests/js/moduleStub.spec.js
// A module that is on the menu but not built yet opens a friendly page that names it, says which phase brings it, and leads back.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ctx, mount, reset, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Module } = await import('@/Pages/Module.vue');
const module = { en: 'Pharmacy', ar: 'الصيدلية', icon: 'pill' };

beforeEach(reset);

describe('a module that is not built yet', () => {
    it('names the module, says which phase brings it, and leads back to the dashboard', async () => {
        const el = await mount(Module, { module, phase: 7 });
        expect(el.textContent).toContain('Pharmacy');
        expect(el.textContent).toContain(ui.en.module_coming);
        expect(el.textContent).toContain(ui.en.module_phase.replace(':phase', '7'));
        expect(el.querySelector('a[href="/dashboard"]').textContent).toContain(ui.en.back_to_dashboard);
    });

    it('is the same in Arabic', async () => {
        ctx.locale = 'ar';
        const el = await mount(Module, { module, phase: 7 });
        expect(el.textContent).toContain('الصيدلية');
        expect(el.textContent).toContain(ui.ar.module_coming);
    });
});

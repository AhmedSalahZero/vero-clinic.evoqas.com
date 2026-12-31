// @vitest-environment jsdom
// Vero Clinics — the stand-in for a form behaves like the real one (run: npm test)
// Location: tests/js/formStandIn.spec.js
// After a good save the values that are in the boxes become the values reset() goes back to. A window that opens again with reset() shows the last payment.
import { beforeEach, expect, it, vi } from 'vitest';
import { router, useForm as realForm } from '@inertiajs/vue3';
import { ctx, inertiaMock, reset } from './helpers.js';

const { useForm: standIn } = await inertiaMock();
const real = vi.spyOn(router, 'post').mockImplementation((url, data, options) => { ctx.calls.push({ url, data, options }); });
const answer = async (what, page = { props: {} }) => ctx.calls.at(-1).options?.[what]?.(page);

beforeEach(() => { reset(); real.mockClear(); });

for (const [name, useForm] of [['Inertia', realForm], ['the stand-in', standIn]]) {
    it(`${name}: after a good save reset() brings back what was sent`, async () => {
        const form = useForm({ method: 'cash', reference: '' });
        Object.assign(form, { method: 'card', reference: '4471' });
        form.post('/payments');
        await answer('onSuccess');
        form.method = 'bank';
        form.reset();
        expect([form.method, form.reference]).toEqual(['card', '4471']);
    });

    it(`${name}: a refused save changes nothing, reset() brings back the first values`, async () => {
        const form = useForm({ method: 'cash', reference: '' });
        form.reference = '4471';
        form.post('/payments', { onError: () => {} });
        await answer('onError', { reference: 'Used before.' });
        form.reset('reference');
        expect(form.reference).toBe('');
    });

    it(`${name}: a page that empties the form when it was saved stays empty`, async () => {
        const form = useForm({ reference: '' });
        const closed = vi.fn(() => form.reset());
        form.reference = '4471';
        form.post('/payments', { onSuccess: closed });
        await answer('onSuccess');
        expect(closed).toHaveBeenCalledOnce();
        form.reference = 'x';
        form.reset();
        expect(form.reference).toBe('');
    });
}

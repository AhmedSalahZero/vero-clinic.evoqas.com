// @vitest-environment jsdom
// Vero Clinics — service and insurance-contract form behaviour tests (run: npm test)
// Location: tests/js/priceForms.spec.js
// The margin that appears while a service's price and cost are typed, and the contract price list:
// ticking, searching, "raise all by %", and exactly which rows are sent when it is saved.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, reset, submit, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: ServiceForm } = await import('@/Pages/Services/Form.vue');
const { default: ContractForm } = await import('@/Pages/Insurers/ContractForm.vue');

beforeEach(reset);

describe('service form', () => {
    const props = (over = {}) => ({ service: null, categories: ['cons', 'derm', 'lab'], currency: 'EGP', vat_on: true, vat_rate: 14, ...over });
    const field = (el, label) => [...el.querySelectorAll('.fld')].find((f) => f.querySelector('label')?.textContent.startsWith(label)).querySelector('input,select');
    const margin = (el) => { const dt = [...el.querySelectorAll('dl.kv dt')].find((d) => d.textContent === ui.en.sv_margin); return dt.nextElementSibling.textContent.trim(); };

    it('shows no margin until both a price and a cost are typed', async () => {
        const el = await mount(ServiceForm, props());
        expect(margin(el)).toBe('—');
        await type(field(el, ui.en.sv_l_price), '500');
        expect(margin(el)).toBe('—');
        await type(field(el, ui.en.sv_l_cost), '200');
        expect(margin(el)).not.toBe('—');
    });

    it('margin = (price - cost) / price: 500 and 200 give 60%; 300 and 100 give 66.7%', async () => {
        const el = await mount(ServiceForm, props());
        await type(field(el, ui.en.sv_l_price), '500'); await type(field(el, ui.en.sv_l_cost), '200');
        expect(margin(el)).toBe('60%');
        await type(field(el, ui.en.sv_l_price), '300'); await type(field(el, ui.en.sv_l_cost), '100');
        expect(margin(el)).toBe('66.7%');
    });

    it('a cost above the price gives a negative margin, and a price of zero gives none', async () => {
        const el = await mount(ServiceForm, props());
        await type(field(el, ui.en.sv_l_price), '100'); await type(field(el, ui.en.sv_l_cost), '150');
        expect(margin(el)).toBe('-50%');
        await type(field(el, ui.en.sv_l_price), '0');
        expect(margin(el)).toBe('—');
    });

    it('a cost of zero is a real cost (100% margin), not "no cost"', async () => {
        const el = await mount(ServiceForm, props());
        await type(field(el, ui.en.sv_l_price), '100'); await type(field(el, ui.en.sv_l_cost), '0');
        expect(margin(el)).toBe('100%');
    });

    it('only offers the VAT switch when VAT is on for the organization', async () => {
        const on = await mount(ServiceForm, props());
        expect(on.textContent).toContain(ui.en.sv_l_taxable);
        reset();
        const off = await mount(ServiceForm, props({ vat_on: false }));
        expect(off.textContent).not.toContain(ui.en.sv_l_taxable);
    });

    it('a new service is created with POST and starts active, not taxable', async () => {
        const el = await mount(ServiceForm, props());
        await type(field(el, ui.en.sv_l_name_en), 'Laser session'); await type(field(el, ui.en.sv_l_price), '1000');
        await submit(el.querySelector('form'));
        expect(lastCall('/services').method).toBe('post');
        expect(lastCall('/services').data).toMatchObject({ name: 'Laser session', price: 1000, category: 'cons', duration_minutes: 20, taxable: false, is_active: true });
    });

    it('an existing service opens filled in and saves with PATCH to its own address', async () => {
        const service = { id: 8, name: 'Peel', name_ar: 'تقشير', category: 'derm', price: 750, cost: 250, duration_minutes: 30, taxable: true, is_active: true };
        const el = await mount(ServiceForm, props({ service }));
        expect(field(el, ui.en.sv_l_name_en).value).toBe('Peel');
        expect(margin(el)).toBe('66.7%');
        await type(field(el, ui.en.sv_l_price), '800');
        await submit(el.querySelector('form'));
        expect(lastCall('/services/8').method).toBe('patch');
        expect(lastCall('/services/8').data).toMatchObject({ price: 800, taxable: true });
    });

    it('the switches turn on and off', async () => {
        const el = await mount(ServiceForm, props());
        const taxable = el.querySelector(`button.sw[aria-label="${ui.en.sv_l_taxable}"]`);
        expect(taxable.getAttribute('aria-checked')).toBe('false');
        await click(taxable);
        expect(taxable.getAttribute('aria-checked')).toBe('true');
    });
});

describe('insurance contract form', () => {
    const services = [
        { id: 1, code: 'S01', name: 'General consultation', name_ar: 'كشف عام', category: 'cons', standard: 450, price: null, listed: false, covered: true, needs_approval: false },
        { id: 2, code: 'S02', name: 'Laser session', name_ar: 'جلسة ليزر', category: 'derm', standard: 1000, price: 900, listed: true, covered: true, needs_approval: false },
        { id: 3, code: 'S03', name: 'MRI knee', name_ar: 'رنين', category: 'rad', standard: 3200, price: null, listed: true, covered: true, needs_approval: true },
        { id: 4, code: 'S04', name: 'Cosmetic peel', name_ar: 'تقشير', category: 'derm', standard: 333.33, price: null, listed: true, covered: false, needs_approval: true },
    ];
    const props = (over = {}) => ({ insurer: { id: 1, name: 'MedNet', name_ar: 'ميدنت' }, contract: null, services, categories: ['cons', 'derm', 'rad'], currency: 'EGP', today: '2026-11-02', ...over });
    const rows = (el) => [...el.querySelectorAll('tbody tr')].filter((r) => r.querySelector('.cb'));
    const price = (row) => row.querySelector('input[type=number]');
    const summary = (el, label) => [...el.querySelectorAll('dl.kv dt')].find((d) => d.textContent === label).nextElementSibling.textContent.trim();
    // a fresh copy of the services each time, because the screen edits its rows
    const fresh = () => services.map((s) => ({ ...s }));

    it('opens with today as the start date, a 20% co-pay, and counts the listed services', async () => {
        const el = await mount(ContractForm, props({ services: fresh() }));
        expect(summary(el, ui.en.ins_c_copay)).toBe('20%');
        expect(summary(el, ui.en.ins_c_period)).toContain('2026-11-02');
        expect(summary(el, ui.en.ins_c_lines)).toBe(ui.en.ins_cf_listed_n.replace(':n', '3'));
    });

    it('ticking a service puts it on the list and unlocks its price', async () => {
        const el = await mount(ContractForm, props({ services: fresh() }));
        const first = rows(el)[0];
        expect(price(first).disabled).toBe(true);
        await click(first.querySelector('.cb'));
        expect(price(first).disabled).toBe(false);
        expect(summary(el, ui.en.ins_c_lines)).toBe(ui.en.ins_cf_listed_n.replace(':n', '4'));
    });

    it('"needs approval" can only be on for a covered service', async () => {
        const el = await mount(ContractForm, props({ services: fresh() }));
        const peel = rows(el)[3];                                           // not covered
        const approval = peel.querySelectorAll('button.sw')[1];
        expect(approval.disabled).toBe(true);
        expect(approval.getAttribute('aria-checked')).toBe('false');         // looks off even though the stored value is on
        await click(peel.querySelectorAll('button.sw')[0]);                  // cover it
        expect(approval.disabled).toBe(false);
        expect(approval.getAttribute('aria-checked')).toBe('true');
        await click(approval);                                              // switch "needs approval" off again
        expect(approval.getAttribute('aria-checked')).toBe('false');
    });

    it('search narrows the rows by name, Arabic name or code', async () => {
        const el = await mount(ContractForm, props({ services: fresh() }));
        const box = el.querySelector('.sch input');
        await type(box, 'laser');
        expect(rows(el).length).toBe(1);
        await type(box, 'S03');
        expect(rows(el).length).toBe(1);
        await type(box, 'رنين');
        expect(rows(el).length).toBe(1);
        await type(box, '');
        expect(rows(el).length).toBe(4);
    });

    it('"tick all" and "untick" act only on the rows that are showing', async () => {
        const el = await mount(ContractForm, props({ services: fresh() }));
        await type(el.querySelector('.sch input'), 'laser');
        await click(button(el, ui.en.ins_cf_untick));
        await type(el.querySelector('.sch input'), '');
        expect(summary(el, ui.en.ins_c_lines)).toBe(ui.en.ins_cf_listed_n.replace(':n', '2'));   // only the laser row was unticked
        await click(button(el, ui.en.ins_cf_tick_all));
        expect(summary(el, ui.en.ins_c_lines)).toBe(ui.en.ins_cf_listed_n.replace(':n', '4'));
    });

    it('"raise all by %" reprices only the listed services from their standard price, rounded to cents', async () => {
        const el = await mount(ContractForm, props({ services: fresh() }));
        await type(el.querySelector('label.row input'), '10');
        await click(button(el, ui.en.ins_cf_fill_btn));
        const [consult, laser, mri, peel] = rows(el);
        expect(price(consult).value).toBe('');                               // not listed: untouched
        expect(price(laser).value).toBe('1100');                             // 1,000 + 10%
        expect(price(mri).value).toBe('3520');                               // 3,200 + 10%
        expect(price(peel).value).toBe('366.66');                            // 333.33 x 1.10 = 366.663 -> 366.66
    });

    it('a negative percentage lowers the prices', async () => {
        const el = await mount(ContractForm, props({ services: fresh() }));
        await type(el.querySelector('label.row input'), '-20');
        await click(button(el, ui.en.ins_cf_fill_btn));
        expect(price(rows(el)[1]).value).toBe('800');
    });

    it('saves only the listed services; an empty price is sent as nothing; approval only counts when covered', async () => {
        const el = await mount(ContractForm, props({ services: fresh() }));
        await type(el.querySelector('input[required]'), '2026 price list');
        await submit(el.querySelector('form'));
        const call = lastCall('/insurers/1/contracts');
        expect(call.method).toBe('post');
        expect(call.data.name).toBe('2026 price list');
        expect(call.data.items).toEqual([
            { service_id: 2, price: 900, covered: true, needs_approval: false },
            { service_id: 3, price: null, covered: true, needs_approval: true },
            { service_id: 4, price: null, covered: false, needs_approval: false },   // not covered, so no approval is asked for
        ]);
    });

    it('an existing contract is saved with PATCH to its own address', async () => {
        const contract = { id: 12, name: '2025', starts_on: '2025-01-01', ends_on: '2025-12-31', copay_percent: 10, unlisted_covered: false, notes: '', is_active: true };
        const el = await mount(ContractForm, props({ contract, services: fresh() }));
        expect(summary(el, ui.en.ins_c_copay)).toBe('10%');
        await submit(el.querySelector('form'));
        expect(lastCall('/contracts/12').method).toBe('patch');
        expect(lastCall('/contracts/12').data).toMatchObject({ copay_percent: 10, unlisted_covered: false });
    });

    it('says "open ended" when there is no end date', async () => {
        const el = await mount(ContractForm, props({ services: fresh() }));
        expect(summary(el, ui.en.ins_c_period)).toContain(ui.en.ins_c_open_ended);
    });
});

describe('Arabic', () => {
    it('shows the margin in Western digits', async () => {
        ctx.locale = 'ar';
        const el = await mount(ServiceForm, { service: { id: 8, name: 'Peel', name_ar: 'تقشير', category: 'derm', price: 750, cost: 250, duration_minutes: 30, taxable: false, is_active: true }, categories: ['derm'], currency: 'EGP', vat_on: false, vat_rate: 14 });
        const dt = [...el.querySelectorAll('dl.kv dt')].find((d) => d.textContent === ui.ar.sv_margin);
        expect(dt.nextElementSibling.textContent.trim()).toBe('66.7%');
    });
});

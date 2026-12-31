// @vitest-environment jsdom
// Vero Clinics — patient profile behaviour tests (run: npm test)
// Location: tests/js/patientActions.spec.js
// The buttons of the patient profile: the tabs, changing who pays, taking an advance, giving credit back,
// and uploading / removing documents. Each test presses the button like a person and checks what is sent to the server.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Show } = await import('@/Pages/Patients/Show.vue');

const patient = { id: 3, code: 'P-10003', name: 'Salma Adel', name_ar: 'سلمى عادل', gender: 'F', age: 31, phone: '0100', payer_type: 'insurance', insurer_name: 'MedNet',
    date_of_birth: null, email: null, national_id: null, source: null, address: null, member_number: 'M-77', card_expiry: '2027-01-01', registered: '2026-10-01',
    emergency_contact: null, emergency_details: null, branch: null, allergies: null, chronic_conditions: null, surgeries: null, family_history: null, blood_group: null };
const payers = [
    { id: 1, current: true, payer_type: 'insurance', insurer_id: 1, insurer_name: 'MedNet', member_number: 'M-77', card_expiry: '2027-01-01', starts_on: '2026-10-01', ends_on: null, note: null, by: 'Hana' },
    { id: 2, current: false, payer_type: 'cash', insurer_id: null, insurer_name: null, member_number: null, card_expiry: null, starts_on: '2026-01-01', ends_on: '2026-09-30', note: null, by: null },
];
const credit = { balance: 500, can_receive: true, has_shift: true, currencies: { main: 'EGP', extra: ['USD'], rates: { USD: 50 } } };
const docs = [
    { id: 11, name: 'xray.pdf', mime: 'application/pdf', size: 2048, date: '2026-11-01' },
    { id: 12, name: 'scan.png', mime: 'image/png', size: 3 * 1048576, date: '2026-11-02' },
    { id: 13, name: 'note.docx', mime: 'application/msword', size: 100, date: '2026-11-03' },
    { id: 14, name: 'other.bin', mime: null, size: 5000, date: '2026-11-04' },
];
const base = (over = {}) => ({ patient, tabs: ['ov', 'tl', 'mh', 'bill', 'doc'], tab: 'ov', can_clinical: true, documents: docs, payers, can_change_payer: true, insurance_on: true,
    insurers: [{ id: 1, name: 'MedNet', name_ar: 'ميدنت', type: 'insurance' }, { id: 2, name: 'Allianz', name_ar: 'أليانز', type: 'insurance' }, { id: 3, name: 'Nile Engineering', name_ar: null, type: 'corporate' }], tests: [], upcoming: [], can_book: true,
    summary: { visits: 2, last_visit: '2026-11-01' }, history: { visits: [], bp_trend: [], medications: [] }, invoices: [], can_invoices: true, credit, packages: [], ...over });
const box = () => document.querySelector('.mdl');
const inputs = () => [...box().querySelectorAll('input.inp')];

beforeEach(() => { reset(); window.confirm = () => true; });

describe('the tabs', () => {
    it('each tab shows its own part and writes itself into the address so a refresh stays on it', async () => {
        const el = await mount(Show, base());
        const tab = (k) => button(el, ui.en['pt_tab_' + k]);
        await click(tab('tl'));
        expect(el.textContent).toContain(ui.en.pt_empty_timeline);
        expect(window.location.search).toBe('?tab=tl');
        await click(tab('mh'));
        expect(el.textContent).toContain(ui.en.pt_card_allergies);
        expect(window.location.search).toBe('?tab=mh');
        await click(tab('bill'));
        expect(el.textContent).toContain(ui.en.pc_balance);
        await click(tab('doc'));
        expect(el.textContent).toContain('xray.pdf');
        expect(window.location.search).toBe('?tab=doc');
        await click(tab('ov'));
        expect(el.textContent).toContain(ui.en.pt_card_contact);
    });
});

describe('changing who pays', () => {
    it('opens filled with the current payer and sends the new one to the server', async () => {
        const el = await mount(Show, base());
        await click(button(el, ui.en.pt_payer_change));
        expect(box()).not.toBeNull();
        expect(inputs()[0].value).toBe('M-77');                 // the member number of the current period
        await type(inputs()[0], 'M-99');
        await pick(box().querySelector('select.inp'), '2');
        await type(inputs()[3], 'moved to Allianz');
        await submit(box());
        expect(lastCall('/patients/3/payer').data).toMatchObject({ payer_type: 'insurance', insurer_id: 2, member_number: 'M-99', note: 'moved to Allianz', correction: false });
        expect(lastCall('/patients/3/payer').data.starts_on).toMatch(/^\d{4}-\d{2}-\d{2}$/);
    });

    it('going to cash hides the insurance boxes, and the correction box can be ticked', async () => {
        const el = await mount(Show, base());
        await click(button(el, ui.en.pt_payer_change));
        await click(button(box(), ui.en.pt_pay_cash));
        expect(box().querySelector('select.inp')).toBeNull();
        await click(box().querySelector('.cb'));
        await submit(box());
        expect(lastCall('/patients/3/payer').data).toMatchObject({ payer_type: 'cash', correction: true });
        await click(box().querySelector('.cb'));                 // ticking again clears it
        await submit(box());
        expect(lastCall('/patients/3/payer').data.correction).toBe(false);
    });

    it('closes by Cancel, by the cross, by a click outside, and after a successful save', async () => {
        const el = await mount(Show, base());
        await click(button(el, ui.en.pt_payer_change));
        await click(button(box(), ui.en.cancel));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pt_payer_change));
        await click(box().querySelector('.ib'));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pt_payer_change));
        await click(document.querySelector('.mb-back'));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pt_payer_change));
        await submit(box());
        lastCall('/patients/3/payer').options.onSuccess();
        await tick();
        expect(box()).toBeNull();
    });

    it('a patient with no history starts from cash and the button is hidden without the right', async () => {
        const el = await mount(Show, base({ payers: [] }));
        await click(button(el, ui.en.pt_payer_change));
        await submit(box());
        expect(lastCall('/patients/3/payer').data).toMatchObject({ payer_type: 'cash', insurer_id: '', member_number: '' });
        reset();
        const none = await mount(Show, base({ can_change_payer: false }));
        expect(button(none, ui.en.pt_payer_change)).toBeUndefined();
    });
});

describe('the patient credit', () => {
    it('an advance: the way of paying, the amount, a foreign currency with its rate, then it is sent', async () => {
        const el = await mount(Show, base({ tab: 'bill' }));
        await click(button(el, ui.en.pc_advance));
        await click(button(box(), ui.en.py_m_card));
        await type(inputs()[0], '300');
        await pick(box().querySelector('select.inp'), 'USD');       // the rate offered comes from the clinic's rates
        expect(inputs()[0].value).toBe('');                        // 300 EGP is not 300 USD: the amount is typed again
        await type(inputs()[0], '300');
        expect(inputs()[1].value).toBe('50');
        await type(inputs()[2], 'REF-1');
        await submit(box());
        expect(lastCall('/patients/3/advances').data).toMatchObject({ method: 'card', amount: 300, currency: 'USD', exchange_rate: 50, reference: 'REF-1' });
        await pick(box().querySelector('select.inp'), 'EGP');       // back to the main currency: no rate
        expect(box().querySelectorAll('input.inp').length).toBe(2);
        await submit(box());
        expect(lastCall('/patients/3/advances').data).toMatchObject({ currency: 'EGP', exchange_rate: '' });
    });

    it('an advance opens clean each time, closes on Cancel and after saving', async () => {
        const el = await mount(Show, base({ tab: 'bill' }));
        await click(button(el, ui.en.pc_advance));
        await type(inputs()[0], '999');
        await click(button(box(), ui.en.cancel));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pc_advance));
        expect(inputs()[0].value).toBe('');
        await click(box().querySelector('.ib'));
        await click(button(el, ui.en.pc_advance));
        await click(document.querySelector('.mb-back'));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pc_advance));
        await submit(box());
        lastCall('/patients/3/advances').options.onSuccess();
        await tick();
        expect(box()).toBeNull();
    });

    it('giving credit back opens with the whole balance and sends the way and the amount', async () => {
        const el = await mount(Show, base({ tab: 'bill' }));
        await click(button(el, ui.en.pc_refund));
        expect(inputs()[0].value).toBe('500');
        await click(button(box(), ui.en.py_m_transfer));
        await type(inputs()[0], '120');
        await type(inputs()[1], 'RF-7');
        await submit(box());
        expect(lastCall('/patients/3/credit-refunds').data).toMatchObject({ method: 'transfer', amount: 120, reference: 'RF-7' });
        lastCall('/patients/3/credit-refunds').options.onSuccess();
        await tick();
        expect(box()).toBeNull();
    });

    it('the refund closes on Cancel, the cross and a click outside; no refund button when nothing is held', async () => {
        const el = await mount(Show, base({ tab: 'bill' }));
        await click(button(el, ui.en.pc_refund));
        await click(button(box(), ui.en.cancel));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pc_refund));
        await click(box().querySelector('.ib'));
        expect(box()).toBeNull();
        await click(button(el, ui.en.pc_refund));
        await click(document.querySelector('.mb-back'));
        expect(box()).toBeNull();
        reset();
        const empty = await mount(Show, base({ tab: 'bill', credit: { ...credit, balance: 0 } }));
        expect(button(empty, ui.en.pc_refund)).toBeUndefined();
        expect(button(empty, ui.en.pc_advance)).toBeDefined();
    });
});

describe('documents', () => {
    it('lists each file with its size in KB or MB and the right icon, and a file is removed by its button', async () => {
        const el = await mount(Show, base({ tab: 'doc' }));
        expect(el.textContent).toContain('2 KB');
        expect(el.textContent).toContain('3.0 MB');
        expect(el.textContent).toContain('1 KB');                  // 100 bytes is shown as 1 KB, never 0
        expect(el.querySelectorAll('.card .av').length).toBe(4);
        await click([...el.querySelectorAll('button')].filter((b) => b.textContent.includes(ui.en.pt_doc_remove))[1]);
        expect(lastCall('/patients/3/documents/12')).toMatchObject({ method: 'delete' });
    });

    it('uploading sends the chosen file; choosing nothing sends nothing', async () => {
        const el = await mount(Show, base({ tab: 'doc' }));
        const input = el.querySelector('input[type=file]');
        let opened = 0;
        input.click = () => { opened++; };
        await click(button(el, ui.en.pt_docs_upload));
        expect(opened).toBe(1);                                      // the big dashed button opens the file chooser
        Object.defineProperty(input, 'files', { value: [], configurable: true });
        input.dispatchEvent(new Event('change'));
        await tick();
        expect(lastCall('/patients/3/documents')).toBeUndefined();
        const file = new File(['abc'], 'lab.pdf', { type: 'application/pdf' });
        Object.defineProperty(input, 'files', { value: [file], configurable: true });
        input.dispatchEvent(new Event('change'));
        await tick();
        const sent = lastCall('/patients/3/documents');
        expect(sent.method).toBe('post');
        expect(sent.options.forceFormData).toBe(true);
    });

    it('shows the empty message when there are no documents', async () => {
        const el = await mount(Show, base({ tab: 'doc', documents: [] }));
        expect(el.textContent).toContain(ui.en.pt_docs_none);
    });
});

describe('what the file says', () => {
    const file = (over = {}, more = {}) => mount(Show, base({ patient: { ...patient, ...over }, ...more }));

    it('the allergy is written, none, or not asked yet, at the top and in the medical history', async () => {
        for (const [over, said, not] of [
            [{ allergies: 'Penicillin' }, 'Penicillin', 'pt_allergy_not_asked'],
            [{ no_known_allergies: true }, ui.en.pt_no_allergy, 'pt_allergy_not_asked'],
            [{ no_known_allergies: false }, ui.en.pt_allergy_not_asked, 'pt_no_allergy'],
        ]) {
            reset();
            const el = await file(over, { tab: 'mh' });
            for (const part of [el.querySelector('.pbanner'), el.querySelector('.grid .card')]) {
                expect(part.textContent).toContain(said);
                expect(part.textContent).not.toContain(ui.en[not]);
            }
        }
        reset();
        expect((await file({}, { can_clinical: false })).textContent).not.toContain(ui.en.pt_allergy_not_asked);
    });

    it('a baby has months, and the insurer its Arabic name everywhere', async () => {
        ctx.locale = 'ar';
        const el = await file({ age: 0, age_in: { n: 3, unit: 'month' }, insurer_name_ar: 'ميدنت' }, { payers: payers.map((x) => ({ ...x, insurer_name_ar: x.insurer_name && 'ميدنت' })) });
        expect(el.querySelector('.pbanner').textContent).toContain(ui.ar.pt_age_months_few.replace(':n', '3'));
        expect(el.textContent.split('ميدنت').length - 1).toBe(3);
        expect(el.textContent).not.toContain('MedNet');
    });

    it('the list of companies follows the kind that pays, and changing the kind clears the choice', async () => {
        const el = await file();
        await click(button(el, ui.en.pt_payer_change));
        const offered = () => [...box().querySelectorAll('select.inp option')].slice(1).map((o) => o.textContent);
        expect(offered()).toEqual(['MedNet', 'Allianz']);
        await click(button(box(), ui.en.pt_pay_corporate));
        expect(offered()).toEqual(['Nile Engineering']);
        expect(box().querySelector('select.inp').value).toBe('');
    });

    it('an advance saved by card opens the next time with cash and an empty amount', async () => {
        const el = await file({}, { tab: 'bill' });
        for (const [open, url] of [[ui.en.pc_advance, '/patients/3/advances'], [ui.en.pc_refund, '/patients/3/credit-refunds']]) {
            await click(button(el, open)); await click(button(box(), ui.en.py_m_card)); await type(inputs()[0], '300'); await type(inputs().at(-1), 'REF');
            await submit(box()); lastCall(url).options.onSuccess(); await tick();
            await click(button(el, open)); await submit(box());
            expect(lastCall(url).data).toMatchObject({ method: 'cash', amount: open === ui.en.pc_advance ? '' : 500, reference: '' });
            await click(button(box(), ui.en.cancel));
        }
    });

    it('a document is removed only after a yes', async () => {
        const el = await file({}, { tab: 'doc' });
        const asked = []; window.confirm = (text) => { asked.push(text); return false; };
        await click(button(el, ui.en.pt_doc_remove));
        expect(asked).toEqual([ui.en.pt_doc_confirm.replace(':name', 'xray.pdf')]);
        expect(lastCall(/documents/)).toBeUndefined();
    });

    it('a date and the word beside it keep their order in Arabic', async () => {
        ctx.locale = 'ar';
        const el = await file({}, { upcoming: [{ id: 1, date: '2026-11-05', time: '10:00', doctor: 'Layla' }], tab: 'ov' });
        expect(el.querySelectorAll('div[dir="ltr"]').length).toBe(0);
        expect([...el.querySelectorAll('.tl .d span[dir="ltr"]')].length).toBe(2);
    });
});

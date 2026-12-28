// @vitest-environment jsdom
// Vero Clinics — laboratory and radiology screens (run: npm test)
// Location: tests/js/investigations.spec.js
// Covers: the mark rule against the hand-written sheet tests/Fixtures/lab_flag_cases.json (the same sheet the server's
// tests use), the worklist, one request (lab and radiology), the printed report and the clinic's test list — in both languages.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { button, click, ctx, lastCall, mount, pick, reset, type, ui } from './helpers.js';
import { rangeText, resultFlag, resultNumber } from '@/lib/resultFlags';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Index } = await import('@/Pages/Investigations/Index.vue');
const { default: Show } = await import('@/Pages/Investigations/Show.vue');
const { default: Report } = await import('@/Pages/Investigations/Report.vue');
const { default: Tests } = await import('@/Pages/Investigations/Tests.vue');
const sheet = JSON.parse(readFileSync('tests/Fixtures/lab_flag_cases.json', 'utf8'));

beforeEach(() => { reset(); window.confirm = () => true; });

const patient = { id: 7, code: 'P-10007', name: 'Mona Fathy', name_ar: 'منى فتحي' };
const row = (over = {}) => ({ id: 1, number: 'LAB-2026-11-00001', status: 'requested', kind: 'lab', name: 'CBC', name_ar: 'صورة دم كاملة', requested: '10:05', requested_date: '2026-11-05', patient, ordered_by: 'Dr. Layla Hamdy', external: false, has_abnormal: false, from_visit: true, ...over });
const listProps = (kind, over = {}) => ({
    kind, rows: { data: [row({ kind })], links: [], total: 1, from: 1, to: 1, prev_page_url: null, next_page_url: null }, filters: { q: '', status: '' },
    steps: kind === 'lab' ? ['requested', 'sample', 'released'] : ['requested', 'scanned', 'reported'],
    counts: { all: 1, abnormal: 0, requested: 1, sample: 0, released: 0, scanned: 0, reported: 0 }, tiles: { today: 1, waiting: 1, working: 0, turnaround_hours: 2.4 },
    tests: [{ id: 18, code: 'S18', name: 'CBC', name_ar: 'صورة دم كاملة' }], can_write: true, can_edit_tests: kind === 'lab', base: kind === 'lab' ? '/lab' : '/radiology', ...over,
});
const results = [
    { id: 11, name: 'Hemoglobin', name_ar: 'الهيموجلوبين', unit: 'g/dL', ref_low: 12, ref_high: 16, range: '12 – 16', value: null, flag: null },
    { id: 12, name: 'WBC', name_ar: 'الكرات البيضاء', unit: '10³/µL', ref_low: 4, ref_high: 11, range: '4 – 11', value: null, flag: null },
];
const inv = (over = {}) => ({ ...row(), visit_id: 5, visit_date: '2026-11-05', started_at: null, started_by: null, charged_at: null, invoice: null, released_at: null, released_by: null, findings: null, impression: null, comment: null, external_cost: null, external_ref: null, supplier: null, bill: null, patient_full: { gender: 'female', age: 34, allergies: null }, results, files: [], ...over });
const showProps = (over = {}) => ({ inv: inv(), previous: null, suppliers: [{ id: 3, name: 'Alpha Lab', name_ar: 'معمل ألفا' }], steps: ['requested', 'sample', 'released'], can_start: true, can_write: true, can_reopen: false, can_delete: false, base: '/lab', ...over });

describe('the mark rule — same answers as the server (tests/Fixtures/lab_flag_cases.json)', () => {
    for (const [input, expected] of sheet.numbers) {
        it(`reads ${JSON.stringify(input)} as ${expected}`, () => expect(resultNumber(input)).toBe(expected === null ? null : expected));
    }
    for (const c of sheet.flags) {
        it(`${c.value || '(empty)'} in ${c.low}–${c.high}: ${c.flag ?? 'no mark'} — ${c.why}`, () => expect(resultFlag(c.value, c.low, c.high)).toBe(c.flag));
    }
    for (const [low, high, text] of sheet.ranges) {
        it(`range ${low}..${high} reads "${text}"`, () => expect(rangeText(low, high)).toBe(text));
    }
});

describe.each(['en', 'ar'])('the worklist in %s', (lang) => {
    for (const kind of ['lab', 'rad']) {
        it(`${kind}: shows the request, the tiles and no raw keys`, async () => {
            ctx.locale = lang;
            const el = await mount(Index, listProps(kind));
            const text = el.textContent;
            expect(text).toContain(ui[lang][kind === 'lab' ? 'lx_lab_title' : 'lx_rad_title']);
            expect(text).toContain('LAB-2026-11-00001');
            expect(text).toContain(lang === 'ar' ? 'منى فتحي' : 'Mona Fathy');
            expect(text).toContain(ui[lang].lx_st_requested);
            expect(text).not.toMatch(/\blx_[a-z_]+/);
            expect(el.querySelectorAll('.tile').length).toBe(4);
        });
    }
});

describe('the worklist', () => {
    it('the test list button is for the lab only', async () => {
        expect(button(await mount(Index, listProps('lab')), ui.en.lx_manage_tests)).toBeTruthy();
        reset();
        expect(button(await mount(Index, listProps('rad')), ui.en.lx_manage_tests)).toBeFalsy();
    });

    it('a status chip asks the server for that status only', async () => {
        const el = await mount(Index, listProps('lab'));
        await click(button(el, ui.en.lx_st_sample));
        expect(lastCall('/lab')).toMatchObject({ method: 'get', data: { status: 'sample' } });
    });

    it('the action on a row follows the status: take sample, enter result, view', async () => {
        const lab = (status) => listProps('lab', { rows: { ...listProps('lab').rows, data: [row({ status })] } });
        expect((await mount(Index, lab('requested'))).textContent).toContain(ui.en.lx_act_sample);
        reset(); expect((await mount(Index, lab('sample'))).textContent).toContain(ui.en.lx_act_enter);
        reset(); expect((await mount(Index, lab('released'))).textContent).toContain(ui.en.lx_act_view);
    });

    it('the Add request button stays off until both a patient and a test are chosen', async () => {
        const el = await mount(Index, listProps('lab'));
        await click(el.querySelector('[data-act="new-request"]'));
        const create = el.querySelector('[data-act="create-request"]');
        expect(create.disabled).toBe(true);
        await pick(el.querySelector('select[name="service_id"]'), '18');
        expect(create.disabled).toBe(true);                                    // still no patient
    });

    it('marks a result that needs a look and a request done outside', async () => {
        const props = listProps('lab', { rows: { ...listProps('lab').rows, data: [row({ status: 'released', has_abnormal: true, external: true, from_visit: false })] } });
        const t = (await mount(Index, props)).textContent;
        expect(t).toContain(ui.en.lx_abnormal_tag); expect(t).toContain(ui.en.lx_outside); expect(t).toContain(ui.en.lx_walkin);
    });
});

describe('one lab request', () => {
    it('shows the mark while typing: low, high and normal — and none for a word', async () => {
        const el = await mount(Show, showProps());
        const hb = el.querySelector('input[name="value-11"]');
        await type(hb, '11');   expect(el.querySelector('[data-flag="low"]')).toBeTruthy();
        await type(hb, '17');   expect(el.querySelector('[data-flag="high"]')).toBeTruthy();
        await type(hb, '13,4'); expect(el.querySelector('[data-flag="normal"]')).toBeTruthy();
        await type(hb, 'Positive'); expect(el.querySelector('[data-flag]')).toBeFalsy();
    });

    it('Save sends everything typed; Release sends the same and goes to the release address', async () => {
        const el = await mount(Show, showProps({ inv: inv({ status: 'sample' }), can_start: false }));
        await type(el.querySelector('input[name="value-11"]'), '13.4');
        await type(el.querySelector('input[name="value-12"]'), '11.8');
        await type(el.querySelector('textarea[name="comment"]'), 'Fasting');
        await click(el.querySelector('[data-act="save"]'));
        expect(lastCall('/investigations/1')).toMatchObject({ method: 'put', data: { values: { 11: '13.4', 12: '11.8' }, comment: 'Fasting', external: false, supplier_id: null } });
        await click(el.querySelector('[data-act="release"]'));
        expect(lastCall('/investigations/1/release')).toMatchObject({ method: 'post', data: { values: { 11: '13.4', 12: '11.8' } } });
    });

    it('the first step is "mark sample taken"', async () => {
        const el = await mount(Show, showProps());
        await click(el.querySelector('[data-act="start"]'));
        expect(lastCall('/investigations/1/start').method).toBe('post');
    });

    it('done outside: the lab, the cost and their number are sent; switched off they are not', async () => {
        const el = await mount(Show, showProps({ inv: inv({ status: 'sample' }), can_start: false }));
        expect(el.querySelector('select[name="supplier_id"]')).toBeFalsy();
        await click(el.querySelector('[data-act="toggle-outside"]'));
        await pick(el.querySelector('select[name="supplier_id"]'), '3');
        await type(el.querySelector('input[name="external_cost"]'), '150');
        await type(el.querySelector('input[name="external_ref"]'), 'AL-77');
        await click(el.querySelector('[data-act="save"]'));
        expect(lastCall('/investigations/1').data).toMatchObject({ external: true, supplier_id: 3, external_cost: 150, external_ref: 'AL-77' });
        await click(el.querySelector('[data-act="toggle-outside"]'));
        await click(el.querySelector('[data-act="save"]'));
        expect(lastCall('/investigations/1').data).toMatchObject({ external: false, supplier_id: null, external_cost: null });
    });

    it('a released result is read-only, shows the saved marks and offers print and correct', async () => {
        const done = inv({ status: 'released', released_at: '2026-11-05 11:00', released_by: 'Mina Gerges', results: [{ ...results[0], value: '17', flag: 'high' }, { ...results[1], value: '5', flag: 'normal' }] });
        const el = await mount(Show, showProps({ inv: done, can_start: false, can_write: false, can_reopen: true }));
        expect(el.querySelector('input[name="value-11"]')).toBeFalsy();
        expect(el.querySelector('[data-flag="high"]')).toBeTruthy();
        expect(el.querySelector('[data-act="release"]')).toBeFalsy();
        expect(el.querySelector('[data-act="print"]').getAttribute('href')).toBe('/investigations/1/report');
        await click(el.querySelector('[data-act="reopen"]'));
        expect(lastCall('/investigations/1/reopen').method).toBe('post');
    });

    it('shows what the patient had last time', async () => {
        const el = await mount(Show, showProps({ previous: { number: 'LAB-2026-10-00009', date: '2026-10-01', values: { Hemoglobin: '12.9' } } }));
        expect(el.textContent).toContain('12.9'); expect(el.textContent).toContain('LAB-2026-10-00009');
    });

    it('a walk-in that nobody started can be removed (after the person agrees)', async () => {
        const el = await mount(Show, showProps({ inv: inv({ from_visit: false, visit_id: null }), can_delete: true }));
        await click(el.querySelector('[data-act="remove"]'));
        expect(lastCall('/investigations/1').method).toBe('delete');
    });

    it('says when the test goes on the bill: not before the sample, and a link to the bill after', async () => {
        const before = await mount(Show, showProps());
        expect(before.querySelector('[data-not-charged]').textContent).toContain(ui.en.lx_charge_when_lab);
        expect(before.querySelector('[data-charged]')).toBeFalsy();
        reset();
        const after = await mount(Show, showProps({ can_invoices: true, inv: inv({ status: 'sample', charged_at: '2026-11-05', invoice: { id: 9, number: null, status: 'draft' } }) }));
        expect(after.querySelector('[data-charged]').textContent).toContain('2026-11-05');
        expect(after.querySelector('[data-charged] a').getAttribute('href')).toBe('/invoices/9');
        expect(after.querySelector('[data-not-charged]')).toBeFalsy();
        reset();
        const noLink = await mount(Show, showProps({ can_invoices: false, inv: inv({ status: 'sample', charged_at: '2026-11-05', invoice: { id: 9, number: null, status: 'draft' } }) }));
        expect(noLink.querySelector('[data-charged] a')).toBeFalsy();
    });

    it('a scan says it is charged when the scan is done', async () => {
        const el = await mount(Show, showProps({ inv: inv({ kind: 'rad', results: [] }), steps: ['requested', 'scanned', 'reported'] }));
        expect(el.querySelector('[data-not-charged]').textContent).toContain(ui.en.lx_charge_when_rad);
    });

    it('a person who may not write sees no buttons that change anything', async () => {
        const el = await mount(Show, showProps({ can_start: false, can_write: false }));
        for (const a of ['start', 'save', 'release', 'remove']) expect(el.querySelector(`[data-act="${a}"]`)).toBeFalsy();
    });

    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        const el = await mount(Show, showProps());
        expect(el.textContent).toContain(ui[lang].lx_results);
        expect(el.textContent).not.toMatch(/\blx_[a-z_]+/);
    });
});

describe('one scan', () => {
    const rad = (over = {}) => showProps({ inv: inv({ kind: 'rad', number: 'RAD-2026-11-00001', name: 'Chest X-ray', name_ar: 'أشعة على الصدر', results: [], status: 'scanned', ...over }), steps: ['requested', 'scanned', 'reported'], base: '/radiology', can_start: false });

    it('has findings and a conclusion, no result table, and signs the report', async () => {
        const el = await mount(Show, rad());
        expect(el.querySelector('table')).toBeFalsy();
        await type(el.querySelector('textarea[name="findings"]'), 'No focal lesion.');
        await type(el.querySelector('textarea[name="impression"]'), 'Normal study.');
        await click(el.querySelector('[data-act="release"]'));
        expect(lastCall('/investigations/1/release').data).toMatchObject({ findings: 'No focal lesion.', impression: 'Normal study.' });
        expect(el.querySelector('[data-act="release"]').textContent).toContain(ui.en.lx_btn_sign);
    });

    it('attaching a file sends it as a file upload; removing one is a delete', async () => {
        const el = await mount(Show, rad({ files: [{ id: 4, name: 'chest.pdf', size: 100, mime: 'application/pdf' }] }));
        await click(el.querySelector('[data-act="drop-file"]'));
        expect(lastCall('/investigations/1/files/4').method).toBe('delete');
        const input = el.querySelector('input[type="file"]');
        Object.defineProperty(input, 'files', { value: [new File(['x'], 'scan.png', { type: 'image/png' })] });
        input.dispatchEvent(new Event('change'));
        expect(lastCall('/investigations/1/files')).toMatchObject({ method: 'post', options: { forceFormData: true } });
    });
});

describe('the printed report', () => {
    const clinic = { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو الطبية', phone: '0100', tax_number: null };

    it('lab: lists only the values that were typed, with H or L for those out of range', async () => {
        const done = inv({ status: 'released', released_at: '2026-11-05 11:00', released_by: 'Mina Gerges', results: [{ ...results[0], value: '17', flag: 'high' }, { ...results[1], value: null, flag: null }] });
        const text = (await mount(Report, { inv: done, clinic })).textContent;
        expect(text).toContain('Hemoglobin'); expect(text).toContain('17'); expect(text).toContain('H'); expect(text).not.toContain('WBC');
        expect(text).toContain('Mina Gerges');
    });

    it('radiology: prints findings and conclusion', async () => {
        const done = inv({ kind: 'rad', name: 'Chest X-ray', results: [], status: 'reported', findings: 'Clear lungs.', impression: 'Normal.', released_at: '2026-11-05 11:00', released_by: 'Dr. Adel' });
        const text = (await mount(Report, { inv: done, clinic })).textContent;
        expect(text).toContain('Clear lungs.'); expect(text).toContain('Normal.'); expect(text).toContain(ui.en.lx_report_rad);
    });

    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        const text = (await mount(Report, { inv: inv({ status: 'released', released_at: 'x', released_by: 'y' }), clinic })).textContent;
        expect(text).not.toMatch(/\blx_[a-z_]+/);
    });
});

describe('the clinic\'s own list of tests', () => {
    const tests = [{ id: 18, code: 'S18', name: 'CBC', name_ar: 'صورة دم', is_active: true, fields: [{ name: 'Hemoglobin', name_ar: 'الهيموجلوبين', unit: 'g/dL', ref_low: 12, ref_high: 16 }] }, { id: 19, code: 'S19', name: 'TSH', name_ar: null, is_active: true, fields: [] }];

    it('lists the tests with how many values each has', async () => {
        const text = (await mount(Tests, { tests })).textContent;
        expect(text).toContain('CBC'); expect(text).toContain(ui.en.lx_f_count.replace(':n', '1')); expect(text).toContain(ui.en.lx_f_none);
    });

    it('add a value, fill it and save: the numbers go as numbers, empty ranges as nothing', async () => {
        const el = await mount(Tests, { tests });
        const toggles = el.querySelectorAll('[data-act="toggle"]');
        await click(toggles[1]);
        await click(el.querySelector('[data-act="add"]'));
        const r = el.querySelector('[data-field-row]');
        await type(r.querySelector('[name="name"]'), 'TSH');
        await type(r.querySelector('[name="unit"]'), 'mIU/L');
        await type(r.querySelector('[name="ref_high"]'), '4.2');
        await click(el.querySelector('[data-act="save"]'));
        expect(lastCall('/lab/tests/19')).toMatchObject({ method: 'put', data: { fields: [{ name: 'TSH', unit: 'mIU/L', ref_low: null, ref_high: 4.2 }] } });
    });

    it('a row with no name is not sent, and a value can be removed', async () => {
        const el = await mount(Tests, { tests });
        await click(el.querySelectorAll('[data-act="toggle"]')[0]);
        await click(el.querySelector('[data-act="drop"]'));
        await click(el.querySelector('[data-act="add"]'));
        await click(el.querySelector('[data-act="save"]'));
        expect(lastCall('/lab/tests/18').data.fields).toEqual([]);
    });

    it('with no lab tests it points to Services & prices', async () => {
        const el = await mount(Tests, { tests: [] });
        expect(el.textContent).toContain(ui.en.lx_tests_none);
    });
});

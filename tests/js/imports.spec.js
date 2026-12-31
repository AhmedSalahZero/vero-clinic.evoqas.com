// @vitest-environment jsdom
// Vero Clinics — importing lists from Excel, and exporting the clinic's data (run: npm test)
// Location: tests/js/imports.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, reset, tick, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Show } = await import('@/Pages/Imports/Show.vue');
const { default: Export } = await import('@/Pages/DataExport/Index.vue');
const { default: Patients } = await import('@/Pages/Patients/Index.vue');
const { default: Services } = await import('@/Pages/Services/Index.vue');

beforeEach(() => reset());

const patientCols = [{ key: 'name', required: true }, { key: 'gender', required: true }, { key: 'phone', required: true }, { key: 'date_of_birth', required: false }];
const base = (over = {}) => ({ type: 'patients', columns: patientCols, preview: null, batches: [], result: null, max_rows: 5000, ...over });
const preview = (over = {}) => ({ token: 'abc', filename: 'patients.xlsx', fatal: null, missing: [], ignored: [], counts: { new: 2, duplicate: 1, error: 1, total: 4 }, hidden: 0, rows: [
    { line: 2, status: 'new', note: null, errors: [], data: { name: 'Sara Adel', name_ar: 'سارة عادل', phone: '01001234567', gender: 'F' } },
    { line: 3, status: 'new', note: null, errors: [], data: { name: 'Omar', name_ar: null, phone: '01112345678', gender: 'M' } },
    { line: 4, status: 'duplicate', note: 'phone_exists', errors: [], data: { name: 'Layla', name_ar: null, phone: '01223334444', gender: 'F' } },
    { line: 5, status: 'error', note: null, errors: [{ e: 'required', col: 'phone' }, { e: 'invalid', col: 'gender' }], data: { name: 'Bad Row', name_ar: null, phone: null, gender: null } },
], ...over });

describe.each(['en', 'ar'])('the import page in %s', (lang) => {
    it('step one and two: the template, the columns and the upload, with no raw keys', async () => {
        ctx.locale = lang;
        const el = await mount(Show, base());
        expect(el.querySelector('[data-act="template"]').getAttribute('href')).toBe('/imports/patients/template');
        expect(el.querySelectorAll('[data-column]').length).toBe(4);
        expect(el.querySelector('[data-column] .neg')).toBeTruthy();                      // the star of a needed column
        expect(el.querySelector('[data-file]')).toBeTruthy();
        expect(el.textContent).not.toMatch(/\bim_[a-z_]+/);
        expect(el.textContent).toContain(ui[lang].im_title_patients);
    });
    it('the preview shows every row with its mark, and no raw keys', async () => {
        ctx.locale = lang;
        const el = await mount(Show, base({ preview: preview() }));
        expect(el.querySelectorAll('[data-row]').length).toBe(4);
        expect(el.textContent).not.toMatch(/\bim_[a-z_]+/);
    });
});

describe('the upload', () => {
    it('the check button needs a file, and sends it as a form', async () => {
        const el = await mount(Show, base());
        expect(el.querySelector('[data-act="upload"]').disabled).toBe(true);
        const file = new File(['x'], 'patients.xlsx');
        Object.defineProperty(el.querySelector('[data-file]'), 'files', { value: [file] });
        el.querySelector('[data-file]').dispatchEvent(new Event('change'));
        await tick();
        await click(el.querySelector('[data-act="upload"]'));
        const c = lastCall('/imports/patients/preview');
        expect(c.method).toBe('post');
        expect(Object.keys(c.data)).toEqual(['file']);
        expect(c.options.forceFormData).toBe(true);
    });
    it('shows why a file was refused', async () => {
        ctx.errors = { file: 'Choose an Excel (.xlsx) or CSV file of up to 5 MB.' };
        expect((await mount(Show, base())).querySelector('[data-error]').textContent).toContain('5 MB');
    });
    it('earlier imports are listed', async () => {
        const el = await mount(Show, base({ batches: [{ id: 1, filename: 'old.xlsx', total: 10, added: 8, duplicate: 1, error: 1, by: 'Dr. Layla', at: '2026-11-01 10:00' }] }));
        expect(el.querySelector('[data-batch]').textContent).toContain('old.xlsx');
        expect(el.querySelector('[data-batch]').textContent).toContain('8');
    });
    it('a finished import says what happened', async () => {
        const el = await mount(Show, base({ result: { added: 8, duplicate: 1, error: 1, file: 'old.xlsx' } }));
        expect(el.querySelector('[data-result]').textContent).toContain('8');
        expect(el.querySelector('[data-result]').textContent).toContain('old.xlsx');
    });
});

describe('the preview', () => {
    it('counts new, already here and problems, and marks each row', async () => {
        const el = await mount(Show, base({ preview: preview() }));
        expect([...el.querySelectorAll('[data-tile]')].map((t) => t.querySelector('.v').textContent)).toEqual(['2', '1', '1', '4']);
        expect([...el.querySelectorAll('[data-row]')].map((r) => r.getAttribute('data-status'))).toEqual(['new', 'new', 'duplicate', 'error']);
        expect(el.querySelectorAll('[data-row]')[0].textContent).toContain('Sara Adel');
    });
    it('says why a row is refused, in words, and why a duplicate is left out', async () => {
        const el = await mount(Show, base({ preview: preview() }));
        const bad = el.querySelectorAll('[data-row]')[3];
        expect([...bad.querySelectorAll('[data-err]')].map((e) => e.textContent)).toEqual([ui.en.im_e_required.replace(':col', ui.en.im_col_phone), ui.en.im_e_invalid.replace(':col', ui.en.im_col_gender)]);
        expect(el.querySelectorAll('[data-row]')[2].querySelector('[data-note]').textContent).toBe(ui.en.im_note_phone_exists);
    });
    it('confirming adds only the new rows, using the file that was checked', async () => {
        const el = await mount(Show, base({ preview: preview() }));
        expect(el.querySelector('[data-act="commit"]').textContent).toContain('2');
        await click(el.querySelector('[data-act="commit"]'));
        expect(lastCall('/imports/patients/commit')).toMatchObject({ method: 'post', data: { token: 'abc' } });
    });
    it('nothing new means nothing to confirm', async () => {
        const el = await mount(Show, base({ preview: preview({ counts: { new: 0, duplicate: 3, error: 0, total: 3 } }) }));
        expect(el.querySelector('[data-act="commit"]')).toBeFalsy();
    });
    it('a file that cannot be read, or lacks columns, says so and offers nothing to confirm', async () => {
        const bad = await mount(Show, base({ preview: preview({ fatal: 'missing_columns', missing: ['phone', 'gender'], rows: [] }) }));
        expect(bad.querySelector('[data-fatal]').textContent).toContain(ui.en.im_col_phone);
        expect(bad.querySelector('[data-act="commit"]')).toBeFalsy();
        reset();
        const broken = await mount(Show, base({ preview: preview({ fatal: 'not_a_workbook', rows: [] }) }));
        expect(broken.querySelector('[data-fatal]').textContent).toContain(ui.en.im_fatal_not_a_workbook);
    });
    it('columns that were not recognised are named, and a long file says how many rows are not listed', async () => {
        const el = await mount(Show, base({ preview: preview({ ignored: ['Favourite colour'], hidden: 150 }) }));
        expect(el.querySelector('[data-ignored]').textContent).toContain('Favourite colour');
        expect(el.querySelector('[data-more]').textContent).toContain('150');
    });
    it('choosing another file goes back to the upload', async () => {
        const el = await mount(Show, base({ preview: preview() }));
        expect(el.querySelector('[data-act="again"]').getAttribute('href')).toBe('/imports/patients');
    });
});

describe('services and the opening balances', () => {
    const svc = (status, data, errors = [], note = null) => ({ line: 2, status, errors, note, data });
    it('services are shown with their category and price', async () => {
        const el = await mount(Show, base({ type: 'services', columns: [{ key: 'name', required: true }, { key: 'price', required: true }], preview: preview({ counts: { new: 1, duplicate: 0, error: 0, total: 1 }, rows: [svc('new', { name: 'Consultation', category: 'cons', price: 300 })] }) }));
        expect(el.querySelector('[data-row]').textContent).toContain('Consultation');
        expect(el.querySelector('[data-row]').textContent).toContain(ui.en.im_cat_cons);
        expect(el.querySelector('[data-row]').textContent).toContain('300');
    });
    it('opening-balance lines are carried to the opening-balances screen, not saved here', async () => {
        const rows = [svc('new', { kind: 'owing', patient: { id: 5, name: 'Sara Adel', name_ar: null, code: 'P-1' }, amount: 450 }), svc('new', { kind: 'equipment', name: 'Ultrasound', group: 'medical', cost: 120000, accumulated: 0 })];
        const el = await mount(Show, base({ type: 'opening', columns: [{ key: 'kind', required: true }], preview: preview({ token: 'tok123', counts: { new: 2, duplicate: 0, error: 0, total: 2 }, rows }) }));
        expect(el.querySelector('[data-act="commit"]')).toBeFalsy();
        expect(el.querySelector('[data-act="use"]').getAttribute('href')).toBe('/opening-balances?import=tok123');
        expect(el.querySelectorAll('[data-row]')[0].textContent).toContain(ui.en.im_k_owing);
        expect(el.querySelectorAll('[data-row]')[1].textContent).toContain('120,000');
        expect(el.querySelector('[data-card="history"]')).toBeFalsy();
    });
});

describe('export my data', () => {
    const groups = [{ key: 'people', tables: 5, rows: 120, sensitive: false }, { key: 'billing', tables: 8, rows: 0, sensitive: false }, { key: 'staff', tables: 5, rows: 14, sensitive: false }, { key: 'medical', tables: 4, rows: 60, sensitive: true }];
    const page = () => mount(Export, { groups, company: 'Vero Clinic' });

    it.each(['en', 'ar'])('lists every group with how many rows it holds, in %s', async (lang) => {
        ctx.locale = lang;
        const el = await page();
        expect(el.querySelectorAll('[data-group]').length).toBe(4);
        expect(el.querySelector('[data-group][data-key="people"] [data-count]').textContent).toBe('120');
        expect(el.textContent).not.toMatch(/\bdx_[a-z_]+/);
    });
    it('what holds something is ticked, the medical records never by themselves', async () => {
        const el = await page();
        const on = (k) => el.querySelector(`[data-group][data-key="${k}"] input`).checked;
        expect([on('people'), on('billing'), on('staff'), on('medical')]).toEqual([true, false, true, false]);
        expect(el.querySelector('[data-act="download"]').getAttribute('href')).toBe('/data-export/download?groups[]=people&groups[]=staff');
    });
    it('the medical records need a tick before the download is offered', async () => {
        const el = await page();
        await click(el.querySelector('[data-group][data-key="medical"] input'));
        expect(el.querySelector('[data-medical]')).toBeTruthy();
        expect(el.querySelector('[data-act="download"]')).toBeFalsy();
        await click(el.querySelector('[data-confirm]'));
        expect(el.querySelector('[data-act="download"]').getAttribute('href')).toContain('groups[]=medical');
        expect(el.querySelector('[data-act="download"]').getAttribute('href')).toContain('&confirm=1');
    });
    it('nothing chosen means nothing to download', async () => {
        const el = await page();
        await click(el.querySelector('[data-group][data-key="people"] input'));
        await click(el.querySelector('[data-group][data-key="staff"] input'));
        expect(el.querySelector('[data-act="download"]')).toBeFalsy();
        expect(el.querySelector('[data-act="download-off"]')).toBeTruthy();
    });
});

describe('the links to the import', () => {
    it('the patients and services lists offer it', async () => {
        const p = await mount(Patients, { patients: { data: [], links: [], total: 0, from: 0, to: 0, prev_page_url: null, next_page_url: null }, filters: { q: '', payer: '' }, counts: { all: 0, cash: 0, insurance: 0, corporate: 0 }, tiles: { total: 0, new: 0, insured: 0, visits: 0, today: 0, with_visits: 0 }, insurance_on: false });
        expect(p.querySelector('[data-act="import"]').getAttribute('href')).toBe('/imports/patients');
        reset();
        const s = await mount(Services, { services: { data: [], links: [], total: 0, from: 0, to: 0, prev_page_url: null, next_page_url: null }, filters: { q: '', category: '', status: '' }, categories: [], counts: {}, currency: 'EGP', vat_on: false, vat_rate: 14 });
        expect(s.querySelector('[data-act="import"]').getAttribute('href')).toBe('/imports/services');
    });
});

describe('a patient with an Arabic name only', () => {
    it('is shown by that name on an English screen', async () => {
        const row = { line: 2, status: 'new', note: null, errors: [], data: { name: null, name_ar: 'سوسن رفعت', phone: '01065605014', gender: 'F' } };
        const el = await mount(Show, base({ preview: preview({ rows: [row] }) }));
        expect(el.querySelector('[data-row]').textContent).toContain('سوسن رفعت');
        reset();
        const owing = { line: 2, status: 'new', note: null, errors: [], data: { kind: 'owing', amount: 20, patient: { id: 1, name: null, name_ar: 'سوسن رفعت', code: 'P-1' } } };
        const opening = await mount(Show, base({ type: 'opening', preview: preview({ rows: [owing] }) }));
        expect(opening.querySelector('[data-row]').textContent).toContain('سوسن رفعت');
    });
});

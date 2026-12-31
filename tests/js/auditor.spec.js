// @vitest-environment jsdom
// Vero Clinics — "For the auditor" screens behaviour tests (run: npm test)
// Location: tests/js/auditor.spec.js
// The journal filters, the entry page and its Reverse step, the account statement, the trial balance and the books check:
// what is shown, what is sent, and that a difference is never hidden.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { button, click, ctx, lastCall, mount, reset, submit, type, ui } from './helpers.js';
import { readFileSync } from 'node:fs';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Journal } = await import('@/Pages/Auditor/Journal.vue');
const { default: Entry } = await import('@/Pages/Auditor/Entry.vue');
const { default: Ledger } = await import('@/Pages/Auditor/Ledger.vue');
const { default: Statement } = await import('@/Pages/Auditor/Statement.vue');
const { default: Chart } = await import('@/Pages/Auditor/Chart.vue');
const { default: Trial } = await import('@/Pages/Auditor/Trial.vue');
const { default: Checks } = await import('@/Pages/Auditor/Checks.vue');

beforeEach(reset);

const tabs = ['journal', 'ledger', 'coa', 'trial', 'bookscheck'];
const q = (el, s) => el.querySelector(`[data-test="${s}"]`);
const qa = (el, s) => [...el.querySelectorAll(`[data-test="${s}"]`)];
const pager = { data: [], from: null, to: null, total: 0, prev_page_url: null, next_page_url: null };

describe('tabs', () => {
    it('shows the tabs given, the open one highlighted, each going to its own address', async () => {
        const el = await mount(Chart, { accounts: [], tabs });
        expect(el.querySelectorAll('nav a')).toHaveLength(5);
        expect(q(el, 'au-tab-coa').className).toContain('on');
        expect(q(el, 'au-tab-trial').getAttribute('href')).toBe('/auditor/trial');
        expect(q(el, 'au-tab-bookscheck').getAttribute('href')).toBe('/auditor/checks');
    });
    it('shows only the tabs the person may open', async () => {
        const el = await mount(Chart, { accounts: [], tabs: ['coa', 'trial'] });
        expect(el.querySelectorAll('nav a')).toHaveLength(2);
    });
});

describe('journal', () => {
    const entries = { ...pager, total: 2, from: 1, to: 2, data: [
        { id: 1, number: 'JV-2026-11-00001', date: '2026-11-02', memo: 'Invoice INV-1', total: 450, kind: 'invoice', is_reversal: false, reversed: true, opening: false },
        { id: 2, number: 'JV-2026-11-00002', date: '2026-11-02', memo: 'Reversal of JV-1', total: 450, kind: 'manual', is_reversal: true, reversed: false, opening: false },
    ] };
    const props = { entries, filters: { from: '2026-11-01', to: '2026-11-30', q: '', kind: '' }, kinds: ['invoice', 'manual'], tabs, currency: 'EGP' };

    it('lists the entries with their source and marks reversals and reversed ones', async () => {
        const el = await mount(Journal, props);
        const rows = qa(el, 'au-entry');
        expect(rows).toHaveLength(2);
        expect(rows[0].textContent).toContain(ui.en.au_kind_invoice);
        expect(rows[0].textContent).toContain(ui.en.au_badge_reversed);
        expect(rows[1].textContent).toContain(ui.en.au_badge_reversal);
    });
    it('sends the dates, the search and the source when "Show" is pressed — and leaves empty ones out', async () => {
        const el = await mount(Journal, props);
        await type(q(el, 'au-q'), 'INV-1');
        await submit(el.querySelector('form.toolbar'));
        const c = lastCall('/auditor/journal');
        expect(c.method).toBe('get');
        expect(c.data).toEqual({ from: '2026-11-01', to: '2026-11-30', q: 'INV-1' });
    });
    it('says so when there is nothing in the period', async () => {
        const el = await mount(Journal, { ...props, entries: pager });
        expect(el.textContent).toContain(ui.en.au_none);
    });
    it('offers every source as a filter, in the right language', async () => {
        ctx.locale = 'ar';
        const el = await mount(Journal, props);
        expect(el.textContent).toContain(ui.ar.au_kind_invoice);
        expect(el.textContent).toContain(ui.ar.au_kind_manual);
    });
});

describe('entry page', () => {
    const entry = (over = {}) => ({
        id: 9, number: 'JV-2026-11-00009', date: '2026-11-02', memo: 'Adjustment', opening: false, created_at: '2026-11-02 10:00', by: 'Karim', branch: { name: 'Main', name_ar: null }, reason: null,
        lines: [{ code: '5900', name: 'Miscellaneous expenses', name_ar: null, debit: 100, credit: 0 }, { code: '1000', name: 'Cash', name_ar: null, debit: 0, credit: 100 }],
        balanced: true, source: { kind: 'manual', number: null, url: null, party: null }, reverses: null, reversed_by: null, can_reverse: true, ...over,
    });

    it('shows every line and the totals, and marks it balanced', async () => {
        const el = await mount(Entry, { entry: entry(), tabs, currency: 'EGP' });
        expect(qa(el, 'au-line')).toHaveLength(2);
        expect(q(el, 'au-balanced').textContent).toBe(ui.en.au_balanced);
        expect(el.textContent).toContain(ui.en.au_manual_note);
    });
    it('an entry that is not balanced is marked in red, never hidden', async () => {
        const el = await mount(Entry, { entry: entry({ balanced: false }), tabs, currency: 'EGP' });
        expect(q(el, 'au-balanced').textContent).toBe(ui.en.au_unbalanced);
        expect(q(el, 'au-balanced').className).toContain('bad');
    });
    it('Reverse asks for a reason first and sends it', async () => {
        const el = await mount(Entry, { entry: entry(), tabs, currency: 'EGP' });
        await click(q(el, 'au-reverse'));
        expect(q(el, 'au-reverse-confirm').disabled).toBe(true);
        await type(q(el, 'au-reason'), 'Posted twice');
        await submit(q(el, 'au-reason').closest('form'));
        const c = lastCall('/auditor/journal/9/reverse');
        expect(c.method).toBe('post');
        expect(c.data).toEqual({ reason: 'Posted twice' });
    });
    it('offers no Reverse when it is not allowed, and points to the document instead', async () => {
        const el = await mount(Entry, { entry: entry({ can_reverse: false, source: { kind: 'invoice', number: 'INV-1', url: '/invoices/3', party: { name: 'Salma', name_ar: null } } }), tabs, currency: 'EGP' });
        expect(q(el, 'au-reverse')).toBeNull();
        expect(el.textContent).toContain(ui.en.au_undo_from_doc);
        expect(el.textContent).toContain('Salma');
        expect(button(el, ui.en.au_open_doc).getAttribute('href')).toBe('/invoices/3');
    });
    it('links a reversal to its original and an original to its reversal', async () => {
        const a = await mount(Entry, { entry: entry({ can_reverse: false, reverses: { id: 4, number: 'JV-4' }, reason: 'Posted twice' }), tabs, currency: 'EGP' });
        expect(a.querySelector('a[href="/auditor/journal/4"]')).not.toBeNull();
        reset();
        const b = await mount(Entry, { entry: entry({ can_reverse: false, reversed_by: { id: 10, number: 'JV-10', date: '2026-11-03' } }), tabs, currency: 'EGP' });
        expect(b.querySelector('a[href="/auditor/journal/10"]')).not.toBeNull();
    });
    it('shows the server\'s refusal inside the box', async () => {
        ctx.errors = { reason: ui.en.au_reverse_has_source };
        const el = await mount(Entry, { entry: entry(), tabs, currency: 'EGP' });
        await click(q(el, 'au-reverse'));
        expect(q(el, 'au-reverse-error').textContent).toContain(ui.en.au_reverse_has_source);
    });
});

describe('general ledger and statement', () => {
    it('lists the accounts that were used, each linking to its statement for the same dates', async () => {
        const rows = [{ code: '1000', name: 'Cash', name_ar: 'النقدية', type: 'asset', used: true, opening: 0, debit: 500, credit: 100, closing: 400 }];
        const el = await mount(Ledger, { rows, filters: { from: '2026-01-01', to: '2026-11-02' }, tabs, currency: 'EGP' });
        const a = qa(el, 'au-account')[0].querySelector('a');
        expect(a.getAttribute('href')).toBe('/auditor/ledger/1000?from=2026-01-01&to=2026-11-02');
        expect(qa(el, 'au-account')[0].textContent).toContain('400');
    });
    it('the statement shows the opening and closing balance, the running balance, and where each line comes from', async () => {
        const rows = [
            { entry_id: 1, number: 'JV-1', date: '2026-11-01', memo: 'Invoice', debit: 500, credit: 0, balance: 1500, source: { kind: 'invoice', number: 'INV-1', url: '/invoices/1', party: { name: 'Salma', name_ar: null } } },
            { entry_id: 2, number: 'JV-2', date: '2026-11-02', memo: 'Receipt', debit: 0, credit: 200, balance: 1300, source: { kind: 'payment', number: 'RC-1', url: '/invoices/1', party: null } },
        ];
        const el = await mount(Statement, { account: { code: '1100', name: 'Patient receivables', name_ar: null, type: 'asset' }, filters: { from: '2026-11-01', to: '2026-11-30' }, opening: 1000, rows, closing: 1300, truncated: false, limit: 1000, tabs, currency: 'EGP' });
        expect(q(el, 'au-opening').textContent).toContain('1,000');
        expect(q(el, 'au-closing').textContent).toContain('1,300');
        const moves = qa(el, 'au-move');
        expect(moves[0].textContent).toContain('Salma');
        expect(moves[0].querySelector('a[href="/invoices/1"]')).not.toBeNull();
        expect(moves[1].textContent).toContain('1,300');
    });
    it('names the branch and keeps it when the dates change', async () => {
        const p = (over) => ({ account: { code: '5300', name: 'Rent', name_ar: null, type: 'expense' }, filters: { from: '2026-10-01', to: '2026-10-31', branch: null }, opening: 0, rows: [], closing: 0, truncated: false, limit: 1000, tabs, currency: 'EGP', ...over });
        const all = await mount(Statement, p({}));
        expect(q(all, 'au-branch')).toBeNull();
        await submit(all.querySelector('form'));
        expect(lastCall('/auditor/ledger/5300').data).toEqual({ from: '2026-10-01', to: '2026-10-31' });
        reset();
        const el = await mount(Statement, p({ filters: { from: '2026-10-01', to: '2026-10-31', branch: 2 }, branch: { name: 'Second', name_ar: null } }));
        expect(q(el, 'au-branch').textContent).toContain('Second');
        await type(q(el, 'au-from'), '2026-09-01');
        await submit(el.querySelector('form'));
        expect(lastCall('/auditor/ledger/5300').data).toEqual({ from: '2026-09-01', to: '2026-10-31', branch: 2 });
    });
    it('warns when only the first movements are shown', async () => {
        const el = await mount(Statement, { account: { code: '1000', name: 'Cash', name_ar: null, type: 'asset' }, filters: { from: '2026-01-01', to: '2026-11-30' }, opening: 0, rows: [], closing: 0, truncated: true, limit: 1000, tabs, currency: 'EGP' });
        expect(q(el, 'au-truncated').textContent).toContain('1000');
    });
});

describe('chart of accounts', () => {
    it('groups accounts by kind and says which were never used', async () => {
        const accounts = [{ code: '1000', name: 'Cash', name_ar: null, type: 'asset', used: true }, { code: '4010', name: 'Consultations', name_ar: null, type: 'income', used: false }];
        const el = await mount(Chart, { accounts, tabs });
        expect(qa(el, 'au-coa')).toHaveLength(2);
        expect(el.textContent).toContain(ui.en.au_type_asset);
        expect(qa(el, 'au-coa')[1].textContent).toContain(ui.en.au_unused);
    });
});

describe('trial balance', () => {
    const rows = [{ code: '1000', name: 'Cash', name_ar: null, debit: 500, credit: 0 }, { code: '3000', name: 'Owners capital', name_ar: null, debit: 0, credit: 500 }];
    it('shows both columns and says the books are equal', async () => {
        const el = await mount(Trial, { as_of: '2026-11-02', trial: { rows, debit: 500, credit: 500, balanced: true, difference: 0 }, tabs, currency: 'EGP' });
        expect(qa(el, 'au-trial-row')).toHaveLength(2);
        expect(q(el, 'au-trial-debit').textContent).toContain('500');
        expect(q(el, 'au-trial-status').textContent).toBe(ui.en.au_trial_ok);
    });
    it('a difference is shown in red with its size', async () => {
        const el = await mount(Trial, { as_of: '2026-11-02', trial: { rows, debit: 500, credit: 450, balanced: false, difference: 50 }, tabs, currency: 'EGP' });
        expect(q(el, 'au-trial-status').className).toContain('bad');
        expect(q(el, 'au-trial-status').textContent).toContain('50');
    });
    it('sends the date', async () => {
        const el = await mount(Trial, { as_of: '2026-11-02', trial: { rows: [], debit: 0, credit: 0, balanced: true, difference: 0 }, tabs, currency: 'EGP' });
        await type(q(el, 'au-as-of'), '2026-10-31');
        await submit(el.querySelector('form.toolbar'));
        expect(lastCall('/auditor/trial').data).toEqual({ as_of: '2026-10-31' });
    });
});

describe('books check', () => {
    const ok = (key, ledger = 0, other = null) => ({ key, ok: true, ledger, other, difference: 0, count: 0 });
    const report = (over = []) => ({ checks: [ok('entries_balanced'), ok('patient_receivables', 500, 500), ...over], pending: ['credits', 'withholding', 'cash_bank'], all_ok: over.length === 0 });

    it('says everything agrees when it does, and lists what is still to come', async () => {
        const el = await mount(Checks, { report: report(), tabs, currency: 'EGP', today: '2026-11-02' });
        expect(q(el, 'au-ck-summary').textContent).toContain(ui.en.au_ck_all_ok);
        expect(qa(el, 'au-ck-pending')).toHaveLength(3);
        expect(q(el, 'au-ck-patient_receivables').textContent).toContain('500');
    });
    it('a difference is shown in red with both figures, and the summary says so', async () => {
        const bad = { key: 'insurer_receivables', ok: false, ledger: 900, other: 800, difference: 100, count: 0 };
        const el = await mount(Checks, { report: report([bad]), tabs, currency: 'EGP', today: '2026-11-02' });
        expect(q(el, 'au-ck-summary').textContent).toContain(ui.en.au_ck_some_bad);
        const card = q(el, 'au-ck-insurer_receivables');
        expect(card.textContent).toContain('900'); expect(card.textContent).toContain('800'); expect(card.textContent).toContain('100');
        expect(card.querySelector('[data-test="au-ck-status"]').className).toContain('bad');
    });
    it('a check with nothing to compare shows how many items need a look', async () => {
        const bad = { key: 'entries_balanced', ok: false, ledger: 0, other: null, difference: 0, count: 3 };
        const el = await mount(Checks, { report: { ...report(), checks: [bad], all_ok: false }, tabs, currency: 'EGP', today: '2026-11-02' });
        expect(q(el, 'au-ck-entries_balanced').textContent).toContain('3');
    });
});

describe('wording', () => {
    it('every auditor wording exists in English and Arabic', () => {
        const keys = new Set([...readFileSync('resources/js/Pages/Auditor/Checks.vue', 'utf8').matchAll(/t\('(au_[a-z_]*[a-z])'/g)].map((m) => m[1]));
        for (const k of keys) { expect(ui.en[k], k).toBeTruthy(); expect(ui.ar[k], k).toBeTruthy(); }
        for (const k of ['entries_balanced', 'books_balanced', 'reversals', 'patient_receivables', 'insurer_receivables', 'supplier_payables', 'vat_output', 'vat_input', 'wht_payable', 'patient_credits', 'wht_receivable', 'cash_bank']) { expect(ui.en['au_ck_' + k], k).toBeTruthy(); expect(ui.ar['au_ck_' + k], k).toBeTruthy(); }
        for (const k of ['credits', 'vat', 'withholding', 'cash_bank']) { expect(ui.en['au_pk_' + k], k).toBeTruthy(); expect(ui.ar['au_pk_' + k], k).toBeTruthy(); }
        for (const k of ['invoice', 'payment', 'credit_note', 'claim', 'claim_payment', 'claim_writeoff', 'shift', 'package', 'package_session', 'opening', 'manual', 'expense', 'bill', 'bill_payment', 'other']) { expect(ui.en['au_kind_' + k], k).toBeTruthy(); expect(ui.ar['au_kind_' + k], k).toBeTruthy(); }
    });
});

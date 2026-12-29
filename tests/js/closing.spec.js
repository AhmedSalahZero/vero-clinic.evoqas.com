// @vitest-environment jsdom
// Vero Clinics — month-end, year-end and the adjustment entry (run: npm test)
// Location: tests/js/closing.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';
import { readFileSync } from 'node:fs';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: MonthEnd } = await import('@/Pages/MonthEnd/Index.vue');
const { default: Closing } = await import('@/Pages/Auditor/Closing.vue');
const { default: Form } = await import('@/Pages/Auditor/AdjustmentForm.vue');
const { default: Adjustment } = await import('@/Pages/Auditor/Adjustment.vue');

beforeEach(reset);

const q = (el, s) => el.querySelector(`[data-test="${s}"]`);
const qa = (el, s) => [...el.querySelectorAll(`[data-test="${s}"]`)];
const sheet = JSON.parse(readFileSync('tests/Fixtures/closing_entries_cases.json', 'utf8'));

const months = (states) => Object.entries(states).map(([key, state]) => ({ key, month: Number(key.slice(5)), state, ended: key < '2026-11', closed_at: state === 'closed' ? '2026-10-05 09:00' : null, closed_by: state === 'closed' ? 'Dr. Auditor' : null, reopened_at: null, reopened_by: null, reopen_reason: null }));
const checklist = (n = 0) => ['draft_invoices', 'open_shifts', 'draft_claims', 'unposted_bills', 'pending_adjustments'].map((key, i) => ({ key, count: i === 0 ? n : 0, url: '/invoices' }));
const closing = (over = {}) => ({ year: 2026, profit: 6900, total: 12000, open_months: [], blockers: [], ready: true, closed: false, closing: null, lines: [
    { account: '4010', debit: 10000, credit: 0, name: 'Consultation revenue', name_ar: null }, { account: '4090', debit: 0, credit: 500, name: 'Discounts allowed', name_ar: null },
    { account: '5300', debit: 0, credit: 1500, name: 'Rent', name_ar: null }, { account: '3900', debit: 0, credit: 6900, name: 'Retained earnings', name_ar: null }], ...over });
const props = (over = {}) => ({ year: 2026, months: months(sheet.month_states[0].states), selected: '2026-10', checklist: checklist(0), can_decide: true, has_auditor: true, is_owner: false, closing: closing(), today: '2026-11-03', ...over });

describe('the month-end screen', () => {
    it('shows the twelve months as closed, open or not yet, as the answer sheet says', async () => {
        const el = await mount(MonthEnd, props());
        expect(qa(el, 'me-month-1')[0].dataset.state).toBe('closed');
        expect(q(el, 'me-month-10').dataset.state).toBe('open');
        expect(q(el, 'me-month-11').dataset.state).toBe('current');
        expect(q(el, 'me-month-12').dataset.state).toBe('future');
    });
    it('shows the closed-month rule to everyone', async () => {
        const el = await mount(MonthEnd, props({ can_decide: false }));
        expect(q(el, 'me-rule').textContent).toContain(ui.en.me_rule);
    });
    it('shows what is still open, with a way to go and fix it', async () => {
        const el = await mount(MonthEnd, props({ checklist: checklist(3) }));
        expect(q(el, 'me-chk-draft_invoices').textContent).toContain('3');
        expect(q(el, 'me-chk-draft_invoices').querySelector('a').getAttribute('href')).toBe('/invoices');
        expect(q(el, 'me-all-clear')).toBeNull();
    });
    it('the auditor closes a clean month with one click', async () => {
        const el = await mount(MonthEnd, props());
        await click(q(el, 'me-close'));
        expect(lastCall('/month-end/close').data).toEqual({ month: '2026-10', acknowledge: false });
    });
    it('with items still open the auditor has to tick the box, and it is sent', async () => {
        const el = await mount(MonthEnd, props({ checklist: checklist(2) }));
        expect(q(el, 'me-ack')).not.toBeNull();
        await click(q(el, 'me-ack'));
        await click(q(el, 'me-close'));
        expect(lastCall('/month-end/close').data.acknowledge).toBe(true);
    });
    it('a month that has not ended offers no close button', async () => {
        const el = await mount(MonthEnd, props({ selected: '2026-11' }));
        expect(q(el, 'me-close')).toBeNull();
    });
    it('a closed month is reopened only with a reason', async () => {
        const el = await mount(MonthEnd, props({ selected: '2026-09' }));
        expect(q(el, 'me-closed-by').textContent).toContain('Dr. Auditor');
        await click(q(el, 'me-reopen-open'));
        expect(q(el, 'me-reopen-confirm').disabled).toBe(true);
        await type(q(el, 'me-reopen-reason'), 'ab');
        expect(q(el, 'me-reopen-confirm').disabled).toBe(true);
        await type(q(el, 'me-reopen-reason'), 'A bill was missed');
        await click(q(el, 'me-reopen-confirm'));
        expect(lastCall('/month-end/reopen').data).toEqual({ month: '2026-09', reason: 'A bill was missed' });
    });
    it('the owner of a clinic that has an auditor can only look', async () => {
        const el = await mount(MonthEnd, props({ can_decide: false, is_owner: true, has_auditor: true }));
        expect(q(el, 'me-close')).toBeNull();
        expect(q(el, 'me-who-view').textContent).toContain(ui.en.me_who_auditor);
    });
    it('the owner of a clinic with no auditor user yet may close, and is told why', async () => {
        const el = await mount(MonthEnd, props({ can_decide: true, is_owner: true, has_auditor: false }));
        expect(q(el, 'me-who-owner').textContent).toContain(ui.en.me_who_owner);
        expect(q(el, 'me-close')).not.toBeNull();
    });
    it('the accountant sees the checklist but no close button', async () => {
        const el = await mount(MonthEnd, props({ can_decide: false, is_owner: false, checklist: checklist(1) }));
        expect(q(el, 'me-chk-draft_invoices')).not.toBeNull();
        expect(q(el, 'me-close')).toBeNull();
    });
    it('moving to another year or month asks the server for it', async () => {
        const el = await mount(MonthEnd, props());
        await click(q(el, 'me-next'));
        expect(lastCall('/month-end').data.year).toBe(2027);
        await click(q(el, 'me-month-9'));
        expect(lastCall('/month-end').data.month).toBe('2026-09');
    });
});

describe('the year-end', () => {
    it('previews the year in plain words and the profit that will move', async () => {
        const el = await mount(MonthEnd, props());
        expect(qa(el, 'me-year-income')).toHaveLength(2);
        expect(qa(el, 'me-year-cost')).toHaveLength(1);
        expect(q(el, 'me-year-profit').textContent).toBe('6,900');
        expect(q(el, 'me-year-income').textContent).toContain('10,000');
    });
    it('closes the year only when it is ready', async () => {
        const el = await mount(MonthEnd, props());
        await click(q(el, 'me-year-close'));
        expect(lastCall('/month-end/year/close').data).toEqual({ year: 2026 });
        reset();
        const b = await mount(MonthEnd, props({ closing: closing({ ready: false, blockers: ['months_open'], open_months: ['2026-10', '2026-11'] }) }));
        expect(q(b, 'me-year-close')).toBeNull();
        expect(q(b, 'me-year-blocked').textContent).toContain(ui.en.me_year_blocked_months_open);
        expect(q(b, 'me-year-open-months').textContent).toContain('2026-10');
    });
    it('a closed year says what moved, and is reopened with a reason', async () => {
        const el = await mount(MonthEnd, props({ closing: closing({ closed: true, ready: false, blockers: ['already_closed'], closing: { status: 'closed', profit: 6900 } }) }));
        expect(q(el, 'me-year-done').textContent).toContain('6,900');
        await click(q(el, 'me-year-reopen-open'));
        await type(q(el, 'me-year-reopen-reason'), 'Auditor adjustment');
        await click(q(el, 'me-year-reopen-confirm'));
        expect(lastCall('/month-end/year/reopen').data).toEqual({ year: 2026, reason: 'Auditor adjustment' });
    });
    it('a year with nothing in it says so', async () => {
        const el = await mount(MonthEnd, props({ closing: closing({ lines: [], profit: 0, ready: false, blockers: ['nothing_to_close'] }) }));
        expect(q(el, 'me-year-nothing')).not.toBeNull();
    });
});

describe('closing entries (auditor area)', () => {
    it('lists the closed years and the adjustment entries with their status', async () => {
        const el = await mount(Closing, {
            tabs: ['journal', 'closing'], currency: 'EGP', can_create: true,
            years: [{ year: 2025, status: 'closed', profit: 5000, entry_id: 9, closed_at: '2026-01-10 10:00' }],
            adjustments: [{ id: 1, number: 'AJ-2026-10-00001', date: '2026-10-31', memo: 'Accrue rent', status: 'pending', total: 1500, by: 'Sara' }],
        });
        expect(qa(el, 'ce-year')).toHaveLength(1);
        expect(q(el, 'ce-status').textContent).toBe(ui.en.ce_status_pending);
        expect(q(el, 'ce-new')).not.toBeNull();
    });
    it('an auditor-area reader who cannot write has no "new" button', async () => {
        const el = await mount(Closing, { tabs: ['closing'], currency: 'EGP', can_create: false, years: [], adjustments: [] });
        expect(q(el, 'ce-new')).toBeNull();
        expect(q(el, 'ce-no-adjustments')).not.toBeNull();
    });
});

describe('the adjustment entry form', () => {
    const fp = () => ({ tabs: ['closing'], currency: 'EGP', today: '2026-11-03', branch_list: [{ id: 1, name: 'Main' }], accounts: [{ code: '5300', name: 'Rent' }, { code: '2150', name: 'Accrued expenses' }] });
    const fill = async (el) => {
        const lines = qa(el, 'ce-line');
        await pick(lines[0].querySelector('[data-test="ce-account"]'), '5300');
        await type(lines[0].querySelector('[data-test="ce-debit"]'), '1500');
        await pick(lines[1].querySelector('[data-test="ce-account"]'), '2150');
        await type(lines[1].querySelector('[data-test="ce-credit"]'), '1500');
        await type(q(el, 'ce-memo'), 'Accrue October rent');
    };
    const attach = async (el) => { const f = q(el, 'ce-files'); Object.defineProperty(f, 'files', { value: [new File(['x'], 'invoice.pdf')], configurable: true }); f.dispatchEvent(new Event('change', { bubbles: true })); await tick(); };

    it('will not send an entry that does not balance, and says by how much', async () => {
        const el = await mount(Form, fp());
        const l = qa(el, 'ce-line');
        await pick(l[0].querySelector('[data-test="ce-account"]'), '5300');
        await type(l[0].querySelector('[data-test="ce-debit"]'), '100');
        expect(q(el, 'ce-balance').textContent).toContain('100');
        expect(q(el, 'ce-submit').disabled).toBe(true);
    });
    it('a line has a debit or a credit, not both', async () => {
        const el = await mount(Form, fp());
        const l = qa(el, 'ce-line')[0];
        await type(l.querySelector('[data-test="ce-debit"]'), '50');
        await type(l.querySelector('[data-test="ce-credit"]'), '30');
        expect(l.querySelector('[data-test="ce-debit"]').value).toBe('');
        expect(l.querySelector('[data-test="ce-credit"]').value).toBe('30');
    });
    it('needs a document before it can be sent', async () => {
        const el = await mount(Form, fp());
        await fill(el);
        expect(q(el, 'ce-submit').disabled).toBe(true);
        await attach(el);
        expect(q(el, 'ce-submit').disabled).toBe(false);
    });
    it('sends the lines, the memo and the document as a form', async () => {
        const el = await mount(Form, fp());
        await fill(el);
        await attach(el);
        await submit(el.querySelector('form'));
        const c = lastCall('/auditor/closing');
        expect(c.options.forceFormData).toBe(true);
        expect(c.data.memo).toBe('Accrue October rent');
        expect(c.data.lines.filter((x) => x.account_code)).toEqual([
            { account_code: '5300', debit: 1500, credit: '' }, { account_code: '2150', debit: '', credit: 1500 }]);
        expect(c.data.branch_id).toBeNull();
    });
    it('lines can be added, and removed down to two', async () => {
        const el = await mount(Form, fp());
        await click(q(el, 'ce-add'));
        expect(qa(el, 'ce-line')).toHaveLength(3);
        await click(q(el, 'ce-remove'));
        expect(qa(el, 'ce-line')).toHaveLength(2);
        expect(q(el, 'ce-remove')).toBeNull();
    });
});

describe('an adjustment entry waiting for approval', () => {
    const adj = (over = {}) => ({ id: 4, number: 'AJ-2026-10-00001', date: '2026-10-31', memo: 'Accrue rent', status: 'pending', by: 'Sara', decided_by: null, decided_at: null, note: null, entry_id: null,
        lines: [{ code: '5300', name: 'Rent', debit: 1500, credit: 0 }, { code: '2150', name: 'Accrued', debit: 0, credit: 1500 }], files: [{ id: 2, name: 'invoice.pdf', size: 10 }], ...over });

    it('the second person can approve it', async () => {
        const el = await mount(Adjustment, { tabs: ['closing'], currency: 'EGP', adjustment: adj(), can_decide: true, waiting_for_other: false });
        await click(q(el, 'ce-approve'));
        expect(lastCall('/auditor/closing/adjustments/4/approve')).toBeTruthy();
    });
    it('the person who wrote it can only wait', async () => {
        const el = await mount(Adjustment, { tabs: ['closing'], currency: 'EGP', adjustment: adj(), can_decide: false, waiting_for_other: true });
        expect(q(el, 'ce-approve')).toBeNull();
        expect(q(el, 'ce-waiting')).not.toBeNull();
    });
    it('rejecting needs a reason', async () => {
        const el = await mount(Adjustment, { tabs: ['closing'], currency: 'EGP', adjustment: adj(), can_decide: true, waiting_for_other: false });
        await click(q(el, 'ce-reject-open'));
        expect(q(el, 'ce-reject-confirm').disabled).toBe(true);
        await type(q(el, 'ce-reject-note'), 'Wrong month');
        await click(q(el, 'ce-reject-confirm'));
        expect(lastCall('/auditor/closing/adjustments/4/reject').data).toEqual({ note: 'Wrong month' });
    });
    it('links the posted entry and the documents', async () => {
        const el = await mount(Adjustment, { tabs: ['closing'], currency: 'EGP', adjustment: adj({ status: 'approved', entry_id: 77, decided_by: 'Karim', decided_at: '2026-11-03 10:00' }), can_decide: false, waiting_for_other: false });
        expect(q(el, 'ce-entry').getAttribute('href')).toBe('/auditor/journal/77');
        expect(q(el, 'ce-file').querySelector('a').getAttribute('href')).toBe('/auditor/closing/files/2');
    });
});

describe('the words', () => {
    it('every wording used exists in English and Arabic', () => {
        for (const f of ['MonthEnd/Index', 'Auditor/Closing', 'Auditor/AdjustmentForm', 'Auditor/Adjustment']) {
            const src = readFileSync(`resources/js/Pages/${f}.vue`, 'utf8');
            const keys = new Set([...src.matchAll(/\bt\('((?:me|ce)_[a-z_0-9]*[a-z0-9])'/g)].map((m) => m[1]));
            for (const k of keys) { expect(ui.en[k], `${f}: ${k}`).toBeTruthy(); expect(ui.ar[k], `${f}: ${k}`).toBeTruthy(); }
        }
        for (const s of ['closed', 'open', 'future', 'current']) { expect(ui.en['me_state_' + s]).toBeTruthy(); expect(ui.ar['me_state_' + s]).toBeTruthy(); }
        for (const k of ['draft_invoices', 'open_shifts', 'draft_claims', 'unposted_bills', 'pending_adjustments']) { expect(ui.en['me_chk_' + k]).toBeTruthy(); expect(ui.ar['me_chk_' + k]).toBeTruthy(); }
        for (const k of ['year_not_ended', 'months_open', 'december_closed', 'already_closed', 'nothing_to_close']) { expect(ui.en['me_year_blocked_' + k]).toBeTruthy(); expect(ui.ar['me_year_blocked_' + k]).toBeTruthy(); }
        for (const e of ['period_closed', 'period_reopened', 'year_closed', 'year_reopened', 'adjustment_created', 'adjustment_approved', 'adjustment_rejected']) { expect(ui.en['ev_' + e]).toBeTruthy(); expect(ui.ar['ev_' + e]).toBeTruthy(); }
    });
    it('the plain-words rule: no accounting jargon on the month-end screen, in either language', () => {
        const banned = /journal|ledger|debit|credit|trial balance|account code|يومية|أستاذ|مدين\b|دائن|ميزان المراجعة/i;
        for (const lang of ['en', 'ar']) {
            for (const [k, v] of Object.entries(ui[lang])) if (k.startsWith('me_')) expect(String(v), `${lang}:${k}`).not.toMatch(banned);
        }
    });
});

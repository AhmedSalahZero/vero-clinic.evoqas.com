// @vitest-environment jsdom
// Vero Clinics — fixed assets screens (run: npm test)
// Location: tests/js/assets.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { reactive } from 'vue';
import { click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';
import { addMonths, allocate, equalLoanRows, equalRows, loanSum, planAmounts } from '@/lib/funding';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Index } = await import('@/Pages/Assets/Index.vue');
const { default: Form } = await import('@/Pages/Assets/Form.vue');
const { default: Show } = await import('@/Pages/Assets/Show.vue');
const { default: BillShow } = await import('@/Pages/Bills/Show.vue');
const sheet = JSON.parse(readFileSync('tests/Fixtures/funding_cases.json', 'utf8'));

beforeEach(() => reset());

const asset = (over = {}) => ({ id: 3, code: 'FA-0003', name: 'Ultrasound machine', name_ar: 'جهاز سونار', category: 'medical', status: 'active', branch: { name: 'Maadi', name_ar: 'المعادي' }, purchase_date: '2026-01-10',
    cost: 120000, life_months: 60, life_years: 5, start_month: '2026-01', accumulated: 20000, book_value: 100000, monthly: 2000, ...over });
const agreement = (diff = 0) => ({ medical: { register: 120000, books: 120000 - diff, difference: diff }, furniture: { register: 0, books: 0, difference: 0 }, accumulated: { register: 20000, books: 20000, difference: 0 } });
const indexProps = (over = {}) => ({
    assets: { data: [asset(), asset({ id: 4, code: 'FA-0004', name: 'Old chair', name_ar: null, category: 'furniture', branch: null, status: 'disposed', cost: 1000, accumulated: 1000, book_value: 0, monthly: 0 })], links: [], total: 2, from: 1, to: 2, prev_page_url: null, next_page_url: null },
    filters: { q: '', status: 'active' }, tiles: { cost: 120000, accumulated: 20000, book: 100000, monthly: 2000 }, agreement: agreement(),
    month: '2026-10', preview: { rows: [{ id: 3, code: 'FA-0003', name: 'Ultrasound machine', name_ar: null, branch_id: 1, from: '2026-09', to: '2026-10', amount: 4000 }], total: 4000 },
    runs: [{ id: 9, number: 'DR-2026-09-00001', month: '2026-09', status: 'posted', total: 2000 }, { id: 8, number: 'DR-2026-08-00001', month: '2026-08', status: 'posted', total: 2000 }], latest_run: 9,
    financing: { loans: [{ id: 1, code: 'LN-0001', lender: 'National Bank', principal: 45000, outstanding: 30000, status: 'active', next: { date: '2026-12-01', amount: 16500 }, asset: { id: 3, code: 'FA-0003', name: 'Ultrasound machine', name_ar: null } }], credit: [{ id: 5, number: 'BL-2026-11-00001', supplier: { name: 'MedSupply', name_ar: null }, payable: 20000, balance: 10000, next: { date: '2027-01-01', amount: 10000 }, asset: { id: 3, code: 'FA-0003', name: 'Ultrasound machine', name_ar: null } }] },
    tab: 'register', currency: 'EGP', this_month: '2026-11', ...over,
});

describe.each(['en', 'ar'])('the register in %s', (lang) => {
    it('shows the tiles, the assets and no raw keys', async () => {
        ctx.locale = lang;
        const el = await mount(Index, indexProps());
        expect(el.textContent).toContain(ui[lang].fa_title);
        expect(el.querySelectorAll('[data-asset]').length).toBe(2);
        expect(el.querySelectorAll('.tile').length).toBe(4);
        expect(el.textContent).not.toMatch(/\bfa_[a-z_]+/);
    });
});

describe('the register', () => {
    it('shows a sold asset as such and a status chip asks the server', async () => {
        const el = await mount(Index, indexProps());
        expect(el.querySelectorAll('[data-asset]')[1].textContent).toContain(ui.en.fa_status_disposed);
        expect(el.querySelectorAll('[data-asset]')[1].textContent).toContain(ui.en.fa_shared);
        await click(el.querySelector('[data-status="disposed"]'));
        expect(lastCall('/assets')).toMatchObject({ method: 'get', data: { status: 'disposed' } });
    });

    it('says whether the register agrees with the books, and where it does not', async () => {
        const ok = await mount(Index, indexProps());
        expect(ok.querySelector('[data-agree]').textContent).toContain(ui.en.fa_agree_ok);
        reset();
        const bad = await mount(Index, indexProps({ agreement: agreement(5000) }));
        expect(bad.querySelector('[data-agree]').textContent).toContain(ui.en.fa_agree_diff);
        expect(bad.querySelector('[data-agree-row="medical"] .neg')).toBeTruthy();
        expect(bad.querySelector('[data-agree-row="furniture"] .neg')).toBeFalsy();
    });

    it('the depreciation tab shows what is due with its total and a count on the tab', async () => {
        const el = await mount(Index, indexProps());
        expect(el.querySelector('[data-tab="depreciation"] .cnt').textContent).toBe('1');
        await click(el.querySelector('[data-tab="depreciation"]'));
        expect(el.querySelectorAll('[data-due]').length).toBe(1);
        expect(el.querySelector('[data-total]').textContent).toBe('4,000');
    });

    it('running depreciation sends the month; with nothing due the button is off', async () => {
        const el = await mount(Index, indexProps({ tab: 'depreciation' }));
        await click(el.querySelector('[data-act="run"]'));
        expect(lastCall('/assets/depreciation')).toMatchObject({ method: 'post', data: { month: '2026-10' } });
        reset();
        const none = await mount(Index, indexProps({ tab: 'depreciation', preview: { rows: [], total: 0 } }));
        expect(none.querySelector('[data-act="run"]').disabled).toBe(true);
        expect(none.querySelector('[data-none]')).toBeTruthy();
    });

    it('only the latest run can be cancelled, with a reason', async () => {
        const el = await mount(Index, indexProps({ tab: 'depreciation' }));
        expect(el.querySelectorAll('[data-act="ask-cancel"]').length).toBe(1);
        await click(el.querySelector('[data-act="ask-cancel"]'));
        expect(el.querySelector('[data-act="cancel-run"]').disabled).toBe(true);
        await type(el.querySelector('[data-cancel-form] input'), 'Wrong month');
        await click(el.querySelector('[data-act="cancel-run"]'));
        expect(lastCall('/assets/depreciation/9/cancel')).toMatchObject({ method: 'post', data: { reason: 'Wrong month' } });
    });

    it('the reason typed for a run is gone when the box is opened again', async () => {
        const el = await mount(Index, indexProps({ tab: 'depreciation' }));
        const ask = el.querySelector('[data-act="ask-cancel"]');
        await click(ask); await type(el.querySelector('[data-cancel-form] input'), 'Wrong month');
        await click(ask); await click(ask);
        expect(el.querySelector('[data-cancel-form] input').value).toBe('');
        expect(el.querySelector('[data-act="cancel-run"]').disabled).toBe(true);
    });
});

describe('the asset form', () => {
    const base = { a: null, locked: false, categories: ['medical', 'furniture'], branch_list: [{ id: 1, name: 'Maadi', name_ar: 'المعادي' }], suppliers: [{ id: 8, name: 'MedSupply', name_ar: null }], today: '2026-11-05', this_month: '2026-11', currency: 'EGP' };

    it('asks which branch pays the cash of a shared asset, and only then', async () => {
        const el = await mount(Form, { ...base, branch_list: [...base.branch_list, { id: 2, name: 'Dokki', name_ar: null }], cash_branch: 1 });
        const box = () => el.querySelector('[name="cash_branch_id"]');
        expect(box().value).toBe('1');
        await pick(box(), '2');
        await submit(el.querySelector('form'));
        expect(lastCall('/assets').data).toMatchObject({ branch_id: null, paid_from: 'cash', cash_branch_id: 2 });

        await pick(el.querySelector('[name="branch_id"]'), '1');
        expect(box()).toBeFalsy();
        await submit(el.querySelector('form'));
        expect(lastCall('/assets').data).toMatchObject({ branch_id: 1, cash_branch_id: null });
        await pick(el.querySelector('[name="branch_id"]'), '');
        await click(el.querySelector('[data-funding="credit"]'));
        expect(box()).toBeFalsy();                                   // nothing is paid now
        await type(el.querySelector('[name="down_payment"]'), '100');
        expect(box()).toBeTruthy();
        await pick(el.querySelector('[name="paid_from"]'), 'owner');
        expect(box()).toBeFalsy();
        expect((await mount(Form, { ...base, cash_branch: 1 })).querySelector('[name="cash_branch_id"]')).toBeFalsy();     // one branch
    });

    it('a purchase is sent with its cost, life in years, the start month (the month AFTER the purchase) and what it was paid from', async () => {
        const el = await mount(Form, base);
        await type(el.querySelector('[name="name"]'), 'Autoclave');
        await type(el.querySelector('[name="cost"]'), '30000');
        await type(el.querySelector('[name="life_years"]'), '8');
        await pick(el.querySelector('[name="paid_from"]'), 'bank');
        await submit(el.querySelector('form'));
        expect(lastCall('/assets')).toMatchObject({ method: 'post', data: { name: 'Autoclave', category: 'medical', source: 'purchase', cost: 30000, salvage_value: 0, opening_accumulated: 0, life_years: 8, start_month: '2026-12', paid_from: 'bank', branch_id: null, funding: 'paid', down_payment: 0, supplier_id: null, plan: [], loan_rows: [] } });
    });

    it('equipment already owned asks for what was written off and no longer for what it was paid from', async () => {
        const el = await mount(Form, base);
        expect(el.querySelector('[name="opening_accumulated"]')).toBeFalsy();
        await click(el.querySelector('[data-source="opening"]'));
        expect(el.querySelector('[name="paid_from"]')).toBeFalsy();
        await type(el.querySelector('[name="name"]'), 'X-ray unit');
        await type(el.querySelector('[name="cost"]'), '80000');
        await type(el.querySelector('[name="opening_accumulated"]'), '30000');
        await type(el.querySelector('[name="life_years"]'), '3.5');
        await submit(el.querySelector('form'));
        expect(lastCall('/assets').data).toMatchObject({ source: 'opening', opening_accumulated: 30000, paid_from: null, life_years: 3.5, cost: 80000 });
    });

    it('editing keeps the cost of a bought asset locked, and everything locked once depreciation has started', async () => {
        const a = { ...asset(), name_ar: null, serial_no: null, notes: null, salvage_value: 0, opening_accumulated: 0, source: 'purchase', branch_id: 1, paid_from: 'cash' };
        const bought = await mount(Form, { ...base, a });
        expect(bought.querySelector('[name="cost"]').disabled).toBe(true);
        expect(bought.querySelector('[name="life_years"]').disabled).toBe(false);
        expect(bought.querySelector('[data-source]')).toBeFalsy();
        reset();
        const started = await mount(Form, { ...base, a, locked: true });
        for (const n of ['life_years', 'start_month', 'salvage_value']) expect(started.querySelector(`[name="${n}"]`).disabled).toBe(true);
        expect(started.querySelector('[data-locked]')).toBeTruthy();
        await type(started.querySelector('[name="name"]'), 'Renamed');
        await submit(started.querySelector('form'));
        expect(lastCall('/assets/3')).toMatchObject({ method: 'patch', data: { name: 'Renamed' } });
    });

    it('the branch and the start month show why they were refused, and Shared can be chosen', async () => {
        ctx.errors = { branch_id: 'Pick your branch.', start_month: ui.en.fa_start_before };
        const two = { ...base, branch_list: [...base.branch_list, { id: 2, name: 'Dokki', name_ar: null }] };
        const el = await mount(Form, { ...two, a: { ...asset(), name_ar: null, serial_no: null, notes: null, salvage_value: 0, opening_accumulated: 0, source: 'opening', branch_id: 2, paid_from: null } });
        const branch = el.querySelector('[name="branch_id"]');
        expect(branch.closest('.fld').textContent).toContain('Pick your branch.');
        expect(el.querySelector('[name="start_month"]').closest('.fld').textContent).toContain(ui.en.fa_start_before);
        expect([...branch.options].map((o) => o.textContent)).toEqual([ui.en.fa_shared, 'Maadi', 'Dokki']);
        branch.value = ''; branch.dispatchEvent(new Event('change', { bubbles: true }));
        await submit(el.querySelector('form'));
        expect(lastCall('/assets/3').data.branch_id).toBeNull();
    });

    it('shows what the server refused', async () => {
        ctx.errors = { cost: 'The cost must be more than nothing.' };
        expect((await mount(Form, base)).textContent).toContain('The cost must be more than nothing.');
    });
});

describe('one asset', () => {
    const detail = (over = {}) => ({ ...asset(), serial_no: 'SN-77', notes: null, salvage_value: 10000, opening_accumulated: 0, source: 'purchase', paid_from: 'cash', last_month: '2026-08', disposed_on: null, disposal_method: null, disposal_proceeds: null, disposal_note: null, depreciable: 110000, ...over });
    const props = (over = {}) => ({ a: detail(), history: [{ id: 1, from: '2026-01', to: '2026-08', amount: 20000, run: 'DR-2026-08-00001' }], book_today: 94000, funding: { kind: 'paid', down_payment: 120000, bill: null, loan: null }, today: '2026-11-05', currency: 'EGP', locked: true, ...over });

    it('shows the value, what is written off, the history and the worth today', async () => {
        const el = await mount(Show, props());
        expect(el.querySelector('[data-book]').textContent).toBe('100,000');
        expect(el.querySelector('[data-acc]').textContent).toBe('20,000');
        expect(el.querySelectorAll('[data-history]').length).toBe(1);
        expect(el.querySelector('[data-book-now]').textContent).toContain('94,000');
    });

    it('selling asks for the date and the money, and sends where it went', async () => {
        const el = await mount(Show, props());
        await type(el.querySelector('[name="proceeds"]'), '90000');
        await pick(el.querySelector('[name="proceeds_to"]'), 'bank');
        await click(el.querySelector('[data-act="dispose"]'));
        expect(lastCall('/assets/3/dispose')).toMatchObject({ method: 'post', data: { method: 'sold', date: '2026-11-05', proceeds: 90000, proceeds_to: 'bank' } });
    });

    it('a shared asset: whose cash takes the money of the sale, and whose cash pays its loan', async () => {
        const cash_branches = [{ id: 1, name: 'Maadi', name_ar: null }, { id: 2, name: 'Dokki', name_ar: null }];
        const loan = { id: 1, code: 'LN-0001', lender: 'Bank', principal: 1000, outstanding: 500, status: 'active', cash_branches, cash_branch: 2, installments: [
            { id: 7, sequence: 1, due_date: '2026-11-01', principal: 500, interest: 0, total: 500, status: 'paid', paid_on: '2026-11-01', paid_from: 'cash', can_void: false },
            { id: 8, sequence: 2, due_date: '2026-12-01', principal: 500, interest: 0, total: 500, status: 'due', paid_on: null, paid_from: null, can_void: true }] };
        const el = await mount(Show, props({ cash_branches, cash_branch: 1, funding: { kind: 'loan', down_payment: 0, bill: null, loan } }));
        const into = () => el.querySelector('[name="cash_branch_id"]'), of = () => el.querySelector('[name="loan_cash_branch_id"]');
        expect([into(), of()]).toEqual([null, null]);
        await type(el.querySelector('[name="proceeds"]'), '900');
        expect(into().value).toBe('1');
        await pick(into(), '2');
        await click(el.querySelector('[data-act="dispose"]'));
        expect(lastCall('/assets/3/dispose').data).toMatchObject({ proceeds_to: 'cash', cash_branch_id: 2 });
        await pick(el.querySelector('[name="proceeds_to"]'), 'bank');
        expect(into()).toBeFalsy();
        await click(el.querySelector('[data-act="dispose"]'));
        expect(lastCall('/assets/3/dispose').data.cash_branch_id).toBeUndefined();

        await pick(el.querySelector('[data-loan] [name="paid_from"]'), 'cash');
        expect(of().value).toBe('2');                                                             // the branch that took the loan
        await pick(of(), '1');
        await click(el.querySelector('[data-act="pay-installment"]'));
        expect(lastCall('/loan-installments/8/pay').data).toMatchObject({ paid_from: 'cash', cash_branch_id: 1 });
        expect(el.querySelector('[data-act="void-installment"]')).toBeFalsy();                    // another branch paid it

        // the branch that took the loan is closed: the only open one is offered, though the sale has nothing to ask
        const one = await mount(Show, props({ cash_branches: [], cash_branch: 1, funding: { kind: 'loan', down_payment: 0, bill: null, loan: { ...loan, cash_branches: [cash_branches[0]], cash_branch: 1 } } }));
        await pick(one.querySelector('[data-loan] [name="paid_from"]'), 'cash');
        expect([...one.querySelector('[name="loan_cash_branch_id"]').options].map((o) => o.textContent)).toEqual(['Maadi']);

        const done = { ...loan, status: 'closed', installments: [loan.installments[0]] };
        expect((await mount(Show, props({ cash_branches, cash_branch: 1, funding: { kind: 'loan', down_payment: 0, bill: null, loan: done } }))).querySelector('[data-loan] [name="paid_from"]')).toBeFalsy();     // nothing to pay
    });

    it('scrapping sends no money, and selling for nothing sends no destination', async () => {
        const el = await mount(Show, props());
        await click(el.querySelector('[data-method="scrapped"]'));
        expect(el.querySelector('[name="proceeds"]')).toBeFalsy();
        await click(el.querySelector('[data-act="dispose"]'));
        expect(lastCall('/assets/3/dispose').data).toMatchObject({ method: 'scrapped', proceeds: 0, proceeds_to: null });
    });

    it('an empty price is sent as empty and a typed 0 as 0, and the refusal stands under the price', async () => {
        ctx.errors = { proceeds: 'The price is required.' };
        const el = await mount(Show, props());
        await click(el.querySelector('[data-act="dispose"]'));
        expect(lastCall('/assets/3/dispose').data).toMatchObject({ method: 'sold', proceeds: null, proceeds_to: null });
        expect(el.querySelector('[name="proceeds"]').closest('.fld').textContent).toContain('The price is required.');
        await type(el.querySelector('[name="proceeds"]'), '0');
        await click(el.querySelector('[data-act="dispose"]'));
        expect(lastCall('/assets/3/dispose').data).toMatchObject({ method: 'sold', proceeds: 0, proceeds_to: null });
    });

    it('once it is sold the page stops offering to sell, change or remove it, without loading again', async () => {
        const p = reactive(props({ locked: false }));
        const el = await mount(Show, p);
        expect(el.querySelector('[data-card="dispose"]')).toBeTruthy(); expect(el.querySelector('[data-act="edit"]')).toBeTruthy(); expect(el.querySelector('[data-card="remove"]')).toBeTruthy();
        Object.assign(p.a, { status: 'disposed', disposed_on: '2026-11-05', disposal_method: 'sold', disposal_proceeds: 90000 }); await tick();
        expect(el.querySelector('[data-card="dispose"]')).toBeFalsy(); expect(el.querySelector('[data-act="edit"]')).toBeFalsy(); expect(el.querySelector('[data-card="remove"]')).toBeFalsy();
        expect(el.querySelector('[data-disposed]').textContent).toContain('2026-11-05');
    });

    it('removing a mistake is offered only before depreciation, and needs a reason', async () => {
        expect((await mount(Show, props())).querySelector('[data-card="remove"]')).toBeFalsy();
        reset();
        const el = await mount(Show, props({ locked: false, history: [] }));
        await click(el.querySelector('[data-act="ask-remove"]'));
        expect(el.querySelector('[data-act="remove"]').disabled).toBe(true);
        await type(el.querySelector('[data-card="remove"] input'), 'Duplicate');
        await click(el.querySelector('[data-act="remove"]'));
        expect(lastCall('/assets/3/cancel')).toMatchObject({ method: 'post', data: { reason: 'Duplicate' } });
    });

    it('a sold asset says so and offers nothing more', async () => {
        const el = await mount(Show, props({ a: detail({ status: 'disposed', disposed_on: '2026-10-20', disposal_method: 'sold', disposal_proceeds: 90000 }), book_today: null }));
        expect(el.querySelector('[data-disposed]').textContent).toContain('2026-10-20');
        expect(el.querySelector('[data-disposed]').textContent).toContain('90,000');
        expect(el.querySelector('[data-card="dispose"]')).toBeFalsy();
        expect(el.querySelector('[data-act="edit"]')).toBeFalsy();
    });

    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        expect((await mount(Show, props())).textContent).not.toMatch(/\bfa_[a-z_]+/);
    });
});


describe('the funding rules — the same answers as the server (tests/Fixtures/funding_cases.json)', () => {
    for (const c of sheet.plans) {
        it(`plan: ${c.name}`, () => {
            const got = planAmounts(c.total, c.rows);
            expect(got.problem).toBe(c.problem);
            expect(got.rows.map((r) => [r.due_date, r.amount])).toEqual(c.problem === 'empty' || c.problem === 'negative' ? [] : got.rows.map((r) => [r.due_date, r.amount]));
            if (c.problem !== 'empty' && c.problem !== 'negative' && !c.problem) expect(got.rows.map((r) => [r.due_date, r.amount])).toEqual(c.out);
        });
    }
    for (const c of sheet.equal) {
        it(`equal installments: ${c.name}`, () => expect(equalRows(c.total, c.count, c.first, c.unit, c.every).map((r) => [r.due_date, r.amount])).toEqual(c.out));
    }
    for (const c of sheet.allocate) {
        it(`oldest first: ${c.name}`, () => expect(allocate(c.amounts, c.paid).map((r) => [r.amount, r.paid, r.remaining])).toEqual(c.out));
    }
    for (const c of sheet.loan_rows) {
        it(`loan rows: ${c.name}`, () => {
            const got = loanSum(c.loan, c.rows);
            expect(got.principal).toBe(c.principal);
            expect(got.interest).toBe(c.interest);
            expect(got.ok).toBe(c.problem === null);
        });
    }
    for (const c of sheet.equal_loan) {
        it(`equal loan repayments: ${c.name}`, () => expect(equalLoanRows(c.loan, c.interest, c.count, c.first, c.every).map((r) => [r.due_date, r.principal, r.interest])).toEqual(c.out));
    }
    it('months never overflow', () => {
        expect(addMonths('2027-01-31', 1)).toBe('2027-02-28');
        expect(addMonths('2028-01-31', 1)).toBe('2028-02-29');
        expect(addMonths('2026-12-15', 12)).toBe('2027-12-15');
    });
});

describe('buying on credit, in installments, or through a loan', () => {
    const base = { a: null, locked: false, categories: ['medical', 'furniture'], branch_list: [], suppliers: [{ id: 8, name: 'MedSupply', name_ar: null }], today: '2026-11-05', this_month: '2026-11', currency: 'EGP' };
    const fill = async (el, name = 'Ultrasound', cost = '30000') => {
        await type(el.querySelector('[name="name"]'), name);
        await type(el.querySelector('[name="cost"]'), cost);
        await type(el.querySelector('[name="life_years"]'), '5');
    };

    it('depreciation starts the month after the purchase, follows the date, and stops following once the person chooses', async () => {
        const el = await mount(Form, base);
        expect(el.querySelector('[name="start_month"]').value).toBe('2026-12');
        await type(el.querySelector('[name="purchase_date"]'), '2026-03-20');
        expect(el.querySelector('[name="start_month"]').value).toBe('2026-04');
        await type(el.querySelector('[name="start_month"]'), '2026-09');
        await type(el.querySelector('[name="purchase_date"]'), '2026-06-02');
        expect(el.querySelector('[name="start_month"]').value).toBe('2026-09');
        reset();
        const dec = await mount(Form, base);
        await type(dec.querySelector('[name="purchase_date"]'), '2026-12-31');
        expect(dec.querySelector('[name="start_month"]').value).toBe('2027-01');
    });

    it('pay now is the default; credit and loan open their own sections', async () => {
        const el = await mount(Form, base);
        expect(el.querySelector('[data-plan-card]')).toBeFalsy();
        expect(el.querySelector('[name="down_payment"]')).toBeFalsy();
        await click(el.querySelector('[data-funding="credit"]'));
        expect(el.querySelector('[data-plan-card]')).toBeTruthy();
        expect(el.querySelector('[name="down_payment"]')).toBeTruthy();
        await click(el.querySelector('[data-funding="loan"]'));
        expect(el.querySelector('[data-loan-card]')).toBeTruthy();
        expect(el.querySelector('[data-plan-card]')).toBeFalsy();
    });

    it('a credit purchase: part now, the rest in rows of a percentage or an amount, each with a due date', async () => {
        const el = await mount(Form, base);
        await fill(el);
        await click(el.querySelector('[data-funding="credit"]'));
        await type(el.querySelector('[name="down_payment"]'), '10000');
        await pick(el.querySelector('[name="supplier_id"]'), '8');
        await click(el.querySelector('[data-act="add-plan"]'));
        await click(el.querySelector('[data-act="add-plan"]'));
        const rows = el.querySelectorAll('[data-plan-row]');
        await type(rows[0].querySelector('[name="plan_value"]'), '60');
        await type(rows[0].querySelector('[name="plan_due"]'), '2026-12-01');
        await pick(rows[1].querySelector('[name="plan_mode"]'), 'amount');
        await type(rows[1].querySelector('[name="plan_value"]'), '8000');
        await type(rows[1].querySelector('[name="plan_due"]'), '2027-01-01');
        expect(el.querySelector('[data-plan-check]').classList.contains('bad')).toBe(false);           // 60% of 20,000 + 8,000 = 20,000
        await submit(el.querySelector('form'));
        expect(lastCall('/assets').data).toMatchObject({ funding: 'credit', down_payment: 10000, supplier_id: 8, paid_from: 'cash', cost: 30000,
            plan: [{ mode: 'percent', value: 60, due_date: '2026-12-01' }, { mode: 'amount', value: 8000, due_date: '2027-01-01' }], lender: null, loan_rows: [] });
    });

    it('the plan says when the rows do not add up, and by how much', async () => {
        const el = await mount(Form, base);
        await fill(el, 'Desk', '1000');
        await click(el.querySelector('[data-funding="credit"]'));
        await click(el.querySelector('[data-act="add-plan"]'));
        await type(el.querySelector('[data-plan-row] [name="plan_value"]'), '700');
        await pick(el.querySelector('[data-plan-row] [name="plan_mode"]'), 'amount');
        expect(el.querySelector('[data-plan-check]').classList.contains('bad')).toBe(true);
        expect(el.querySelector('[data-plan-check]').textContent).toContain('300');
    });

    it('installments every 30 days: the spacing and its unit can be changed before the rows are filled', async () => {
        const el = await mount(Form, base);
        await fill(el, 'Unit', '6000');
        await click(el.querySelector('[data-funding="credit"]'));
        await type(el.querySelector('[name="eq_count"]'), '2');
        await type(el.querySelector('[name="eq_every"]'), '30');
        await pick(el.querySelector('[name="eq_unit"]'), 'days');
        await type(el.querySelector('[name="eq_first"]'), '2026-11-10');
        await click(el.querySelector('[data-act="fill-plan"]'));
        const rows = el.querySelectorAll('[data-plan-row]');
        expect([...rows].map((r) => r.querySelector('[name="plan_due"]').value)).toEqual(['2026-11-10', '2026-12-10']);
    });

    it('"fill the rows" makes equal installments and the rows can then be edited or removed', async () => {
        const el = await mount(Form, base);
        await fill(el, 'Unit', '10000');
        await click(el.querySelector('[data-funding="credit"]'));
        await type(el.querySelector('[name="eq_count"]'), '3');
        await type(el.querySelector('[name="eq_first"]'), '2026-12-01');
        await click(el.querySelector('[data-act="fill-plan"]'));
        const rows = el.querySelectorAll('[data-plan-row]');
        expect(rows.length).toBe(3);
        expect([...rows].map((r) => r.querySelector('[name="plan_value"]').value)).toEqual(['3333.33', '3333.33', '3333.34']);
        expect([...rows].map((r) => r.querySelector('[name="plan_due"]').value)).toEqual(['2026-12-01', '2027-01-01', '2027-02-01']);
        expect(el.querySelector('[data-plan-check]').classList.contains('bad')).toBe(false);
        await click(el.querySelectorAll('[data-act="drop-plan"]')[2]);
        expect(el.querySelector('[data-plan-check]').classList.contains('bad')).toBe(true);
    });

    it('with no suppliers it says to add one first', async () => {
        const el = await mount(Form, { ...base, suppliers: [] });
        await click(el.querySelector('[data-funding="credit"]'));
        expect(el.querySelector('[data-no-suppliers]')).toBeTruthy();
    });

    it('a loan: the bank, the part paid now, and each repayment with its principal and interest', async () => {
        const el = await mount(Form, base);
        await fill(el, 'X-ray unit', '50000');
        await click(el.querySelector('[data-funding="loan"]'));
        await type(el.querySelector('[name="down_payment"]'), '5000');
        await pick(el.querySelector('[name="paid_from"]'), 'bank');
        await type(el.querySelector('[name="lender"]'), 'National Bank');
        expect(el.querySelector('[data-financed]').textContent).toContain('45,000');
        await type(el.querySelector('[name="lq_count"]'), '3');
        await type(el.querySelector('[name="lq_interest"]'), '2700');
        await type(el.querySelector('[name="lq_first"]'), '2027-01-01');
        await click(el.querySelector('[data-act="fill-loan"]'));
        expect(el.querySelectorAll('[data-loan-row]').length).toBe(3);
        expect(el.querySelector('[data-loan-check]').classList.contains('bad')).toBe(false);
        await submit(el.querySelector('form'));
        expect(lastCall('/assets').data).toMatchObject({ funding: 'loan', down_payment: 5000, paid_from: 'bank', lender: 'National Bank', supplier_id: null, plan: [],
            loan_rows: [{ due_date: '2027-01-01', principal: 15000, interest: 900 }, { due_date: '2027-02-01', principal: 15000, interest: 900 }, { due_date: '2027-03-01', principal: 15000, interest: 900 }] });
    });

    it('loan repayments: the spacing, each row\'s date and interest can be edited, and a row can be removed', async () => {
        const el = await mount(Form, base);
        await fill(el, 'X-ray unit', '50000');
        await click(el.querySelector('[data-funding="loan"]'));
        await type(el.querySelector('[name="lq_count"]'), '3');
        await type(el.querySelector('[name="lq_every"]'), '2');
        await type(el.querySelector('[name="lq_first"]'), '2027-01-01');
        await click(el.querySelector('[data-act="fill-loan"]'));
        const rows = () => el.querySelectorAll('[data-loan-row]');
        expect(rows().length).toBe(3);
        await type(rows()[0].querySelector('[name="loan_due"]'), '2027-01-15');
        await type(rows()[0].querySelector('[name="loan_interest"]'), '250');
        await click(rows()[2].querySelector('[data-act="drop-loan"]'));
        expect(rows().length).toBe(2);
        await submit(el.querySelector('form'));
        expect(lastCall('/assets').data.loan_rows[0]).toMatchObject({ due_date: '2027-01-15', interest: 250 });
        expect(lastCall('/assets').data.loan_rows).toHaveLength(2);
    });

    it('loan rows that do not add up to the loan are flagged', async () => {
        const el = await mount(Form, base);
        await fill(el, 'X-ray unit', '50000');
        await click(el.querySelector('[data-funding="loan"]'));
        await click(el.querySelector('[data-act="add-loan"]'));
        await type(el.querySelector('[data-loan-row] [name="loan_principal"]'), '20000');
        expect(el.querySelector('[data-loan-check]').classList.contains('bad')).toBe(true);
    });

    it('equipment already owned has no funding section at all', async () => {
        const el = await mount(Form, base);
        await click(el.querySelector('[data-source="opening"]'));
        expect(el.querySelector('[data-card="funding"]')).toBeFalsy();
        expect(el.querySelector('[name="start_month"]').value).toBe('2026-11');                       // this month for what is already owned
    });

    it('shows what the server refused about the plan', async () => {
        ctx.errors = { plan: 'The rows add up to 700.00, but 1,000.00 has to be covered (difference 300.00).' };
        const el = await mount(Form, base);
        await click(el.querySelector('[data-funding="credit"]'));
        expect(el.textContent).toContain('difference 300.00');
    });
});

describe('how an asset was paid for, on its page', () => {
    const detail = (over = {}) => ({ ...asset(), serial_no: null, notes: null, salvage_value: 0, opening_accumulated: 0, source: 'purchase', paid_from: 'cash', last_month: null, disposed_on: null, disposal_method: null, disposal_proceeds: null, disposal_note: null, depreciable: 120000, ...over });
    const show = (funding, over = {}) => ({ a: detail(), history: [], book_today: 120000, funding, today: '2026-11-05', currency: 'EGP', locked: false, ...over });
    const bill = (paid) => ({ id: 5, number: 'BL-2026-11-00001', status: 'posted', payable: 20000, paid, balance: 20000 - paid, supplier: { name: 'MedSupply', name_ar: null },
        plan: allocate([10000, 10000], paid).map((r, i) => ({ id: i + 1, due_date: ['2026-12-01', '2027-01-01'][i], ...r })) });

    it('a credit purchase shows the down payment, the plan with what is paid, and a link to pay on the bill', async () => {
        const el = await mount(Show, show({ kind: 'credit', down_payment: 10000, bill: bill(12500), loan: null }));
        expect(el.querySelector('[data-down]').textContent).toContain('10,000');
        const rows = el.querySelectorAll('[data-plan-row]');
        expect(rows.length).toBe(2);
        expect(rows[0].querySelector('[data-plan-status]').getAttribute('data-plan-status')).toBe('paid');
        expect(rows[1].querySelector('[data-plan-status]').getAttribute('data-plan-status')).toBe('part');
        expect(el.querySelector('[data-bill-balance]').textContent).toBe('7,500');
        expect(el.querySelector('[data-act="open-bill"]').getAttribute('href')).toBe('/bills/5');
    });

    it('nothing paid yet: every row is still to pay', async () => {
        const el = await mount(Show, show({ kind: 'credit', down_payment: 0, bill: bill(0), loan: null }));
        expect([...el.querySelectorAll('[data-plan-status]')].map((x) => x.getAttribute('data-plan-status'))).toEqual(['due', 'due']);
    });

    const loan = (paidFirst) => ({ id: 2, code: 'LN-0001', lender: 'National Bank', principal: 45000, status: 'active', outstanding: paidFirst ? 30000 : 45000, installments: [
        { id: 21, sequence: 1, due_date: '2026-12-01', principal: 15000, interest: 900, total: 15900, status: paidFirst ? 'paid' : 'due', paid_on: paidFirst ? '2026-12-01' : null, paid_from: paidFirst ? 'bank' : null },
        { id: 22, sequence: 2, due_date: '2027-01-01', principal: 15000, interest: 900, total: 15900, status: 'due', paid_on: null, paid_from: null },
        { id: 23, sequence: 3, due_date: '2027-02-01', principal: 15000, interest: 900, total: 15900, status: 'due', paid_on: null, paid_from: null }] });

    it('a loan shows what is still owed to the bank and pays one repayment from cash or the bank', async () => {
        const el = await mount(Show, show({ kind: 'loan', down_payment: 5000, bill: null, loan: loan(true) }));
        expect(el.querySelector('[data-outstanding]').textContent).toContain('30,000');
        expect(el.querySelectorAll('[data-installment]').length).toBe(3);
        expect(el.querySelectorAll('[data-act="pay-installment"]').length).toBe(2);
        await pick(el.querySelector('[name="paid_from"]'), 'cash');
        await click(el.querySelectorAll('[data-act="pay-installment"]')[0]);
        expect(lastCall('/loan-installments/22/pay')).toMatchObject({ method: 'post', data: { paid_from: 'cash', paid_on: '2026-11-05' } });
    });

    it('a paid repayment can be cancelled with a reason', async () => {
        const el = await mount(Show, show({ kind: 'loan', down_payment: 5000, bill: null, loan: loan(true) }));
        await click(el.querySelector('[data-act="void-installment"]'));
        expect(el.querySelector('[data-act="void-confirm"]').disabled).toBe(true);
        await type(el.querySelector('[data-void-form] input'), 'Wrong account');
        await click(el.querySelector('[data-act="void-confirm"]'));
        expect(lastCall('/loan-installments/21/void')).toMatchObject({ method: 'post', data: { reason: 'Wrong account' } });
    });

    it('the reason typed for one repayment does not wait in the box of the next', async () => {
        const two = loan(true); Object.assign(two.installments[1], { status: 'paid', paid_on: '2027-01-01', paid_from: 'bank' });
        const el = await mount(Show, show({ kind: 'loan', down_payment: 5000, bill: null, loan: two }));
        const ask = el.querySelectorAll('[data-act="void-installment"]');
        await click(ask[0]); await type(el.querySelector('[data-void-form] input'), 'Wrong account');
        await click(ask[1]);
        expect(el.querySelector('[data-void-form] input').value).toBe('');
        expect(el.querySelector('[data-act="void-confirm"]').disabled).toBe(true);
    });

    it('a fully repaid loan says so', async () => {
        const closed = { ...loan(true), status: 'closed', outstanding: 0 };
        const el = await mount(Show, show({ kind: 'loan', down_payment: 5000, bill: null, loan: closed }));
        expect(el.querySelector('[data-loan]').textContent).toContain(ui.en.fa_loan_status_closed);
    });

    it.each(['en', 'ar'])('opens in %s with no raw keys', async (lang) => {
        ctx.locale = lang;
        expect((await mount(Show, show({ kind: 'loan', down_payment: 5000, bill: null, loan: loan(true) }))).textContent).not.toMatch(/\bfa_[a-z_]+/);
    });
});

describe('loans and credit on the register screen', () => {
    it('lists the loans and the unpaid credit purchases with the next payment', async () => {
        const el = await mount(Index, indexProps({ tab: 'financing' }));
        expect(el.querySelector('[data-loan-row]').textContent).toContain('National Bank');
        expect(el.querySelector('[data-loan-row]').textContent).toContain('2026-12-01');
        expect(el.querySelector('[data-credit-row]').textContent).toContain('MedSupply');
        expect(el.querySelector('[data-credit-row]').textContent).toContain('10,000');
    });

    it('says when there is nothing', async () => {
        const el = await mount(Index, indexProps({ tab: 'financing', financing: { loans: [], credit: [] } }));
        expect(el.querySelectorAll('.mute')[0]).toBeTruthy();
        expect(el.textContent).toContain(ui.en.fa_fin_none);
    });
});

describe('the supplier bill of an asset', () => {
    const billProps = (over = {}) => ({ bill: { id: 5, number: 'BL-2026-11-00001', ref: null, date: '2026-11-05', due: '2026-12-01', supplier: { name: 'MedSupply', name_ar: null }, net: 20000, vat_rate: 0, vat: 0, wht_rate: 0, wht: 0, payable: 20000, paid: 0, balance: 20000,
        status: 'unpaid', notes: null, cancel_reason: null, has_receipt: false, entry_id: 1, lines: [], payments: [], asset: { id: 3, code: 'FA-0003', name: 'Ultrasound', name_ar: null },
        plan: [{ id: 1, due_date: '2026-12-01', amount: 10000, paid: 0, remaining: 10000 }, { id: 2, due_date: '2027-01-01', amount: 10000, paid: 0, remaining: 10000 }], ...over }, currency: 'EGP', today: '2026-11-05', branch: 1, balances: { cash: 0, bank: 0 }, can_pay: true });

    it('shows which asset it bought and its plan, and cannot be cancelled on its own', async () => {
        const el = await mount(BillShow, billProps());
        expect(el.querySelector('[data-test="px-asset-link"]').getAttribute('href')).toBe('/assets/3');
        expect(el.querySelectorAll('[data-test="px-plan-row"]').length).toBe(2);
        expect(el.querySelector('[data-test="px-cancel-open"]')).toBeFalsy();
        expect(el.querySelector('[data-test="px-pay-open"]')).toBeTruthy();
    });

    it('an ordinary bill is unchanged: its lines, and the cancel button', async () => {
        const el = await mount(BillShow, billProps({ asset: null, plan: [], lines: [{ description: 'Rent', category: { name: 'Rent', name_ar: null }, amount: 20000 }] }));
        expect(el.querySelector('[data-test="px-asset-bill"]')).toBeFalsy();
        expect(el.querySelectorAll('[data-test="px-bill-line"]').length).toBe(1);
        expect(el.querySelector('[data-test="px-cancel-open"]')).toBeTruthy();
    });
});

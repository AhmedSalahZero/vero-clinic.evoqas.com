// Suppliers, bills, expenses, tax, statements, assets, opening balances, adjustments, closing.
import { BEFORE, C1, NOW, R, check, TAG, THIS, TODAY, day, last, mine, one, pdf, reason, send } from './saves-core.mjs';

export default async function () {
    const by = 'accountant', no = ['pharmacy', 'reception'], old = `${BEFORE}-10`;
    // ── suppliers and bills: 200 + 14% = 228 ──
    await R('POST suppliers', { by, deny: ['reception', 'nurse'], body: () => ({ name: `Saved supplier ${TAG}` }), count: ['suppliers'], bad: [[{ name: '' }, ['name']], [{ name: 'Supplier Maadi' }, ['name']]], vue: 'Pages/Bills/Index' });
    await R('PATCH suppliers/{supplier}', { by, deny: ['reception', 'nurse'], path: () => `/suppliers/${last('suppliers')}`, body: () => ({ name: `Saved supplier ${TAG}`, phone: '01012345678' }), after: ['select phone from suppliers order by id desc limit 1', '01012345678'], many: true, bad: [[{ name: '' }, ['name']], [{ name: 'Supplier Maadi' }, ['name']]], vue: 'Pages/Bills/Supplier' });
    const cat = () => Number(one(`select id from expense_categories where company_id=${C1} limit 1`)), bill = () => last('supplier_bills');
    const body = () => ({ supplier_id: Number(last('suppliers')), bill_date: TODAY, due_date: TODAY, vat: true, wht: false, lines: [{ category_id: cat(), description: 'Gloves', amount: 200 }] });
    await R('POST bills', { by, deny: ['reception', 'nurse'], body, count: ['supplier_bills'], bad: [[{ supplier_id: null, bill_date: '' }, ['supplier_id', 'bill_date']], [{ lines: [{ category_id: null, description: '', amount: 0 }] }, ['lines']]], vue: 'Pages/Bills/Form' });
    await R('POST bills/{bill}/pay', { by, deny: ['reception', 'nurse'], path: () => `/bills/${bill()}/pay`, body: () => ({ amount: 100, paid_from: 'bank', paid_on: TODAY }), count: ['supplier_payments'], bad: [[{ amount: 5000 }, ['amount']], [{ paid_from: '' }, ['paid_from']]], vue: 'Pages/Bills/Show' });
    await R('POST bill-payments/{payment}/void', { by, deny: ['reception', 'nurse'], path: () => `/bill-payments/${last('supplier_payments')}/void`, body: () => ({ reason: 'Wrong bank' }), after: ['select voided_at is not null from supplier_payments order by id desc limit 1', 1], bad: reason, vue: 'Pages/Bills/Show' });
    await R('POST bills/{bill}/cancel', { by, deny: ['reception', 'nurse'], path: () => `/bills/${bill()}/cancel`, body: () => ({ reason: 'Wrong supplier' }), after: ['select status from supplier_bills order by id desc limit 1', 'cancelled'], bad: reason, vue: 'Pages/Bills/Show' });
    // ── expenses ──
    await R('POST expense-categories', { by, deny: no, body: () => ({ name: `Saved kind ${TAG}`, account_code: '5200' }), count: ['expense_categories'], bad: [[{ name: '' }, ['name']], [{ account_code: '9' }, ['account_code']]], vue: 'Pages/Expenses/Index' });
    await R('POST expenses', { by, deny: no, body: () => ({ expense_date: TODAY, category_id: cat(), description: 'Water', net: 100, vat: true, paid_from: 'bank' }), count: ['expenses'], bad: [[{ net: 0, description: '' }, ['net', 'description']], [{ expense_date: '2099-01-01' }, ['expense_date']], [{ category_id: null }, ['category_id']]], vue: 'Pages/Expenses/Index' });
    await R('POST expenses/{expense}/void', { by, deny: no, path: () => `/expenses/${last('expenses')}/void`, body: () => ({ reason: 'Typed twice' }), after: ['select status from expenses order by id desc limit 1', 'voided'], bad: reason, vue: 'Pages/Expenses/Index' });
    // ── cash and bank: the owner puts 500 in the bank, and the movement is voided ──
    await R('POST money', { by, deny: [...no, 'cashier'], body: () => ({ kind: 'owner_in', amount: 500, moved_on: TODAY, place: 'bank' }), count: ['money_movements'], bad: [[{ kind: '', amount: 0 }, ['kind', 'amount']], [{ moved_on: '2099-01-01' }, ['moved_on']], [{ place: '' }, ['place']]], vue: 'Pages/Money/Index' });
    await R('POST money/{movement}/void', { by, deny: [...no, 'cashier'], path: () => `/money/${last('money_movements')}/void`, body: () => ({ reason: 'Typed twice' }), after: ['select status from money_movements order by id desc limit 1', 'voided'], bad: reason, vue: 'Pages/Money/Index' });
    // ── tax of last month: one expense of 100 + 14 ──
    await send(by, 'POST', '/bills', { ...body(), bill_date: old, due_date: old });
    await R('POST tax/file', { by, deny: no, body: () => ({ month: BEFORE }), count: ['tax_filings', `company_id=${C1}`] });
    { const n = one('select count(*) from tax_filings'), [r] = await send(by, 'POST', '/tax/file', { month: 'x' }); check('POST tax/file: a month that is no month files nothing', one('select count(*) from tax_filings') === n && !r.flash?.success, JSON.stringify(r).slice(0, 200)); await send('owner', 'POST', '/tax/reopen', { month: BEFORE, reason: 'Reset' }); await send(by, 'POST', '/tax/file', { month: BEFORE }); }
    await R('POST tax/reopen', { by: 'owner', deny: [...no, 'accountant'], body: () => ({ month: BEFORE, reason: 'A late bill' }), bad: reason, vue: 'Pages/Tax/Index' });
    await R('POST tax/payments', { by, deny: no, body: () => ({ kind: 'vat', amount: 30, paid_from: 'bank', paid_on: TODAY }), count: ['tax_payments'], bad: [[{ amount: 0 }, ['amount']], [{ paid_on: '' }, ['paid_on']]], vue: 'Pages/Tax/Index' });
    if (last('tax_payments')) await R('POST tax/payments/{payment}/void', { by, deny: no, path: () => `/tax/payments/${last('tax_payments')}/void`, body: () => ({ reason: 'Not paid' }), after: ['select voided_at is not null from tax_payments order by id desc limit 1', 1], bad: reason, vue: 'Pages/Tax/Index' });
    await R('POST statements/issue', { by, deny: no, body: () => ({ from: `${THIS}-01`, to: TODAY, compare: false }), count: ['statement_issues'], bad: [[{ from: '' }, ['from']], [{ to: '2099-01-01' }, ['to']]], vue: 'Pages/Statements/Issue' });
    // ── assets: 12,000 over 5 years, half paid by a loan of two parts ──
    const next = (n) => day(new Date(NOW.getFullYear(), NOW.getMonth() + n, 1));
    const asset = { name: `Saved device ${TAG}`, category: 'medical', purchase_date: old, cost: 12000, source: 'purchase', life_years: 5, start_month: BEFORE, funding: 'loan', lender: 'Nile Bank', down_payment: 0, loan_rows: [{ due_date: TODAY, principal: 6000, interest: 100 }, { due_date: next(1), principal: 6000, interest: 100 }] };
    const dev = () => `/assets/${last('fixed_assets', `name like 'Saved device ${TAG}%'`)}`;
    await R('POST assets', { by, deny: no, body: () => asset, count: ['fixed_assets'], bad: [[{ name: '', cost: 0, life_years: '' }, ['name', 'cost', 'life_years']]], vue: 'Pages/Assets/Form' });
    await R('PATCH assets/{asset}', { by, deny: no, path: dev, body: () => ({ ...asset, serial_no: 'SN-1' }), after: ['select serial_no from fixed_assets order by id desc limit 1', 'SN-1'], bad: [[{ name: '' }, ['name']]], vue: 'Pages/Assets/Form' });
    const part = () => one(`select id from loan_installments order by id desc limit 1 offset 1`);
    await R('POST loan-installments/{installment}/pay', { by, deny: no, path: () => `/loan-installments/${part()}/pay`, body: () => ({ paid_from: 'bank', paid_on: TODAY }), after: ['select status from loan_installments order by id desc limit 1 offset 1', 'paid'], bad: [[{ paid_from: '' }, ['paid_from']]], vue: 'Pages/Assets/Show' });
    await R('POST loan-installments/{installment}/void', { by, deny: no, path: () => `/loan-installments/${part()}/void`, body: () => ({ reason: 'Bank refused' }), after: ["select status<>'paid' from loan_installments order by id desc limit 1 offset 1", 1], bad: reason, vue: 'Pages/Assets/Show' });
    await R('POST assets/depreciation', { by, deny: no, body: () => ({ month: BEFORE }), count: ['depreciation_runs'], bad: [[{ month: '' }, ['month']]], vue: 'Pages/Assets/Index' });
    await R('POST assets/depreciation/{run}/cancel', { by, deny: no, path: () => `/assets/depreciation/${last('depreciation_runs')}/cancel`, body: () => ({ reason: 'Wrong month' }), after: ['select status from depreciation_runs order by id desc limit 1', 'cancelled'], bad: reason, vue: 'Pages/Assets/Index' });
    await R('POST assets/{asset}/cancel', { by, deny: no, body: () => ({ reason: 'Never bought' }), path: () => `${dev()}/cancel`, after: ['select status from fixed_assets order by id desc limit 1', 'cancelled'], bad: reason, vue: 'Pages/Assets/Show' });
    await send(by, 'POST', '/assets', { ...asset, name: `Saved device ${TAG} two`, funding: 'paid', paid_from: 'bank', lender: null, loan_rows: [] });
    await R('POST assets/{asset}/dispose', { by, deny: no, path: () => `${dev()}/dispose`, body: () => ({ method: 'sold', date: TODAY, proceeds: 9000, proceeds_to: 'bank' }), after: ["select status<>'active' from fixed_assets order by id desc limit 1", 1], bad: [[{ method: '', date: '' }, ['method', 'date']]], vue: 'Pages/Assets/Show' });
    // ── opening balances ──
    await R('POST opening-balances', { by, deny: no, body: () => ({ as_of: `${BEFORE}-01`, cash: [{ branch_id: 1, amount: 700 }], bank: 3000 }), count: ['opening_balances'], bad: [[{ as_of: '' }, ['as_of']], [{ bank: -5 }, ['bank']]], vue: 'Pages/OpeningBalance/Index' });
    // money has moved since, so it can no longer be cleared (clearing one that may be cleared: import.mjs, on the screen)
    await R('POST opening-balances/{openingBalance}/clear', { by: 'owner', deny: no, twice: false, path: () => `/opening-balances/${mine('opening_balances')}/clear`, body: () => ({ reason: 'Wrong bank' }), bad: [...reason, [{ reason: 'Wrong bank' }, ['clear']]], after: ['select status from opening_balances where company_id=1 order by id desc limit 1', 'posted'], refusedOnly: true, vue: 'Pages/OpeningBalance/Index' });
    // ── the auditor's area ──
    await R('POST auditor/journal/{entry}/reverse', { by: 'owner', deny: [...no, 'accountant'], path: () => `/auditor/journal/${mine('journal_entries')}/reverse`, body: () => ({ reason: 'Asked by the auditor' }), bad: reason, vue: 'Pages/Auditor/Entry' });
    const adj = { entry_date: TODAY, memo: `Accrued water ${TAG}`, lines: [{ account_code: '5200', debit: 40, credit: 0 }, { account_code: '2000', debit: 0, credit: 40 }] };
    await R('POST auditor/closing', { by, deny: [...no, 'owner'], body: () => adj, file: pdf('files[]'), count: ['adjustment_entries'], bad: [[{ memo: '', lines: [] }, ['memo', 'lines', 'files']]], vue: 'Pages/Auditor/AdjustmentForm' });
    const last_ = () => last('adjustment_entries');
    await R('POST auditor/closing/adjustments/{adjustment}/reject', { by: 'auditor', deny: no, path: () => `/auditor/closing/adjustments/${last_()}/reject`, body: () => ({ note: 'No paper for it' }), after: ['select status from adjustment_entries order by id desc limit 1', 'rejected'], bad: [[{ note: '' }, ['note']]], vue: 'Pages/Auditor/Adjustment' });
    await send(by, 'POST', '/auditor/closing', { ...adj, memo: `Accrued water again ${TAG}` }, { file: pdf('files[]') });
    await R('POST auditor/closing/adjustments/{adjustment}/approve', { by: 'auditor', deny: no, path: () => `/auditor/closing/adjustments/${last_()}/approve`, after: ['select status from adjustment_entries order by id desc limit 1', 'approved'] });
    // ── closing: this clinic has an auditor, so it is the auditor who closes ──
    const y = Number(BEFORE.slice(0, 4)) - 1, dec = `${y}-12`;
    await R('POST month-end/close', { by: 'auditor', deny: no, body: () => ({ month: `${y}-01`, acknowledge: true }), count: ['accounting_periods', "status='closed'"], bad: [[{ month: 'x' }, ['month']]], vue: 'Pages/MonthEnd/Index' });
    await R('POST month-end/reopen', { by: 'auditor', deny: no, body: () => ({ month: `${y}-01`, reason: 'A late paper' }), count: ['accounting_periods', "status='closed'"], rows: -1, bad: reason, vue: 'Pages/MonthEnd/Index' });
    for (let m = 1; m <= 12; m++) await send('auditor', 'POST', '/month-end/close', { month: `${y}-${String(m).padStart(2, '0')}`, acknowledge: true, n: m });
    await R('POST month-end/year/close', { by: 'auditor', deny: no, body: () => ({ year: y }), bad: [[{ year: 'x' }, ['year']]], vue: 'Pages/MonthEnd/Index' });
    await R('POST month-end/year/reopen', { by: 'auditor', deny: no, body: () => ({ year: y, reason: 'A late paper' }), bad: reason, vue: 'Pages/MonthEnd/Index' });
}

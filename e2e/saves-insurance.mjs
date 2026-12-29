// Insurers, contracts and claims.
import { R, TAG, TODAY, ahead, ago, last, one, reason, send, sql } from './saves-core.mjs';

export default async function () {
    const ins = () => last('insurers', `name like 'Saved cover ${TAG}%'`), body = { name: `Saved cover ${TAG}`, type: 'insurance', credit_terms_days: 30, is_active: true };
    await R('POST insurers', { by: 'accountant', deny: ['pharmacy', 'reception'], body: () => body, count: ['insurers'], bad: [[{ name: '', credit_terms_days: 999 }, ['name', 'credit_terms_days']], [{ email: 'x', credit_limit: -1 }, ['email', 'credit_limit']]], vue: 'Pages/Insurers/Form' });
    await R('PATCH insurers/{insurer}', { by: 'accountant', deny: ['pharmacy', 'reception'], path: () => `/insurers/${ins()}`, body: () => ({ ...body, credit_terms_days: 45 }), after: ['select credit_terms_days from insurers order by id desc limit 1', 45], bad: [[{ name: '' }, ['name']]], vue: 'Pages/Insurers/Form' });
    await R('POST insurers/{insurer}/contracts', { by: 'accountant', deny: ['pharmacy', 'reception'], path: () => `/insurers/${ins()}/contracts`, body: () => ({ name: 'Staff', starts_on: ago(60), copay_percent: 10, unlisted_covered: true, is_active: true, items: [{ service_id: 1, price: 400, covered: true, needs_approval: false }] }), count: ['insurer_contracts'], bad: [[{ name: '', copay_percent: 120 }, ['name', 'copay_percent']], [{ ends_on: ago(90) }, ['ends_on']]], vue: 'Pages/Insurers/ContractForm' });
    await R('PATCH contracts/{contract}', { by: 'accountant', deny: ['pharmacy', 'reception'], path: () => `/contracts/${last('insurer_contracts')}`, body: () => ({ name: 'Staff', starts_on: ago(60), copay_percent: 25, unlisted_covered: true, is_active: true, items: [] }), after: ['select copay_percent from insurer_contracts order by id desc limit 1', '25.00'], bad: [[{ copay_percent: '' }, ['copay_percent']]], vue: 'Pages/Insurers/ContractForm' });
    await R('PATCH insurers/{insurer}/toggle-active', { by: 'accountant', deny: ['pharmacy', 'reception'], path: () => `/insurers/${ins()}/toggle-active`, after: ['select is_active from insurers order by id desc limit 1', 0] });

    // three insured bills of 300, 240 each on the insurer (the way the seed makes them)
    const [cover, patient] = [one("select insurer_id from invoices where number='T-103'"), 1];
    const make = (n) => { sql(`insert into invoices (company_id,branch_id,patient_id,insurer_id,number,series_ym,seq,status,invoice_date,currency,exchange_rate,subtotal,total,patient_share,insurer_share,issued_at,created_at) values (1,1,${patient},${cover},'S-${TAG}-${n}','2612',${9000 + n},'issued','${TODAY}','EGP',1,300,300,60,240,now(),now())`); return Number(last('invoices')); };
    const [a, b, d] = [1, 2, 3].map(make);
    const claim = () => last('claims'), at = (x = '') => `/claims/${claim()}${x}`, no = ['pharmacy', 'doctor'], by = 'accountant', vue = 'Pages/Claims/Show';
    const status = (s) => [`select status from claims order by id desc limit 1`, s], line = (i) => Number(one(`select id from claim_invoices where claim_id=${claim()} and invoice_id=${i}`));
    await R('POST claims', { by, deny: no, body: () => ({ insurer_id: Number(cover), invoice_ids: [a, b] }), count: ['claims'], bad: [[{ insurer_id: null, invoice_ids: [] }, ['insurer_id', 'invoice_ids']]], vue: 'Pages/Claims/Index' });
    await R('POST claims/{claim}/add', { by, deny: no, path: () => at('/add'), body: () => ({ invoice_ids: [d] }), count: ['claim_invoices'], bad: [[{ invoice_ids: [] }, ['invoice_ids']]], vue });
    await R('POST claims/{claim}/remove', { by, deny: no, path: () => at('/remove'), body: () => ({ invoice_id: d }), count: ['claim_invoices'], rows: -1, bad: [[{ invoice_id: null }, ['invoice_id']]], vue });
    await R('POST claims/{claim}/submit', { by, deny: no, path: () => at('/submit'), body: () => ({ reference: 'R-1', submitted_on: TODAY }), after: status('submitted'), bad: [[{ submitted_on: ahead(3) }, ['submitted_on']]], vue });
    await R('POST claims/{claim}/pending', { by, deny: no, path: () => at('/pending'), after: status('pending') });
    // the first accepted, the second refused
    await R('POST claims/{claim}/respond', { by, deny: no, path: () => at('/respond'), body: () => ({ answers: [{ claim_invoice_id: line(a), approved: 240 }, { claim_invoice_id: line(b), approved: 0, reason: 'Not covered' }] }), after: ['select sum(approved) from claim_invoices where claim_id=(select max(id) from claims)', '240.00'], bad: [[{ answers: [] }, ['answers']]], vue });
    await R('POST claims/{claim}/pay', { by, deny: ['pharmacy', 'doctor'], path: () => at('/pay'), body: () => ({ method: 'transfer', gross: 240, withheld: 0, received_on: TODAY }), count: ['claim_payments'], bad: [[{ gross: 99999 }, ['gross']], [{ received_on: ahead(2) }, ['received_on']]], vue });
    await R('POST claim-payments/{claimPayment}/void', { by, deny: no, path: () => `/claim-payments/${last('claim_payments')}/void`, body: () => ({ reason: 'Bounced' }), after: ['select status from claim_payments order by id desc limit 1', 'voided'], bad: reason, vue });
    await R('POST claims/{claim}/writeoff', { by, deny: no, path: () => at('/writeoff'), body: () => ({ claim_invoice_id: line(a), amount: 40, reason: 'Gave up' }), count: ['claim_writeoffs'], bad: [[{ amount: 0, reason: '' }, ['amount', 'reason']], [{ amount: 5000 }, ['amount']]], vue });
    await R('POST claims/{claim}/release', { by, deny: no, path: () => at('/release'), body: () => ({ claim_invoice_id: line(b) }), after: [`select state<>'open' from claim_invoices where invoice_id=${b} order by id desc limit 1`, 1] });
    await R('POST claims/{claim}/resubmit', { by, deny: no, path: () => at('/resubmit') });
    await send(by, 'POST', '/claims', { insurer_id: Number(cover), invoice_ids: [d] });
    await R('DELETE claims/{claim}', { by, deny: no, path: at, count: ['claims'], rows: -1 });
}
